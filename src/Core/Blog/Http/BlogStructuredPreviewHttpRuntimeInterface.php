<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\BlogPostVariant;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;

/** Optional, read-only presentation data for the authenticated preview. */
interface BlogStructuredPreviewHttpRuntimeInterface extends
    BlogStructuredEditorHttpRuntimeInterface
{
    /**
     * @return array{
     *   taxonomies:array{
     *     categories:list<array{locale:string,slug:string,name:string}>,
     *     tags:list<array{locale:string,slug:string,name:string}>
     *   },
     *   related:list<array<string,mixed>>,
     *   author:?WebAdminPublicProfile,
     *   index:?string,
     *   latest:bool
     * }
     */
    public function previewContext(
        BlogPostVariant $variant,
        #[\SensitiveParameter] string $sessionToken
    ): array;
}
