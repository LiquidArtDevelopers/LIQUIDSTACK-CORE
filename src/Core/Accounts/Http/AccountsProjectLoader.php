<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use RuntimeException;
use Throwable;
/** Fixed project extension points: neither a request nor a manifest supplies an executable path. */
final class AccountsProjectLoader
{
    public function providers(string $root): AccountsProviderFactory
    {
        $value = $this->load($root, 'accounts-providers.php');
        if (!$value instanceof AccountsProviderFactory) throw new RuntimeException('accounts.provider_unavailable');
        return $value;
    }
    public function files(string $root): ?AccountsFileLocator
    {
        $path = rtrim($root, '/\\') . '/App/app/accounts-files.php';
        if (!file_exists($path) && !is_link($path)) return null;
        $value = $this->load($root, 'accounts-files.php');
        if (!$value instanceof AccountsFileLocator) throw new RuntimeException('accounts.files_unavailable');
        return $value;
    }
    private function load(string $root, string $name): mixed
    {
        $root = rtrim($root, '/\\');
        $path = $root . '/App/app/' . $name;
        foreach ([$root . '/App', $root . '/App/app', $path] as $part) if (is_link($part)) throw new RuntimeException('accounts.extension_unavailable');
        if (!is_file($path) || !is_readable($path)) throw new RuntimeException('accounts.extension_unavailable');
        $level = ob_get_level(); ob_start();
        try {
            $value = (static function (string $file): mixed { return require $file; })($path);
            $output = ob_get_clean();
            if ($output !== '') throw new RuntimeException();
            return $value;
        } catch (Throwable) {
            while (ob_get_level() > $level) ob_end_clean();
            throw new RuntimeException('accounts.extension_unavailable');
        }
    }
}
