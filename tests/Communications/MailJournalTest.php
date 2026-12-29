<?php

declare(strict_types=1);

use App\Core\Communications\{Communications,MailJournal};
use App\Core\Modules\ModuleRuntimeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MailJournalTest extends TestCase
{
    public function testOptInStoresOnlyMaskedAddressesAndOutcomesAndIgnoresUnavailableStorage(): void
    {
        $base = sys_get_temp_dir() . '/journal-' . bin2hex(random_bytes(6));
        $root = $base . '/site';
        mkdir($root . '/App/config', 0700, true);
        $env = ['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$base . '/media'];
        try {
            MailJournal::record($root, $env, 'contact', 'example@example.test', true);
            self::assertDirectoryDoesNotExist($base . '/communications');
            file_put_contents($root . '/App/config/communications.php', "<?php return ['permission'=>'portal'];");
            MailJournal::record($root, [], 'contact', 'example@example.test', false);
            MailJournal::record($root, $env, 'contact', 'example@example.test', true);
            MailJournal::record($root, $env, 'account_invitation', 'example@example.test', false);
            MailJournal::record($root, $env, 'untrusted', 'example@example.test', true);
            $service = new Communications(new ModuleRuntimeContext($root, $env));
            $entries = $service->queue()->recentEvents();
            self::assertSame(['failed','sent'], array_column($entries, 'status'));
            self::assertSame(['account_invitation','contact'], array_column($entries, 'kind'));
            self::assertSame('e…@example.test', $entries[0]['email']);
            self::assertStringNotContainsString('example@example.test', json_encode($entries, JSON_THROW_ON_ERROR));
            self::assertFalse($service->queue()->pending());
        } finally {
            (new Filesystem())->remove($base);
        }
    }
}
