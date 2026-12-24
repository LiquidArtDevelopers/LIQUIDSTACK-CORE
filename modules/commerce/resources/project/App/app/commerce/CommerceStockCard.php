<?php

declare(strict_types=1);

namespace App\CommercePresentation;

/** Datos de una ficha abreviada. Los textos editables pertenecen al recurso. */
final class CommerceStockCard
{
    public function __construct(
        public readonly CommerceProductViewModel $product,
        public readonly bool $example = false,
        public readonly string $placeholder = ''
    ) {
    }
}
