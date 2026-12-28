<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Authorization\WebAdminAuthorizedActor;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

/** One independent plan per registered collection, or '' for the main calendar. */
final class PdoCalendarDayPlans
{
    private readonly WebAdminTableNames $tables;

    public function __construct(private readonly PDO $pdo, string|WebAdminTableNames $prefix)
    {
        $this->tables = is_string($prefix) ? WebAdminTableNames::fromPdo($pdo, $prefix) : $prefix;
        if ($this->tables->driver() !== $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new CalendarException();
        }
    }

    public function find(string $scope): ?array
    {
        if ($scope !== '' && !CalendarPublicConfig::validSlug($scope)) {
            CalendarEventInput::fail('scope');
        }
        try {
            $row = $this->row($scope, false);
            if ($row === null) {
                return null;
            }
            if (strlen($row['payload_json']) > CalendarDayPlan::MAX_BYTES || (int) $row['lock_version'] < 1) {
                throw new CalendarException();
            }
            $payload = json_decode($row['payload_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($payload) || array_diff(array_keys($payload), ['types', 'ranges'])) {
                throw new CalendarException();
            }
            return CalendarDayPlan::normalize([
                'scope' => $scope,
                'lock_version' => (int) $row['lock_version'],
                'types' => $payload['types'] ?? null,
                'ranges' => $payload['ranges'] ?? null,
            ]);
        } catch (PDOException $error) {
            // While 0009 is pending older consumer pages can still read events.
            if ($error->getCode() === '42S02'
                || ($this->tables->driver() === 'sqlite' && str_contains($error->getMessage(), 'no such table:'))) {
                return null;
            }
            throw new CalendarException();
        } catch (Throwable) {
            throw new CalendarException();
        }
    }

    /** CalendarService authorizes the scope and owns the transaction, including audit. */
    public function save(
        array $plan,
        WebAdminAuthorizedActor $actor,
        DateTimeImmutable $now,
        string $requestId
    ): array {
        if (!$this->pdo->inTransaction()) {
            throw new CalendarException();
        }
        $expected = $plan['lock_version'] ?? null;
        if (!is_int($expected) || $expected < 0) {
            CalendarEventInput::fail('lock_version');
        }
        // Check the persisted revision too, including a possible extra digit at the size limit.
        $plan['lock_version'] = $expected + 1;
        $plan = CalendarDayPlan::normalize($plan);
        $scope = $plan['scope'];
        $payload = json_encode(
            ['types' => $plan['types'], 'ranges' => $plan['ranges']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $old = $this->row($scope, true);
        if ($expected === 0 && (int) ($old['lock_version'] ?? 0) === 1 && $old['payload_json'] === $payload) {
            // Idempotent replay of a creation after a lost response.
            return $plan;
        }
        if ((int) ($old['lock_version'] ?? 0) !== $expected) {
            throw new CalendarException('calendar.conflict');
        }

        $table = $this->tables->table('calendar_days');
        $id = $old['public_id'] ?? (new RandomUuidV4Generator())->generateV4();
        $stamp = CalendarEventInput::utc($now);
        $bindings = ['scope' => $scope, 'payload' => $payload, 'updated' => $stamp];
        if ($old === null) {
            $sql = 'INSERT INTO ' . $table
                . ' (scope_key, public_id, payload_json, lock_version, created_at, updated_at)'
                . ' VALUES (:scope, :id, :payload, 1, :created, :updated)';
            $bindings += ['id' => $id, 'created' => $stamp];
        } else {
            $sql = 'UPDATE ' . $table
                . ' SET payload_json=:payload, lock_version=lock_version+1, updated_at=:updated'
                . ' WHERE scope_key=:scope AND lock_version=:expected';
            $bindings['expected'] = $expected;
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);
        if ($statement->rowCount() !== 1) {
            throw new CalendarException('calendar.conflict');
        }
        CalendarAudit::saved($this->pdo, $this->tables, $actor, $now, $requestId, 'day_plan', $id);
        return $plan;
    }

    private function row(string $scope, bool $lock): ?array
    {
        $sql = 'SELECT public_id, lock_version, payload_json FROM ' . $this->tables->table('calendar_days')
            . ' WHERE scope_key=:scope' . ($lock && $this->tables->driver() === 'mysql' ? ' FOR UPDATE' : '');
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['scope' => $scope]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
