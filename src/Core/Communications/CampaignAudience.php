<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\Http\Admin\AccountsAdminRuntime;
use RuntimeException;

final class CampaignAudience
{
    public function __construct(private readonly AccountsAdminRuntime $runtime, private readonly string $permission, private readonly string $defaultLanguage = 'es')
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
            $people[$id]['language'] = $this->language($membership['accounts'][$id]['locale'] ?? null);
            $people[$id]['categories'] = $membership['accounts'][$id]['selected'];
        }
        $categories = [];
        foreach ($membership['labels'] as $id => $label) $categories[] = compact('id', 'label');
        return ['categories' => $categories, 'people' => array_values($people)];
    }

    private function language(?string $value): string
    {
        return in_array($value, ['eu','es'], true) ? $value : $this->defaultLanguage;
    }

    /** External recipients must not bypass suspension, pending activation or loss of access. */
    private function isAccount(string $email): bool
    {
        $page = 1;
        do {
            $result = $this->runtime->roles->listAccounts(substr($email,0,240),'',$page,100);
            foreach ($result->items() as $row) {
                if (strcasecmp($row['email'], $email) === 0) return true;
            }
        } while ($page++ * 100 < $result->total());
        return false;
    }

    private static function external(string $email, string $language): array
    {
        $id = 'outside:' . hash('sha256', $email);
        return compact('id','email','language') + ['label'=>'', 'eligibility'=>hash('sha256', $id . ':' . $language)];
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
        $directory = $this->directory();
        if (isset($draft['audience'])) {
            $scope = $draft['audience'];
            if (($scope['missing'] ?? 0) > 0) throw new \DomainException('Revisa las direcciones sin confirmar.');
            if ($scope['mode'] === 1 && array_diff($scope['tags'],array_column($directory['categories'],'id'))) {
                throw new \DomainException('Ha cambiado una categoría. Vuelve a elegir los destinatarios.');
            }
            foreach ($scope['external'] as [$email,$language]) {
                if ($this->isAccount($email)) throw new \DomainException('Selecciona las cuentas desde el directorio.');
                if (!in_array($email, $scope['excluded'], true)) $people[$email] = self::external($email,$language);
            }
        }
        foreach ($directory['people'] as $row) {
            if (!isset($draft['audience']) && $draft['scope'] === 'selection' && !in_array($row['id'], $draft['people'], true)
                && !array_intersect($draft['categories'], $row['categories'])) continue;
            $recipient = $this->resolve($row['id'], $draft, $row['language']);
            if ($recipient) $people[strtolower($recipient['email'])] = $recipient;
        }
        ksort($people, SORT_STRING);
        return array_values($people);
    }

    /** Recheck both the active account and its precise grant before each SMTP handoff. */
    public function resolve(string $id, array $draft, ?string $language = null): ?array
    {
        if (str_starts_with($id,'outside:')) {
            foreach ($draft['audience']['external'] ?? [] as [$email,$lang]) {
                $recipient = self::external($email,$lang);
                if ($recipient['id'] === $id && !in_array($email,$draft['audience']['excluded'],true)) {
                    return $this->isAccount($email) ? null : $recipient;
                }
            }
            return null;
        }
        $row = $this->runtime->roles->account($id);
        if (!$row || !$this->eligible($row)) return null;
        $matches = [];
        if (isset($draft['audience'])) {
            $scope = $draft['audience'];
            $mode = $scope['mode'];
            if ($mode === 3 || in_array(strtolower($row['email']),$scope['excluded'],true)) return null;
            if ($mode === 2 && !in_array($id,$scope['manual'],true)) return null;
            if ($mode === 1 && !in_array($id,$scope['additions'],true)) {
                $memberships = $this->runtime->categories->memberships($id);
                $matches = array_intersect_key($memberships, array_flip($scope['tags']));
                if (!$matches || ($scope['match'] === 'every' && count($matches) !== count($scope['tags']))) return null;
                ksort($matches);
            }
            $language ??= $this->language($this->runtime->categories->directory([$id])['accounts'][$id]['locale'] ?? null);
            $eligibility = hash('sha256', json_encode([$this->permission, $id, $row['auth_version'], $matches, $language], JSON_THROW_ON_ERROR));
            return self::person($row) + compact('eligibility','language');
        }
        if ($draft['scope'] !== 'all'  && !in_array($id, $draft['people'], true)) {
            $memberships = $this->runtime->categories->memberships($id);
            $matches = array_intersect_key($memberships, array_flip($draft['categories']));
            if (!$matches) return null;
            ksort($matches);
        }
        $eligibility = hash('sha256', json_encode([$this->permission, $id, $row['auth_version'], $matches], JSON_THROW_ON_ERROR));
        return self::person($row) + compact('eligibility');
    }
}
