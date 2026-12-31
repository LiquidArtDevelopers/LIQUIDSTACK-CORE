<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Http\Request;
final class AccountsRequestPolicy
{
    public function accepts(string $operation, Request $request): bool
    {
        if (!$request->isValid() || strlen($request->body()) > 16384 || $request->isMultipartFormData() || $request->uploadedFiles() !== []) return false;
        if ($operation === 'context') return in_array($request->method(), ['GET', 'HEAD'], true) && $request->queryParams() === [] && $request->formParams() === [] && $request->body() === '';
        if ($operation === 'publication-image') {
            $params = $request->queryParams();
            return in_array($request->method(), ['GET', 'HEAD'], true) && !$request->formParams() && !$request->body()
                && count($params) === 2 && is_string($params['entry'] ?? null) && is_string($params['file'] ?? null)
                && preg_match('/\A[a-f0-9]{32}\z/', $params['entry']) && preg_match('/\A[a-f0-9]{32}\z/', $params['file']);
        }
        if ($operation === 'file') return in_array($request->method(), ['GET', 'HEAD'], true) && $request->formParams() === [] && array_diff(array_keys($request->queryParams()), ['id']) === [] && is_string($request->queryParams()['id'] ?? null) && preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $request->queryParams()['id']) === 1;
        if ($request->method() !== 'POST' || $request->queryParams() !== [] || strtolower(trim(explode(';', $request->header('content-type') ?? '')[0])) !== 'application/x-www-form-urlencoded') return false;
        $allowed = match ($operation) {
            'login' => ['csrf', 'locale', 'email', 'password'],
            'recover' => ['csrf', 'locale', 'email'],
            'reset' => ['csrf', 'locale', 'password', 'password_confirmation', 'accepted', 'acceptance_version'],
            'change-password' => ['csrf', 'locale', 'current_password', 'password', 'password_confirmation'],
            'logout' => ['csrf', 'locale'],
            default => [],
        };
        if ($allowed === [] || array_diff(array_keys($request->formParams()), $allowed) !== []) return false;
        if ($operation === 'change-password' && array_diff($allowed, array_keys($request->formParams())) !== []) return false;
        if ($operation === 'reset') {
            $form = $request->formParams();
            if (array_key_exists('accepted', $form) && $form['accepted'] !== '1') return false;
            if (isset($form['acceptance_version']) && (!is_string($form['acceptance_version'])
                || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $form['acceptance_version']) !== 1)) return false;
        }
        foreach ($request->formParams() as $key => $value) if (!is_string($value) || strlen($value) > match ($key) { 'email' => 254, 'password', 'password_confirmation', 'current_password' => 1024, 'locale' => 12, default => 128 }) return false;
        return true;
    }
    public function sameOrigin(Request $request, string $origin, string $authority): bool
    {
        if ($request->header('host') !== $authority) return false;
        $declared = $request->header('origin');
        if ($declared !== null && $declared !== $origin) return false;
        $site = $request->header('sec-fetch-site');
        if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) return false;
        $referer = $request->header('referer');
        if ($declared === null && $referer !== null && $referer !== $origin && !str_starts_with($referer, $origin . '/')) return false;
        return true;
    }
    public function wantsJson(Request $request): bool { return str_contains(strtolower($request->header('accept') ?? ''), 'application/json'); }
}
