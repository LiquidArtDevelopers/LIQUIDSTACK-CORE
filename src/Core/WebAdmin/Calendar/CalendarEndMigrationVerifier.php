<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use App\Core\Modules\Migrations\MigrationPostconditionVerifierInterface;
use App\Core\Modules\Migrations\MigrationResumptionVerifierInterface;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use App\Core\WebAdmin\Forms\FormsMigrationVerifier;
use PDO;
use Throwable;

final class CalendarEndMigrationVerifier implements MigrationPostconditionVerifierInterface, MigrationResumptionVerifierInterface
{
    public function contractVersion(): string { return 'webadmin-calendar-end-v2'; }
    public function preflightIssueCodes(PDO $pdo,MigrationScope $scope): array
    {
        try {
            $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if($driver==='mysql')return [];
            if($driver!=='sqlite')return ['migration.schema_driver_unsupported'];
            $version=(string)$pdo->query('SELECT sqlite_version()')->fetchColumn();
            if(!preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/',$version)||version_compare($version,'3.37.0','<'))return ['migration.sqlite_version_unsupported'];
            $known=['calendar_events'=>'ix_cal_window','calendar_locales'=>null,'calendar_links'=>null,'calendar_except'=>'ix_cal_move'];
            $query=$pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=:table");$present=0;
            foreach($known as $table=>$index) {
                $query->execute(['table'=>$scope->tableName($table)]);if($query->fetchColumn()===false)continue;$present++;
                foreach($pdo->query('PRAGMA index_list('.$scope->quotedTable($table,'sqlite').')')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if($row['origin']==='c' && ($index===null || $row['name']!==$scope->tableName($index)))return ['migration.schema_consumer_index_present'];
                }
            }
            if($present!==0&&$present!==count($known))return ['migration.schema_preflight_unavailable'];
            if($present===0)return []; // Fresh/legacy pre-Calendar, before 0006.
            $rebuilt=array_map(fn(string $table):string=>$scope->tableName($table),array_keys($known));
            $children=array_map(fn(string $table):string=>$scope->tableName($table),['calendar_locales','calendar_links','calendar_except']);
            foreach($pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
                foreach($pdo->query('PRAGMA foreign_key_list("'.str_replace('"','""',$table).'")')->fetchAll(PDO::FETCH_ASSOC) as $fk)
                    if(in_array($fk['table'],$rebuilt,true)&&!in_array($table,$children,true))return ['migration.schema_consumer_reference_present'];
            }
            return [];
        }catch(Throwable){return ['migration.schema_preflight_unavailable'];}
    }
    public function verify(PDO $pdo,MigrationScope $scope): bool { return $this->issueCodes($pdo,$scope)===[]; }
    public function issueCodes(PDO $pdo,MigrationScope $scope): array
    {
        try {
            $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $issues=(new FormsMigrationVerifier())->issueCodesForCalendarSchema($pdo,$scope,WebAdminCalendarEndMigrationProvider::schemaStatements($driver));
            if(!$this->dataValid($pdo,$scope,$driver))$issues[]='webadmin.calendar.end_data_invalid';
            return array_values(array_unique($issues));
        } catch(Throwable) { return ['webadmin.calendar.end_schema_unavailable']; }
    }
    /** Each table must match one whole known version, never an arbitrary mix. */
    public function canResume(PDO $pdo,MigrationScope $scope): bool
    {
        try {
            $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if($driver!=='mysql')return false;
            $old=WebAdminCalendarMigrationProvider::statements($driver);
            $new=WebAdminCalendarEndMigrationProvider::schemaStatements($driver);
            $inspector=new CalendarSchemaInspector();$expected=[];
            foreach(CalendarMigrationVerifier::TABLES as $suffix=>$unused) {
                $prefix='CREATE TABLE IF NOT EXISTS {{table:'.$suffix.'}}';
                $oldSql=array_values(array_filter($old,static fn(string $sql):bool=>str_starts_with($sql,$prefix)));
                $newSql=array_values(array_filter($new,static fn(string $sql):bool=>str_starts_with($sql,$prefix)));
                if($inspector->verify($pdo,$scope,$driver,$newSql))array_push($expected,...$newSql);
                elseif($inspector->verify($pdo,$scope,$driver,$oldSql))array_push($expected,...$oldSql);
                else return false;
            }
            return (new FormsMigrationVerifier())->issueCodesForCalendarSchema($pdo,$scope,$expected)===[] && $this->dataValid($pdo,$scope,$driver);
        } catch(Throwable) { return false; }
    }
    private function dataValid(PDO $pdo,MigrationScope $scope,string $driver): bool
    {
        $events=$scope->quotedTable('calendar_events',$driver);$exceptions=$scope->quotedTable('calendar_except',$driver);
        // The table CHECK proves interval order and paired NULLs. This joined
        // proof additionally protects all-day exceptions, which cannot be
        // expressed by a row CHECK referencing their parent.
        $query='SELECT COUNT(*) FROM '.$exceptions.' x JOIN '.$events." e ON e.public_id=x.event_public_id WHERE x.action='move' AND e.all_day=1 AND (x.ends_at IS NULL OR x.ends_local IS NULL OR x.ends_at<=x.starts_at OR x.ends_local<=x.starts_local OR SUBSTR(x.starts_local,12,5)<>'00:00' OR SUBSTR(x.ends_local,12,5)<>'00:00')";
        if((int)$pdo->query($query)->fetchColumn()!==0)return false;
        return (int)$pdo->query('SELECT COUNT(*) FROM '.$events." WHERE all_day=1 AND (ends_at IS NULL OR ends_local IS NULL OR ends_at<=starts_at OR ends_local<=starts_local OR SUBSTR(starts_local,12,5)<>'00:00' OR SUBSTR(ends_local,12,5)<>'00:00')")->fetchColumn()===0;
    }
}
