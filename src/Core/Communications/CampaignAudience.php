<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\Http\Admin\AccountsAdminRuntime;
use RuntimeException;

final class CampaignAudience
{
    public function __construct(private readonly AccountsAdminRuntime $runtime, private readonly string $permission)
    {
        if (!$runtime->categories || !in_array($permission, $runtime->catalog->codes(), true)) {
            throw new RuntimeException('Invalid communications permission.');
        }
    }

    private function eligible(array $row): bool
    {
        $acceptance = $this->runtime->accounts->acceptanceVersion();
        return $row['status'] === 'active'
            && (!$this->runtime->tracksActivation() || $row['password_set_at'] !== null)
            // Accounts applies a new acceptance version to pending activations only.
            // Keep the original record of existing accounts, including its version.
            && ($acceptance === null || ($row['accepted_at'] !== null && ($row['accepted_version'] ?? '') !== ''))
            && in_array($this->permission, $this->runtime->roles->accountRoles($row['id'])->effectivePermissions(), true);
    }

    public function directory(): array
    {
        $people = [];
        $page = 1;
        do {
            $result = $this->runtime->roles->listAccounts('', 'active', $page, 100);
            if ($result->total() > 5000) throw new RuntimeException('Directory too large.');
            foreach ($result->items() as $row) {
                if ($this->eligible($row)) $people[$row['id']] = self::person($row);
            }
        } while ($page++ * 100 < $result->total());
        $membership = $this->runtime->categories->directory(array_keys($people));
        foreach ($people as $id => $person) {
            $people[$id]['categories'] = $membership['accounts'][$id]['selected'];
        }
        $categories = [];
        foreach ($membership['labels'] as $id => $label) $categories[] = compact('id', 'label');
        return ['categories' => $categories, 'people' => array_values($people)];
    }

    private static function person(array $row): array
    {
        return [
            'id' => $row['id'], 'email' => $row['email'],
            'label' => $row['admin_alias'] ?: ($row['display_name'] ?: $row['email']),
        ];
    }

    public function recipients(array $draft): array
    {
        $people = [];
        foreach ($this->directory()['people'] as $row) {
            if ($draft['scope'] === 'selection' && !in_array($row['id'], $draft['people'], true)
                && !array_intersect($draft['categories'], $row['categories'])) continue;
            $recipient = $this->resolve($row['id'], $draft);
            if ($recipient) $people[strtolower($recipient['email'])] = $recipient;
        }
        ksort($people, SORT_STRING);
        return array_values($people);
    }

    /** Recheck both the active account and its precise grant before each SMTP handoff. */
    public function resolve(string $id, array $draft): ?array
    {
        $row = $this->runtime->roles->account($id);
        if (!$row || !$this->eligible($row)) return null;
        $matches = [];
        if ($draft['scope'] !== 'all' && !in_array($id, $draft['people'], true)) {
            $memberships = $this->runtime->categories->memberships($id);
            $matches = array_intersect_key($memberships, array_flip($draft['categories']));
            if (!$matches) return null;
            ksort($matches);
        }
        $eligibility = hash('sha256', json_encode([$this->permission, $id, $row['auth_version'], $matches], JSON_THROW_ON_ERROR));
        return self::person($row) + compact('eligibility');
    }
}
