<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use RuntimeException;
/** Composes the existing Auth02 templates. No authentication or project copy is implemented here. */
final class AccountsAuthHtmlRenderer
{
    public function __construct(private readonly ?string $templateRoot = null) {}
    public function form(AccountsPageState $page): string
    {
        if (!$page->canSubmit()) return $this->unavailable($page);
        $change = $page->kind() === 'change-password';
        if ($change && ($page->principal() === null || $page->csrfToken() === '')) return $this->unavailable($page);
        $kind = match ($page->kind()) { 'recovery', 'recover' => 'recover', 'reset', 'change-password' => 'reset', default => 'login' };
        $template = match ($kind) { 'recover' => '_moduleFormAuthRecover02.html', 'reset' => '_moduleFormAuthPassword02.html', default => '_moduleFormAuthLogin02.html' };
        $path = ($this->templateRoot ?? dirname(__DIR__, 4) . '/stubs/App/templates') . '/' . $template;
        if (!is_file($path) || is_link($path) || !is_readable($path)) throw new RuntimeException('accounts.resource_unavailable');
        $source = file_get_contents($path);
        if (!is_string($source)) throw new RuntimeException('accounts.resource_unavailable');
        preg_match_all('/\{[a-zA-Z][a-zA-Z0-9-]*\}/', $source, $matches);
        $values = array_fill_keys(array_unique($matches[0]), '');
        $prefix = 'accounts-' . ($change ? 'change-password' : $kind);
        $text = static fn(string $name): string => AccountsText::escape(AccountsText::text($page->locale(), $name));
        foreach (['root', 'form', 'legend', 'email', 'email-hint', 'email-error', 'password', 'password-hint', 'password-error', 'confirmation', 'confirmation-hint', 'confirmation-error'] as $name) $values['{' . $name . '-id}'] = $prefix . '-' . $name;
        foreach (['email' => 'email', 'password' => 'password', 'confirmation' => 'password_confirmation'] as $name => $field) $values['{' . $name . '-name}'] = $field;
        $values['{classVar}'] = 'moduleFormAuth02--accounts';
        $values['{form-action}'] = AccountsText::escape($page->action()); $values['{form-method}'] = 'post';
        $values['{hidden-fields}'] = '<input type="hidden" name="csrf" value="' . AccountsText::escape($page->csrfToken()) . '"><input type="hidden" name="locale" value="' . AccountsText::escape($page->locale()) . '">';
        foreach (['legend-text' => $kind, 'intro-text' => 'intro' . ucfirst($kind), 'email-label-text' => 'email', 'email-hint-text' => 'emailHint', 'password-label-text' => 'password', 'password-hint-text' => $kind === 'reset' ? 'newHint' : 'passwordHint', 'confirmation-label-text' => 'repeat', 'confirmation-hint-text' => 'repeatHint', 'toggle-show-text' => 'show', 'toggle-hide-text' => 'hide', 'submit-text' => 'submit' . ucfirst($kind), 'requirements-label' => 'requirements', 'summary-progress' => 'progress', 'summary-complete' => 'complete'] as $slot => $label) $values['{' . $slot . '}'] = $text($label);
        $values['{email-placeholder}'] = 'nombre@dominio.com'; $values['{email-autocomplete}'] = 'username';
        foreach (['length', 'lowercase', 'uppercase', 'number', 'symbol', 'match'] as $rule) $values['{requirement-' . $rule . '-text}'] = $text($rule);
        $values['{feedback-slot}'] = '<p data-accounts-feedback role="' . ($page->status() === 'error' ? 'alert' : 'status') . '" tabindex="-1">' . AccountsText::escape($page->feedback()) . '</p>';
        $linkName = $kind === 'login' ? 'recover' : 'login';
        $values['{secondary-action-slot}'] = '<a href="' . AccountsText::escape($page->path($linkName)) . '">' . $text($kind === 'login' ? 'recover' : 'back') . '</a>';
        if ($page->kind() === 'reset' && $page->acceptanceVersion() !== null) {
            $values['{legend-text}'] = $text('activate');
            $values['{intro-text}'] = $text('introActivate');
            $values['{submit-text}'] = $text('activate');
            $values['{hidden-fields}'] .= '<input type="hidden" name="acceptance_version" value="' . AccountsText::escape($page->acceptanceVersion()) . '">';
            $source = str_replace('</fieldset>', '{acceptance-slot}</fieldset>', $source, $count);
            if ($count !== 1) throw new RuntimeException('accounts.resource_unavailable');
            $values['{acceptance-slot}'] = $this->acceptance($page, $prefix . '-accepted');
        }
        if ($change) {
            $values['{legend-text}'] = $text('changePassword');
            $values['{intro-text}'] = $text('introChangePassword');
            $values['{password-label-text}'] = $text('newPassword');
            $values['{confirmation-label-text}'] = $text('repeatNew');
            $values['{secondary-action-slot}'] = '<a href="' . AccountsText::escape($page->path('home')) . '">' . $text('privateHome') . '</a>';
            // Keep the Auth02 rules scoped to the new-password pair.
            $id = $prefix . '-current';
            $current = '<div class="moduleFormAuth02-field moduleFormAuth02-field--password">'
                . '<label for="' . $id . '">' . $text('currentPassword') . '</label>'
                . '<div class="moduleFormAuth02-passwordControl">'
                . '<input id="' . $id . '" name="current_password" type="password" autocomplete="current-password" data-auth02-password-input required>'
                . '<button class="moduleFormAuth02-toggle" type="button" aria-controls="' . $id . '" aria-pressed="false" aria-label="{toggle-show-text}" data-auth02-password-toggle data-auth-label-show="{toggle-show-text}" data-auth-label-hide="{toggle-hide-text}">'
                . '<span class="moduleFormAuth02-toggleIcon" aria-hidden="true"></span>'
                . '<span class="moduleFormAuth02-visuallyHidden" data-auth02-password-toggle-text>{toggle-show-text}</span></button></div></div>';
            $slot = '{intro-text}</p>';
            $source = str_replace($slot, $slot . $current, $source, $count);
            if ($count !== 1) throw new RuntimeException('accounts.resource_unavailable');
        }
        $html = strtr($source, $values);
        $html = preg_replace('/<form\s/', '<form data-accounts-form data-accounts-network-error="' . $text('unavailable') . '" ', $html, 1) ?? $html;
        $html = preg_replace_callback('/<input\b[^>]*\bname="email"[^>]*>/', static fn(array $m): string => substr($m[0], 0, -1) . ' value="' . AccountsText::escape($page->email()) . '">', $html) ?? $html;
        $html = preg_replace('/(<input\b[^>]*\btype="password")/', '$1 maxlength="1024"', $html) ?? $html;
        return $html;
    }
    private function acceptance(AccountsPageState $page, string $id): string
    {
        $copy = $page->config()->acceptance($page->locale());
        if ($copy === null || $page->config()->acceptanceVersion() !== $page->acceptanceVersion()) {
            throw new RuntimeException('accounts.acceptance_unavailable');
        }
        $e = AccountsText::escape(...);
        $link = static fn(string $key): string => '<a href="' . $e($copy[$key . '_url'])
            . '" target="_blank" rel="noopener noreferrer">' . $e($copy[$key . '_label']) . '</a>';
        $label = implode(' ', array_filter([
            trim($e($copy['prefix'])), $link('terms'), trim($e($copy['between'])), $link('privacy'),
        ], static fn(string $part): bool => $part !== '')) . $e($copy['suffix']);
        return '<div class="moduleFormAuth02-field moduleFormAuth02-acceptance">'
            . '<input id="' . $id . '" type="checkbox" name="accepted" value="1" autocomplete="off" required>'
            . '<label for="' . $id . '">' . $label . '</label></div>';
    }
    public function document(AccountsPageState $page): string
    {
        $kind = match ($page->kind()) { 'recover', 'recovery' => 'recover', 'reset' => 'reset', 'change-password' => 'changePassword', default => 'login' };
        if ($kind === 'reset' && $page->acceptanceVersion() !== null) $kind = 'activate';
        $title = AccountsText::escape(AccountsText::text($page->locale(), $kind));
        return $this->documentBody($page, $title, $this->form($page));
    }
    public function accessDenied(AccountsPageState $page): string
    {
        if ($page->principal() === null) throw new RuntimeException('accounts.authenticated_page_required');
        $e = AccountsText::escape(...);
        $title = $e(AccountsText::text($page->locale(), 'deniedTitle'));
        $body = '<p>' . $e(AccountsText::text($page->locale(), 'deniedIntro')) . '</p>' . $this->logoutForm($page)
            . '<p><a href="/">' . $e(AccountsText::text($page->locale(), 'publicHome')) . '</a></p>';
        return $this->documentBody($page, $title, $body);
    }
    /** Shared by the private page helper and the SSR permission-denied response. */
    public function logoutForm(AccountsPageState $page): string
    {
        if ($page->principal() === null) throw new RuntimeException('accounts.authenticated_page_required');
        $e = AccountsText::escape(...);
        return '<form class="accounts-logout" data-accounts-form action="' . $e($page->path('logout')) . '" method="post" data-accounts-network-error="' . $e(AccountsText::text($page->locale(), 'unavailable')) . '"><input type="hidden" name="csrf" value="' . $e($page->csrfToken()) . '"><input type="hidden" name="locale" value="' . $e($page->locale()) . '"><button class="moduleFormAuth02-submit" type="submit">' . $e(AccountsText::text($page->locale(), 'logout')) . '</button><p data-accounts-feedback role="status" tabindex="-1"></p></form>';
    }
    private function unavailable(AccountsPageState $page): string
    {
        $e = AccountsText::escape(...);
        $reset = $page->kind() === 'reset';
        $message = $page->feedback() !== '' ? $page->feedback() : AccountsText::text($page->locale(), $reset ? 'invalidToken' : 'unavailable');
        // A server-rejected capability has no form or password controls. The
        // unchanged Auth02 password policy cannot re-enable a rejected action.
        return '<div class="moduleFormAuth02 moduleFormAuth02--accounts"><div class="moduleFormAuth02-feedback"><p data-accounts-feedback role="alert" tabindex="-1">' . $e($message) . '</p></div><div class="moduleFormAuth02-secondaryAction"><a href="' . $e($page->path($reset ? 'recover' : 'login')) . '">' . $e(AccountsText::text($page->locale(), $reset ? 'recover' : 'retryLogin')) . '</a></div></div>';
    }
    private function documentBody(AccountsPageState $page, string $escapedTitle, string $body): string
    {
        $base = AccountsText::escape($page->config()->backendPath());
        return '<!doctype html><html lang="' . AccountsText::escape($page->locale()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title>' . $escapedTitle . '</title><link rel="stylesheet" href="' . $base . '/assets/accounts.css"><script type="module" src="' . $base . '/assets/standalone.js"></script></head><body class="accounts-standalone"><main><h1>' . $escapedTitle . '</h1>' . $body . '</main></body></html>';
    }
}
