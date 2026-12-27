<?php
declare(strict_types=1);
namespace App\Core\Accounts;

use App\Core\Accounts\Domain\{AccountsPolicy,AccountsSession,AccountPrincipal,AdmissionProvider,MailDelivery,ResetMessage,InvalidCredentials,InvalidCsrf,InvalidActionToken,InvalidPassword,RateLimitExceeded,MailDeliveryFailed};
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\Security\CredentialVerifier;
use App\Core\Accounts\Security\LocalPasswordAuthenticationProvider;
use App\Core\Accounts\Domain\{AuthenticationProof,AuthenticationProvider,PasswordProof};
use App\Core\Accounts\Domain\AdminAlias;
use App\Core\Accounts\Support\{Clock,SystemClock};
use DateTimeImmutable;
use Throwable;

/** Independent account domain: local credentials and durable admission grants. */
final class AccountsService
{
    private Clock $clock;
    private readonly AuthenticationProvider $authentication;
    public function __construct(
        private readonly AccountsRepository $repository,
        private readonly CredentialVerifier $credentials,
        private readonly AdmissionProvider $admission,
        private readonly MailDelivery $mail,
        private readonly AccountsPolicy $policy,
        ?Clock $clock=null,
        ?AuthenticationProvider $authentication=null
    ){
        $this->clock=$clock??new SystemClock();
        $this->authentication=$authentication??new LocalPasswordAuthenticationProvider($repository,$credentials);
        $providerId=$this->authentication->providerId();
        if(preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/',$providerId)!==1
            ||($providerId===LocalPasswordAuthenticationProvider::ID&&!$this->authentication instanceof LocalPasswordAuthenticationProvider)){
            throw new \InvalidArgumentException('Invalid account authentication provider.');
        }
    }
    private function now():int{return $this->clock->now()->getTimestamp();}
    private function date(int $time):DateTimeImmutable{return (new DateTimeImmutable('@'.$time))->setTimezone(new \DateTimeZone('UTC'));}
    private function digest(string $type,#[\SensitiveParameter]string $value):string{return $this->policy->digest($type,$value);}
    private function token():string{return rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');}
    private function newAccountId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
    private function tokenShape(?string $token):bool{return is_string($token)&&preg_match('/\A[A-Za-z0-9_-]{43}\z/',$token)===1;}
    private function csrf(#[\SensitiveParameter]string $token):string{return $this->digest('csrf',$token);}
    public static function canonicalEmail(string $email):?string
    {
        $email=strtolower(trim($email));
        return strlen($email)<=254&&preg_match('/\A[\x21-\x7E]+\z/',$email)===1&&filter_var($email,FILTER_VALIDATE_EMAIL)!==false?$email:null;
    }
    private function rate(string $kind,string $identity,int $limit,int $window):void
    {
        if(!$this->repository->reserveAttempt($this->digest('rate:'.$kind,$identity),$limit,$window,$this->now())){throw new RateLimitExceeded();}
    }
    private function client(string $clientKey):string
    {
        // A validated peer identifier comes from HTTP, never Forwarded headers.
        if($clientKey===''||strlen($clientKey)>256){throw new InvalidCsrf();}
        return $clientKey;
    }
    private function sessionData(string $token,?array $account,int $now):array
    {
        $ttl=$account===null?$this->policy->preauthTtlSeconds:$this->policy->absoluteTtlSeconds;
        return ['token_hash'=>$this->digest('sid',$token),'account_id'=>$account['id']??null,'csrf_hash'=>$this->digest('csrf-store',$this->csrf($token)),
            'auth_version'=>$account===null?null:(int)$account['auth_version'],'created_at'=>$now,'last_seen_at'=>$now,
            'idle_expires_at'=>$now+($account===null?$ttl:$this->policy->idleTtlSeconds),'absolute_expires_at'=>$now+$ttl];
    }
    private function principal(array $account):AccountPrincipal
    {
        return new AccountPrincipal($account['id'],$account['email_canonical'],$account['display_name'],$this->repository->permissions($account['id']),$this->repository->roleCodes($account['id']));
    }
    public function beginSession(string $clientKey):AccountsSession
    {
        $this->rate('preauth',$this->client($clientKey),120,900);
        $token=$this->token();$now=$this->now();$row=$this->sessionData($token,null,$now);
        $this->repository->insertSession($row);
        return new AccountsSession($token,$this->csrf($token),$this->date($row['absolute_expires_at']),null);
    }
    private function readSession(?string $token,bool $authenticated,bool $touch=false):?AccountsSession
    {
        if(!$this->tokenShape($token)){return null;}
        $row=$this->repository->session($this->digest('sid',$token));$now=$this->now();
        if(!$row||$row['revoked_at']!==null||(int)$row['idle_expires_at']<=$now||(int)$row['absolute_expires_at']<=$now
            ||($row['account_id']!==null)!==$authenticated){return null;}
        $principal=null;
        if($authenticated){
            $account=$this->repository->account($row['account_id']);
            if(!$account||$account['status']!=='active'||(int)$account['auth_version']!==(int)$row['auth_version']){return null;}
            $principal=$this->principal($account);
            if($touch){$this->repository->touchSession($row['token_hash'],$now,$now+$this->policy->idleTtlSeconds);}
        }
        return new AccountsSession($token,$this->csrf($token),$this->date((int)$row['absolute_expires_at']),$principal);
    }
    public function session(?string $token):?AccountsSession{return $this->readSession($token,true,true);}
    public function sessionReadonly(?string $token):?AccountsSession{return $this->readSession($token,true);}
    public function preAuthenticationSession(?string $token):?AccountsSession{return $this->readSession($token,false);}
    private function requireCsrf(#[\SensitiveParameter]string $token,#[\SensitiveParameter]string $csrf,bool $authenticated):AccountsSession
    {
        $session=$this->readSession($token,$authenticated);
        if($session===null||strlen($csrf)!==64||!hash_equals($session->csrfToken(),$csrf)){throw new InvalidCsrf();}
        return $session;
    }
    public function login(#[\SensitiveParameter]string $preauthToken,#[\SensitiveParameter]string $csrf,string $email,#[\SensitiveParameter]string $password,string $clientKey):AccountsSession
    {
        return $this->authenticate($preauthToken,$csrf,new PasswordProof($email,$password),$clientKey);
    }
    /** Protocol adapters supply their own proof type through the configured provider. */
    public function authenticate(#[\SensitiveParameter]string $preauthToken,#[\SensitiveParameter]string $csrf,#[\SensitiveParameter]AuthenticationProof $proof,string $clientKey):AccountsSession
    {
        $this->requireCsrf($preauthToken,$csrf,false);
        $this->rate('login-peer',$this->client($clientKey),40,900);
        if($proof instanceof PasswordProof){$this->rate('login-email',self::canonicalEmail($proof->email())??'invalid',10,900);}
        $identity=$this->authentication->authenticate($proof);
        if($identity===null||$identity->provider()!==$this->authentication->providerId()){throw new InvalidCredentials();}
        $local=$this->authentication instanceof LocalPasswordAuthenticationProvider;
        if($local){
            if($identity->expectedLocalHash()===null||$identity->observedAuthVersion()===null){throw new InvalidCredentials();}
            $account=$this->repository->account($identity->stableSubject());$binding=null;
        }else{
            if($identity->expectedLocalHash()!==null||$identity->upgradedLocalHash()!==null){throw new InvalidCredentials();}
            $account=$this->repository->accountByExternalIdentity($identity->provider(),$identity->stableSubject());
            $binding=['provider'=>$identity->provider(),'subject'=>$identity->stableSubject()];
            $this->rate('login-subject',$identity->provider()."\0".$identity->stableSubject(),10,900);
        }
        if(!$account||$account['status']==='suspended'
            || ($account['status'] === 'pending' && $this->tracksActivation())
            ||($identity->observedAuthVersion()!==null&&$identity->observedAuthVersion()!==(int)$account['auth_version'])
            ||($identity->observedEmail()!==null&&self::canonicalEmail($identity->observedEmail())!==$account['email_canonical'])){throw new InvalidCredentials();}
        $token=$this->token();$now=$this->now();$row=$this->sessionData($token,$account,$now);
        $this->repository->establishAuthenticatedSession($account['id'],(int)$account['auth_version'],$this->digest('sid',$preauthToken),$row,$now,$identity->expectedLocalHash(),$identity->upgradedLocalHash(),$binding,$this->tracksActivation());
        return new AccountsSession($token,$this->csrf($token),$this->date($row['absolute_expires_at']),$this->principal($account));
    }
    private function tracksActivation(): bool
    {
        return $this->policy->invitationOnly || $this->policy->acceptanceVersion !== null;
    }

    public function requestPasswordReset(#[\SensitiveParameter]string $preauthToken,#[\SensitiveParameter]string $csrf,string $email,string $clientKey,string $locale='es'):void
    {
        $this->requireCsrf($preauthToken,$csrf,false);
        $this->rate('reset-peer',$this->client($clientKey),20,3600);
        $canonical=self::canonicalEmail($email);
        $this->rate('reset-email',$canonical??'invalid',5,3600);
        if($canonical===null){return;}
        $account=$this->repository->credentialByEmail($canonical);
        // Existing credentials (including pending activation) are durable.
        // No provider call can upgrade a future customer to portal membership.
        if($account===null){
            if ($this->policy->invitationOnly) return;
            $grant=$this->admission->admit($canonical);
            if($grant===null){return;}
            if ($this->tracksActivation()) $this->repository->requireActivationSchema();
            $account=$this->repository->provision($this->newAccountId(),$canonical,$grant->displayName(),null,$grant->permissions(),$this->now(),$grant);
        }
        if($account['status']==='suspended'){return;}
        if ($account['status'] === 'pending' && $this->tracksActivation()) $this->repository->requireActivationSchema();
        if(preg_match('/\A[a-z]{2}(?:-[a-zA-Z]{2})?\z/',$locale)!==1){$locale='es';}
        $token=$this->token();$now=$this->now();$expires=$now+$this->policy->actionTtlSeconds;$hash=$this->digest('action',$token);
        if(!$this->repository->issueReset($account['id'],$hash,$now,$expires)){return;}
        $this->deliverAction($account, $token, $hash, $expires, $locale, false);
    }

    /** Trusted operator port. The project's access catalogue supplies the initial permissions. */
    public function invite(string $email, string $locale, array $permissions, callable $guard, string $alias = ''): string
    {
        $canonical = self::canonicalEmail($email);
        if ($canonical === null || $permissions === [] || !array_is_list($permissions)
            || preg_match('/\A[a-z]{2}(?:-[a-z]{2})?\z/', $locale) !== 1) {
            throw new \InvalidArgumentException('accounts.invalid_invitation');
        }
        $token = $this->token();
        $hash = $this->digest('action', $token);
        $now = $this->now();
        $expires = $now + $this->policy->actionTtlSeconds;
        $account = $this->repository->issueInvitation($this->newAccountId(), $canonical, $permissions,
            $this->digest('rate:invite-email', $canonical), $hash, $now, $expires, $guard,
            AdminAlias::normalize($alias), $this->tracksActivation());
        $this->deliverAction($account, $token, $hash, $expires, $locale, true);
        return $account['id'];
    }

    /** Delivery always happens after commit. A failed send revokes only its own capability. */
    private function deliverAction(array $account, #[\SensitiveParameter] string $token, string $hash, int $expires, string $locale, bool $invitation): void
    {
        try{$this->mail->deliver(new ResetMessage($account['email_canonical'],$account['display_name'],$token,$this->date($expires),$locale,$invitation));}
        catch(Throwable){$this->repository->revokeAction($hash,$this->now());throw new MailDeliveryFailed();}
    }
    public function resetTokenIsValid(#[\SensitiveParameter]string $token):bool
    {
        return $this->validResetAction($token) !== null;
    }
    /** Display hint only. completeReset rechecks the locked account, token and version. */
    public function requiredAcceptanceVersion(#[\SensitiveParameter] string $token): ?string
    {
        if ($this->policy->acceptanceVersion === null) return null;
        return ($this->validResetAction($token)['status'] ?? null) === 'pending' ? $this->policy->acceptanceVersion : null;
    }
    private function validResetAction(#[\SensitiveParameter] string $token): ?array
    {
        if(!$this->tokenShape($token)){return null;}
        $action=$this->repository->action($this->digest('action',$token));
        return $action!==null&&$action['status']!=='suspended'&&$action['consumed_at']===null
            &&(int)$action['expires_at']>$this->now()&&(int)$action['auth_version']===(int)$action['current_auth_version'] ? $action : null;
    }
    public function completePasswordReset(
        #[\SensitiveParameter] string $preauthToken,
        #[\SensitiveParameter] string $csrf,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $repeatPassword,
        string $clientKey,
        bool $accepted = false,
        ?string $acceptedVersion = null
    ): void
    {
        $this->requireCsrf($preauthToken,$csrf,false);
        $this->rate('reset-complete',$this->client($clientKey),20,900);
        if(!$this->tokenShape($token)){throw new InvalidActionToken();}
        if(!hash_equals($password,$repeatPassword)){throw new InvalidPassword();}
        $hash=$this->credentials->hash($password);
        $this->repository->completeReset($this->digest('action',$token), $hash, $this->now(),
            $this->policy->acceptanceVersion, $accepted ? $acceptedVersion : null);
    }
    /** Authenticated rotation is local-only. It never provisions an identity or sends recovery mail. */
    public function changePassword(
        #[\SensitiveParameter] string $sessionToken,
        #[\SensitiveParameter] string $csrf,
        #[\SensitiveParameter] string $currentPassword,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $repeatPassword,
        string $clientKey
    ): void {
        $principal = $this->requireCsrf($sessionToken, $csrf, true)->principal();
        if ($principal === null || !$this->authentication instanceof LocalPasswordAuthenticationProvider) {
            throw new InvalidCredentials();
        }
        $this->rate('change-peer', $this->client($clientKey), 20, 900);
        $this->rate('change-account', $principal->id(), 5, 900);
        $identity = $this->authentication->authenticate(new PasswordProof($principal->email(), $currentPassword));
        if ($identity === null || $identity->stableSubject() !== $principal->id()
            || $identity->observedAuthVersion() === null || $identity->expectedLocalHash() === null) {
            throw new InvalidCredentials();
        }
        if (!hash_equals($password, $repeatPassword) || hash_equals($currentPassword, $password)) {
            throw new InvalidPassword();
        }
        $this->repository->changePassword(
            $principal->id(), $identity->observedAuthVersion(), $identity->expectedLocalHash(),
            $this->digest('sid', $sessionToken), $this->digest('csrf-store', $csrf),
            $this->credentials->hash($password), $this->clock
        );
    }

    public function logout(#[\SensitiveParameter]string $sessionToken,#[\SensitiveParameter]string $csrf):void
    {
        $this->requireCsrf($sessionToken,$csrf,true);
        $this->repository->revokeSession($this->digest('sid',$sessionToken),$this->now());
    }
    /** Private trusted-operator port; authorization belongs to its future caller. */
    public function suspendAccount(string $id):void
    {
        $this->repository->suspendAccount($id,$this->now());
    }
}
