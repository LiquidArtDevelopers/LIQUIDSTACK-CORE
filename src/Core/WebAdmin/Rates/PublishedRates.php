<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Rates;

use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormDefinitionException;
use InvalidArgumentException;
use Throwable;

/**
 * Read-only projection. Only a fixed registered catalogue path or form copy
 * scalar may receive a new monetary value. The original source stays editable.
 */
final class PublishedRates
{
    private function __construct(private readonly array $groups)
    {
    }

    public static function forProject(string $root): self
    {
        if (!RateStore::enabled($root)) {
            return new self([]);
        }
        return new self((new RateStore($root))->load()['groups']);
    }

    public static function catalog(string $root, string $catalog, string $locale, object $data): object
    {
        if (!RateStore::enabled($root)) {
            return $data;
        }
        try {
            $rates = self::forProject($root);
            foreach ($rates->patches('catalog:' . $catalog, $locale) as $path => [$before, $after]) {
                $segments = explode('.', $path);
                if (count($segments) !== 2 || $segments[1] !== 'text') {
                    continue;
                }
                $field = $data->{$segments[0]} ?? null;
                if (is_object($field) && is_string($field->text ?? null)) {
                    try {
                        $field->text = RateMoney::apply($field->text, $before, $after);
                    } catch (InvalidArgumentException) {
                        // Never apply old numbers to revised copy.
                        error_log('LiquidStack rates: review a changed source in WebAdmin.');
                    }
                }
            }
        } catch (Throwable) {
            error_log('LiquidStack rates: published catalogue unavailable.');
        }
        return $data;
    }

    public function patches(string $scope, string $locale): array
    {
        $patches = [];
        foreach ($this->groups as $group) {
            $patches += $group['targets'][$scope][$locale] ?? [];
        }
        return $patches;
    }

    public function form(FormDefinition $definition): FormDefinition
    {
        $data = $definition->toArray();
        $changed = false;
        foreach ($data['locales'] as $locale) {
            foreach ($this->patches('form:' . $definition->key(), $locale) as $path => [$base, $amounts]) {
                $field = &$data['copy'][$locale];
                foreach (explode('.', $path) as $part) {
                    if (!is_array($field) || !array_key_exists($part, $field)) {
                        throw new FormDefinitionException('forms.rates_source_changed');
                    }
                    $field = &$field[$part];
                }
                if (!is_string($field)) {
                    throw new FormDefinitionException('forms.rates_source_changed');
                }
                $field = RateMoney::apply($field, $base, $amounts);
                unset($field);
                $changed = true;
            }
        }
        return $changed ? FormDefinition::fromArray($data) : $definition;
    }

    /**
     * The inline editor sees the effective published price, but its storage target
     * is the original editorial copy. Restore original amounts under its write lock.
     */
    public function catalogUpdates(string $catalog, string $locale, array $original, array $updates): array
    {
        $patches = $this->patches('catalog:' . $catalog, $locale);
        foreach ($updates as $key => $entry) {
            $path = $key . '.text';
            if (!isset($patches[$path])) {
                continue;
            }
            if (!is_string($entry['text'] ?? null) || !is_string($original[$key]['text'] ?? null)) {
                throw new InvalidArgumentException('rates.source_changed');
            }
            $updates[$key]['text'] = $this->originalCopy('catalog:' . $catalog, $locale, $path, $entry['text'], $original[$key]['text']);
        }
        return $updates;
    }

    public function formCopy(FormDefinition $source, string $locale, string $path, string $value): string
    {
        $text = $source->copy($locale);
        foreach (explode('.', $path) as $segment) {
            $text = is_array($text) ? ($text[$segment] ?? null) : null;
        }
        if (!is_string($text)) {
            throw new FormDefinitionException('forms.copy_path_invalid');
        }
        return $this->originalCopy('form:' . $source->key(), $locale, $path, $value, $text);
    }

    private function originalCopy(string $scope, string $locale, string $path, string $value, string $raw): string
    {
        $patch = $this->patches($scope, $locale)[$path] ?? null;
        if ($patch === null) {
            return $value;
        }
        try {
            if (RateMoney::read($raw) !== $patch[0]) {
                throw new InvalidArgumentException('rates.source_changed');
            }
            if (RateMoney::apply($raw, $patch[0], $patch[1]) === $value) {
                return $raw;
            }
            if (in_array(null, $patch[0], true)) {
                throw new InvalidArgumentException('rates.source_changed');
            }
            return RateMoney::apply($value, $patch[1], $patch[0]);
        } catch (InvalidArgumentException) {
            throw new FormDefinitionException('forms.rates_conflict');
        }
    }
}
