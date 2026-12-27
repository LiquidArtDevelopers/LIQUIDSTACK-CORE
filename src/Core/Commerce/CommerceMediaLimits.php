<?php

declare(strict_types=1);

namespace App\Core\Commerce;

/** Per-product contract shared by the admin form, persistence and public projection. */
final class CommerceMediaLimits
{
    public const COVERS = 1;
    public const GALLERY = 50;
    public const VARIANTS_PER_ASSET = 9;
    public const VARIANT_ROWS = (self::COVERS + self::GALLERY) * self::VARIANTS_PER_ASSET;

    private function __construct() {}
}
