<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommerceCourseCatalog01Test extends TestCase
{
    #[RunInSeparateProcess]
    public function testThePortalIsIndependentAndTheIncludeOnlyPublishesConfiguredChannels(): void
    {
        $fs = new Filesystem();
        $project = sys_get_temp_dir() . '/liquidstack-course-views-' . bin2hex(random_bytes(8));
        $source = dirname(__DIR__, 2) . '/modules/commerce/resources/project/App';
        $original = Paths::projectRoot();
        try {
            foreach (['controllers/moduleCourseCatalog01.php', 'templates/_moduleCourseCatalog01.html', 'includes/_moduleCourseCatalog01.php'] as $file) {
                $fs->copy($source . '/' . $file, $project . '/App/' . $file);
            }
            Paths::setProjectRoot($project);
            $html = controller('moduleCourseCatalog01', 1, [
                'portal' => true, 'locale' => 'eu', 'header_level' => 8, 'label' => '<title>"',
            ]);
            self::assertStringContainsString('id="moduleCourseCatalog01-1"', $html);
            self::assertStringContainsString('data-course-catalog01="portal"', $html);
            self::assertStringContainsString('data-level="5"', $html);
            self::assertStringContainsString('data-endpoint=""', $html);
            self::assertStringContainsString('aria-label="&lt;title&gt;&quot;"', $html);
            self::assertStringContainsString('Ordutegiak kargatzen', $html);
            self::assertStringNotContainsString('data-language-ssr-region', $html);
            self::assertDoesNotMatchRegularExpression('/\{[a-z-]+}/', $html);

            $render = require $project . '/App/includes/_moduleCourseCatalog01.php';
            $_ENV['SCHEDULED_ENABLED'] = '0';
            self::assertSame('', $render('art', 'es'));
            $_ENV['SCHEDULED_ENABLED'] = '1';
            self::assertSame('', $render('art', 'es'));
            self::assertSame('', controller('moduleCourseCatalog01', 0, ['channel' => 'art']));
            $config = [
                'channels' => ['art' => 'Arte', 'photo' => 'Fotografía'],
                'embedded_views' => ['art' => 'cards'],
                'labels' => ['eu' => ['art' => 'Artea']],
                'paths' => ['es' => '/horarios/', 'eu' => '/eu/ordutegiak/'],
            ];
            $fs->dumpFile($project . '/App/config/scheduled.php', '<?php return ' . var_export($config, true) . ';');
            self::assertSame('', $render('photo', 'es'));
            self::assertSame('', $render('none', 'es'));
            $html = $render('art', 'eu', 2, 1);
            self::assertStringContainsString('data-course-catalog01="embedded"', $html);
            self::assertStringContainsString('data-language-ssr-region', $html);
            self::assertStringContainsString('data-endpoint="/eu/ordutegiak/"', $html);
            self::assertStringContainsString('aria-label="Artea"', $html);
            self::assertStringContainsString('data-view-default="cards"', $html);
            self::assertStringContainsString('data-level="2"', $html);
            self::assertStringContainsString('id="moduleCourseCatalog01-2"', $html);
            self::assertStringContainsString('data-endpoint="/horarios/"', $render('art', 'es'));
            // The parent section owns editorial copy. Inventory isn't inline-editable.
            self::assertDoesNotMatchRegularExpression('/\b(?:data-lang=|contenteditable=)/', $html);
            $config['paths']['es'] = '//other.example/';
            $fs->dumpFile($project . '/App/config/scheduled.php', '<?php return ' . var_export($config, true) . ';');
            self::assertSame('', $render('art', 'es'));
        } finally {
            Paths::setProjectRoot($original);
            $fs->remove($project);
        }
    }
}
