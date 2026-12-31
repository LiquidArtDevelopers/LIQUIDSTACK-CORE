<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use DateTimeZone;
use DomainException;
use LogicException;

/** Reusable labels for the planner. Program IDs remain part of the public URL contract. */
final class CourseOptions
{
    // Venues precede rooms so an imported room always has its parent.
    private const LIMITS = ['course_type'=>90, 'category'=>90, 'venue'=>160, 'room'=>100];

    public function __construct(private readonly Store $s, private readonly array $config) {}

    private function groups(): array
    {
        return $this->s->rows("SELECT g.id, g.category, g.venue, g.room, COALESCE(t.course_type,'') AS course_type
            FROM sc_groups g LEFT JOIN sc_group_types t ON t.group_id=g.id");
    }

    private static function key(string $kind, ?string $parent, string $label): string
    {
        return $kind."\0".$parent."\0".$label;
    }

    private static function folded(string $label): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $label)));
    }

    private static function checkName(array $items, string $kind, ?string $parent, string $label,
        ?string $id = null, bool $quick = false): void
    {
        $folded = self::folded($label);
        if ($folded === '') throw new DomainException('field');
        $elsewhere = false;
        foreach ($items as $row) {
            if ($row['id'] === $id || $row['kind'] !== $kind || self::folded($row['label']) !== $folded) continue;
            if ($row['parent_id'] === $parent) throw new DomainException('options_duplicate');
            $elsewhere = true;
        }
        // A room with the same name elsewhere needs explicit creation under the second facility.
        if ($quick && $elsewhere) throw new DomainException('options_room');
    }

    private function insert(array $row): void
    {
        $this->s->run('INSERT INTO sc_taxonomy (id,kind,label,parent_id) VALUES (?,?,?,?)',
            [$row['id'], $row['kind'], $row['label'], $row['parent_id']]);
    }

    /**
     * Older groups only have labels. Include those in reads without modifying the DB.
     * The next write keeps them even when the last group changes or is removed.
     */
    private function snapshot(array $groups, bool $persist = false): array
    {
        if ($persist && !$this->s->db->inTransaction()) throw new LogicException('scheduled.options.transaction');
        $items = $keys = $references = [];
        foreach ($this->s->rows('SELECT id,kind,label,parent_id FROM sc_taxonomy') as $row) {
            $items[$row['id']] = $row;
            $keys[self::key($row['kind'], $row['parent_id'], $row['label'])] = $row['id'];
        }
        foreach ($groups as $g) {
            $venue = null;
            foreach (self::LIMITS as $kind=>$limit) {
                $label = $g[$kind] ?? '';
                if ($label === '') continue;
                $parent = $kind === 'room' ? $venue : null;
                $key = self::key($kind, $parent, $label);
                if (!isset($keys[$key])) {
                    // Stable while this label is virtual, including after an earlier label was renamed.
                    $id = substr(hash('sha256', $key), 0, 32);
                    while (isset($items[$id])) $id = substr(hash('sha256', $id), 0, 32);
                    $keys[$key] = $id;
                    $items[$id] = ['id'=>$id, 'kind'=>$kind, 'label'=>$label, 'parent_id'=>$parent];
                    if ($persist) $this->insert($items[$id]);
                }
                $id = $keys[$key];
                if ($kind === 'venue') $venue = $id;
                $references[$id][] = (int)$g['id'];
            }
        }
        ksort($items);
        $revision = hash('sha256', json_encode($items, JSON_THROW_ON_ERROR));
        return compact('items', 'revision', 'references', 'keys');
    }

    public function listing(array $groups): array
    {
        $state = $this->snapshot($groups);
        $items = $occupied = [];
        foreach ($groups as $g) {
            if (($g['paid'] ?? 0) + ($g['held'] ?? 0) + ($g['offered'] ?? 0) + ($g['retained'] ?? 0)) {
                $occupied[$g['id']] = true;
            }
        }
        foreach ($state['items'] as $id=>$row) {
            $references = $state['references'][$id] ?? [];
            $locked = in_array($row['kind'], ['venue','room'], true) && array_intersect_key(array_flip($references), $occupied);
            $items[] = $row + ['used'=>count($references), 'locked'=>$locked];
        }
        return ['revision'=>$state['revision'], 'items'=>$items];
    }

    /** Check before Commerce creates a draft. Repeat under the inventory lock on save. */
    public function check(array $group): void
    {
        $channel = $group['channel'] ?? null;
        if (!is_string($channel) || !isset($this->config['channels'][$channel])) throw new DomainException('channel');
        if (!empty($group['request_id']) && is_string($group['request_id']) && empty($group['id'])
            && $this->s->scalar('SELECT id FROM sc_groups WHERE request_id=?', [$group['request_id']])) return;
        $this->prepare($group, $group['options_revision'] ?? null, false);
    }

    public function remember(array $group, mixed $revision): void
    {
        $this->prepare($group, $revision, true);
    }

    private function prepare(array $group, mixed $revision, bool $persist): void
    {
        $state = $this->snapshot($this->groups(), $persist);
        if ($revision !== null && $state['revision'] !== $revision) throw new DomainException('options_changed');
        $venue = null;
        foreach (self::LIMITS as $kind=>$limit) {
            $label = Schedule::text($group[$kind] ?? '', $limit, $kind === 'category' || $kind === 'venue');
            if ($label === '') continue;
            $parent = $kind === 'room' ? $venue : null;
            $id = $state['keys'][self::key($kind, $parent, $label)] ?? null;
            if ($id === null) {
                self::checkName($state['items'], $kind, $parent, $label, quick:true);
                $id = bin2hex(random_bytes(16));
                if ($persist) $this->insert(['id'=>$id, 'kind'=>$kind, 'label'=>$label, 'parent_id'=>$parent]);
            }
            if ($kind === 'venue') $venue = $id;
        }
    }

    public function change(string $action, array $data, int $actor): array
    {
        if ($actor < 1) throw new DomainException('admin');
        if (!in_array($action, ['options.save','options.delete'], true)) throw new DomainException('action');
        $kind = $data['kind'] ?? null;
        if (!is_string($kind) || !isset(self::LIMITS[$kind])) throw new DomainException('field');
        return $this->s->transaction(function(int $now) use ($action, $data, $kind, $actor) {
            $state = $this->snapshot($this->groups(), true);
            if (($data['revision'] ?? null) !== $state['revision']) throw new DomainException('options_changed');
            $id = $data['id'] ?? null;
            $old = is_string($id) ? ($state['items'][$id] ?? null) : null;
            if (($id !== null || $action === 'options.delete') && ($old['kind'] ?? null) !== $kind) {
                throw new DomainException('options_changed');
            }
            $groups = $id === null ? [] : ($state['references'][$id] ?? []);
            if ($action === 'options.delete') {
                if ($groups || in_array($id, array_column($state['items'], 'parent_id'), true)) {
                    throw new DomainException('options_used');
                }
                $this->s->run('DELETE FROM sc_taxonomy WHERE id=?', [$id]);
                $event = 'delete';
            } else {
                $label = Schedule::text($data['label'] ?? '', self::LIMITS[$kind]);
                $parent = $data['parent_id'] ?? null;
                if ($kind === 'room' ? !is_string($parent) || ($state['items'][$parent]['kind'] ?? null) !== 'venue' : $parent !== null) {
                    throw new DomainException('options_venue');
                }
                if ($groups && $parent !== $old['parent_id']) throw new DomainException('options_used');
                self::checkName($state['items'], $kind, $parent, $label, $id);
                if ($old) {
                    if ($label === $old['label'] && $parent === $old['parent_id']) return ['id'=>$id];
                    $this->rename($kind, $groups, $label, $now);
                    $this->s->run('UPDATE sc_taxonomy SET label=?,parent_id=? WHERE id=?', [$label, $parent, $id]);
                    $event = 'edit';
                } else {
                    $id = bin2hex(random_bytes(16));
                    $this->insert(['id'=>$id, 'kind'=>$kind, 'label'=>$label, 'parent_id'=>$parent]);
                    $event = 'create';
                }
            }
            $this->s->audit($actor, 'options.'.$kind.'.'.$event, $id, $now);
            return ['id'=>$id];
        });
    }

    private function rename(string $kind, array $groups, string $label, int $now): void
    {
        $schedule = new Schedule($this->s, new DateTimeZone($this->config['timezone'] ?? 'UTC'));
        foreach ($groups as $id) {
            if (($kind === 'venue' || $kind === 'room') && array_sum($schedule->counts($id, $now))) {
                throw new DomainException('options_occupied');
            }
            if ($kind === 'course_type') {
                $this->s->run('UPDATE sc_group_types SET course_type=? WHERE group_id=?', [$label, $id]);
                $this->s->run('UPDATE sc_groups SET version=version+1 WHERE id=?', [$id]);
            } else {
                // Only fields from LIMITS reach this branch.
                $this->s->run("UPDATE sc_groups SET $kind=?,version=version+1 WHERE id=?", [$label, $id]);
            }
            $this->s->mark($id);
        }
    }
}
