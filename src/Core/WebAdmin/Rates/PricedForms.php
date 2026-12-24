<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Rates;

use App\Core\Forms\EditableFormDefinitionProviderInterface;
use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormDefinitionException;

/** The public render, nonce binding, server validation and mail share the same effective definition. */
final class PricedForms implements EditableFormDefinitionProviderInterface
{
    public function __construct(
        private readonly EditableFormDefinitionProviderInterface $source,
        private readonly string|PublishedRates $root
    ) {
    }

    public function get(string $key): ?FormDefinition
    {
        $definition = $this->source->get($key);
        return $definition === null ? null : $this->rates()->form($definition);
    }

    public function owns(string $key): bool
    {
        return $this->source->owns($key);
    }

    public function owner(string $key): string
    {
        return $this->source->owner($key);
    }

    public function all(): array
    {
        $prices = $this->rates();
        return array_map($prices->form(...), $this->source->all());
    }

    public function saveCopy(string $key, string $locale, string $path, string $value, string $expectedHash): FormDefinition
    {
        $prices = $this->rates();
        $source = $this->source->get($key);
        if (!$source || !hash_equals($prices->form($source)->hash(), $expectedHash)) {
            throw new FormDefinitionException('forms.definition_conflict');
        }
        $text = $prices->formCopy($source, $locale, $path, $value);
        return $prices->form($this->source->saveCopy($key, $locale, $path, $text, $source->hash()));
    }

    private function rates(): PublishedRates
    {
        return $this->root instanceof PublishedRates ? $this->root : PublishedRates::forProject($this->root);
    }
}
