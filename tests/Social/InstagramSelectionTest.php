<?php

declare(strict_types=1);

use App\Core\WebAdmin\Social\SocialStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class InstagramSelectionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/selection-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/App/config/modules', 0700, true);
        file_put_contents($this->root . '/App/config/modules/social.php', "<?php return [
            'enabled'=>true, 'instagram'=>['username'=>'school.test','posts'=>['https://instagram.com/p/news_1/']]
        ];");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testProfileAndPinnedPostsAreReadWithoutAnAppOrDiskWrites(): void
    {
        $store = new SocialStore($this->root);
        self::assertTrue(SocialStore::enabled($this->root));
        self::assertFalse($store->read()['configured']);
        self::assertSame(['https://www.instagram.com/school.test/', 'https://www.instagram.com/p/news_1/'],
            array_column($store->items(), 'permalink'));
        self::assertDirectoryDoesNotExist($this->root . '/storage');
    }

    public function testCanonicalSharedLinksAndReorderingSurviveAnotherRelease(): void
    {
        $env = ['LIQUIDSTACK_SOCIAL_STORAGE' => $this->root . '/shared/social'];
        $store = new SocialStore($this->root, $env);
        $store->save(['mode' => 'manual', 'posts' => [
            ' https://www.instagram.com/School.test/reel/Video_5/?igsh=discard ',
            'https://m.instagram.com/p/Photo2#discard',
            'https://instagram.com/reel/News_3/',
        ]], $store->read()['version'], 10);
        $next = $this->root . '/releases/site2';
        (new Filesystem())->mirror($this->root . '/App', $next . '/App');
        $reader = new SocialStore($next, $env);
        self::assertSame(['https://www.instagram.com/reel/Video_5/', 'https://www.instagram.com/p/Photo2/',
            'https://www.instagram.com/reel/News_3/'], array_column($reader->items(), 'permalink'));
        self::assertStringNotContainsString('discard', file_get_contents($env['LIQUIDSTACK_SOCIAL_STORAGE'] . '/school.test/state.json'));
        $reader->save(['mode' => 'manual', 'posts' => ['','','']], $reader->read()['version'], 10);
        self::assertSame([], $store->items());
    }

    public static function rejected(): iterable
    {
        yield 'foreign host' => [['https://instagram.com.invalid/p/valid1/']];
        yield 'foreign profile' => [['https://instagram.com/other/reel/valid1/']];
        yield 'username and password' => [['https://instagram.com@invalid.example/p/valid1/']];
        yield 'credentials' => [['https://a:b@instagram.com/p/valid1/']];
        yield 'unsupported shortlink' => [['https://www.instagram.com/share/reel/valid1/']];
        yield 'story' => [['https://instagram.com/stories/other/valid1/']];
        yield 'embedded html' => [['<iframe src="https://instagram.com/p/valid1/"></iframe>']];
        yield 'newline' => [["https://instagram.com/p/news1/?a=\nfoo"]];
        yield 'duplicate post' => [['https://instagram.com/p/News_1/', 'https://instagram.com/reel/News_1/?x']];
        yield 'invalid data' => [[[1]]];
        yield 'profile and three pins' => [['https://instagram.com/p/valid1/', 'https://instagram.com/p/valid2/', 'https://instagram.com/p/valid3/']];
    }

    #[DataProvider('rejected')]
    public function testInvalidSelectionLeavesThePreviousChoiceIntact(array $posts): void
    {
        $store = new SocialStore($this->root);
        $before = $store->read();
        try {
            $store->save(['mode'=>'manual', 'profile'=>true, 'posts'=>$posts], $before['version'], 2);
            self::fail('Selection accepted');
        } catch (InvalidArgumentException $expected) {
            self::assertSame($before, $store->read());
        }
    }

    public function testStorageInsidePublicIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        new SocialStore($this->root, ['LIQUIDSTACK_SOCIAL_STORAGE' => $this->root . '/public/test']);
    }

    public function testAutoRequiresActiveCredentials(): void
    {
        $store = new SocialStore($this->root);
        $this->expectException(InvalidArgumentException::class);
        $store->save(['mode'=>'automatic', 'profile'=>false, 'posts'=>[]], $store->read()['version'], 2);
    }
}
