<?php
declare(strict_types=1);
namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationProviderInterface;
use App\Core\Modules\Migrations\MySqlConstraintNames;
use App\Core\WebAdmin\Calendar\CalendarMigrationVerifier;

/** Additive intrinsic WebAdmin feature; historical migrations stay immutable. */
final class WebAdminCalendarMigrationProvider implements MigrationProviderInterface
{
    public const ID = '0006_webadmin_calendar';
    public static function moduleId(): string { return 'webadmin'; }
    public static function migrations(): iterable
    {
        yield MigrationDefinition::sql(
            id:self::ID,
            description:'Añade el calendario editorial y sus directorios a WebAdmin.',
            statementsByDriver:['mysql'=>self::statements('mysql'),'sqlite'=>self::statements('sqlite')],
            destructive:false, transactionalDrivers:['sqlite'], retrySafe:true,
            postconditionVerifier:new CalendarMigrationVerifier(),
            mySqlConstraintNames: new MySqlConstraintNames(anonymous: [
                'calendar_cats' => ['c_cal_cat_lock'],
                'calendar_orgs' => ['c_cal_org_lock'],
                'calendar_venues' => ['c_cal_venue_lock'],
                'calendar_events' => [
                    'c_cal_ev_status', 'c_cal_ev_day', 'c_cal_ev_lock', 'c_cal_ev_range',
                    'f_cal_ev_org', 'f_cal_ev_venue', 'f_cal_ev_media',
                ],
                'calendar_locales' => ['f_cal_loc_event'],
                'calendar_links' => ['f_cal_link_event', 'f_cal_link_cat'],
                'calendar_except' => ['c_cal_ex_action', 'c_cal_ex_lock', 'c_cal_ex_range', 'f_cal_ex_event'],
            ])
        );
    }
    public static function statements(string $driver): array
    {
        $mysql=$driver==='mysql';
        $id=$mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
        $uuid=$mysql?'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin':'TEXT COLLATE BINARY';
        $text=$mysql?'LONGTEXT':'TEXT';
        $int=$mysql?'BIGINT UNSIGNED':'INTEGER';
        $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        $out=[];
        foreach(['categories','organizers','venues'] as $kind) {
            $directorySuffix=['categories'=>'calendar_cats','organizers'=>'calendar_orgs','venues'=>'calendar_venues'][$kind];
            $out[]='CREATE TABLE IF NOT EXISTS {{table:'.$directorySuffix.'}} ('
                .'id '.$id.', public_id '.$uuid.' NOT NULL UNIQUE, name VARCHAR(180) NOT NULL, '
                .'slug VARCHAR(180) '.($kind==='categories'?'NOT NULL UNIQUE':'NULL').', color VARCHAR(7) NULL, '
                .'payload_json '.$text.' NOT NULL, fingerprint CHAR(64) NOT NULL, lock_version '.$int.' NOT NULL CHECK(lock_version > 0), '
                .'created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL)'.$suffix;
        }
        $out[]='CREATE TABLE IF NOT EXISTS {{table:calendar_events}} ('
            .'id '.$id.', public_id '.$uuid.' NOT NULL UNIQUE, '
            ."status VARCHAR(16) NOT NULL CHECK(status IN ('draft','published','cancelled','archived')), "
            .'timezone VARCHAR(64) NOT NULL, starts_at VARCHAR(32) NOT NULL, ends_at VARCHAR(32) NOT NULL, '
            .'starts_local VARCHAR(16) NOT NULL, ends_local VARCHAR(16) NOT NULL, '
            .'all_day INTEGER NOT NULL CHECK(all_day IN (0,1)), '
            .'first_published_at VARCHAR(32) NULL, '
            .'series_ends_at VARCHAR(32) NULL, '
            .'organizer_id '.$uuid.' NULL, venue_id '.$uuid.' NULL, featured_media_id '.$uuid.' NULL, '
            .'payload_json '.$text.' NOT NULL, fingerprint CHAR(64) NOT NULL, lock_version '.$int.' NOT NULL CHECK(lock_version > 0), '
            .'created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL, '
            .'CHECK(ends_at > starts_at), '
            .'FOREIGN KEY(organizer_id) REFERENCES {{table:calendar_orgs}}(public_id) ON DELETE RESTRICT, '
            .'FOREIGN KEY(venue_id) REFERENCES {{table:calendar_venues}}(public_id) ON DELETE RESTRICT, '
            .'FOREIGN KEY(featured_media_id) REFERENCES {{table:media_assets}}(public_id) ON DELETE RESTRICT'
            .($mysql?', KEY ix_cal_window(status,series_ends_at,starts_at)':'').')'.$suffix;
        if(!$mysql)$out[]='CREATE INDEX IF NOT EXISTS {{table:ix_cal_window}} ON {{table:calendar_events}} (status,series_ends_at,starts_at)';
        $out[]='CREATE TABLE IF NOT EXISTS {{table:calendar_locales}} ('
            .'event_public_id '.$uuid.' NOT NULL, locale VARCHAR(16) NOT NULL, slug VARCHAR(180) NOT NULL, '
            .'title VARCHAR(200) NOT NULL, description '.$text.' NOT NULL, PRIMARY KEY(event_public_id,locale), '
            .'UNIQUE(locale,slug), FOREIGN KEY(event_public_id) REFERENCES {{table:calendar_events}}(public_id) ON DELETE CASCADE)'.$suffix;
        $out[]='CREATE TABLE IF NOT EXISTS {{table:calendar_links}} ('
            .'event_public_id '.$uuid.' NOT NULL, category_public_id '.$uuid.' NOT NULL, PRIMARY KEY(event_public_id,category_public_id), '
            .'FOREIGN KEY(event_public_id) REFERENCES {{table:calendar_events}}(public_id) ON DELETE CASCADE, '
            .'FOREIGN KEY(category_public_id) REFERENCES {{table:calendar_cats}}(public_id) ON DELETE RESTRICT)'.$suffix;
        $out[]='CREATE TABLE IF NOT EXISTS {{table:calendar_except}} ('
            .'id '.$id.', public_id '.$uuid.' NOT NULL UNIQUE, event_public_id '.$uuid.' NOT NULL, '
            .'occurrence_key VARCHAR(16) NOT NULL, action VARCHAR(8) NOT NULL CHECK(action IN (\'cancel\',\'move\',\'restore\')), '
            .'starts_local VARCHAR(16) NULL, ends_local VARCHAR(16) NULL, starts_at VARCHAR(32) NULL, ends_at VARCHAR(32) NULL, fingerprint CHAR(64) NOT NULL, '
            .'lock_version '.$int.' NOT NULL CHECK(lock_version > 0), created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL, '
            .'UNIQUE(event_public_id,occurrence_key), '
            .'CHECK((action IN (\'cancel\',\'restore\') AND starts_local IS NULL AND ends_local IS NULL AND starts_at IS NULL AND ends_at IS NULL) OR (action=\'move\' AND starts_local IS NOT NULL AND ends_local IS NOT NULL AND ends_local > starts_local AND starts_at IS NOT NULL AND ends_at IS NOT NULL AND ends_at > starts_at)), '
            .'FOREIGN KEY(event_public_id) REFERENCES {{table:calendar_events}}(public_id) ON DELETE CASCADE'
            .($mysql?', KEY ix_cal_move(starts_at,ends_at,event_public_id)':'').')'.$suffix;
        if(!$mysql)$out[]='CREATE INDEX IF NOT EXISTS {{table:ix_cal_move}} ON {{table:calendar_except}} (starts_at,ends_at,event_public_id)';
        foreach(['view','manage','publish'] as $capability) {
            $code='webadmin.calendar.'.$capability;
            $out[]=($mysql?'INSERT IGNORE':'INSERT').' INTO {{table:capabilities}} (module_id,code,label_key,is_delegable) '
                ."SELECT 'webadmin', '$code', 'webadmin.capabilities.calendar_$capability', 1 "
                ."WHERE NOT EXISTS (SELECT 1 FROM {{table:capabilities}} WHERE code='$code')";
            $out[]='INSERT INTO {{table:role_capabilities}} (role_id,capability_id) '
                .'SELECT r.id,c.id FROM {{table:roles}} r CROSS JOIN {{table:capabilities}} c '
                ."WHERE r.code IN ('system_superadmin','site_admin') AND c.code='$code' "
                .'AND NOT EXISTS (SELECT 1 FROM {{table:role_capabilities}} x WHERE x.role_id=r.id AND x.capability_id=c.id)'
                .($mysql?' ON DUPLICATE KEY UPDATE role_id=VALUES(role_id)':'');
        }
        return $out;
    }
}
