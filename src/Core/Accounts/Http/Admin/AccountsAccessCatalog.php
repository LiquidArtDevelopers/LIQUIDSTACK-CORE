<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Accounts\AccountsCategories;
use App\Core\Accounts\Configuration\AccountsConfig;
use InvalidArgumentException;
/** Project-declared access descriptions and optional direct grants for a new invitation. */
final class AccountsAccessCatalog
{
    /** @param array<string,array{label:string,description?:string,paths?:array<string,string|list<string>>}> $permissions */
    public function __construct(private readonly array $permissions = [], private readonly array $invitationPermissions = [], private readonly array $categories = [])
    {
        AccountsCategories::defaults($categories);
        if (!array_is_list($invitationPermissions)) throw new InvalidArgumentException('accounts.access_catalog_invalid');
        $seen = [];
        foreach ($invitationPermissions as $code) {
            if (!is_string($code) || !isset($permissions[$code]) || isset($seen[$code])) throw new InvalidArgumentException('accounts.access_catalog_invalid');
            $seen[$code] = true;
        }
        if (count($permissions) > 100) throw new InvalidArgumentException('accounts.access_catalog_invalid');
        foreach ($permissions as $code => $entry) {
            if (!is_string($code) || preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $code) !== 1 || str_starts_with($code, 'webadmin.') || !is_array($entry) || array_diff(array_keys($entry), ['label', 'description', 'paths']) !== []) throw new InvalidArgumentException('accounts.access_catalog_invalid');
            foreach (['label' => 160, 'description' => 1000] as $key => $limit) {
                $value = $entry[$key] ?? ($key === 'description' ? '' : null);
                if (!is_string($value) || ($key === 'label' && trim($value) === '') || strlen($value) > $limit || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) throw new InvalidArgumentException('accounts.access_catalog_invalid');
            }
            $paths = $entry['paths'] ?? [];
            if (!is_array($paths) || count($paths) > 20) throw new InvalidArgumentException('accounts.access_catalog_invalid');
            foreach ($paths as $locale => $localePaths) {
                if (!is_string($locale) || preg_match('/\A[a-z]{2}(?:-[a-z]{2})?\z/', $locale) !== 1) throw new InvalidArgumentException('accounts.access_catalog_invalid');
                $urls = is_string($localePaths) ? [$localePaths] : $localePaths;
                if (!is_array($urls) || !array_is_list($urls) || count($urls) > 100) throw new InvalidArgumentException('accounts.access_catalog_invalid');
                foreach ($urls as $path) if (!is_string($path) || strlen($path) > 1024 || ($path !== '/' && !AccountsConfig::isPublicPath($path))) throw new InvalidArgumentException('accounts.access_catalog_invalid');
            }
        }
    }
    /** @return list<string> */
    public function codes(): array { return array_keys($this->permissions); }
    /** @return list<string> Internal suggestions, never permissions. */
    public function categories(): array { return $this->categories; }
    /** @return list<string> An empty list disables manual invitations. */
    public function invitationPermissions(): array { return $this->invitationPermissions; }
    /** @return array<string,array{label:string,description?:string,paths?:array<string,string|list<string>>}> */
    public function entries(): array { return $this->permissions; }
}
