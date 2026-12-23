<?php
declare(strict_types=1);
use App\Core\WebAdmin\Calendar\Public\CalendarPublicAssetSet;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CalendarPublicAssetSetTest extends TestCase
{
    private string $root;
    protected function setUp():void
    {
        $this->root=sys_get_temp_dir().'/calendar-assets-'.bin2hex(random_bytes(8));$fs=new Filesystem();$fs->mkdir([$this->root.'/public/.vite',$this->root.'/public/assets/js',$this->root.'/public/assets/css']);
        foreach(['js/calendar-hash.js','js/shared-hash.js','css/calendar-hash.css','css/shared-hash.css','js/calendarOther-hash.js'] as $asset)file_put_contents($this->root.'/public/assets/'.$asset,'/* fixture */');
    }
    protected function tearDown():void{(new Filesystem())->remove($this->root);}
    private function manifest(array $replace=[]):array
    {
        return array_replace(['src/js/calendar.js'=>['file'=>'assets/js/calendar-hash.js','css'=>['assets/css/calendar-hash.css'],'imports'=>['_shared.js']],'_shared.js'=>['file'=>'assets/js/shared-hash.js','css'=>['assets/css/shared-hash.css']]],$replace);
    }
    private function write(array $manifest):void{file_put_contents($this->root.'/public/.vite/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));}
    public function testProductionLoadsOnlyExactEntryAndImportedCssInDependencyOrder():void
    {
        $this->write($this->manifest());$assets=CalendarPublicAssetSet::forProject($this->root,['RAIZ'=>'https://example.test','DEV_MODE'=>false]);
        self::assertSame('https://example.test/assets/js/calendar-hash.js',$assets->script());self::assertSame(['https://example.test/assets/css/shared-hash.css','https://example.test/assets/css/calendar-hash.css'],$assets->stylesheets());
    }
    public function testDevelopmentDoesNotRequireProductionManifestAndNoLookalikeEntryIsGuessed():void
    {
        $assets=CalendarPublicAssetSet::forProject($this->root,['RAIZ'=>'http://127.0.0.1:8890','DEV_MODE'=>'1']);self::assertSame([],$assets->stylesheets());self::assertNull($assets->script());
        $this->write(['src/js/calendarOther.js'=>['file'=>'assets/js/calendarOther-hash.js','css'=>['assets/css/calendar-hash.css']]]);
        $this->expectException(RuntimeException::class);CalendarPublicAssetSet::forProject($this->root,['RAIZ'=>'https://example.test']);
    }
    public function testMalformedRemoteTraversalMissingAssetAndCyclicImportFailClosed():void
    {
        $cases=[
            $this->manifest(['src/js/calendar.js'=>['file'=>'https://evil.test/calendar.js','css'=>['assets/css/calendar-hash.css']]]),
            $this->manifest(['src/js/calendar.js'=>['file'=>'assets/js/../calendar-hash.js','css'=>['assets/css/calendar-hash.css']]]),
            $this->manifest(['src/js/calendar.js'=>['file'=>'assets/js/calendar-hash.js','css'=>['assets/css/missing.css']]]),
            $this->manifest(['_shared.js'=>['file'=>'assets/js/shared-hash.js','imports'=>['src/js/calendar.js'],'css'=>['assets/css/shared-hash.css']]]),
        ];
        foreach($cases as $manifest){$this->write($manifest);try{CalendarPublicAssetSet::forProject($this->root,['RAIZ'=>'https://example.test']);self::fail('Unsafe manifest accepted');}catch(RuntimeException $error){self::assertSame('calendar.public.assets_unavailable',$error->getMessage());}}
        file_put_contents($this->root.'/public/.vite/manifest.json','{broken');$this->expectException(RuntimeException::class);CalendarPublicAssetSet::forProject($this->root,['RAIZ'=>'https://example.test']);
    }
    public function testSharedCssIsDeduplicatedAcrossImportsAndRoot():void
    {
        $manifest=$this->manifest();$manifest['src/js/calendar.js']['css'][]='assets/css/shared-hash.css';$this->write($manifest);
        self::assertCount(2,CalendarPublicAssetSet::forProject($this->root,['RAIZ'=>'https://example.test'])->stylesheets());
    }
}
