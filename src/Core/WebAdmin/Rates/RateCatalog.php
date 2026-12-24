<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Rates;

use App\Core\Forms\FormDefinitionProviderInterface;
use App\Core\WebAdmin\Forms\FormsException;
use InvalidArgumentException;
use RuntimeException;

/**
 * A project binds stable price IDs to existing catalogue or form copy, never HTML supplied by the editor.
 * One publication covers all languages, repeated uses and derived totals in a group.
 */
final class RateCatalog
{
    private array $groups;
    private readonly RateStore $store;

    public function __construct(private readonly string $root, private readonly FormDefinitionProviderInterface $forms)
    {
        if (!RateStore::enabled($root)) {
            throw new RuntimeException('rates.disabled');
        }
        $this->store = new RateStore($root);
        $groups = (static fn(string $path): mixed => require $path)($root . '/App/config/webadmin-rates.php');
        if (!is_array($groups) || !$groups || count($groups) > 200) {
            throw new RuntimeException('rates.configuration');
        }
        $claimed = [];
        foreach ($groups as $id => $group) {
            self::id($id);
            if (empty($group['items']) || count($group['items']) > 150 || empty($group['targets'])) {
                throw new RuntimeException('rates.configuration');
            }
            foreach (array_keys($group['items']) as $field) {
                self::id($field);
            }
            foreach ($group['targets'] as $source => $locales) {
                if (!preg_match('/\A(?:form|catalog):[a-zA-Z0-9_-]{1,128}\z/D', $source)) {
                    throw new RuntimeException('rates.source');
                }
                foreach ($locales as $lang => $paths) {
                    if (!preg_match('/\A[a-z]{2}(?:-[a-zA-Z]{2})?\z/D', $lang)) {
                        throw new RuntimeException('rates.locale');
                    }
                    foreach ($paths as $path => $slots) {
                        if (isset($claimed[$source][$lang][$path]) || !array_is_list($slots)
                            || !$slots || !preg_match('/\A[a-zA-Z0-9_.-]{1,200}\z/D', $path)
                            || (str_starts_with($source, 'catalog:') && !preg_match('/\A[a-zA-Z0-9_-]+\.text\z/D', $path))) {
                            throw new RuntimeException('rates.field');
                        }
                        $claimed[$source][$lang][$path] = true;
                        foreach ($slots as $slot) {
                            if (!is_string($slot) && (!is_array($slot) || !$slot)) {
                                throw new RuntimeException('rates.reference');
                            }
                            foreach ((is_string($slot) ? [$slot => 1] : $slot) as $key => $factor) {
                                if (!isset($group['items'][$key]) || !is_int($factor) || $factor < 1 || $factor > 1000) {
                                    throw new RuntimeException('rates.reference');
                                }
                            }
                        }
                    }
                }
            }
        }
        $this->groups = $groups;
    }

    private static function id(string $id): void
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/D', $id)) {
            throw new RuntimeException('rates.key');
        }
    }

    public function index(): array
    {
        $state = $this->store->load();
        $result = [];
        foreach ($this->groups as $id => $group) {
            $saved = $state['groups'][$id] ?? [];
            $result[$id] = [
                'label' => $group['label'], 'category' => $group['category'],
                'count' => count($group['items']), 'revision' => $saved['revision'] ?? 0,
                'updated' => $saved['updated'] ?? null,
            ];
        }
        return $result;
    }

    public function detail(string $id): array
    {
        return $this->snapshot($id, $this->store->load());
    }

    private function snapshot(string $id, array $state): array
    {
        $group = $this->groups[$id] ?? throw new FormsException('forms.not_found');
        $saved = $state['groups'][$id] ?? [];
        $entries = $observations = $totals = [];
        $broken = false;
        foreach ($group['targets'] as $source => $locales) {
            [$kind, $name] = explode(':', $source);
            $form = $kind === 'form' ? $this->forms->get($name)?->toArray() : null;
            foreach ($locales as $locale => $paths) {
                $document = $kind === 'form' ? ($form['copy'][$locale] ?? []) : $this->language($name, $locale);
                foreach ($paths as $path => $slots) {
                    $text = $document;
                    foreach (explode('.', $path) as $part) {
                        $text = is_array($text) ? ($text[$part] ?? null) : null;
                    }
                    $numbers = is_string($text) ? RateMoney::read($text) : [];
                    if (count($numbers) !== count($slots)) {
                        $broken = true;
                        continue;
                    }
                    $entries[$source][$locale][$path] = $numbers;
                    foreach ($slots as $i => $slot) {
                        if (is_string($slot)) {
                            $observations[$slot][$locale][] = $numbers[$i];
                        } else {
                            $totals[self::hash($slot)] = $slot;
                        }
                    }
                }
            }
        }
        $rows = [];
        foreach ($group['items'] as $key => $label) {
            $seen = $observations[$key] ?? [];
            // A quote on request (null) and a free rate (0) are distinct.
            $base = array_values(array_unique(array_merge(...array_values($seen)), SORT_STRING));
            if (!$base) {
                $broken = true;
            }
            $rows[$key] = [
                'label' => $label, 'base' => $base[0] ?? null, 'amount' => $base[0] ?? null,
                'mixed' => count($base) > 1, 'observed' => $seen, 'overridden' => false,
            ];
        }
        $fingerprint = self::hash([$group['targets'], $entries]);
        $stale = !empty($saved['values']) && ($saved['source'] ?? '') !== $fingerprint;
        if (!$stale) {
            foreach ($saved['values'] ?? [] as $key => $value) {
                if (isset($rows[$key])) {
                    $rows[$key]['amount'] = $value;
                    $rows[$key]['overridden'] = true;
                }
            }
        }
        return [
            'id' => $id, 'label' => $group['label'], 'category' => $group['category'],
            'rows' => $rows, 'entries' => $entries, 'source' => $fingerprint,
            'totals' => array_values($totals),
            'revision' => $saved['revision'] ?? 0,
            'version' => self::hash([$fingerprint, $saved['revision'] ?? 0]),
            'broken' => $broken, 'stale' => $stale, 'previous' => $saved['values'] ?? [],
            'history' => $saved['history'] ?? [],
        ];
    }

    private function language(string $name, string $locale): array
    {
        $folder = $this->root . '/App/config/languages/' . $name;
        $path = $folder . '/' . $locale . '.json';
        if (!is_file($path) || is_link($path) || is_link($folder) || filesize($path) > 2097152) {
            return [];
        }
        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * Receive only explicitly changed prices. An empty string restores the registered
     * source. Combining different original languages requires explicit confirmation.
     */
    public function publish(string $id, string $version, array $changes, string $actor): array
    {
        if (!$changes || count($changes) > 150 || array_is_list($changes)) {
            throw new FormsException('forms.validation');
        }
        $next = $this->store->update(function (array $state) use ($id, $version, $changes, $actor): array {
            $current = $this->snapshot($id, $state);
            if (!hash_equals($current['version'], $version) || $current['broken']) {
                throw new FormsException('forms.conflict');
            }
            $values = $current['stale'] ? [] : $current['previous'];
            if ($current['stale'] && array_diff_key($current['previous'], $changes)) {
                throw new FormsException('forms.conflict');
            }
            $errors = [];
            foreach ($changes as $key => $text) {
                $row = $current['rows'][$key] ?? null;
                if (!$row || !is_string($text) || strlen($text) > 24) {
                    throw new FormsException('forms.validation');
                }
                if ($text === '') {
                    unset($values[$key]);
                    continue;
                }
                try {
                    $value = RateMoney::cents($text);
                    if ($row['base'] === $value && !$row['mixed']) {
                        unset($values[$key]);
                    } else {
                        $values[$key] = $value;
                    }
                } catch (InvalidArgumentException) {
                    $errors[$key] = 'amount';
                }
            }
            if ($errors || (!$current['stale'] && $values == $current['previous'])) {
                throw new FormsException('forms.validation', $errors);
            }
            $targets = [];
            foreach ($this->groups[$id]['targets'] as $source => $locales) {
                foreach ($locales as $locale => $paths) {
                    foreach ($paths as $path => $slots) {
                        $base = $current['entries'][$source][$locale][$path];
                        $amounts = $base;
                        foreach ($slots as $i => $slot) {
                            if (is_string($slot)) {
                                $amounts[$i] = $values[$slot] ?? $base[$i];
                            } elseif (array_intersect_key($slot, $values)) {
                                $total = 0;
                                foreach ($slot as $key => $factor) {
                                    $component = $current['rows'][$key];
                                    if (!isset($values[$key]) && ($component['mixed'] || $component['base'] === null)) {
                                        throw new FormsException('forms.validation', [$key => 'amount']);
                                    }
                                    $total += $factor * ($values[$key] ?? $component['base']);
                                }
                                if ($total > 99999999) {
                                    throw new FormsException('forms.validation', array_fill_keys(array_keys($slot), 'amount'));
                                }
                                $amounts[$i] = $total;
                            }
                        }
                        if ($amounts !== $base) {
                            $targets[$source][$locale][$path] = [$base, $amounts];
                        }
                    }
                }
            }
            $history = $current['history'];
            $revision = $current['revision'] + 1;
            $when = gmdate('Y-m-d\TH:i:s\Z');
            $history[] = ['revision' => $revision, 'at' => $when, 'by' => $actor, 'values' => $values];
            $state['groups'][$id] = [
                'revision' => $revision, 'updated' => $when, 'source' => $current['source'],
                'values' => $values, 'targets' => $targets, 'history' => array_slice($history, -10),
            ];
            return $state;
        });
        return $next['groups'][$id];
    }
}
