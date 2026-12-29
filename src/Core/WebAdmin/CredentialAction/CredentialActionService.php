<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\CredentialAction;

use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Mail\PasswordResetMailSenderInterface;
use App\Core\WebAdmin\Security\ConstantTime;
use App\Core\WebAdmin\Security\EmailAddress;
use App\Core\WebAdmin\Security\ExceptionTraceGuard;
use App\Core\WebAdmin\Security\InvalidEmailAddress;
use App\Core\WebAdmin\Security\InvalidPassword;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\UuidGeneratorInterface;
use App\Core\WebAdmin\Support\WebAdminLocale;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Credential recovery/activation domain, isolated from login sessions.
 *
 * Raw link, browser-session, CSRF and password values remain process-local.
 * The persistence boundary receives only hashes or password hashes.
 */
final class CredentialActionService
{
    public const INVITATION = 'invite';
    public const PASSWORD_RESET = 'password_reset';

    private const RESET_IDENTIFIER_ACTION = 'password_reset.identifier';
    private const RESET_IP_ACTION = 'password_reset.ip';
    private const LOGIN_IDENTIFIER_ACTION = 'login.identifier';
    private const CHANGE_ACCOUNT = 'password_change.account';
    private const CHANGE_IP = 'password_change.ip';
    private const ACTION_IDLE_TTL_SECONDS = 900;
    private const ACTION_ABSOLUTE_TTL_SECONDS = 1800;

    private readonly PasswordHasher $passwordHasher;

    public function __construct(
        private readonly CredentialActionRepository $repository,
        private readonly WebAdminConfig $config,
        private readonly SecurityKey $securityKey,
        private readonly ClockInterface $clock,
        private readonly UuidGeneratorInterface $uuidGenerator,
        ?PasswordHasher $passwordHasher = null,
        private readonly SecureTokenGenerator $tokenGenerator =
            new SecureTokenGenerator(),
        private readonly CredentialActionRateLimitPolicy $rateLimitPolicy =
            new CredentialActionRateLimitPolicy(),
        private readonly ?PasswordResetMailSenderInterface
            $passwordResetMailSender = null
    ) {
        ExceptionTraceGuard::assertEnabled();
        $this->passwordHasher = $passwordHasher
            ?? PasswordHasher::productive();
    }

    public static function isSupportedPurpose(string $purpose): bool
    {
        return in_array($purpose, [
            self::INVITATION,
            self::PASSWORD_RESET,
        ], true);
    }

    /**
     * An active account or a pristine, protected bootstrap owner can request
     * one short-lived reset link. This request never creates outbox work.
     */
    public function requestPasswordReset(
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] string $remoteAddress,
        #[\SensitiveParameter] ?string $userAgent = null,
        string $locale = 'und'
    ): PasswordResetRequestResult {
        $now = $this->now();
        $canonicalEmail = $this->canonicalEmailOrNull($email);
        $identifierHash = $this->identifierSubjectHash(
            $email,
            $canonicalEmail,
            self::RESET_IDENTIFIER_ACTION
        );
        $ipHash = $this->ipSubjectHash(
            $remoteAddress,
            self::RESET_IP_ACTION
        );
        $userAgentHash = $this->userAgentSubjectHash($userAgent);
        $safeLocale = $this->safeLocale($locale);

        $delivery = $this->repository->transaction(function () use (
            $canonicalEmail,
            $identifierHash,
            $ipHash,
            $userAgentHash,
            $safeLocale,
            $now
        ): ?PasswordResetDelivery {
            $identifierLimit = $this->readRateLimit(
                self::RESET_IDENTIFIER_ACTION,
                $identifierHash,
                $now
            );
            $ipLimit = $this->readRateLimit(
                self::RESET_IP_ACTION,
                $ipHash,
                $now
            );
            $limited = $identifierLimit['blocked'] || $ipLimit['blocked'];

            $this->recordRequest(
                self::RESET_IDENTIFIER_ACTION,
                $identifierHash,
                $identifierLimit,
                $this->rateLimitPolicy->identifierRequestLimit(),
                $now
            );
            $this->recordRequest(
                self::RESET_IP_ACTION,
                $ipHash,
                $ipLimit,
                $this->rateLimitPolicy->ipRequestLimit(),
                $now
            );

            $initial = !$limited && $canonicalEmail !== null
                ? $this->repository->lockPendingInitialInvitations($canonicalEmail) : null;
            $user = $this->repository->findUserCredentialByEmailForUpdate(
                $canonicalEmail
                    ?? '__invalid__' . hash('sha256', $identifierHash)
            );
            $firstPassword = ($user['user_status'] ?? null) === 'invited';
            $eligible = !$limited && (!$firstPassword || ($initial !== null
                && $initial['user_id'] === $this->positiveInteger($user['user_id'])))
                && $this->isResetRequestEligible($user, $now);
            $targetPublicId = null;
            $delivery = null;
            if ($eligible) {
                $userId = $this->positiveInteger($user['user_id'] ?? null);
                $authVersion = $this->positiveInteger(
                    $user['user_auth_version'] ?? null
                );
                $targetPublicId = $this->uuidValue(
                    $user['user_public_id'] ?? null
                );
                $rawToken = $this->tokenGenerator->generate();
                if ($firstPassword) {
                    // This explicit first request supersedes only this owner's legacy invitations.
                    $this->repository->retireInitialInvitations($userId, $initial['ids']);
                    $this->repository->revokeOtherActionTokens($userId, null, $now);
                    $this->repository->revokeAllUserAndActionSessions($userId, $now);
                } else {
                    $this->repository->revokeLivePasswordResetTokens($userId, $now);
                }
                $actionTokenId =
                    $this->repository->insertPasswordResetActionToken(
                        $userId,
                        $this->tokenGenerator->hashForStorage($rawToken),
                        $authVersion,
                        $now,
                        $this->addSeconds(
                            $now,
                            self::ACTION_ABSOLUTE_TTL_SECONDS
                        )
                    );
                $delivery = new PasswordResetDelivery(
                    $actionTokenId,
                    $userId,
                    $authVersion,
                    $this->stringValue($user['email_canonical'] ?? null),
                    $safeLocale,
                    $rawToken
                );
            }

            // Once either fixed bucket is already blocked, suppress further
            // append-only audit writes as well as delivery work. This keeps a
            // single hostile source from causing unbounded persistence.
            if (!$limited) {
                // No email, raw address, reason or metadata is persisted.
                $this->repository->insertAuditEvent(
                    $this->uuidV4(),
                    'webadmin.password_reset.requested',
                    'success',
                    null,
                    null,
                    $targetPublicId,
                    $ipHash,
                    $userAgentHash,
                    $now
                );
            }

            return $delivery;
        });

        if ($delivery === null) {
            return new PasswordResetRequestResult();
        }

        if ($this->passwordResetMailSender === null) {
            $this->revokePasswordResetDelivery($delivery);

            return new PasswordResetRequestResult(true);
        }

        try {
            // SMTP must never hold database locks or an open transaction.
            $this->passwordResetMailSender->send($delivery);
        } catch (Throwable) {
            $this->revokePasswordResetDelivery($delivery);

            return new PasswordResetRequestResult(true);
        }

        return new PasswordResetRequestResult(
            !$this->acknowledgePasswordResetDelivery($delivery)
        );
    }

    private function acknowledgePasswordResetDelivery(
        PasswordResetDelivery $delivery
    ): bool {
        try {
            return $this->repository->transaction(function () use (
                $delivery
            ): bool {
                $now = $this->now();
                $user = $this->repository->findUserCredentialByIdForUpdate(
                    $delivery->userId()
                );
                $action = $this->repository->findActionByIdForUpdate(
                    $delivery->actionTokenId()
                );
                if (!$this->isAcknowledgablePasswordResetDelivery(
                    $delivery,
                    $user,
                    $action,
                    $now
                )) {
                    if ($this->passwordResetActionBelongsToDelivery(
                        $delivery,
                        $action
                    )) {
                        $this->repository->revokePasswordResetActionToken(
                            $delivery->actionTokenId(),
                            $delivery->userId(),
                            $now
                        );
                    }

                    return false;
                }

                $delivered =
                    $this->repository->markPasswordResetActionDelivered(
                        $delivery->actionTokenId(),
                        $delivery->userId(),
                        $delivery->authVersion(),
                        $this->tokenGenerator->hashForStorage(
                            $delivery->rawToken()
                        ),
                        $now
                    );
                if (!$delivered) {
                    $this->repository->revokePasswordResetActionToken(
                        $delivery->actionTokenId(),
                        $delivery->userId(),
                        $now
                    );
                }

                return $delivered;
            });
        } catch (Throwable) {
            // A token without delivered_at is unusable. Revocation is still
            // attempted so failed sends do not accumulate live credentials.
            $this->revokePasswordResetDelivery($delivery);

            return false;
        }
    }

    private function revokePasswordResetDelivery(
        PasswordResetDelivery $delivery
    ): void {
        try {
            $this->repository->transaction(function () use (
                $delivery
            ): void {
                $user = $this->repository->findUserCredentialByIdForUpdate(
                    $delivery->userId()
                );
                if ($user === null) {
                    return;
                }
                $action = $this->repository->findActionByIdForUpdate(
                    $delivery->actionTokenId()
                );
                if (!$this->passwordResetActionBelongsToDelivery(
                    $delivery,
                    $action
                )) {
                    return;
                }

                $this->repository->revokePasswordResetActionToken(
                    $delivery->actionTokenId(),
                    $delivery->userId(),
                    $this->now()
                );
            });
        } catch (Throwable) {
            // Never expose cleanup/storage diagnostics through recovery UI.
        }
    }

    /**
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>|null $action
     */
    private function isAcknowledgablePasswordResetDelivery(
        PasswordResetDelivery $delivery,
        ?array $user,
        ?array $action,
        DateTimeImmutable $now
    ): bool {
        if (
            !$this->isResetRequestEligible($user, $now)
            || !$this->passwordResetActionBelongsToDelivery(
                $delivery,
                $action
            )
            || ($action['delivered_at'] ?? null) !== null
            || ($action['used_at'] ?? null) !== null
            || ($action['token_revoked_at'] ?? null) !== null
            || ($action['email_canonical'] ?? null)
                !== $delivery->recipientEmail()
        ) {
            return false;
        }

        try {
            return $this->positiveInteger(
                $user['user_auth_version'] ?? null
            ) === $delivery->authVersion()
                && $this->positiveInteger(
                    $action['token_auth_version'] ?? null
                ) === $delivery->authVersion()
                && CredentialActionRepository::parseTimestamp(
                    $action['token_created_at'] ?? null
                ) <= $now
                && CredentialActionRepository::parseTimestamp(
                    $action['expires_at'] ?? null
                ) > $now;
        } catch (
            CredentialActionStorageException
            | InvalidArgumentException
        ) {
            return false;
        }
    }

    /** @param array<string, mixed>|null $action */
    private function passwordResetActionBelongsToDelivery(
        PasswordResetDelivery $delivery,
        ?array $action
    ): bool {
        if ($action === null) {
            return false;
        }

        try {
            return $this->positiveInteger(
                $action['action_token_id'] ?? null
            ) === $delivery->actionTokenId()
                && $this->positiveInteger(
                    $action['user_id'] ?? null
                ) === $delivery->userId()
                && ($action['purpose'] ?? null) === self::PASSWORD_RESET
                && ConstantTime::equals(
                    (string) ($action['token_hash'] ?? ''),
                    $this->tokenGenerator->hashForStorage(
                        $delivery->rawToken()
                    )
                );
        } catch (
            CredentialActionStorageException
            | InvalidArgumentException
        ) {
            return false;
        }
    }

    /**
     * Exchanges a delivered raw action link for an unrelated browser action
     * session. The action remains unused until a CSRF-protected completion.
     */
    public function bindActionToken(
        #[\SensitiveParameter] string $rawActionToken,
        string $expectedPurpose
    ): ?CredentialActionSessionSecrets {
        $this->assertPurpose($expectedPurpose);
        if (!$this->tokenGenerator->hasValidFormat($rawActionToken)) {
            return null;
        }
        $now = $this->now();

        return $this->repository->transaction(function () use (
            $rawActionToken,
            $expectedPurpose,
            $now
        ): ?CredentialActionSessionSecrets {
            $action = $this->lockActionByHash(
                $this->tokenGenerator->hashForStorage($rawActionToken)
            );
            if (!$this->isActionEligible($action, $expectedPurpose, $now)) {
                return null;
            }

            $actionExpiry = CredentialActionRepository::parseTimestamp(
                $action['expires_at'] ?? null
            );
            $absoluteExpiresAt = $this->earliest(
                $this->addSeconds(
                    $now,
                    min(
                        self::ACTION_ABSOLUTE_TTL_SECONDS,
                        $this->config->absoluteTtlSeconds()
                    )
                ),
                $actionExpiry
            );
            $idleExpiresAt = $this->earliest(
                $this->addSeconds(
                    $now,
                    min(
                        self::ACTION_IDLE_TTL_SECONDS,
                        $this->config->idleTtlSeconds()
                    )
                ),
                $absoluteExpiresAt
            );
            $sessionToken = $this->tokenGenerator->generate();
            $csrfToken = $this->csrfTokenForSession($sessionToken);
            $actionTokenId = $this->positiveInteger(
                $action['action_token_id'] ?? null
            );
            $this->repository->insertActionSession(
                $this->uuidV4(),
                $this->tokenGenerator->hashForStorage($sessionToken),
                $this->tokenGenerator->hashForStorage($csrfToken),
                $actionTokenId,
                $now,
                $idleExpiresAt,
                $absoluteExpiresAt
            );
            /*
             * Every action flow now uses user -> action -> session. Keeping
             * insertion and pruning in this transaction preserves the
             * three-session bound without an orphan window or inverse lock.
             */
            $this->repository->pruneActionSessionsForToken(
                $actionTokenId,
                $now,
                3
            );

            return new CredentialActionSessionSecrets(
                $sessionToken,
                $csrfToken,
                $expectedPurpose,
                $absoluteExpiresAt
            );
        });
    }

    /**
     * Resolves a clean-URL action page from its dedicated cookie. No raw link
     * is needed and the action is still not consumed.
     */
    public function resolveBoundAction(
        #[\SensitiveParameter] string $actionSessionToken,
        string $expectedPurpose
    ): ?BoundCredentialAction {
        $form = $this->boundActionCsrfToken($actionSessionToken, $expectedPurpose);

        return $form === null ? null : new BoundCredentialAction($form->purpose(), $form->expiresAt());
    }

    /**
     * The form can identify only the recipient of the validated action.
     * Resolve the address in the same transaction, never from the login session.
     */
    public function boundActionCsrfToken(
        #[\SensitiveParameter] string $actionSessionToken,
        string $expectedPurpose
    ): ?CredentialActionCsrfToken {
        $this->assertPurpose($expectedPurpose);
        if (!$this->tokenGenerator->hasValidFormat($actionSessionToken)) {
            return null;
        }
        $now = $this->now();

        return $this->repository->transaction(function () use (
            $actionSessionToken,
            $expectedPurpose,
            $now
        ): ?CredentialActionCsrfToken {
            $locked = $this->lockActionSessionAndAction(
                $actionSessionToken
            );
            $session = $locked['session'];
            if (!$this->isActionSessionStructurallyValid($session, $now)) {
                $this->revokeInvalidActionSession($session, $now);

                return null;
            }
            if (!$this->sessionCsrfBindingIsValid(
                $actionSessionToken,
                $session
            )) {
                $this->revokeInvalidActionSession($session, $now);

                return null;
            }

            $action = $locked['action'];
            if (!$this->isActionEligible($action, $expectedPurpose, $now)) {
                $this->repository->revokeSession(
                    $this->positiveInteger($session['id'] ?? null),
                    $now
                );

                return null;
            }

            $absoluteExpiresAt = CredentialActionRepository::parseTimestamp(
                $session['absolute_expires_at'] ?? null
            );
            $idleExpiresAt = $this->earliest(
                $this->addSeconds(
                    $now,
                    min(
                        self::ACTION_IDLE_TTL_SECONDS,
                        $this->config->idleTtlSeconds()
                    )
                ),
                $absoluteExpiresAt
            );
            $this->repository->touchSession(
                $this->positiveInteger($session['id'] ?? null),
                $now,
                $idleExpiresAt
            );

            return new CredentialActionCsrfToken(
                $this->csrfTokenForSession($actionSessionToken),
                $expectedPurpose,
                $this->earliest(
                    CredentialActionRepository::parseTimestamp(
                        $action['expires_at'] ?? null
                    ),
                    $absoluteExpiresAt
                ),
                $this->stringValue($action['email_canonical'])
            );
        });
    }

    /**
     * CSRF-protected cancellation/cleanup for the separate action cookie.
     * It never accepts a login pre-authentication or authenticated session.
     */
    public function revokeActionSession(
        #[\SensitiveParameter] string $actionSessionToken,
        #[\SensitiveParameter] string $csrfToken,
        string $expectedPurpose
    ): bool {
        $this->assertPurpose($expectedPurpose);
        if (
            !$this->tokenGenerator->hasValidFormat($actionSessionToken)
            || !$this->tokenGenerator->hasValidFormat($csrfToken)
        ) {
            return false;
        }
        $now = $this->now();

        return $this->repository->transaction(function () use (
            $actionSessionToken,
            $csrfToken,
            $expectedPurpose,
            $now
        ): bool {
            $locked = $this->lockActionSessionAndAction(
                $actionSessionToken
            );
            $session = $locked['session'];
            if (
                !$this->isActionSessionStructurallyValid($session, $now)
                || !$this->submittedCsrfIsValid(
                    $actionSessionToken,
                    $csrfToken,
                    $session
                )
            ) {
                return false;
            }
            $action = $locked['action'];
            if (($action['purpose'] ?? null) !== $expectedPurpose) {
                return false;
            }

            $this->repository->revokeSession(
                $this->positiveInteger($session['id'] ?? null),
                $now
            );

            return true;
        });
    }

    /**
     * The only target is the authenticated actor. No reset link or email is issued.
     * Reauthentication, throttling, credential rotation and revocation share one transaction.
     */
    public function changeOwnPassword(
        #[\SensitiveParameter] string $sessionToken,
        #[\SensitiveParameter] string $csrfToken,
        #[\SensitiveParameter] string $currentPassword,
        #[\SensitiveParameter] string $newPassword,
        #[\SensitiveParameter] string $remoteAddress = '',
        #[\SensitiveParameter] ?string $userAgent = null
    ): PasswordChangeResult {
        $gate = $this->repository->actorGate(
            $this->config, $this->securityKey, $this->clock, $this->tokenGenerator, $this->passwordHasher
        );
        $ipHash = $this->ipSubjectHash($remoteAddress, self::CHANGE_IP);
        $agentHash = $this->userAgentSubjectHash($userAgent);
        $loginHash = null;
        $result = $this->repository->transaction(function () use (
            $gate, $sessionToken, $csrfToken, $currentPassword, $newPassword, $ipHash, $agentHash, &$loginHash
        ): PasswordChangeResult {
            $actor = $gate->authorizeAll($sessionToken, $csrfToken, ['webadmin.access', 'webadmin.profile.manage_self']);
            if ($actor === null) {
                return PasswordChangeResult::DENIED;
            }
            $id = $actor->userId();
            $now = $this->now();
            $accountHash = $this->securityKey->subjectHash(self::CHANGE_ACCOUNT, $actor->userPublicId());
            // Dedicated buckets shared across sessions, independent from login and email recovery.
            $account = $this->readRateLimit(self::CHANGE_ACCOUNT, $accountHash, $now);
            $ip = $this->readRateLimit(self::CHANGE_IP, $ipHash, $now);
            $audit = function (PasswordChangeResult $result) use (
                $actor, $id, $ipHash, $agentHash, $now
            ): PasswordChangeResult {
                $changed = $result === PasswordChangeResult::CHANGED;
                $this->repository->insertAuditEvent(
                    $this->uuidV4(),
                    $changed ? 'webadmin.password_change.completed' : 'webadmin.password_change.denied',
                    $changed ? 'success' : 'denied', $changed ? null : $result->value,
                    $id, $actor->userPublicId(), $ipHash, $agentHash, $now
                );
                return $result;
            };
            if ($account['blocked'] || $ip['blocked']) {
                return $audit(PasswordChangeResult::RATE_LIMITED);
            }
            $user = $this->repository->findUserCredentialByIdForUpdate($id);
            if ($user === null || $user['user_public_id'] !== $actor->userPublicId()) {
                throw new CredentialActionStorageException();
            }
            if (!$this->passwordHasher->verify($currentPassword, $this->stringValue($user['password_hash']))) {
                $this->recordRequest(self::CHANGE_ACCOUNT, $accountHash, $account,
                    $this->rateLimitPolicy->identifierRequestLimit(), $now);
                $this->recordRequest(self::CHANGE_IP, $ipHash, $ip, $this->rateLimitPolicy->ipRequestLimit(), $now);
                return $audit(PasswordChangeResult::CURRENT_INVALID);
            }
            if (ConstantTime::equals($currentPassword, $newPassword)) {
                return $audit(PasswordChangeResult::UNCHANGED);
            }
            try {
                $hash = $this->passwordHasher->hash($newPassword);
            } catch (InvalidPassword) {
                return $audit(PasswordChangeResult::INVALID_NEW);
            }
            $version = $this->positiveInteger($user['user_auth_version']);
            $this->repository->replaceCredential($id, $hash, $now);
            $this->repository->advanceUserAuthenticationVersion($id, $version, 'active', false, $now);
            $this->repository->revokeOtherActionTokens($id, null, $now);
            $this->repository->revokeAllUserAndActionSessions($id, $now);
            $this->repository->deleteRateLimit(self::CHANGE_ACCOUNT, $accountHash);
            $email = $this->stringValue($user['email_canonical']);
            $loginHash = $this->identifierSubjectHash($email, $email, self::LOGIN_IDENTIFIER_ACTION);

            return $audit(PasswordChangeResult::CHANGED);
        }, actorGate: true);
        if ($result === PasswordChangeResult::CHANGED && $loginHash !== null) {
            $this->clearLoginLimit($loginHash);
        }

        return $result;
    }

    public function completeInvitation(
        #[\SensitiveParameter] string $actionSessionToken,
        #[\SensitiveParameter] string $csrfToken,
        #[\SensitiveParameter] string $newPassword,
        #[\SensitiveParameter] string $remoteAddress = '',
        #[\SensitiveParameter] ?string $userAgent = null
    ): CredentialActionCompletion {
        return $this->complete(
            $actionSessionToken,
            $csrfToken,
            $newPassword,
            self::INVITATION,
            $remoteAddress,
            $userAgent
        );
    }

    public function completePasswordReset(
        #[\SensitiveParameter] string $actionSessionToken,
        #[\SensitiveParameter] string $csrfToken,
        #[\SensitiveParameter] string $newPassword,
        #[\SensitiveParameter] string $remoteAddress = '',
        #[\SensitiveParameter] ?string $userAgent = null
    ): CredentialActionCompletion {
        return $this->complete(
            $actionSessionToken,
            $csrfToken,
            $newPassword,
            self::PASSWORD_RESET,
            $remoteAddress,
            $userAgent
        );
    }

    private function complete(
        #[\SensitiveParameter] string $actionSessionToken,
        #[\SensitiveParameter] string $csrfToken,
        #[\SensitiveParameter] string $newPassword,
        string $expectedPurpose,
        #[\SensitiveParameter] string $remoteAddress,
        #[\SensitiveParameter] ?string $userAgent
    ): CredentialActionCompletion {
        if (
            !$this->tokenGenerator->hasValidFormat($actionSessionToken)
            || !$this->tokenGenerator->hasValidFormat($csrfToken)
        ) {
            return CredentialActionCompletion::failed();
        }

        /*
         * Reject forged but well-formed session/CSRF pairs before Argon2.
         * This short transaction releases every lock before hashing; the
         * final transaction below repeats all predicates, so the preflight
         * grants no authority and opens no TOCTOU window.
         */
        if (!$this->completionPreflight(
            $actionSessionToken,
            $csrfToken,
            $expectedPurpose
        )) {
            return CredentialActionCompletion::failed();
        }

        // Argon2 work must never hold row locks. The transaction revalidates
        // every mutable predicate after the hash has been computed.
        $passwordHash = $this->passwordHasher->hash($newPassword);
        $now = $this->now();
        $ipHash = $this->ipSubjectHash(
            $remoteAddress,
            'audit.credential_action.ip'
        );
        $userAgentHash = $this->userAgentSubjectHash($userAgent);

        $loginIdentifierHash = null;
        $completion = $this->repository->transaction(function () use (
            $actionSessionToken,
            $csrfToken,
            $passwordHash,
            $expectedPurpose,
            $ipHash,
            $userAgentHash,
            $now,
            &$loginIdentifierHash
        ): CredentialActionCompletion {
            $locked = $this->lockActionSessionAndAction(
                $actionSessionToken
            );
            $session = $locked['session'];
            if (
                !$this->isActionSessionStructurallyValid($session, $now)
                || !$this->submittedCsrfIsValid(
                    $actionSessionToken,
                    $csrfToken,
                    $session
                )
            ) {
                return CredentialActionCompletion::failed();
            }

            $action = $locked['action'];
            if (!$this->isActionEligible($action, $expectedPurpose, $now)) {
                $this->repository->revokeSession(
                    $this->positiveInteger($session['id'] ?? null),
                    $now
                );

                return CredentialActionCompletion::failed();
            }

            $userId = $this->positiveInteger($action['user_id'] ?? null);
            $authVersion = $this->positiveInteger(
                $action['user_auth_version'] ?? null
            );
            $actionTokenId = $this->positiveInteger(
                $action['action_token_id'] ?? null
            );
            $targetPublicId = $this->uuidValue(
                $action['user_public_id'] ?? null
            );

            $this->repository->replaceCredential(
                $userId,
                $passwordHash,
                $now
            );
            $activate = $action['user_status'] === 'invited';
            $this->repository->advanceUserAuthenticationVersion(
                $userId,
                $authVersion,
                $activate ? 'invited' : 'active',
                $activate,
                $now
            );
            $this->repository->markActionTokenUsed($actionTokenId, $now);
            $this->repository->revokeOtherActionTokens(
                $userId,
                $actionTokenId,
                $now
            );
            $this->repository->revokeAllUserAndActionSessions($userId, $now);
            $loginIdentifierHash = $this->identifierSubjectHash(
                $this->stringValue($action['email_canonical'] ?? null),
                $this->stringValue($action['email_canonical'] ?? null),
                self::LOGIN_IDENTIFIER_ACTION
            );
            $this->repository->insertAuditEvent(
                $this->uuidV4(),
                $expectedPurpose === self::INVITATION
                    ? 'webadmin.invitation.completed'
                    : 'webadmin.password_reset.completed',
                'success',
                null,
                null,
                $targetPublicId,
                $ipHash,
                $userAgentHash,
                $now
            );

            return CredentialActionCompletion::succeeded();
        });

        if ($completion->isCompleted() && is_string($loginIdentifierHash)) {
            $this->clearLoginLimit($loginIdentifierHash);
        }

        return $completion;
    }

    private function clearLoginLimit(string $loginIdentifierHash): void
    {
        /*
         * Login takes rate-limit locks before the user lock. Cleaning the
         * identifier bucket inside the credential transaction would invert
         * that order and can deadlock with a concurrent login. This cleanup
         * grants no authority, so it runs separately and is best-effort after
         * the password/action transaction has committed.
         */
        try {
            $this->repository->transaction(function () use ($loginIdentifierHash): void {
                $this->repository->deleteRateLimit(self::LOGIN_IDENTIFIER_ACTION, $loginIdentifierHash);
            });
        } catch (CredentialActionStorageException) {
            // A bounded login lockout may remain until its normal expiry.
        }
    }

    private function completionPreflight(
        #[\SensitiveParameter] string $actionSessionToken,
        #[\SensitiveParameter] string $csrfToken,
        string $expectedPurpose
    ): bool {
        $now = $this->now();

        return $this->repository->transaction(function () use (
            $actionSessionToken,
            $csrfToken,
            $expectedPurpose,
            $now
        ): bool {
            $locked = $this->lockActionSessionAndAction(
                $actionSessionToken
            );
            $session = $locked['session'];
            if (
                !$this->isActionSessionStructurallyValid($session, $now)
                || !$this->submittedCsrfIsValid(
                    $actionSessionToken,
                    $csrfToken,
                    $session
                )
            ) {
                return false;
            }

            $action = $locked['action'];

            return $this->isActionEligible(
                $action,
                $expectedPurpose,
                $now
            );
        });
    }

    /** @return array<string, mixed>|null */
    private function lockActionByHash(string $tokenHash): ?array
    {
        $reference = $this->repository->actionReferenceByHash($tokenHash);
        if ($reference === null) {
            return null;
        }

        return $this->lockReferencedAction($reference, $tokenHash);
    }

    /**
     * Action flows use user -> action token -> action session. The initial
     * reference is a non-authoritative routing hint; every relationship is
     * re-read under locks before the caller validates it.
     *
     * @return array{session: array<string, mixed>|null, action: array<string, mixed>|null}
     */
    private function lockActionSessionAndAction(
        #[\SensitiveParameter] string $rawSessionToken
    ): array {
        $tokenHash = $this->tokenGenerator->hashForStorage(
            $rawSessionToken
        );
        $reference = $this->repository->actionSessionReference($tokenHash);
        $referencedActionId = $this->nullablePositiveInteger(
            $reference['pending_action_token_id'] ?? null
        );
        $action = $referencedActionId === null
            ? null
            : $this->lockActionById($referencedActionId);
        $session = $this->repository->findSessionForUpdate($tokenHash);

        if (
            $session === null
            || $this->nullablePositiveInteger(
                $session['pending_action_token_id'] ?? null
            ) !== $referencedActionId
        ) {
            $action = null;
        }

        return ['session' => $session, 'action' => $action];
    }

    /** @return array<string, mixed>|null */
    private function lockActionById(int $actionTokenId): ?array
    {
        $reference = $this->repository->actionReferenceById($actionTokenId);
        if ($reference === null) {
            return null;
        }

        return $this->lockReferencedAction($reference, null);
    }

    /**
     * Outbox delivery locks outbox -> user -> action token. Credential-action
     * reads take non-locking references and then lock user -> action token ->
     * action session, so delivery and consumption cannot form an inverse
     * user/token cycle. A reference is never trusted: all authoritative data
     * is re-read and checked under its corresponding locks.
     *
     * @param array{action_token_id: mixed, user_id: mixed} $reference
     * @return array<string, mixed>|null
     */
    private function lockReferencedAction(
        array $reference,
        ?string $expectedTokenHash
    ): ?array {
        $actionTokenId = $this->nullablePositiveInteger(
            $reference['action_token_id'] ?? null
        );
        $userId = $this->nullablePositiveInteger(
            $reference['user_id'] ?? null
        );
        if ($actionTokenId === null || $userId === null) {
            return null;
        }

        $user = $this->repository->findUserCredentialByIdForUpdate($userId);
        if ($user === null) {
            return null;
        }
        $action = $this->repository->findActionByIdForUpdate($actionTokenId);
        if (
            $action === null
            || $this->nullablePositiveInteger($action['user_id'] ?? null)
                !== $userId
            || $this->nullablePositiveInteger(
                $action['action_token_id'] ?? null
            ) !== $actionTokenId
            || (
                $expectedTokenHash !== null
                && ($action['token_hash'] ?? null) !== $expectedTokenHash
            )
        ) {
            return null;
        }

        return $action;
    }

    /** @param array<string, mixed>|null $action */
    private function isActionEligible(
        ?array $action,
        string $expectedPurpose,
        DateTimeImmutable $now
    ): bool {
        if (
            $action === null
            || ($action['purpose'] ?? null) !== $expectedPurpose
            || ($action['used_at'] ?? null) !== null
            || ($action['token_revoked_at'] ?? null) !== null
            || !is_string($action['token_hash'] ?? null)
            || preg_match(
                '/\A[0-9a-f]{64}\z/',
                $action['token_hash']
            ) !== 1
        ) {
            return false;
        }

        try {
            $userId = $this->positiveInteger($action['user_id'] ?? null);
            $credentialUserId = $this->positiveInteger(
                $action['credential_user_id'] ?? null
            );
            $tokenVersion = $this->positiveInteger(
                $action['token_auth_version'] ?? null
            );
            $userVersion = $this->positiveInteger(
                $action['user_auth_version'] ?? null
            );
            $createdAt = CredentialActionRepository::parseTimestamp(
                $action['token_created_at'] ?? null
            );
            $deliveredAt = CredentialActionRepository::parseTimestamp(
                $action['delivered_at'] ?? null
            );
            $expiresAt = CredentialActionRepository::parseTimestamp(
                $action['expires_at'] ?? null
            );
            $email = EmailAddress::fromString(
                $this->stringValue($action['email_canonical'] ?? null)
            );
            $this->uuidValue($action['user_public_id'] ?? null);
        } catch (
            CredentialActionStorageException
            | InvalidEmailAddress
            | InvalidArgumentException
        ) {
            return false;
        }

        if (
            $userId !== $credentialUserId
            || $tokenVersion !== $userVersion
            || $userVersion >= PHP_INT_MAX
            || $email->value() !== ($action['email_canonical'] ?? null)
            || $deliveredAt < $createdAt
            || $deliveredAt > $now
            || $expiresAt <= $now
            || $expiresAt <= $createdAt
        ) {
            return false;
        }

        if ($expectedPurpose === self::INVITATION) {
            return ($action['user_status'] ?? null) === 'invited'
                && ($action['password_hash'] ?? null) === null
                && ($action['password_set_at'] ?? null) === null
                && ($action['activated_at'] ?? null) === null
                && ($action['suspended_at'] ?? null) === null;
        }

        if (($action['user_status'] ?? null) === 'invited') {
            return $expectedPurpose === self::PASSWORD_RESET
                && $action['issued_by'] === null
                && $this->repository->maySetInitialPassword($userId, $now)
                && CredentialActionRepository::parseTimestamp($action['invited_at']) <= $createdAt;
        }

        if (
            ($action['user_status'] ?? null) !== 'active'
            || ($action['suspended_at'] ?? null) !== null
            || !is_string($action['password_hash'] ?? null)
            || $action['password_hash'] === ''
        ) {
            return false;
        }

        try {
            CredentialActionRepository::parseTimestamp(
                $action['password_set_at'] ?? null
            );
            CredentialActionRepository::parseTimestamp(
                $action['activated_at'] ?? null
            );
        } catch (CredentialActionStorageException) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed>|null $session */
    private function isActionSessionStructurallyValid(
        ?array $session,
        DateTimeImmutable $now
    ): bool {
        if (
            $session === null
            || ($session['session_type'] ?? null) !== 'preauth'
            || ($session['user_id'] ?? null) !== null
            || ($session['auth_version'] ?? null) !== null
            || ($session['revoked_at'] ?? null) !== null
            || $this->nullablePositiveInteger(
                $session['pending_action_token_id'] ?? null
            ) === null
        ) {
            return false;
        }

        try {
            $createdAt = CredentialActionRepository::parseTimestamp(
                $session['created_at'] ?? null
            );
            $idleExpiresAt = CredentialActionRepository::parseTimestamp(
                $session['idle_expires_at'] ?? null
            );
            $absoluteExpiresAt = CredentialActionRepository::parseTimestamp(
                $session['absolute_expires_at'] ?? null
            );
        } catch (CredentialActionStorageException) {
            return false;
        }

        return $createdAt <= $now
            && $now < $idleExpiresAt
            && $now < $absoluteExpiresAt
            && $idleExpiresAt <= $absoluteExpiresAt;
    }

    /** @param array<string, mixed>|null $session */
    private function revokeInvalidActionSession(
        ?array $session,
        DateTimeImmutable $now
    ): void {
        if (
            $session !== null
            && ($session['session_type'] ?? null) === 'preauth'
            && ($session['revoked_at'] ?? null) === null
            && $this->nullablePositiveInteger(
                $session['pending_action_token_id'] ?? null
            ) !== null
        ) {
            $this->repository->revokeSession(
                $this->positiveInteger($session['id'] ?? null),
                $now
            );
        }
    }

    /** @param array<string, mixed>|null $user */
    private function isResetRequestEligible(?array $user, DateTimeImmutable $now): bool
    {
        if (($user['user_status'] ?? null) === 'invited') {
            return $this->repository->maySetInitialPassword($this->positiveInteger($user['user_id']), $now);
        }

        if (
            $user === null
            || ($user['user_status'] ?? null) !== 'active'
            || ($user['suspended_at'] ?? null) !== null
            || !is_string($user['password_hash'] ?? null)
            || $user['password_hash'] === ''
        ) {
            return false;
        }

        try {
            return $this->positiveInteger($user['user_id'] ?? null)
                    === $this->positiveInteger(
                        $user['credential_user_id'] ?? null
                    )
                && $this->positiveInteger(
                    $user['user_auth_version'] ?? null
                ) < PHP_INT_MAX
                && CredentialActionRepository::parseTimestamp(
                    $user['password_set_at'] ?? null
                ) instanceof DateTimeImmutable
                && CredentialActionRepository::parseTimestamp(
                    $user['activated_at'] ?? null
                ) instanceof DateTimeImmutable
                && $this->uuidValue(
                    $user['user_public_id'] ?? null
                ) !== '';
        } catch (
            CredentialActionStorageException
            | InvalidArgumentException
        ) {
            return false;
        }
    }

    /**
     * @return array{exists: bool, window_started_at: DateTimeImmutable, attempts: int, blocked_until: DateTimeImmutable|null, blocked: bool}
     */
    private function readRateLimit(
        string $action,
        string $subjectHash,
        DateTimeImmutable $now
    ): array {
        $row = $this->repository->findRateLimitForUpdate(
            $action,
            $subjectHash
        );
        if ($row === null) {
            return [
                'exists' => false,
                'window_started_at' => $now,
                'attempts' => 0,
                'blocked_until' => null,
                'blocked' => false,
            ];
        }

        $windowStartedAt = CredentialActionRepository::parseTimestamp(
            $row['window_started_at'] ?? null
        );
        $blockedUntil = ($row['blocked_until'] ?? null) === null
            ? null
            : CredentialActionRepository::parseTimestamp(
                $row['blocked_until']
            );
        $attempts = $this->nonNegativeInteger($row['attempts'] ?? null);
        if ($blockedUntil !== null && $now < $blockedUntil) {
            return [
                'exists' => true,
                'window_started_at' => $windowStartedAt,
                'attempts' => $attempts,
                'blocked_until' => $blockedUntil,
                'blocked' => true,
            ];
        }

        if (
            $now >= $this->addSeconds(
                $windowStartedAt,
                $this->rateLimitPolicy->windowSeconds()
            )
            || ($blockedUntil !== null && $now >= $blockedUntil)
        ) {
            return [
                'exists' => true,
                'window_started_at' => $now,
                'attempts' => 0,
                'blocked_until' => null,
                'blocked' => false,
            ];
        }

        return [
            'exists' => true,
            'window_started_at' => $windowStartedAt,
            'attempts' => $attempts,
            'blocked_until' => null,
            'blocked' => false,
        ];
    }

    /**
     * @param array{exists: bool, window_started_at: DateTimeImmutable, attempts: int, blocked_until: DateTimeImmutable|null, blocked: bool} $state
     */
    private function recordRequest(
        string $action,
        string $subjectHash,
        array $state,
        int $requestLimit,
        DateTimeImmutable $now
    ): void {
        if ($state['blocked']) {
            $attempts = $requestLimit;
            $blockedUntil = $state['blocked_until'];
        } else {
            $attempts = min($requestLimit, $state['attempts'] + 1);
            $blockedUntil = $attempts >= $requestLimit
                ? $this->addSeconds(
                    $now,
                    $this->rateLimitPolicy->blockSeconds()
                )
                : null;
        }

        if ($state['exists']) {
            $this->repository->updateRateLimit(
                $action,
                $subjectHash,
                $state['window_started_at'],
                $attempts,
                $blockedUntil,
                $now
            );

            return;
        }

        $this->repository->insertRateLimit(
            $action,
            $subjectHash,
            $state['window_started_at'],
            $attempts,
            $blockedUntil,
            $now,
            $requestLimit,
            $this->addSeconds($now, $this->rateLimitPolicy->blockSeconds())
        );
    }

    /** @param array<string, mixed> $session */
    private function sessionCsrfBindingIsValid(
        string $sessionToken,
        array $session
    ): bool {
        $storedHash = $session['csrf_token_hash'] ?? null;

        return is_string($storedHash)
            && $this->tokenGenerator->verify(
                $this->csrfTokenForSession($sessionToken),
                $storedHash
            );
    }

    /** @param array<string, mixed>|null $session */
    private function submittedCsrfIsValid(
        string $sessionToken,
        string $submittedToken,
        ?array $session
    ): bool {
        if ($session === null) {
            return false;
        }
        $expected = $this->csrfTokenForSession($sessionToken);

        return $this->sessionCsrfBindingIsValid($sessionToken, $session)
            && ConstantTime::equals($expected, $submittedToken);
    }

    private function csrfTokenForSession(string $sessionToken): string
    {
        return $this->securityKey->deriveToken(
            CredentialActionSessionSecrets::CSRF_PURPOSE,
            $sessionToken
        );
    }

    private function canonicalEmailOrNull(string $email): ?string
    {
        try {
            return EmailAddress::fromString($email)->value();
        } catch (InvalidEmailAddress) {
            return null;
        }
    }

    private function identifierSubjectHash(
        string $rawEmail,
        ?string $canonicalEmail,
        string $action
    ): string {
        $subject = $canonicalEmail === null
            ? 'invalid:' . hash('sha256', $rawEmail)
            : 'email:' . $canonicalEmail;

        return $this->securityKey->subjectHash($action, $subject);
    }

    private function ipSubjectHash(
        string $remoteAddress,
        string $action
    ): string {
        $packed = @inet_pton($remoteAddress);
        $subject = is_string($packed)
            ? 'ip:' . $packed
            : 'invalid';

        return $this->securityKey->subjectHash($action, $subject);
    }

    private function userAgentSubjectHash(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        return $this->securityKey->subjectHash(
            'audit.user_agent',
            hash('sha256', $userAgent, true)
        );
    }

    private function safeLocale(string $locale): string
    {
        return WebAdminLocale::normalize($locale);
    }

    private function assertPurpose(string $purpose): void
    {
        if (!self::isSupportedPurpose($purpose)) {
            throw new InvalidArgumentException(
                'Invalid WebAdmin credential-action purpose.'
            );
        }
    }

    private function uuidV4(): string
    {
        $value = $this->uuidGenerator->generateV4();

        return $this->uuidValue($value);
    }

    private function uuidValue(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
                $value
            ) !== 1
        ) {
            throw new InvalidArgumentException('Invalid UUID.');
        }

        return $value;
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }

    private function addSeconds(
        DateTimeImmutable $value,
        int $seconds
    ): DateTimeImmutable {
        return $value->modify('+' . $seconds . ' seconds');
    }

    private function earliest(
        DateTimeImmutable $first,
        DateTimeImmutable $second
    ): DateTimeImmutable {
        return $first < $second ? $first : $second;
    }

    private function positiveInteger(mixed $value): int
    {
        $parsed = $this->nullablePositiveInteger($value);
        if ($parsed === null) {
            throw new CredentialActionStorageException();
        }

        return $parsed;
    }

    private function nullablePositiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (
            is_string($value)
            && preg_match('/\A[1-9][0-9]*\z/', $value) === 1
            && (string) (int) $value === $value
        ) {
            return (int) $value;
        }

        return null;
    }

    private function nonNegativeInteger(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (
            is_string($value)
            && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1
            && (string) (int) $value === $value
        ) {
            return (int) $value;
        }

        throw new CredentialActionStorageException();
    }

    private function stringValue(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new CredentialActionStorageException();
        }

        return $value;
    }
}
