<?php
declare(strict_types=1);
namespace App\Core\Accounts;

use App\Core\Accounts\Domain\{AccountProfile, InvalidProfile, ProfileConflict};
use App\Core\Accounts\Persistence\AccountsProfileRepository;
use Normalizer;

/** Internal labels only. No roles, grants, credentials or delivery permissions. */
final class AccountsCategories
{
    public const PROFILE = 'accounts.distribution';
    public const LIMIT = 32;
    private readonly AccountsProfileStore $profiles;
    private readonly array $defaults;

    public function __construct(
        private readonly AccountsProfileRepository $repository,
        array $categories = []
    ) {
        $this->profiles = new AccountsProfileStore($repository);
        $this->defaults = self::defaults($categories);
    }

    /** @return array<string,string> Stable category code => configured label. */
    public static function defaults(array $labels): array
    {
        if (!array_is_list($labels) || count($labels) > 100) throw new InvalidProfile();
        $result = [];
        foreach ($labels as $label) {
            if (!is_string($label)) throw new InvalidProfile();
            $label = self::normalize($label);
            $key = self::key($label);
            if (isset($result[$key])) throw new InvalidProfile();
            $result[$key] = $label;
        }
        return $result;
    }

    private static function normalize(string $label): string
    {
        if (preg_match('/\A[^\p{C}\p{Zl}\p{Zp}<>]{1,60}\z/u', $label) !== 1) throw new InvalidProfile();
        $label = Normalizer::normalize(trim(preg_replace('/\p{Zs}+/u', ' ', $label)));
        if (!is_string($label) || preg_match('/[\p{L}\p{N}]/u', $label) !== 1) throw new InvalidProfile();
        return $label;
    }

    private static function key(string $label): string
    {
        return 'c' . substr(hash('sha256', mb_strtolower($label, 'UTF-8')), 0, 32);
    }

    public static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/\Ac[0-9a-f]{32}\z/', $key) === 1;
    }

    /** Never repair unknown or malformed profile formats by overwriting them. */
    private function entries(?AccountProfile $profile): array
    {
        if ($profile === null) return [];
        $data = $profile->data();
        if (array_diff(array_keys($data), ['memberships','locale']) || !array_key_exists('memberships', $data)
            || (isset($data['locale']) && (!is_string($data['locale']) || !preg_match('/\A[a-z]{2}(?:-[a-zA-Z]{2})?\z/', $data['locale']))) || !is_array($data['memberships'])
            || count($data['memberships']) > self::LIMIT) throw new InvalidProfile();
        foreach ($data['memberships'] as $key => $entry) {
            if (!is_array($entry) || !is_string($entry['label'] ?? null)
                || self::key(self::normalize($entry['label'])) !== $key
                || !is_string($entry['id'] ?? null) || preg_match('/\A[0-9a-f]{32}\z/', $entry['id']) !== 1
                || !is_int($entry['since'] ?? null)) throw new InvalidProfile();
        }
        return $data['memberships'];
    }

    /** Only return assignments for the visible accounts. Never include membership tokens in forms. */
    public function directory(array $accountIds): array
    {
        $labels = $this->defaults;
        $visible = array_fill_keys($accountIds, ['revision' => 0, 'selected' => [], 'locale' => null]);
        foreach ($this->repository->categoryProfiles() as $profile) {
            $entries = $this->entries($profile);
            foreach ($entries as $key => $entry) $labels[$key] ??= $entry['label'];
            if (isset($visible[$profile->accountId()])) {
                $visible[$profile->accountId()] = ['revision' => $profile->revision(), 'selected' => array_keys($entries), 'locale' => $profile->data()['locale'] ?? null];
            }
        }
        $catalog = $this->repository->catalog();
        foreach ($catalog['labels'] ?? [] as $key => $record) {
            if (!self::validKey($key) || !is_array($record) || self::key(self::normalize($record['origin'])) !== $key) throw new InvalidProfile();
            if (isset($record['label'])) $labels[$key] = self::normalize($record['label']);
            else unset($labels[$key]);
        }
        natcasesort($labels);
        return ['labels' => $labels, 'accounts' => $visible, 'catalog_revision' => $catalog['revision'] ?? null];
    }

    /** A later admission to the same category must never revive a previous delivery. */
    public function memberships(string $id): array
    {
        $entries = $this->entries($this->profiles->get($id, self::PROFILE));
        return array_map(static fn(array $entry): string => $entry['id'], $entries);
    }

    private static function find(array $labels, string $label): ?string
    {
        foreach ($labels as $key => $value) if (self::key($value) === self::key($label)) return $key;
        return null;
    }

    /** Retired keys are never recycled. A rename does not modify a membership. */
    private static function register(array &$records, string $label): string
    {
        $origin = $label;
        if (isset($records[self::key($label)])) $origin = 'group-' . bin2hex(random_bytes(16));
        $records[$key = self::key($origin)] = ['origin' => $origin, 'label' => $label];
        return $key;
    }

    public function replace(string $id, array $selected, string $newLabel, int $revision, callable $guard, ?string $locale = null): void
    {
        if (!array_is_list($selected) || count($selected) > self::LIMIT
            || ($locale !== null && $locale !== '' && !preg_match('/\A[a-z]{2}(?:-[a-zA-Z]{2})?\z/', $locale))) throw new InvalidProfile();
        if ($newLabel !== '') self::normalize($newLabel);
        foreach ($selected as $code) if (!self::validKey($code)) throw new InvalidProfile();
        if (count(array_unique($selected)) !== count($selected) || array_diff($selected, array_keys($this->directory([])['labels']))) throw new InvalidProfile();
        $prepare = function (array $catalog) use ($id, $selected, $newLabel, $revision, $locale) {
            $profile = $this->profiles->get($id, self::PROFILE);
            if (($profile?->revision() ?? 0) !== $revision) throw new ProfileConflict();
            $current = $this->entries($profile);
            $records = $catalog['labels'];
            $labels = $this->directory([])['labels'];
            $wanted = [];
            foreach ($selected as $key) {
                if (!self::validKey($key) || isset($wanted[$key]) || !isset($labels[$key])) throw new InvalidProfile();
                $wanted[$key] = $records[$key]['origin'] ?? $labels[$key];
            }
            if ($newLabel !== '') {
                $label = self::normalize($newLabel);
                $key = self::find($labels, $label) ?? self::register($records, $label);
                $wanted[$key] = $records[$key]['origin'] ?? $labels[$key];
            }
            if (count($wanted) > self::LIMIT || count($records) > 5000) throw new InvalidProfile();
            ksort($wanted);
            $entries = [];
            foreach ($wanted as $key => $label) {
                $entries[$key] = $current[$key] ?? self::membership($label);
                $records[$key] ??= ['origin' => $label, 'label' => $label];
            }
            foreach ($current as $key => $entry) $records[$key] ??= ['origin' => $entry['label'], 'label' => $entry['label']];
            $data = ['memberships' => $entries];
            $language = $locale ?? $profile?->data()['locale'] ?? '';
            if ($language !== '') $data['locale'] = $language;
            return [[$id => [$revision, $data]], $records];
        };
        if ($this->repository->catalog() === null) {
            [$changes] = $prepare(['labels' => []]);
            $this->profiles->put($id, self::PROFILE, $changes[$id][1], $revision, $guard);
        } else {
            $this->repository->distribute($prepare, $guard);
        }
    }

    private static function membership(string $origin): array
    {
        return ['label' => $origin, 'id' => bin2hex(random_bytes(16)), 'since' => time()];
    }

    /** A page submits only its own assignments. Other pages and roles are untouched. */
    public function edit(string $key, string $label, int $revision, array $versions, array $checked, bool $delete, callable $guard): void
    {
        if (($key !== '' && !self::validKey($key)) || ($delete && $key === '') || count($versions) > 100
            || array_diff($checked, array_keys($versions))) throw new InvalidProfile();
        $this->repository->distribute(function (array $catalog) use ($key,$label,$revision,$versions,$checked,$delete) {
            if ($catalog['revision'] !== $revision) throw new ProfileConflict();
            $labels = $this->directory([])['labels'];
            if ($key !== '' && !isset($labels[$key])) throw new ProfileConflict();
            $records = $catalog['labels'];
            if (!$delete) {
                $label = self::normalize($label);
                if (($found = self::find($labels, $label)) !== null && $found !== $key) throw new InvalidProfile();
            }
            if ($key === '') $key = self::register($records, $label);
            $origin = $records[$key]['origin'] ?? $labels[$key];
            $records[$key] = ['origin' => $origin, 'label' => $delete ? null : $label];
            if (count($records) > 5000) throw new InvalidProfile();
            $changes = [];
            if ($delete) {
                foreach ($this->repository->categoryProfiles() as $profile) {
                    if (isset($this->entries($profile)[$key])) $versions[$profile->accountId()] = $profile->revision();
                }
            }
            foreach ($versions as $id => $expected) {
                $profile = $this->profiles->get($id, self::PROFILE);
                if (($profile?->revision() ?? 0) !== (int)$expected) throw new ProfileConflict();
                $entries = $this->entries($profile);
                $want = !$delete && in_array($id, $checked, true);
                if ($want === isset($entries[$key])) continue;
                if ($want) $entries[$key] = self::membership($origin);
                else unset($entries[$key]);
                if (count($entries) > self::LIMIT) throw new InvalidProfile();
                ksort($entries);
                $changes[$id] = [(int)$expected, ['memberships' => $entries] + ($profile?->data() ?? [])];
            }
            return [$changes, $records];
        }, $guard);
    }
}
