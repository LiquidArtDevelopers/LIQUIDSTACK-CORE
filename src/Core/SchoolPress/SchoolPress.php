<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use RuntimeException;
use Throwable;

/** One newspaper per school, with its own private, persistent data directory. */
final class SchoolPress
{
    private readonly array $config;
    private readonly string $origin;
    private const UI = __DIR__ . '/../../../resources/schoolpress/ui/index.html';

    public function __construct(
        private readonly ModuleRuntimeContext $context,
        private readonly ?\Closure $media = null
    ) {
        $this->config = require $context->projectRoot() . '/App/config/schoolpress.php';
        $this->origin = ProjectRuntimeProfile::fromEnvironment($context->environment())->origin();
    }

    private static function storage(ModuleRuntimeContext $context, bool $create = false): ?string
    {
        $media = $context->environment()['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'] ?? null;
        $root = realpath($context->projectRoot());
        $parent = is_string($media) && $media !== '' ? realpath(dirname($media)) : false;
        if (!$root || !$parent || dirname($parent) === $parent) {
            if (!$create) return null;
            throw new RuntimeException('Missing private storage');
        }
        $dir = $parent . DIRECTORY_SEPARATOR . 'schoolpress';
        if (is_link($dir) || is_link($dir . '/schoolpress.sqlite')
            || str_starts_with(strtolower($dir . DIRECTORY_SEPARATOR), strtolower($root . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Invalid private storage');
        }
        if (!is_dir($dir)) {
            if (!$create) return null;
            if (!@mkdir($dir, 0700) && !is_dir($dir)) throw new RuntimeException('Storage unavailable');
        }
        return $dir;
    }

    /** @return array<string,array{key:string,title:string,alt:string,grantId:string}> */
    public static function selectedPhotos(ModuleRuntimeContext $context, \Closure $media): array
    {
        if (!$context->environmentIsUsable()) return [];
        $dir = self::storage($context);
        return $dir === null ? [] : Classroom::selectedPhotos($dir, $media);
    }

    /** @param list<string> $ids @return list<string> */
    public static function photosInUse(ModuleRuntimeContext $context, array $ids): array
    {
        if (!$context->environmentIsUsable()) throw new RuntimeException('Storage unavailable');
        $dir = self::storage($context);
        return $dir === null ? [] : Classroom::photosInUse($dir, $ids);
    }

    /** @return array{stories:int,issues:int}|null */
    public static function pendingReviews(ModuleRuntimeContext $context): ?array
    {
        if (!$context->environmentIsUsable()) return null;
        $dir = self::storage($context);
        return $dir === null ? null : Classroom::pendingReviews($dir);
    }

    public static function sitemap(ModuleRuntimeContext $context): array
    {
        $entries = [['path' => '/egunkaria/']];
        if (!$context->environmentIsUsable()) return $entries;
        $press = new self($context);
        foreach ($press->read(null)['issues'] as $issue) {
            $entries[] = ['path' => $issue['url']];
        }
        return $entries;
    }

    private function display(array $identity): array
    {
        $initial = $this->config['identity'];
        $identity['drawnBadge'] = $identity['shortName'] === $initial['shortName'] ? ($this->config['badge'] ?? '') : '';
        $identity['drawnTitle'] = $identity['name'] === $initial['name'] && $identity['theme'] === $initial['theme']
            ? ($this->config['title'] ?? '') : '';
        return $identity;
    }

    private function read(?int $number): array
    {
        $dir = self::storage($this->context);
        $initial = $this->config['identity'];
        if ($dir && is_file($dir . '/schoolpress.sqlite')) {
            return (new Classroom($dir, $initial, media: $this->media))->publication($number);
        }
        if ($number !== null) throw new RequestError('missing', 404);
        return ['issues' => [], 'identity' => $initial + ['logo' => '', 'version' => 1]];
    }

    public static function response(int $status, string $body = '', string $type = 'text/plain; charset=utf-8', bool $index = false): Response
    {
        $headers = [
            'Content-Type' => $type, 'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'",
        ];
        if (!$index) $headers['X-Robots-Tag'] = 'noindex, nofollow';
        return new Response($status, $body, $headers);
    }

    private static function json(array $data, int $status = 200): Response
    {
        return self::response($status, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/json; charset=utf-8');
    }

    /** @return array{head?:string,menu?:string} Trusted project markup, never editorial data. */
    private function navigation(): array
    {
        $render = $this->config['navigation'] ?? null;
        return $render instanceof \Closure ? $render() : [];
    }

    /** Only the authenticated WebAdmin HTML route opts in. A missing example must not block the classroom. */
    private function teacherExample(): string
    {
        $load = $this->config['teacherExample'] ?? null;
        if (!$load instanceof \Closure) return '';
        try {
            $example = $load();
            if (!is_array($example) || !is_array($example['issue'] ?? null)
                || !is_array($example['pages'] ?? null) || !$example['pages']
                || !is_array($example['stories'] ?? null)) return '';
            $data = array_intersect_key($example, array_flip(['issue', 'pages', 'stories']));
            return '<script type="application/json" id="teacher-example">' .
                json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG |
                    JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT, 16) . '</script>';
        } catch (Throwable) {
            return '';
        }
    }

    /** Only fingerprint local assets in the template head, never article or classroom content. */
    private function versionHead(string $html): string
    {
        $end = strpos($html, '</head>');
        if ($end === false) return $html;
        $head = substr($html, 0, $end);
        $root = $this->context->projectRoot() . '/public/assets/egunkaria/';
        $head = preg_replace_callback(
            '~\b(src|href)="/assets/egunkaria/((?:lib/)?[a-zA-Z0-9_-]+\.(?:js|css))"~',
            static function (array $match) use ($root): string {
                $file = $root . $match[2];
                if (!is_file($file)) $file = dirname(self::UI) . '/' . $match[2];
                if (!is_readable($file)) return $match[0];
                $hash = hash_file('sha256', $file);
                return $hash ? substr($match[0], 0, -1) . '?v=' . substr($hash, 0, 16) . '"' : $match[0];
            },
            $head
        );
        return $head === null ? $html : $head . substr($html, $end);
    }

    public function studio(bool $pupilEntry = false, bool $teacherEntry = false): Response
    {
        $navigation = $pupilEntry ? $this->navigation() : [];
        $html = strtr((string) file_get_contents(self::UI), [
            '<!-- site:head -->' => $navigation['head'] ?? '',
            '<!-- site:menu -->' => $navigation['menu'] ?? '',
            '<!-- teacher:example -->' => $teacherEntry && !$pupilEntry ? $this->teacherExample() : '',
        ]);
        return self::response(200, $this->versionHead($html), 'text/html; charset=utf-8');
    }

    public function reader(Request $request): Response
    {
        if (!$request->isValid()) return self::response(400);
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return self::response(405)->withAddedHeader('Allow', 'GET, HEAD');
        }
        $path = $request->path();
        if (preg_match('~^/egunkaria/irudia/([a-f0-9-]{36})$~D', $path, $match)) {
            $response = $this->photo($request, 'media:' . $match[1], 'large', true);
            return $request->method() === 'HEAD' ? $response->withoutBody() : $response;
        }
        if (preg_match('~^/egunkaria/identity-logo/([a-f0-9]{64})$~D', $path, $match)) {
            $dir = self::storage($this->context);
            $logo = $dir && is_file($dir . '/schoolpress.sqlite')
                ? (new Classroom($dir, $this->config['identity']))->identityLogo($match[1]) : null;
            return $logo === null ? self::response(404) : self::response(200, $logo, 'image/webp');
        }
        if ($path === '/egunkaria/weather') {
            try {
                return self::json(Weather::forecast(self::storage($this->context, true), $this->config['latitude'], $this->config['longitude']));
            } catch (Throwable) {
                return self::json(['error' => 'forecast'], 503);
            }
        }
        if (!preg_match('~^/egunkaria(?:/([1-9][0-9]{0,17}))?/?$~D', $path, $match)) return self::response(404);
        if (!str_ends_with($path, '/')) return self::response(301)->withAddedHeader('Location', $path . '/');
        $number = isset($match[1]) ? (int) $match[1] : null;
        $data = $this->read($number);
        $data['identity'] = $this->display($data['identity']);
        $html = Publication::render($data, (string) file_get_contents(self::UI), $this->origin . $path, $this->navigation());
        return self::response(200, $this->versionHead($html), 'text/html; charset=utf-8', true);
    }

    public function api(Request $request, ?array $teacher = null): Response
    {
        try {
            $podcast = $request->query('podcast') === '1';
            $watch = array_key_exists('watch', $request->queryParams());
            if (($podcast && !class_exists(\App\Core\Podcast\Podcast::class))
                || ($podcast && $watch)
                || (($podcast || $watch) && array_intersect(['photo', 'entry'], array_keys($request->queryParams())))) {
                throw new RequestError('invalid', 400);
            }
            if ($watch) {
                if ($request->method() !== 'GET') return self::response(405)->withAddedHeader('Allow', 'GET');
                $dir = self::storage($this->context);
                if (!$dir || !is_file($dir . '/schoolpress.sqlite')) throw new RequestError('expired', 401);
                if (!$teacher) {
                    if (!$request->cookie('SCHOOLPRESS')) throw new RequestError('expired', 401);
                    $this->startSession($dir, $request, true);
                }
                $room = new Classroom($dir, $this->config['identity'], $teacher, $this->media);
                return self::json($room->watch($teacher ?? $_SESSION ?? [], (int) $request->query('watch'), (string) $request->query('stamp')));
            }
            if (array_key_exists('photo', $request->queryParams())) {
                if ($request->method() !== 'GET') return self::response(405)->withAddedHeader('Allow', 'GET');
                return $this->photo($request, $request->query('photo'), $request->query('size'), false, $teacher);
            }
            $post = null;
            if ($request->method() === 'POST') {
                if ($request->header('origin') !== $this->origin || $request->header('sec-fetch-site') === 'cross-site') {
                    throw new RequestError('csrf', 403);
                }
            }
            if ($request->method() === 'POST' && !$podcast) {
                if (strtolower(trim(explode(';', (string) $request->header('content-type'))[0])) !== 'application/json') {
                    throw new RequestError('invalid', 415);
                }
                if ($request->bodySize() > 573440) throw new RequestError('invalid', 413);
                $post = json_decode($request->body(), true, 12);
                if (!is_array($post) || !is_string($post['action'] ?? null)) throw new RequestError('invalid', 400);
                if ($request->bodySize() > 131072 && (!$teacher || !in_array($post['action'], ['identity','photos'], true))) {
                    throw new RequestError('invalid', 413);
                }
            }
            $dir = self::storage($this->context, true);
            $room = new Classroom($dir, $this->config['identity'], $teacher, $this->media);
            $originalTeacher = $teacher;
            $csrf = (string) $request->header('X-CSRF');
            if ($teacher !== null) {
                $idle = $teacher['idleSeconds'];
                $data = $room->request($teacher, $post, $csrf, $podcast);
                $data['idleSeconds'] = $idle;
            } else {
                $data = $this->pupil($dir, $request, $room, $post, $csrf);
            }
            $data['identity'] = $this->display($data['identity']);
            if ($podcast) {
                return \App\Core\Podcast\Podcast::school($this->context, $request, $data, $originalTeacher, $this->media);
            }
            if ($data['role'] !== 'guest' && class_exists(\App\Core\Podcast\Podcast::class)) {
                $data['podcast'] = \App\Core\Podcast\Podcast::availableFor($this->context, $data['role']);
            }
            return self::json($data);
        } catch (RequestError $e) {
            $error = self::json(['error' => $e->getMessage(), 'retryAfter' => $e->retryAfter], $e->getCode());
            return $e->retryAfter ? $error->withAddedHeader('Retry-After', (string) $e->retryAfter) : $error;
        } catch (Throwable) {
            return self::json(['error' => 'server'], 503);
        }
    }

    private function photo(Request $request, mixed $key, mixed $size, bool $public, ?array $teacher = null): Response
    {
        if (!PhotoAlbum::valid($key) || !in_array($size, ['thumb','large'], true)) return self::response(404);
        $dir = self::storage($this->context);
        if (!$dir || !is_file($dir . '/schoolpress.sqlite')) return self::response(404);
        $room = new Classroom($dir, $this->config['identity'], $teacher, $this->media);
        $session = $teacher;
        if (!$public && !$teacher) {
            if (!$request->cookie('SCHOOLPRESS')) return self::response(404);
            // Image fetches never renew an idle session, change the open issue or issue a login token.
            $this->startSession($dir, $request, true);
            $session = $_SESSION ?? [];
        }
        $bytes = $room->photo($key, $size, $session);
        return $bytes === null ? self::response(404) : self::response(200, $bytes, 'image/avif');
    }

    private function startSession(string $dir, Request $request, bool $readOnly = false): void
    {
        if (session_status() !== PHP_SESSION_NONE) throw new RuntimeException('Session conflict');
        session_name('SCHOOLPRESS');
        if (!session_start([
            'read_and_close' => $readOnly,
            'save_handler' => 'files', 'save_path' => $dir, 'use_strict_mode' => 1,
            'use_only_cookies' => 1, 'cookie_path' => '/egunkaria/ikasleak/api',
            'cookie_secure' => $request->isSecureTransport(), 'cookie_httponly' => 1,
            'cookie_samesite' => 'Strict', 'cache_limiter' => '', 'gc_maxlifetime' => 900,
        ])) throw new RuntimeException('Session unavailable');
    }

    private function pupil(string $dir, Request $request, Classroom $room, ?array $post, string $csrf): array
    {
        $this->startSession($dir, $request);
        try {
            $before = $_SESSION['csrf'] ?? null;
            if ($post === null && isset($request->queryParams()['entry'])) $_SESSION = [];
            $data = $room->request($_SESSION, $post, $csrf, $request->query('podcast') === '1');
            if ($before !== null && $before !== $data['csrf'] && !session_regenerate_id(true)) {
                $_SESSION = [];
                throw new RuntimeException('Session rotation failed');
            }
            return $data;
        } finally {
            session_write_close();
        }
    }
}
