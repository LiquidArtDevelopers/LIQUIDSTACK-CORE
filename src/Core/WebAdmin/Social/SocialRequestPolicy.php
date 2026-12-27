<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use App\Core\Http\Request;

/** Only bounded scalar form values reach the runtime. Reject third-party POSTs. */
final class SocialRequestPolicy
{
    public function accepts(string $action, Request $request): bool
    {
        if (!$request->isValid() || !$request->hasValidHeaders() || $request->uploadedFiles()
            || $request->isMultipartFormData() || $request->bodySize() > 32768) {
            return false;
        }
        $read = in_array($action, ['index', 'return'], true);
        $values = $read ? $request->queryParams() : $request->formParams();
        if ($read) {
            if (!in_array($request->method(), ['GET', 'HEAD'], true) || $request->formParams()) {
                return false;
            }
        } else {
            $length = $request->header('Content-Length', '0');
            if ($request->method() !== 'POST' || $request->queryParams() || !ctype_digit($length)
                || (int) $length > 32768 || strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/x-www-form-urlencoded'
                || strtolower((string) $request->header('Sec-Fetch-Site')) === 'cross-site') {
                return false;
            }
        }
        foreach ($values as $name => $value) {
            if (!is_string($value) || strlen($value) > ($name === 'code' ? 4096 : 2048)
                || preg_match('/[\x00-\x1f\x7f]/u', $value) !== 0) {
                return false;
            }
        }
        $allowed = match ($action) {
            'index' => ['done'],
            'save' => ['csrf', 'version', 'mode', 'profile', 'post1', 'post2', 'post3'],
            'return' => ['state', 'code', 'error', 'error_reason', 'error_description'],
            'confirm' => ['state', 'code'],
            'callback' => ['csrf', 'state', 'code', 'cancel'],
            'connect', 'sync' => ['csrf'],
            'disconnect' => ['csrf', 'confirm'],
            default => [],
        };
        if (!$allowed || array_diff(array_keys($values), $allowed)) {
            return false;
        }
        if ($action === 'index') {
            return !$values || in_array($values['done'], ['saved', 'connected', 'cancelled', 'disconnected', 'synced'], true);
        }
        if (in_array('csrf', $allowed, true) && (!isset($values['csrf']) || strlen($values['csrf']) > 128)) {
            return false;
        }
        if (in_array('state', $allowed, true)) {
            if (preg_match('/\A[a-f0-9]{64}\z/', $values['state'] ?? '') !== 1) {
                return false;
            }
            if ($action === 'return') {
                $hasCode = ($values['code'] ?? '') !== '';
                return isset($values['error']) !== $hasCode;
            }
            return isset($values['code']);
        }
        if ($action === 'save') {
            return preg_match('/\A[a-f0-9]{64}\z/', $values['version'] ?? '') === 1
                && isset($values['mode'], $values['post1'], $values['post2'], $values['post3'])
                && in_array($values['profile'] ?? '0', ['0', '1'], true);
        }
        return $action !== 'disconnect' || ($values['confirm'] ?? '') === '1';
    }
}
