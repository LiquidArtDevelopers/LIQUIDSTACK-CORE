<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

/** Allows the editor to opt into product version checks without changing the original runtime contract. */
interface CommerceAdminVersionedMediaRuntimeInterface extends CommerceAdminHttpRuntimeInterface
{
    public function saveProductMediaLocalization(
        string $productPublicId,
        string $mediaPublicId,
        string $locale,
        string $alternativeText,
        ?string $caption,
        #[\SensitiveParameter] string $sessionToken,
        #[\SensitiveParameter] string $csrfToken,
        ?int $expectedLockVersion = null
    ): bool;
}
