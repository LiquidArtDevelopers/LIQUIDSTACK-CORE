<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use RuntimeException;
use Throwable;
final class AccountsAccessCatalogLoader
{
    public const PROJECT_PATH = 'App/config/accounts-access.php';
    public function load(string $projectRoot): AccountsAccessCatalog
    {
        $path = rtrim($projectRoot, '/\\') . '/' . self::PROJECT_PATH;
        if (!file_exists($path) && !is_link($path)) return new AccountsAccessCatalog();
        foreach ([dirname($path, 2), dirname($path), $path] as $part) if (is_link($part)) throw new RuntimeException('accounts.access_catalog_unavailable');
        if (!is_file($path) || !is_readable($path)) throw new RuntimeException('accounts.access_catalog_unavailable');
        $level = ob_get_level(); ob_start();
        try {
            $data = (static fn(string $file): mixed => require $file)($path);
            $output = ob_get_clean();
            if ($output !== '' || !is_array($data) || array_diff(array_keys($data), ['permissions', 'invitations', 'categories']) !== [] || !is_array($data['permissions'] ?? null)) throw new RuntimeException();
            $categories = array_key_exists('categories', $data) ? $data['categories'] : [];
            if (!array_key_exists('invitations', $data)) return new AccountsAccessCatalog($data['permissions'], [], $categories);
            $invitations = $data['invitations'];
            if (!is_array($invitations) || array_keys($invitations) !== ['permissions'] || !is_array($invitations['permissions']) || $invitations['permissions'] === []) throw new RuntimeException();
            return new AccountsAccessCatalog($data['permissions'], $invitations['permissions'], $categories);
        } catch (Throwable) {
            while (ob_get_level() > $level) ob_end_clean();
            throw new RuntimeException('accounts.access_catalog_unavailable');
        }
    }
}
