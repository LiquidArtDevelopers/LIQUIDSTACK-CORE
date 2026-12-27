<?php

declare(strict_types=1);

use App\Core\Http\Request;

// Synthetic WebAdmin request for Playwright. CLI only, temporary project, SQLite in memory.
if (PHP_SAPI !== 'cli' || !preg_match('/^[a-f0-9]{32}$/D', $argv[1] ?? '')) {
    exit(1);
}
require dirname(__DIR__, 4) . '/vendor/autoload.php';
require dirname(__DIR__) . '/SocialAdminFixture.php';
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/webadmin-social-browser-' . $argv[1];
$in = json_decode(stream_get_contents(STDIN), true, 6, JSON_THROW_ON_ERROR);
if ($in['path'] === 'init') {
    if (!mkdir($root . '/App/config/modules', 0700, true)) {
        exit(1);
    }
    file_put_contents($root . '/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
    file_put_contents($root . '/App/config/langs.php', "<?php return ['es'];");
    file_put_contents($root . '/App/config/modules/social.php', "<?php return ['enabled'=>true,'instagram'=>['username'=>'school_test']];");
    exit;
}
if ($in['path'] === 'finish') {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
    exit;
}
if ($in['path'] === '/admin/social/callback' && $in['method'] === 'POST' && !empty($in['form']['code'])) {
    exit(2); // This fixture never exchanges a code or makes a network request.
}
$fixture = new SocialAdminFixture($root, [
    'LIQUIDSTACK_SOCIAL_ENCRYPTION_KEY' => base64_encode(str_repeat('A', 32)),
    'LIQUIDSTACK_INSTAGRAM_APP_ID' => '112233',
    'LIQUIDSTACK_INSTAGRAM_APP_SECRET' => 'fake-secret',
]);
$request = Request::fromInput(
    ['REQUEST_METHOD' => $in['method'], 'REQUEST_URI' => $in['path'],
        'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'],
    $in['query'], $in['form'], $in['loggedIn'] ? ['LS_WEBADMIN_SID' => $fixture->f->sid] : [],
    ['Host' => 'example.test', 'Origin' => $in['origin'], 'Content-Type' => 'application/x-www-form-urlencoded']
);
$response = $fixture->routes->dispatch($request);
echo json_encode([
    'status' => $response->status(), 'headers' => $response->headers(), 'body' => $response->body(),
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
