<?php

declare(strict_types=1);

namespace App\Core\Podcast;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\Podcast\PodcastProvider;
use App\Core\Modules\WebAdmin\SchoolPressProvider;
use Closure;
use DomainException;
use JsonException;
use RuntimeException;
use Throwable;

/** Uses the host's authenticated session. There are no Podcast passwords or public upload routes. */
final class Podcast
{
    private const RESOURCES = __DIR__ . '/../../../resources/podcast';
    private readonly array $config;

    public function __construct(
        private readonly ModuleRuntimeContext $context,
        private readonly string $base,
        private readonly ?Closure $media = null
    ) {
        $this->config = require $context->projectRoot() . '/App/config/podcast.php';
    }

    /** Storage is a private sibling of Media and survives atomic code releases. */
    public static function store(ModuleRuntimeContext $context, bool $create = false): ?EpisodeStore
    {
        $media = $context->environment()['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'] ?? null;
        $root = realpath($context->projectRoot());
        $parent = is_string($media) && $media !== '' ? realpath(dirname($media)) : false;
        if (!$context->environmentIsUsable() || !$root || !$parent || dirname($parent) === $parent) {
            throw new RuntimeException('Missing private storage');
        }
        $dir = $parent . DIRECTORY_SEPARATOR . 'podcast';
        if (is_link($dir) || is_link($dir . '/podcast.sqlite')
            || str_starts_with(strtolower($dir . DIRECTORY_SEPARATOR), strtolower($root . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Invalid private storage');
        }
        if (!$create && !is_file($dir . '/podcast.sqlite')) return null;
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new RuntimeException('Storage unavailable');
        }
        return new EpisodeStore($dir);
    }

    public static function inSchool(ModuleRuntimeContext $context): bool
    {
        $root = $context->projectRoot();
        if (!PodcastProvider::availableIn($root) || !SchoolPressProvider::availableIn($root)) return false;
        $config = require $root . '/App/config/podcast.php';
        return ($config['school'] ?? false) === true && ModuleRegistry::forProject($root)->isEnabled('podcast');
    }

    public static function availableFor(ModuleRuntimeContext $context, string $role): bool
    {
        try {
            if (!self::inSchool($context)) return false;
            return $role === 'teacher' || ($role === 'student' && self::store($context)?->enabled());
        } catch (Throwable) {
            return false;
        }
    }

    /** Called only by the authenticated SchoolPress endpoints, after the session is refreshed. */
    public static function school(
        ModuleRuntimeContext $context,
        Request $request,
        array $data,
        ?array $teacher,
        ?Closure $media = null
    ): Response {
        $role = $data['role'] ?? '';
        if ($role !== ($teacher ? 'teacher' : 'student') || empty($data['csrf'])) {
            return self::json(['error'=>'expired'], 401);
        }
        if (!self::availableFor($context, $role)) return self::json(['error'=>'disabled'], 403);
        return (new self($context, '', $media))->api($request, [
            'role'=>$role,
            'id'=>$teacher ? ($teacher['userId'] ?? '') : ($data['actor'] ?? ''),
            'languages'=>$teacher ? $data['availableLanguages'] : $data['studentLanguages'],
            'photos'=>$data['photos'] ?? [],
            'idleSeconds'=>$data['idleSeconds'] ?? 0,
        ], $data['csrf']);
    }

    public static function response(int $status, string $body = '', string $type = 'text/plain; charset=utf-8'): Response
    {
        return new Response($status, $body, [
            'Content-Type'=>$type, 'Cache-Control'=>'private, no-store', 'X-Robots-Tag'=>'noindex, nofollow',
            'Cross-Origin-Resource-Policy'=>'same-origin', 'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'same-origin', 'Permissions-Policy'=>'microphone=(self), camera=()',
            'Content-Security-Policy'=>"default-src 'self'; img-src 'self' data:; connect-src 'self'; media-src 'self' blob:; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'self'",
        ]);
    }

    private static function json(array $data, int $status = 200): Response
    {
        return self::response($status, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/json; charset=utf-8');
    }

    public function studio(Request $request, string $mode, string $defaultLanguage): Response
    {
        $school = self::inSchool($this->context);
        $lang = $request->query('lang', $defaultLanguage) === 'eu' ? 'eu' : 'es';
        $base = $this->base;
        $title = (string) ($this->config['title'] ?? ($lang === 'eu' ? 'Irratia' : 'Podcast'));
        ob_start();
        try {
            require self::RESOURCES . '/ui/studio.php';
            return self::response(200, (string) ob_get_contents(), 'text/html; charset=utf-8');
        } finally {
            ob_end_clean();
        }
    }

    public function reader(Request $request): Response
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return self::response(405)->withAddedHeader('Allow', 'GET, HEAD');
        }
        $path = $request->path();
        if ($path === '/podcast') return self::response(301)->withAddedHeader('Location', '/podcast/');
        if ($path === '/podcast/feed') return $this->api($request, ['role'=>'public'], '');
        if ($path === '/podcast/' || $path === '/podcast/studio') {
            $mode = $path === '/podcast/' ? 'public' : $request->query('mode');
            if ($path !== '/podcast/' && (!in_array($mode, ['student','teacher'], true)
                || !self::availableFor($this->context, $mode))) return self::response(404);
            return $this->studio($request, $mode, $this->context->languages()[0] ?? 'es');
        }
        $file = match ($path) {
            '/podcast/ui/expiry.js' => self::RESOURCES . '/../schoolpress/ui/expiry.js',
            '/podcast/ui/session.js', '/podcast/ui/audio.js', '/podcast/ui/pcm.js',
            '/podcast/ui/studio.js', '/podcast/ui/pads.js', '/podcast/ui/words.js',
            '/podcast/ui/art.js', '/podcast/ui/studio.css',
            '/podcast/sounds/news.wav','/podcast/sounds/warm.wav','/podcast/sounds/mystery.wav',
            '/podcast/sounds/applause.wav','/podcast/sounds/horn.wav','/podcast/sounds/boo.wav',
            '/podcast/sounds/scream.wav','/podcast/sounds/siren.wav','/podcast/sounds/crash.wav',
            '/podcast/sounds/drum.wav','/podcast/sounds/rim.wav','/podcast/sounds/bell.wav',
            '/podcast/sounds/magic.wav','/podcast/sounds/birds.wav','/podcast/sounds/camera.wav',
            '/podcast/sounds/whistle.wav','/podcast/sounds/train.wav','/podcast/sounds/ouch.wav'
                => self::RESOURCES . substr($path, 8),
            default=>null,
        };
        if (!$file || !is_file($file)) return self::response(404);
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        if ($ext === 'wav') return self::stream($request, filesize($file),
            static fn(int $start, int $length): string => file_get_contents($file, false, null, $start, $length));
        $bytes = file_get_contents($file);
        return self::response(200, $bytes, ($ext === 'css' ? 'text/css' : 'text/javascript') . '; charset=utf-8');
    }

    public function api(Request $request, array $actor, string $csrf): Response
    {
        try {
            $public = $actor['role'] === 'public';
            $post = ['op'=>'list'];
            $audio = null;
            if (!$request->isValid()) throw new DomainException('invalid', 400);
            if ($request->method() === 'POST') {
                $origin = ProjectRuntimeProfile::fromEnvironment($this->context->environment())->origin();
                if ($public || !$csrf || !hash_equals($csrf, (string) $request->header('X-CSRF'))
                    || $origin !== $request->header('origin') || $request->header('sec-fetch-site') === 'cross-site') {
                    throw new DomainException('forbidden', 403);
                }
                $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
                if ($request->isMultipartFormData()) {
                    $raw = $request->form('payload');
                    $file = $request->uploadedFile('audio');
                    if (!$file || $file->size() > 1048576 || count($request->uploadedFiles()) !== 1) {
                        throw new DomainException('audio', 422);
                    }
                    $audio = file_get_contents($file->temporaryPath());
                    if ($audio === false || strlen($audio) !== $file->size()) throw new DomainException('audio', 422);
                } elseif ($type === 'application/json') {
                    $raw = $request->body();
                } else throw new DomainException('invalid', 415);
                if (!is_string($raw) || strlen($raw) > 32768) throw new DomainException('invalid', 413);
                $post = json_decode($raw, true, 6, JSON_THROW_ON_ERROR);
                if (!is_array($post) || (($post['op'] ?? '') === 'append') !== ($audio !== null)) {
                    throw new DomainException('invalid', 400);
                }
            } elseif (!in_array($request->method(), ['GET','HEAD'], true)) {
                throw new DomainException('method', 405);
            }
            $actor['school'] = self::inSchool($this->context);
            $store = self::store($this->context, !$public);
            $episode = $request->query('episode');
            $cover = $request->query('cover');
            if (!$store) {
                if ($episode !== null || $cover !== null) throw new DomainException('missing', 404);
                return self::json(['episodes'=>[]]);
            }
            $page = $request->query('coversPage', '1');
            if (!is_string($page) || !preg_match('/\A[1-9]\d{0,5}\z/', $page)) throw new DomainException('invalid', 400);
            $requested = $request->method() === 'POST' ? ($post['cover'] ?? null) : $cover;
            $album = new CoverAlbum($this->media, $this->context, $store, $actor, (int) $page,
                is_string($requested) ? $requested : null, $cover !== null || $episode !== null);
            $actor['covers'] = $album->keys();
            if ($request->method() !== 'POST') {
                if ($episode !== null) {
                    $take = $request->query('take');
                    foreach ([$episode, $take] as $id) {
                        if ($id !== null && (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id))) {
                            throw new DomainException('missing', 404);
                        }
                    }
                    return $store->audio($actor, $episode, $take, static fn(int $size, callable $read): Response =>
                        self::stream($request, $size, $read));
                }
                if ($cover !== null) {
                    if (!is_string($cover)) throw new DomainException('missing', 404);
                    return self::response(200, $album->image($cover), 'image/avif');
                }
            }
            $state = $store->request($actor, $post, $audio);
            if (!$public) {
                $state += ['role'=>$actor['role'], 'csrf'=>$csrf, 'covers'=>$actor['covers'], 'album'=>$album->titles(),
                    'moreCovers'=>$album->hasNext(),
                    'languages'=>$actor['languages'], 'animal'=>$actor['role'] === 'student' ? $actor['id'] : null,
                    'idleSeconds'=>$actor['idleSeconds']];
            }
            return self::json($state);
        } catch (DomainException $error) {
            return self::json(['error'=>$error->getMessage()], $error->getCode());
        } catch (JsonException) {
            return self::json(['error'=>'invalid'], 400);
        } catch (Throwable) {
            return self::json(['error'=>'server'], 503);
        }
    }

    private static function stream(Request $request, int $size, callable $read): Response
    {
        $start = 0;
        $end = $size - 1;
        $range = $request->header('Range');
        if ($range !== null) {
            if (!preg_match('/\Abytes=(\d*)-(\d*)\z/', $range, $m) || $m[1].$m[2] === '') {
                $start = $size;
            } elseif ($m[1] === '') {
                $start = max(0, $size - (int)$m[2]);
            } else {
                $start = (int)$m[1];
                if ($m[2] !== '') $end = min($end, (int)$m[2]);
            }
            if ($start > $end) return self::response(416)->withAddedHeader('Content-Range', 'bytes */' . $size);
        }
        $length = $end - $start + 1;
        $response = self::response($range !== null ? 206 : 200,
            $request->method() === 'HEAD' ? '' : $read($start, $length), 'audio/wav')
            ->withAddedHeader('Accept-Ranges', 'bytes')->withAddedHeader('Content-Length', (string)$length);
        return $range !== null ? $response->withAddedHeader('Content-Range', "bytes $start-$end/$size") : $response;
    }
}
