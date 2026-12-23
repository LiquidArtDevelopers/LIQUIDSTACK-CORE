<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use App\Core\Modules\Migrations\MigrationPostconditionVerifierInterface;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminMediaQuarantineMigrationPostconditionVerifier;
use PDO;
use Throwable;

final class CalendarMigrationVerifier implements MigrationPostconditionVerifierInterface
{
    public const TABLES=[
        'calendar_cats'=>['id','public_id','name','slug','color','payload_json','fingerprint','lock_version','created_at','updated_at'],
        'calendar_orgs'=>['id','public_id','name','slug','color','payload_json','fingerprint','lock_version','created_at','updated_at'],
        'calendar_venues'=>['id','public_id','name','slug','color','payload_json','fingerprint','lock_version','created_at','updated_at'],
        'calendar_events'=>['id','public_id','status','timezone','starts_at','ends_at','starts_local','ends_local','all_day','first_published_at','series_ends_at','organizer_id','venue_id','featured_media_id','payload_json','fingerprint','lock_version','created_at','updated_at'],
        'calendar_locales'=>['event_public_id','locale','slug','title','description'],
        'calendar_links'=>['event_public_id','category_public_id'],
        'calendar_except'=>['id','public_id','event_public_id','occurrence_key','action','starts_local','ends_local','starts_at','ends_at','fingerprint','lock_version','created_at','updated_at'],
    ];
    public function contractVersion(): string { return 'webadmin-calendar-v1'; }
    public function verify(PDO $pdo,MigrationScope $scope): bool { return $this->issueCodes($pdo,$scope)===[]; }
    public function issueCodes(PDO $pdo,MigrationScope $scope): array
    {
        return $this->issueCodesForSchema($pdo,$scope);
    }
    /** Shared seed/foreign-key proof; the default remains the immutable v1. */
    public function issueCodesForSchema(PDO $pdo,MigrationScope $scope,?array $expectedStatements=null): array
    {
        try {
            $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $issues=(new WebAdminMediaQuarantineMigrationPostconditionVerifier())->issueCodes($pdo,$scope);
            if(!(new CalendarSchemaInspector())->verify($pdo,$scope,$driver,$expectedStatements)) $issues[]='webadmin.calendar.schema_contract_invalid';
            foreach(self::TABLES as $table=>$expected) {
                $rows=$pdo->query($driver==='sqlite'?'PRAGMA table_info('.$scope->quotedTable($table,$driver).')':'SHOW COLUMNS FROM '.$scope->quotedTable($table,$driver))->fetchAll(PDO::FETCH_ASSOC);
                if(array_column($rows,$driver==='sqlite'?'name':'Field')!==$expected) $issues[]='webadmin.calendar.schema_invalid';
            }
            $rows=$pdo->query('SELECT code,module_id,label_key,is_delegable FROM '.$scope->quotedTable('capabilities',$driver)." WHERE code LIKE 'webadmin.calendar.%' ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
            $expected=[];
            foreach(['manage','publish','view'] as $cap) $expected[]=['code'=>'webadmin.calendar.'.$cap,'module_id'=>'webadmin','label_key'=>'webadmin.capabilities.calendar_'.$cap,'is_delegable'=>1];
            foreach($rows as &$row) $row['is_delegable']=(int)$row['is_delegable']; unset($row);
            if($rows!==$expected) $issues[]='webadmin.calendar.seed_invalid';
            $edges=$pdo->query('SELECT r.code AS role_code,c.code AS capability_code FROM '.$scope->quotedTable('roles',$driver).' r JOIN '.$scope->quotedTable('role_capabilities',$driver).' rc ON rc.role_id=r.id JOIN '.$scope->quotedTable('capabilities',$driver)." c ON c.id=rc.capability_id WHERE r.code IN ('system_superadmin','site_admin') AND c.code LIKE 'webadmin.calendar.%' ORDER BY r.code,c.code")->fetchAll(PDO::FETCH_ASSOC);
            $wanted=[]; foreach(['site_admin','system_superadmin'] as $role) foreach(['manage','publish','view'] as $cap) $wanted[]=['role_code'=>$role,'capability_code'=>'webadmin.calendar.'.$cap];
            if($edges!==$wanted) $issues[]='webadmin.calendar.roles_invalid';
            if($driver==='sqlite' && $pdo->query('PRAGMA foreign_key_check')->fetch()!==false) $issues[]='webadmin.calendar.foreign_keys_invalid';
            return array_values(array_unique($issues));
        }catch(Throwable){return ['webadmin.calendar.schema_unavailable'];}
    }
}
