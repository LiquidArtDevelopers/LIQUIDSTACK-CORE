<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Accounts\Http\AccountsHttpResponseFactory;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Documents\DocumentAudience;

/** Private content uses a live Accounts principal. Media requests re-evaluate the audience. */
final class PrivateReader
{
    private function __construct(
        private readonly CommunicationStore $store,
        private readonly array $categories,
        private readonly string $prefix
    ) {}

    public static function forAccount(ModuleRuntimeContext $context, AccountPrincipal $principal): ?self
    {
        $root = $context->projectRoot();
        if (!is_file($root . '/App/config/communications.php')) return null;
        $mail = new Communications($context);
        if (!$principal->hasPermission($mail->permission())) return null;
        $config = (new AccountsConfigLoader())->load($root, $context->environment());
        $audience = new DocumentAudience($root, $context->environment(), $mail->permission());
        return new self($mail->publications(), $audience->currentCategories($principal), $config->backendPath());
    }

    public function image(string $entry, string $file): ?Response
    {
        $data = $this->store->image($entry, $file, $this->categories);
        if (!$data || !in_array($data['mime'], ['image/avif','image/webp','image/jpeg','image/png','image/gif'], true)) return null;
        return new Response(200, $data['bytes'], AccountsHttpResponseFactory::privateHeaders() + [
            'Content-Type' => $data['mime'], 'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function sections(string $locale, bool $summary = false): array
    {
        $entries = $this->store->visible($this->categories, $locale);
        $sections = [];
        foreach (['avisos','noticias'] as $kind) {
            $cards = array_values(array_filter($entries, static fn(array $e) => $e['kind'] === $kind));
            if ($summary) $cards = array_slice($cards, 0, $kind === 'avisos' ? 1 : 3);
            $sections[$kind] = PrivatePublicationView::render($kind, $cards, $locale, $this->prefix);
        }
        return $sections;
    }
}
