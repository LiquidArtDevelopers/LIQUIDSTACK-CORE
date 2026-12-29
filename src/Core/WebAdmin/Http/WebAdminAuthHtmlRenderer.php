<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Environment\ProjectRuntimeProfile;
use InvalidArgumentException;

/**
 * Renders WebAdmin credential screens through canonical LiquidStack
 * resources. It owns presentation only; authentication remains in the
 * application coordinators and services.
 */
final class WebAdminAuthHtmlRenderer
{
    public readonly WebAdminAuthLabels $labels;

    public function __construct(
        private readonly WebAdminResourceTemplateRenderer $resources =
            new WebAdminResourceTemplateRenderer(),
        private readonly WebAdminPageDocumentRenderer $documents =
            new WebAdminPageDocumentRenderer(),
        private readonly ?WebAdminBrand $brand = null,
        private readonly ?ProjectRuntimeProfile $site = null
    ) {
        $this->labels = new WebAdminAuthLabels(WebAdminUi::language($brand?->locale ?? 'es'));
    }

    /** @param array<string,mixed> $environment */
    public static function forProject(string $root, #[\SensitiveParameter] array $environment): self
    {
        try {
            $site = ProjectRuntimeProfile::fromEnvironment($environment);
        } catch (InvalidArgumentException) {
            // An unconfigured origin must never fall back to request headers.
            $site = null;
        }

        return new self(brand: WebAdminBrand::forProject($root), site: $site);
    }

    public function login(
        string $basePath,
        string $csrf,
        bool $failed,
        ?string $notice = null
    ): string {
        $feedback = '';
        if ($notice !== null && trim($notice) !== '') {
            $feedback .= '<p id="webadmin-login-notice" role="status" '
                . 'aria-live="polite">'
                . $this->escape($notice) . '</p>';
        }
        if ($failed) {
            $feedback .= '<p id="webadmin-login-error" role="alert" '
                . 'aria-live="assertive">'
                . $this->labels->html('loginError') . '</p>';
        }

        $form = $this->resources->render(
            '_moduleFormAuthLogin02.html',
            $this->loginValues($basePath, $csrf, $feedback)
        );

        return $this->authDocument($this->labels->html('login'), 'webadmin-login', $form);
    }

    public function forgotPassword(string $basePath, string $csrf): string
    {
        $prefix = 'webadmin-forgot';
        $form = $this->resources->render(
            '_moduleFormAuthRecover02.html',
            [
                '{root-id}' => $prefix . '-root',
                '{form-id}' => $prefix . '-form',
                '{legend-id}' => $prefix . '-legend',
                '{classVar}' => 'moduleFormAuthRecover02--webadmin',
                '{form-action}' => $this->path($basePath, '/password/forgot'),
                '{form-method}' => 'post',
                '{hidden-fields}' => $this->csrfInput($csrf),
                '{legend-lang-attr}' => '',
                '{legend-text}' => $this->labels->html('request'),
                '{intro-lang-attr}' => '',
                '{intro-text}' => $this->labels->html('recoverIntro'),
                '{email-id}' => $prefix . '-email',
                '{email-name}' => 'email',
                '{email-autocomplete}' => 'username',
                '{email-hint-id}' => $prefix . '-email-description',
                '{email-error-id}' => $prefix . '-email-error',
                '{email-label-lang-attr}' => '',
                '{email-label-text}' => $this->labels->html('email'),
                '{email-placeholder-lang-attr}' => '',
                '{email-placeholder}' => $this->labels->html('emailExample'),
                '{email-hint-lang-attr}' => '',
                '{email-hint-text}' => $this->labels->html('emailHint'),
                '{email-error-slot}' => '',
                '{submit-lang-attr}' => '',
                '{submit-text}' => $this->labels->html('send'),
                '{feedback-slot}' => '',
                '{secondary-action-slot}' => '<a href="'
                    . $this->path($basePath, '/login')
                    . '">' . $this->labels->html('back') . '</a>',
            ]
        );

        return $this->authDocument($this->labels->html('recover'), $prefix, $form);
    }

    public function credentialAction(
        string $basePath,
        string $purpose,
        string $csrf,
        bool $failed,
        #[\SensitiveParameter] ?string $account = null
    ): string {
        $presentation = match ($purpose) {
            'invite' => [
                'prefix' => 'webadmin-credential-action',
                'title' => $this->labels->html('activate'),
                'action' => '/activate',
                'button' => $this->labels->html('activate'),
            ],
            'password_reset' => [
                'prefix' => 'webadmin-credential-action',
                'title' => $this->labels->html('define'),
                'action' => '/password/reset',
                'button' => $this->labels->html('save'),
            ],
            default => throw new InvalidArgumentException(
                'Unsupported credential action purpose.'
            ),
        };
        $prefix = $presentation['prefix'];
        $feedback = $failed
            ? '<p id="webadmin-credential-action-error" role="alert" '
                . 'aria-live="assertive">' . $this->labels->html('actionError') . '</p>'
            : '';
        $form = $this->resources->render(
            '_moduleFormAuthPassword02.html',
            $this->passwordValues(
                $basePath,
                $csrf,
                $presentation['action'],
                $presentation['button'],
                $feedback
            )
        );

        // Display-only context. The POST still accepts just CSRF and the two passwords.
        $recipient = $account === null ? '' : '<p class="webadminAccess-account">'
            . $this->labels->html('account') . ' <bdi dir="ltr">' . $this->escape($account) . '</bdi></p>';

        return $this->authDocument($presentation['title'], $prefix, $recipient . $form);
    }

    public function profilePasswordForm(
        string $basePath,
        string $csrf,
        #[\SensitiveParameter] string $account,
        ?string $error
    ): string {
        $labels = $this->labels;
        $values = $this->passwordValues($basePath, $csrf, '/profile/password', $labels->html('save'), '');
        $values['{password-name}'] = 'new_password';
        $values['{intro-text}'] = $labels->html('signOutAfterChange');
        // The current password must not participate in Auth02's new-password checks.
        $values['{hidden-fields}'] .= '<div class="moduleFormAuth02-field">'
            . '<label for="webadmin-current-password">' . $labels->html('currentPassword') . '</label>'
            . '<div class="moduleFormAuth02-passwordControl">'
            . '<input id="webadmin-current-password" type="password" name="current_password" '
            . 'autocomplete="current-password" data-auth02-password-input required>'
            . '<button type="button" class="moduleFormAuth02-toggle" aria-pressed="false" '
            . 'aria-controls="webadmin-current-password" aria-label="' . $labels->html('show') . '" '
            . 'data-auth02-password-toggle data-auth-label-show="' . $labels->html('show') . '" '
            . 'data-auth-label-hide="' . $labels->html('hide') . '">'
            . '<span class="moduleFormAuth02-toggleIcon" aria-hidden="true"></span>'
            . '</button></div></div>';

        return '<details class="webadminPasswordChange" lang="' . $this->escape($labels->language) . '"'
            . ($error === null ? '' : ' open') . '><summary>' . $labels->html('change') . '</summary>'
            . '<p>' . $labels->html('account') . ' <strong><bdi dir="ltr">' . $this->escape($account)
            . '</bdi></strong></p>'
            . '<input type="text" autocomplete="username" hidden readonly form="' . $values['{form-id}']
            . '" value="' . $this->escape($account) . '">'
            . ($error === null ? '' : '<p role="alert" tabindex="-1" autofocus>' . $labels->html($error) . '</p>')
            . $this->resources->render('_moduleFormAuthPassword02.html', $values)
            . '</details>';
    }

    /** @return array<string, string> */
    private function loginValues(
        string $basePath,
        string $csrf,
        string $feedback
    ): array {
        $prefix = 'webadmin-login';

        return [
            '{root-id}' => $prefix . '-root',
            '{form-id}' => $prefix . '-form',
            '{legend-id}' => $prefix . '-legend',
            '{classVar}' => 'moduleFormAuthLogin02--webadmin',
            '{form-action}' => $this->path($basePath, '/login'),
            '{form-method}' => 'post',
            '{hidden-fields}' => $this->csrfInput($csrf),
            '{legend-lang-attr}' => '',
            '{legend-text}' => $this->labels->html('loginLegend'),
            '{intro-lang-attr}' => '',
            '{intro-text}' => $this->labels->html('loginIntro'),
            '{email-id}' => 'webadmin-email',
            '{email-name}' => 'email',
            '{email-hint-id}' => 'webadmin-email-description',
            '{email-error-id}' => 'webadmin-email-error',
            '{email-label-lang-attr}' => '',
            '{email-label-text}' => $this->labels->html('email'),
            '{email-placeholder-lang-attr}' => '',
            '{email-placeholder}' => $this->labels->html('emailExample'),
            '{email-hint-lang-attr}' => '',
            '{email-hint-text}' => $this->labels->html('emailHint'),
            '{email-error-slot}' => '',
            '{password-id}' => 'webadmin-password',
            '{password-name}' => 'password',
            '{password-hint-id}' => 'webadmin-password-description',
            '{password-error-id}' => 'webadmin-password-error',
            '{password-label-lang-attr}' => '',
            '{password-label-text}' => $this->labels->html('password'),
            '{password-placeholder-lang-attr}' => '',
            '{password-placeholder}' => $this->labels->html('passwordExample'),
            '{password-hint-lang-attr}' => '',
            '{password-hint-text}' => $this->labels->html('passwordHint'),
            '{password-error-slot}' => '',
            '{toggle-show-lang-attr}' => '',
            '{toggle-show-text}' => $this->labels->html('show'),
            '{toggle-hide-text}' => $this->labels->html('hide'),
            '{submit-lang-attr}' => '',
            '{submit-text}' => $this->labels->html('loginButton'),
            '{feedback-slot}' => $feedback,
            '{secondary-action-slot}' => '<a href="'
                . $this->path($basePath, '/password/forgot')
                . '">' . $this->labels->html('forgot') . '</a>',
        ];
    }

    /** @return array<string, string> */
    private function passwordValues(
        string $basePath,
        string $csrf,
        string $action,
        string $submit,
        string $feedback
    ): array {
        $prefix = 'webadmin-credential-action';

        return [
            '{root-id}' => $prefix . '-root',
            '{form-id}' => $prefix . '-form',
            '{legend-id}' => $prefix . '-legend',
            '{classVar}' => 'moduleFormAuthPassword02--webadmin',
            '{form-action}' => $this->path($basePath, $action),
            '{form-method}' => 'post',
            '{hidden-fields}' => $this->csrfInput($csrf),
            '{legend-lang-attr}' => '',
            '{legend-text}' => $this->labels->html('define'),
            '{intro-lang-attr}' => '',
            '{intro-text}' => $this->labels->html('defineIntro'),
            '{requirements-label}' => $this->labels->html('requirements'),
            '{requirement-length-lang-attr}' => '',
            '{requirement-length-text}' => $this->labels->html('length'),
            '{requirement-lowercase-lang-attr}' => '',
            '{requirement-lowercase-text}' => $this->labels->html('lowercase'),
            '{requirement-uppercase-lang-attr}' => '',
            '{requirement-uppercase-text}' => $this->labels->html('uppercase'),
            '{requirement-number-lang-attr}' => '',
            '{requirement-number-text}' => $this->labels->html('number'),
            '{requirement-symbol-lang-attr}' => '',
            '{requirement-symbol-text}' => $this->labels->html('symbol'),
            '{requirement-match-lang-attr}' => '',
            '{requirement-match-text}' => $this->labels->html('match'),
            '{summary-progress}' => $this->labels->html('progress'),
            '{summary-complete}' => $this->labels->html('complete'),
            '{password-id}' => 'webadmin-new-password',
            '{password-name}' => 'password',
            '{password-hint-id}' => 'webadmin-new-password-description',
            '{password-error-id}' => 'webadmin-new-password-error',
            '{password-label-lang-attr}' => '',
            '{password-label-text}' => $this->labels->html('newPassword'),
            '{password-placeholder-lang-attr}' => '',
            '{password-placeholder}' => $this->labels->html('newPassword'),
            '{password-hint-lang-attr}' => '',
            '{password-hint-text}' => $this->labels->html('newHint'),
            '{password-error-slot}' => '',
            '{confirmation-id}' => 'webadmin-password-confirmation',
            '{confirmation-name}' => 'password_confirmation',
            '{confirmation-hint-id}' =>
                'webadmin-password-confirmation-description',
            '{confirmation-error-id}' =>
                'webadmin-password-confirmation-error',
            '{confirmation-label-lang-attr}' => '',
            '{confirmation-label-text}' => $this->labels->html('confirm'),
            '{confirmation-placeholder-lang-attr}' => '',
            '{confirmation-placeholder}' => $this->labels->html('repeat'),
            '{confirmation-hint-lang-attr}' => '',
            '{confirmation-hint-text}' => $this->labels->html('repeatHint'),
            '{confirmation-error-slot}' => '',
            '{toggle-show-lang-attr}' => '',
            '{toggle-show-text}' => $this->labels->html('show'),
            '{toggle-hide-text}' => $this->labels->html('hide'),
            '{submit-lang-attr}' => '',
            '{submit-text}' => $submit,
            '{feedback-slot}' => $feedback,
            '{secondary-action-slot}' => '',
        ];
    }

    public function forgotPasswordSent(string $basePath): string
    {
        return $this->authDocument(
            $this->labels->html('checkMail'),
            'webadmin-forgot-sent',
            '<div class="webadminAccess-message"><p role="status" aria-live="polite">'
            . $this->labels->html('sent') . '</p>'
            . '<p><a href="' . $this->path($basePath, '/login')
            . '">' . $this->labels->html('back') . '</a></p>'
            . '</div>'
        );
    }

    public function forgotPasswordUnavailable(string $basePath): string
    {
        return $this->authDocument(
            $this->labels->html('mailError'),
            'webadmin-forgot-unavailable',
            '<div class="webadminAccess-message"><p role="alert" aria-live="assertive">'
            . $this->labels->html('mailRetry') . '</p>'
            . '<p><a href="' . $this->path($basePath, '/password/forgot')
            . '">' . $this->labels->html('retry') . '</a></p>'
            . '<p><a href="' . $this->path($basePath, '/login')
            . '">' . $this->labels->html('back') . '</a></p>'
            . '</div>'
        );
    }

    public function actionUnavailable(string $basePath): string
    {
        return $this->authDocument(
            $this->labels->html('unavailable'),
            'webadmin-action-unavailable',
            '<div class="webadminAccess-message"><p role="alert" aria-live="assertive">'
            . $this->labels->html('invalid') . '</p>'
            . '<p>' . $this->labels->html('newLink') . '</p>'
            . '<p><a href="' . $this->path($basePath, '/password/forgot')
            . '">' . $this->labels->html('forgot') . '</a></p>'
            . '<p><a href="' . $this->path($basePath, '/login')
            . '">' . $this->labels->html('back') . '</a></p>'
            . '</div>'
        );
    }

    /** Compose all credential screens with the same local identity and no public page dependencies. */
    private function authDocument(string $title, string $prefix, string $content): string
    {
        $authority = $this->site?->authority();
        $site = $this->escape($this->brand?->name ?? $authority ?? 'LiquidStack');
        $logo = $this->brand?->logo === null ? ''
            : '<img src="' . $this->escape($this->brand->logo) . '" alt="">';
        $domain = $authority !== null && $this->brand !== null && $this->brand->name !== $authority
            ? '<bdi class="webadminAccess-domain" dir="ltr">' . $this->escape($authority) . '</bdi>'
            : '';
        $identity = '<div class="webadminAccess-site">' . $logo . '<div><strong>' . $site
            . '</strong><span>' . $this->labels->html('admin') . '</span>' . $domain . '</div></div>';
        $credit = $this->brand === null && $authority === null ? '' : '<span class="webadminAccess-credit" lang="en">'
            . 'Powered by <strong>LiquidStack</strong></span>';

        $body = '<main class="webadminAccess">' . $this->resources->render(
            '_artAuth02.html',
            [
                '{article-id}' => $prefix . '-article',
                '{heading-id}' => $prefix . '-title',
                '{classVar}' => 'artAuth02--webadmin',
                '{header-primary}' => '<div class="webadminAccess-studio" role="img" '
                    . 'aria-label="Liquid Art Developers" lang="en"></div>',
                '{intro-lang-attr}' => '',
                '{intro-text}' => '',
                '{header-secondary}' => '',
                '{support-lang-attr}' => '',
                '{support-text}' => '',
                '{aside-slot}' => $credit,
                '{form-slot}' => '<div class="webadminAccess-home"><a href="/">'
                    . $this->labels->html('website') . '</a></div>'
                    . '<div class="webadminAccess-content">'
                    . (in_array($prefix, ['webadmin-login', 'webadmin-forgot', 'webadmin-forgot-sent', 'webadmin-forgot-unavailable'], true)
                        ? WebAdminUi::switcher() : '') . $identity
                    . '<h1 id="' . $prefix . '-title">' . $title . '</h1>'
                    . $content . '</div>',
            ]
        ) . '</main>';

        $assets = $prefix === 'webadmin-login' ? new WebAdminPageAssets(
            stylesheets: ['/assets/modules/webadmin/webadmin-access.css'],
            scripts: ['/assets/modules/webadmin/webadmin-access.js']
        ) : null;

        return $this->documents->render($title . ' · ' . $site, $body, $assets, $this->labels->language);
    }

    private function csrfInput(string $csrf): string
    {
        return '<input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '">';
    }

    private function path(string $basePath, string $suffix): string
    {
        $basePath = rtrim($basePath, '/');
        $path = ($basePath === '' ? '' : $basePath) . $suffix;

        return $this->escape($path === '' ? '/' : $path);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}
