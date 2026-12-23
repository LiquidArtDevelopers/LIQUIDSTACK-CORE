<?php
declare(strict_types=1);
namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationProviderInterface;
use App\Core\WebAdmin\Calendar\CalendarEndMigrationVerifier;
use App\Core\WebAdmin\Calendar\CalendarMigrationVerifier;

/** Native upgrade; the published 0006 SQL and its checksum stay immutable. */
final class WebAdminCalendarEndMigrationProvider implements MigrationProviderInterface
{
    public const ID='0008_webadmin_calendar_end';
    public const OLD_EVENT_CHECK='ends_at > starts_at';
    public const END_CHECK='(ends_at IS NULL AND ends_local IS NULL) OR (ends_at IS NOT NULL AND ends_local IS NOT NULL AND ends_at >= starts_at AND ends_local >= starts_local)';
    public const DAY_CHECK='all_day = 0 OR (ends_at IS NOT NULL AND ends_local IS NOT NULL AND ends_at > starts_at AND ends_local > starts_local)';
    public const OLD_EXCEPTION_CHECK="(action IN ('cancel','restore') AND starts_local IS NULL AND ends_local IS NULL AND starts_at IS NULL AND ends_at IS NULL) OR (action='move' AND starts_local IS NOT NULL AND ends_local IS NOT NULL AND ends_local > starts_local AND starts_at IS NOT NULL AND ends_at IS NOT NULL AND ends_at > starts_at)";
    public const EXCEPTION_CHECK="(action IN ('cancel','restore') AND starts_local IS NULL AND ends_local IS NULL AND starts_at IS NULL AND ends_at IS NULL) OR (action='move' AND starts_local IS NOT NULL AND starts_at IS NOT NULL AND ((ends_local IS NULL AND ends_at IS NULL) OR (ends_local IS NOT NULL AND ends_at IS NOT NULL AND ends_local >= starts_local AND ends_at >= starts_at)))";

    public static function moduleId(): string { return 'webadmin'; }
    public static function migrations(): iterable
    {
        yield MigrationDefinition::schemaWidening(
            id:self::ID,description:'Permite eventos con fin desconocido e intervalos puntuales sin inventar fechas.',
            mySqlOperations:self::mySqlOperations(),sqliteStatements:self::sqliteStatements(),
            postconditionVerifier:new CalendarEndMigrationVerifier(),resumptionVerifier:new CalendarEndMigrationVerifier(),
            supersedesPostconditions:[WebAdminCalendarMigrationProvider::ID,WebAdminFormsMigrationProvider::ID]
        );
    }
    public static function mySqlOperations(): array
    {
        return [
            ['table'=>'calendar_events','nullable_columns'=>['ends_at'=>'VARCHAR(32)','ends_local'=>'VARCHAR(16)'],
                'replace_checks'=>[['from'=>self::OLD_EVENT_CHECK,'to'=>[
                    ['name'=>'c_cal_end','expression'=>self::END_CHECK],['name'=>'c_cal_day','expression'=>self::DAY_CHECK]]]]],
            ['table'=>'calendar_except','nullable_columns'=>[],
                'replace_checks'=>[['from'=>self::OLD_EXCEPTION_CHECK,'to'=>[['name'=>'c_cal_move','expression'=>self::EXCEPTION_CHECK]]]]],
        ];
    }
    /** Complete expected schema, not an executable replacement of 0006. */
    public static function schemaStatements(string $driver): array
    {
        return array_map(static function(string $sql):string {
            if(str_starts_with($sql,'CREATE TABLE IF NOT EXISTS {{table:calendar_events}}')) {
                $sql=str_replace(['ends_at VARCHAR(32) NOT NULL','ends_local VARCHAR(16) NOT NULL'],['ends_at VARCHAR(32) NULL','ends_local VARCHAR(16) NULL'],$sql);
                $sql=str_replace('CHECK('.self::OLD_EVENT_CHECK.')','CONSTRAINT {{table:c_cal_end}} CHECK('.self::END_CHECK.'), CONSTRAINT {{table:c_cal_day}} CHECK('.self::DAY_CHECK.')',$sql);
            }
            if(str_starts_with($sql,'CREATE TABLE IF NOT EXISTS {{table:calendar_except}}'))
                $sql=str_replace('CHECK('.self::OLD_EXCEPTION_CHECK.')','CONSTRAINT {{table:c_cal_move}} CHECK('.self::EXCEPTION_CHECK.')',$sql);
            return $sql;
        },WebAdminCalendarMigrationProvider::statements($driver));
    }
    public static function sqliteStatements(): array
    {
        $out=['PRAGMA defer_foreign_keys = ON'];
        // A rebuild must never cascade into an unknown consumer-owned table.
        // table-valued PRAGMAs resolve the scoped identifiers without embedding
        // a prefix in a SQL literal or extending the SQL token grammar.
        $out[]='CREATE TABLE {{table:cal_guard}} (n INTEGER NOT NULL CHECK(n=0))';
        $out[]="INSERT INTO {{table:cal_guard}} (n) SELECT COUNT(*) FROM sqlite_master m JOIN pragma_foreign_key_list(m.name) f WHERE m.type='table' AND f.\"table\" IN (SELECT name FROM pragma_table_list({{table:calendar_events}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_locales}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_links}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_except}})) AND m.name NOT IN (SELECT name FROM pragma_table_list({{table:calendar_locales}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_links}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_except}}))";
        $out[]="INSERT INTO {{table:cal_guard}} (n) SELECT COUNT(*) FROM sqlite_master m JOIN pragma_index_list(m.name) i WHERE m.type='table' AND m.name IN (SELECT name FROM pragma_table_list({{table:calendar_events}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_locales}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_links}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_except}})) AND i.origin='c' AND NOT ((m.name IN (SELECT name FROM pragma_table_list({{table:calendar_events}})) AND i.name=SUBSTR(m.name,1,LENGTH(m.name)-LENGTH('calendar_events'))||'ix_cal_window') OR (m.name IN (SELECT name FROM pragma_table_list({{table:calendar_except}})) AND i.name=SUBSTR(m.name,1,LENGTH(m.name)-LENGTH('calendar_except'))||'ix_cal_move'))";
        $out[]='CREATE TABLE {{table:cal_seq}} AS SELECT name,seq FROM sqlite_sequence WHERE name IN (SELECT name FROM pragma_table_list({{table:calendar_events}}) UNION ALL SELECT name FROM pragma_table_list({{table:calendar_except}}))';
        foreach(['calendar_events'=>'cal_e_old','calendar_locales'=>'cal_l_old','calendar_links'=>'cal_c_old','calendar_except'=>'cal_x_old'] as $table=>$backup) {
            $columns=implode(',',CalendarMigrationVerifier::TABLES[$table]);
            $out[]='CREATE TABLE {{table:'.$backup.'}} AS SELECT '.$columns.' FROM {{table:'.$table.'}}';
        }
        foreach(['calendar_except','calendar_links','calendar_locales','calendar_events'] as $table)$out[]='DROP TABLE {{table:'.$table.'}}';
        foreach(self::schemaStatements('sqlite') as $sql) {
            if(preg_match('/\ACREATE TABLE IF NOT EXISTS \{\{table:(calendar_events|calendar_locales|calendar_links|calendar_except)\}\}/',$sql)
                || str_starts_with($sql,'CREATE INDEX IF NOT EXISTS {{table:ix_cal_')) $out[]=$sql;
        }
        foreach(['calendar_events'=>'cal_e_old','calendar_locales'=>'cal_l_old','calendar_links'=>'cal_c_old','calendar_except'=>'cal_x_old'] as $table=>$backup) {
            $columns=implode(',',CalendarMigrationVerifier::TABLES[$table]);
            $out[]='INSERT INTO {{table:'.$table.'}} ('.$columns.') SELECT '.$columns.' FROM {{table:'.$backup.'}}';
        }
        // Explicit IDs preserve rows; sqlite_sequence also preserves deleted
        // high IDs so the next allocation never reuses an old identity.
        $out[]='DELETE FROM sqlite_sequence WHERE name IN (SELECT name FROM {{table:cal_seq}})';
        $out[]='INSERT INTO sqlite_sequence (name,seq) SELECT name,seq FROM {{table:cal_seq}}';
        foreach(['cal_e_old','cal_l_old','cal_c_old','cal_x_old','cal_seq','cal_guard'] as $table)$out[]='DROP TABLE {{table:'.$table.'}}';
        return $out;
    }
}
