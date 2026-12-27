<?php

declare(strict_types=1);

namespace Tests\WebAdmin\Media;

use App\Core\WebAdmin\Media\MediaException;
use App\Core\WebAdmin\Media\MediaStorageOpenBasedir;
use Composer\Util\Filesystem as ComposerFilesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class MediaStorageOpenBasedirTest extends TestCase
{
    /** Paths for both systems run on each host. */
    public static function boundaries(): iterable
    {
        yield 'open Unix' => ['/home/site/media', '', '/', false, null];
        yield 'open Windows' => ['C:\Site\Media', '', 'C:\Site', true, null];
        yield 'Unix site' => ['/home/site/media', '/tmp:/home/site/', '/', false, '/home/site'];
        yield 'Unix overlapping' => ['/home/site/media', '/home/site/media:/home//site/./', '/', false, '/home/site'];
        yield 'Unix volume' => ['/home/site/media', '/tmp:/:/home/site', '/', false, ''];
        yield 'Unix relative' => ['/home/site/media', '.:/var/tmp', '/home/site', false, '/home/site'];
        yield 'Unix exact' => ['/home/site/media', '/home/site/media', '/', false, '/home/site/media'];
        yield 'Windows volume' => ['C:\Site\Media', 'C:\;D:\Tmp', 'D:\\', true, 'c:'];
        yield 'Windows overlapping' => ['C:\Site\Media', 'd:/tmp;C:\Site\Media;c:/SITE/', 'D:\\', true, 'c:/site'];
        yield 'Windows relative' => ['C:\Site\Media', '.;D:\tmp', 'C:\Site', true, 'c:/site'];
    }

    #[DataProvider('boundaries')]
    public function testSelectsTheOutermostAuthorizedAncestor(
        string $path,
        string $restriction,
        string $cwd,
        bool $windows,
        ?string $expected
    ): void {
        self::assertSame($expected, MediaStorageOpenBasedir::boundary($path, $restriction, $cwd, $windows));
    }

    public static function deniedPaths(): iterable
    {
        yield 'Unix sibling' => ['/home/site-backup/media', '/home/site:/tmp', '/', false];
        yield 'Unix case' => ['/home/SITE/media', '/home/site', '/', false];
        yield 'Unix empty entries' => ['/opt/media', ':/tmp::/home:', '/', false];
        yield 'Windows sibling' => ['D:\site2\media', 'D:\site;C:\site2', 'D:\\', true];
        yield 'Windows other drive' => ['C:\site\media', 'D:\site', 'C:\\', true];
        yield 'UNC is not a local drive' => ['C:\server\share\media', '//server/share', 'C:\\', true];
    }

    #[DataProvider('deniedPaths')]
    public function testNeverAcceptsABarePrefixOrAnotherVolume(
        string $path,
        string $restriction,
        string $cwd,
        bool $windows
    ): void {
        $this->expectException(MediaException::class);
        MediaStorageOpenBasedir::boundary($path, $restriction, $cwd, $windows);
    }

    public static function runtimeCases(): iterable
    {
        yield 'without restrictions' => ['open', 'initialized'];
        yield 'inside permitted site' => ['inside', 'initialized'];
        yield 'authorized root itself' => ['exact', 'initialized'];
        yield 'overlapping roots' => ['nested', 'initialized'];
        yield 'relative entry' => ['relative', 'initialized'];
        yield 'outside adjacent root' => ['sibling', 'webadmin.media.storage_root_invalid'];
        yield 'authorized root missing' => ['missing', 'webadmin.media.storage_root_invalid'];
        yield 'link at restricted root' => ['root-link', 'webadmin.media.storage_symlink_rejected'];
        yield 'link below restricted root' => ['inside-link', 'webadmin.media.storage_symlink_rejected'];
        yield 'link between overlapping roots' => ['nested-link', 'webadmin.media.storage_symlink_rejected'];
        yield 'link without restrictions' => ['open-link', 'webadmin.media.storage_symlink_rejected'];
    }

    #[DataProvider('runtimeCases')]
    public function testStorageInAnIsolatedPhpProcess(string $mode, string $expected): void
    {
        $fs = new Filesystem();
        $sandbox = sys_get_temp_dir() . '/liquidstack-basedir-' . bin2hex(random_bytes(8));
        $project = $sandbox . '/project';
        $site = $sandbox . '/site';
        $target = $site . '/target';
        $alias = $site . '/linked';
        $fs->mkdir([$project, $site, $target]);
        $composer = new ComposerFilesystem();
        $link = str_ends_with($mode, '-link');
        try {
            if ($link) {
                if (DIRECTORY_SEPARATOR === '\\') {
                    try {
                        $composer->junction($target, $alias);
                    } catch (\Throwable) {
                        self::markTestSkipped('Cannot create a junction in this environment.');
                    }
                } elseif (!function_exists('symlink') || !@symlink($target, $alias)) {
                    self::markTestSkipped('Cannot create a symbolic link in this environment.');
                }
            }

            // Restrict only the child. Even suppressed open_basedir warnings
            // fail the test, so silencing is_link() would not make it pass.
            $probe = <<<'PHP'
                require $argv[1] . '/vendor/autoload.php';
                $site = realpath($argv[2]);
                $project = realpath($argv[3]);
                $mode = $argv[4];
                chdir($site);
                $alias = $site . '/linked';
                $root = match ($mode) {
                    'exact' => $site,
                    'sibling' => $site . '-backup/media',
                    'root-link', 'inside-link', 'nested-link', 'open-link' => $alias . '/media',
                    default => $site . '/absent/deep/media',
                };
                $permitted = match ($mode) {
                    'relative' => ['.'],
                    'missing' => [$root],
                    'root-link' => [$alias, $site . '/target'],
                    'nested' => [$site . '/absent', $site],
                    'nested-link' => [$alias . '/media', $site],
                    default => [$site],
                };
                set_error_handler(static function (int $severity, string $message): bool {
                    if (str_contains($message, 'open_basedir')) {
                        throw new RuntimeException('Probed beyond the allowed boundary.');
                    }
                    return false;
                });
                if (!in_array($mode, ['open', 'open-link'], true)
                    && ini_set('open_basedir', implode(PATH_SEPARATOR, [$argv[1], $project, ...$permitted])) === false) {
                    throw new RuntimeException('Could not set open_basedir.');
                }
                try {
                    $storage = new \App\Core\WebAdmin\Media\PrivateMediaStorage($project, $root);
                    $storage->initialize();
                    $storage->initialize();
                    if (!is_dir($storage->createStagingDirectory())) exit(2);
                    echo 'initialized';
                } catch (\App\Core\WebAdmin\Media\MediaException $error) {
                    echo $error->issueCode();
                }
                PHP;
            if ($mode === 'exact') {
                $site = $sandbox . '/empty';
                $fs->mkdir($site);
            }
            $process = new Process([PHP_BINARY, '-r', $probe, dirname(__DIR__, 3), $site, $project, $mode]);
            $process->run();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
            self::assertSame('', $process->getErrorOutput());
            self::assertSame($expected, $process->getOutput());
            self::assertDirectoryDoesNotExist($target . '/media');
            self::assertDirectoryDoesNotExist($site . '-backup');
        } finally {
            if ($link && DIRECTORY_SEPARATOR === '\\' && $composer->isJunction($alias)) {
                $composer->removeJunction($alias);
            }
            $fs->remove($sandbox);
        }
    }
}
