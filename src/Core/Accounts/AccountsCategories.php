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
        if (array_keys($data) !== ['memberships'] || !is_array($data['memberships'])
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
        $visible = array_fill_keys($accountIds, ['revision' => 0, 'selected' => []]);
        foreach ($this->repository->categoryProfiles() as $profile) {
            $entries = $this->entries($profile);
            foreach ($entries as $key => $entry) $labels[$key] ??= $entry['label'];
            if (isset($visible[$profile->accountId()])) {
                $visible[$profile->accountId()] = ['revision' => $profile->revision(), 'selected' => array_keys($entries)];
            }
        }
        natcasesort($labels);
        return ['labels' => $labels, 'accounts' => $visible];
    }

    /** A later admission to the same category must never revive a previous delivery. */
    public function memberships(string $id): array
    {
        $entries = $this->entries($this->profiles->get($id, self::PROFILE));
        return array_map(static fn(array $entry): string => $entry['id'], $entries);
    }

    public function replace(string $id, array $selected, string $newLabel, int $revision, callable $guard): void
    {
        if (!array_is_list($selected) || count($selected) > self::LIMIT) throw new InvalidProfile();
        $profile = $this->profiles->get($id, self::PROFILE);
        if (($profile?->revision() ?? 0) !== $revision) throw new ProfileConflict();
        $current = $this->entries($profile);
        $labels = $this->directory([])['labels'];
        $wanted = [];
        foreach ($selected as $key) {
            if (!self::validKey($key) || isset($wanted[$key]) || !isset($labels[$key])) throw new InvalidProfile();
            $wanted[$key] = $labels[$key];
        }
        if ($newLabel !== '') {
            $label = self::normalize($newLabel);
            $key = self::key($label);
            $wanted[$key] = $labels[$key] ?? $label;
        }
        if (count($wanted) > self::LIMIT) throw new InvalidProfile();
        ksort($wanted);
        $entries = [];
        foreach ($wanted as $key => $label) {
            $entries[$key] = $current[$key] ?? ['label' => $label, 'id' => bin2hex(random_bytes(16)), 'since' => time()];
        }
        $this->profiles->put($id, self::PROFILE, ['memberships' => $entries], $revision, $guard);
    }
}
