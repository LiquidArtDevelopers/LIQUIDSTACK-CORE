<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Routing\PublicUrlPolicy;
use DateTimeZone;
use InvalidArgumentException;

/** Public exposure is optional; Calendar administration is intrinsic to WebAdmin. */
final class CalendarPublicConfig
{
    public function __construct(
        private readonly bool $publicEnabled = false,
        private readonly array $publicPaths = [],
        private readonly string $defaultTimezone = 'UTC',
        private readonly string $mediaPrefix = '/calendar/media',
        private readonly array $views = [],
        private readonly PublicUrlPolicy $urlPolicy = new PublicUrlPolicy([]),
        private readonly string $defaultLocale = 'en',
        private readonly array $securitySources = [],
        private readonly ?string $contentFallbackLocale = null,
        private readonly array $pageMetadata = [],
        private readonly ?string $sitemapPath = null,
    ) {
        try { new DateTimeZone($defaultTimezone); } catch (\Throwable) { throw new InvalidArgumentException('calendar.public.timezone_invalid'); }
        self::path($mediaPrefix);
        if ($sitemapPath !== null && (!preg_match('~\A/[a-z0-9][a-z0-9_-]*\.xml\z~D', $sitemapPath)
            || in_array($sitemapPath, ['/sitemap.xml', '/sitemap_index.xml'], true))) {
            throw new InvalidArgumentException('calendar.public.sitemap_invalid');
        }
        foreach ($publicPaths as $locale => $paths) {
            if (!is_string($locale) || !preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/', $locale) || !is_array($paths) || array_diff(array_keys($paths), ['index', 'event', 'category', 'collection'])) throw new InvalidArgumentException('calendar.public.paths_invalid');
            foreach (['index', 'event'] as $key) if (!is_string($paths[$key] ?? null)) throw new InvalidArgumentException('calendar.public.paths_invalid');
            self::path($paths['index']);
            foreach (['event', 'category', 'collection'] as $kind) if (array_key_exists($kind,$paths)) {
                if (!is_string($paths[$kind]) || substr_count($paths[$kind], '{slug}') !== 1 || !str_ends_with($paths[$kind], '{slug}/')) throw new InvalidArgumentException('calendar.public.paths_invalid');
                self::path(str_replace('{slug}', 'example', $paths[$kind]));
            }
        }
        if($contentFallbackLocale!==null&&!array_key_exists($contentFallbackLocale,$publicPaths))throw new InvalidArgumentException('calendar.public.fallback_locale_invalid');
        foreach($pageMetadata as $locale=>$pages){
            if(!is_string($locale)||!array_key_exists($locale,$publicPaths)||!is_array($pages)||($pages!==[]&&array_is_list($pages)))throw new InvalidArgumentException('calendar.public.metadata_invalid');
            foreach($pages as $path=>$metadata){
                if(!is_string($path)||!is_array($metadata)||$metadata===[]||array_is_list($metadata)||array_diff(array_keys($metadata),['title','description']))throw new InvalidArgumentException('calendar.public.metadata_invalid');
                self::path($path);
                $validPath=$path===$this->urlPolicy->publicPath($publicPaths[$locale]['index'],$this->defaultLocale);
                foreach(['event','category'] as $kind)if(isset($publicPaths[$locale][$kind])){
                    $template=$this->urlPolicy->publicPath(str_replace('{slug}','example',$publicPaths[$locale][$kind]),$this->defaultLocale);
                    $prefix=substr($template,0,strrpos($template,'example'));
                    $slug=str_starts_with($path,$prefix)?trim(substr($path,strlen($prefix)),'/'):'';
                    if(self::validSlug($slug)&&$path===$this->urlPolicy->publicPath(str_replace('{slug}',$slug,$publicPaths[$locale][$kind]),$this->defaultLocale))$validPath=true;
                }
                if(!$validPath)throw new InvalidArgumentException('calendar.public.metadata_path_invalid');
                foreach($metadata as $field=>$text)if(!is_string($text)||trim($text)===''||strlen($text)>($field==='title'?2048:8192)||preg_match('//u',$text)!==1||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$text)||preg_match('/<\/?[a-z][^>]*>/i',$text))throw new InvalidArgumentException('calendar.public.metadata_invalid');
            }
        }
        foreach ($securitySources as $directive => $sources) {
            if (!in_array($directive, ['script', 'style', 'image', 'connect', 'frame'], true) || !is_array($sources) || !array_is_list($sources)) throw new InvalidArgumentException('calendar.public.security_invalid');
            foreach ($sources as $source) if (!is_string($source) || !preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?\z~i', $source)) throw new InvalidArgumentException('calendar.public.security_invalid');
        }
        $prefixes = [$this->mediaPrefix()=>true];
        foreach ($publicPaths as $paths) foreach ($paths as $kind => $path) {
            $normalized=$this->urlPolicy->publicPath(str_replace('{slug}','example',$path),$this->defaultLocale);
            $prefix = rtrim($kind === 'index' ? $normalized : substr($normalized, 0, strrpos($normalized, 'example')), '/');
            if (isset($prefixes[$prefix])) throw new InvalidArgumentException('calendar.public.path_collision');
            $prefixes[$prefix] = true;
        }
    }
    public function sitemapPath(): ?string { return $this->enabled() ? $this->sitemapPath : null; }
    public function enabled(): bool { return $this->publicEnabled; }
    public function timezone(): string { return $this->defaultTimezone; }
    public function locales(): array { return array_keys($this->publicPaths); }
    public function contentFallbackLocale(): ?string { return $this->contentFallbackLocale; }
    public function indexPath(string $locale): ?string { return $this->enabled() && isset($this->publicPaths[$locale]) ? $this->urlPolicy->publicPath($this->publicPaths[$locale]['index'], $this->defaultLocale) : null; }
    public function eventPath(string $locale, string $slug): ?string { return $this->localizedPath($locale, $slug, 'event'); }
    public function categoryPath(string $locale, string $slug): ?string { return $this->localizedPath($locale, $slug, 'category'); }
    public function collectionPath(string $locale, string $slug): ?string { return $this->localizedPath($locale, $slug, 'collection'); }
    public function mediaPrefix(): string { return rtrim($this->mediaPrefix, '/'); }
    public function mediaUrl(string $uuid, int $width = 960): string
    {
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid) || $width < 1 || $width > 2560) throw new InvalidArgumentException('calendar.public.media_invalid');
        return $this->mediaPrefix() . '/' . $uuid . '/' . $width . '.avif';
    }
    public function view(string $kind): ?string { return $this->views[$kind] ?? null; }
    public function sources(): array { return $this->securitySources; }
    /** Plain head copy only. Canonical, robots, H1 and event facts remain native. */
    public function metadata(string $locale,string $canonicalPath):array { return $this->pageMetadata[$locale][$canonicalPath]??[]; }
    public function prefixes(): array
    {
        if (!$this->enabled()) return [];
        $prefixes = [$this->mediaPrefix()];
        if ($this->sitemapPath !== null) $prefixes[] = $this->sitemapPath;
        foreach ($this->publicPaths as $locale => $paths) foreach ($paths as $kind => $path) {
            $path = $kind === 'index' ? $this->indexPath($locale) : $this->localizedPath($locale,'example',$kind);
            if($kind!=='index')$path=substr($path,0,strrpos($path,'example'));
            $prefixes[] = rtrim($path, '/');
        }
        return array_values(array_unique($prefixes));
    }
    public function match(string $path): ?array
    {
        if (!$this->enabled() || str_contains($path,'//')) return null;
        foreach ($this->publicPaths as $locale => $paths) {
            if (rtrim($path, '/') === rtrim((string) $this->indexPath($locale), '/')) return ['kind' => 'index', 'locale' => $locale, 'slug' => null];
            foreach (['event', 'category', 'collection'] as $kind) if (isset($paths[$kind])) {
                $normalized=$this->localizedPath($locale,'example',$kind);
                $prefix = substr($normalized, 0, strrpos($normalized, 'example'));
                if (str_starts_with($path, $prefix)) {
                    $slug = trim(substr($path, strlen($prefix)), '/');
                    if (self::validSlug($slug)) return ['kind' => $kind, 'locale' => $locale, 'slug' => $slug];
                }
            }
        }
        return null;
    }
    private function localizedPath(string $locale, string $slug, string $kind): ?string
    {
        if (!$this->enabled() || !isset($this->publicPaths[$locale][$kind]) || !self::validSlug($slug)) return null;
        return $this->urlPolicy->publicPath(str_replace('{slug}', $slug, $this->publicPaths[$locale][$kind]), $this->defaultLocale);
    }
    public static function validSlug(string $slug): bool { return strlen($slug) <= 180 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1; }
    private static function path(string $path): void
    {
        if (!preg_match('~\A/[a-z0-9][a-z0-9/_-]*/?\z~', $path) || str_contains($path, '//') || preg_match('~\A/(?:admin|api)(?:/|$)~', $path)) throw new InvalidArgumentException('calendar.public.path_invalid');
    }
}
