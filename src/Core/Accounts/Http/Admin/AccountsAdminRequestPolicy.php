<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Accounts\AccountsCategories;
use App\Core\Http\Request;
final class AccountsAdminRequestPolicy
{
    public function accepts(string $operation, Request $request): bool
    {
        if ($operation === 'communications') return \App\Core\Communications\CampaignDraft::accepts($request);
        if (!$request->isValid() || $request->bodySize() > 32768 || $request->uploadedFiles() !== [] || $request->isMultipartFormData()) return false;
        if (in_array($operation, ['index', 'user', 'roles'], true)) {
            if (!in_array($request->method(), ['GET', 'HEAD'], true) || $request->formParams() !== [] || $request->body() !== '') return false;
            $allowed = match ($operation) { 'index' => ['q', 'status', 'category', 'page', 'deleted'], 'user' => ['id', 'saved', 'invited', 'alias_saved', 'categories_saved'], default => ['role', 'saved', 'deleted'] };
            if (array_diff(array_keys($request->queryParams()), $allowed) !== []) return false;
            foreach ($request->queryParams() as $key => $value) if (!is_string($value) || strlen($value) > ($key === 'q' ? 200 : 100)) return false;
            if ($operation === 'user' && !$this->uuid($request->query('id'))) return false;
            if ($operation === 'index' && $request->query('deleted') !== null && $request->query('deleted') !== '1') return false;
            if ($request->query('page') !== null && preg_match('/\A[1-9][0-9]{0,5}\z/', (string)$request->query('page')) !== 1) return false;
            if ($request->query('status') !== null && !in_array($request->query('status'), ['', 'active', 'pending', 'suspended'], true)) return false;
            if ($request->query('category', '') !== '' && !AccountsCategories::validKey($request->query('category'))) return false;
            if ($request->query('categories_saved') !== null && $request->query('categories_saved') !== '1') return false;
            if ($request->query('role') !== null && !$this->code($request->query('role'))) return false;
            return true;
        }
        if ($request->method() !== 'POST' || $request->queryParams() !== [] || strtolower(trim(explode(';', $request->header('content-type') ?? '')[0])) !== 'application/x-www-form-urlencoded') return false;
        $allowed = match ($operation) {
            'invite' => ['csrf', 'email', 'locale', 'admin_alias'],
            'alias' => ['csrf', 'id', 'version', 'admin_alias'],
            'categories' => ['csrf', 'id', 'revision', 'categories', 'new_category', 'mail_locale'],
            'catalog' => ['csrf','revision','category','label','versions','checked','confirm','remove'],
            'assign' => ['csrf', 'id', 'version', 'roles'],
            'direct' => ['csrf', 'id', 'version', 'permissions'],
            'suspend', 'resume' => ['csrf', 'id', 'version'],
            'deleteAccount' => ['csrf', 'id', 'version', 'confirm_email', 'confirm'],
            'saveRole' => ['csrf', 'code', 'revision', 'label', 'permissions'],
            'deleteRole' => ['csrf', 'code', 'revision', 'confirm'],
            default => [],
        };
        if ($allowed === [] || array_diff(array_keys($request->formParams()), $allowed) !== []) return false;
        foreach ($request->formParams() as $key => $value) {
            if ($operation === 'catalog' && $key === 'versions') {
                if (!is_array($value) || count($value) > 100) return false;
                foreach ($value as $id => $revision) if (!$this->uuid($id) || !$this->version($revision, true)) return false;
            } elseif ($operation === 'catalog' && $key === 'checked') {
                if (!is_array($value) || !array_is_list($value) || count($value) > 100) return false;
                foreach ($value as $id) if (!$this->uuid($id)) return false;
            } elseif ($key === 'categories') {
                if (!is_array($value) || !array_is_list($value) || count($value) > AccountsCategories::LIMIT) return false;
                foreach ($value as $item) if (!AccountsCategories::validKey($item)) return false;
            } elseif (in_array($key, ['roles', 'permissions'], true)) {
                if (!is_array($value) || !array_is_list($value) || count($value) > 100) return false;
                foreach ($value as $item) if (!$this->code($item)) return false;
            } elseif (!is_string($value) || strlen($value) > match ($key) { 'email', 'confirm_email' => 254, 'label' => 160, 'admin_alias' => 480, 'new_category' => 240, default => 128 }) return false;
        }
        if ($operation === 'catalog' && (!$this->version($request->form('revision'), true)
            || $request->form('label') === null || ($request->form('category') !== '' && !AccountsCategories::validKey($request->form('category')))
            || ($request->form('remove') !== null && ($request->form('remove') !== '1' || $request->form('confirm') !== 'delete')))) return false;
        if ($operation === 'alias' && $request->form('admin_alias') === null) return false;
        if ($operation === 'categories' && (!$this->uuid($request->form('id'))
            || !$this->version($request->form('revision'), true) || $request->form('new_category') === null)) return false;
        if (in_array($operation, ['alias', 'assign', 'direct', 'suspend', 'resume', 'deleteAccount'], true) && (!$this->uuid($request->form('id')) || !$this->version($request->form('version'), false))) return false;
        if (in_array($operation, ['saveRole', 'deleteRole'], true) && (!$this->code($request->form('code')) || !$this->version($request->form('revision'), $operation === 'saveRole'))) return false;
        return true;
    }
    public function sameOrigin(Request $request, string $origin, string $authority): bool { return (new \App\Core\Accounts\Http\AccountsRequestPolicy())->sameOrigin($request, $origin, $authority); }
    public function wantsJson(Request $request): bool { return $request->header('x-liquidstack-accounts-admin') === 'async' && str_contains(strtolower($request->header('accept') ?? ''), 'application/json'); }
    private function code(mixed $value): bool { return is_string($value) && preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $value) === 1; }
    private function uuid(mixed $value): bool { return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $value) === 1; }
    private function version(mixed $value, bool $allowZero): bool { return is_string($value) && preg_match($allowZero ? '/\A(?:0|[1-9][0-9]{0,9})\z/' : '/\A[1-9][0-9]{0,9}\z/', $value) === 1; }
}
