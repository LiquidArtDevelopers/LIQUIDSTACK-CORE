<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Simulation;

use DomainException;
use PDO;
use App\Core\Commerce\Scheduled\Kernel;

/** The shared exercise has its own persistent switch. No live portal can use it. */
final class PublicAccess
{
    private const NAME='practice_public_open';
    private const ACTIONS=['shell','state','ticket','practice-login','logout','hold','release','intent','simulate','cart-pay','check','move'];

    public static function allows(string $action): bool
    {
        return in_array($action,self::ACTIONS,true);
    }

    /** Called only after Workspace::open verifies both the workspace and the inventory mode. */
    public static function isOpen(PDO $db,array $config): bool
    {
        if (empty($config['public_paths']) || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite') return false;
        $query=$db->prepare('SELECT value FROM sc_settings WHERE name=?');
        $query->execute([self::NAME]);
        $value=$query->fetchColumn();
        return $value===false ? ($config['public_open_by_default']??false)===true : $value==='1';
    }

    public static function change(Kernel $kernel,int $actor,bool $open): void
    {
        if (!$kernel->simulation() || empty($kernel->config['simulation']['public_paths'])) {
            throw new DomainException('disabled');
        }
        $kernel->s->transaction(static function(int $now) use ($kernel,$actor,$open):void {
            $s=$kernel->s;
            $s->run('INSERT INTO sc_settings(name,value) VALUES (?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',
                [self::NAME,$open?'1':'0']);
            $s->audit($actor,$open?'practice.open':'practice.close','public',$now);
            // Revalidate all connected schedules through the regular simulation outbox.
            $group=$s->scalar('SELECT id FROM sc_groups ORDER BY id LIMIT 1');
            if ($group) $s->mark((int)$group);
        });
    }
}
