<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms;

use App\Core\Modules\Migrations\MigrationPostconditionVerifierInterface;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\WebAdmin\Calendar\CalendarMigrationVerifier;
use PDO;
use Throwable;

final class FormsMigrationVerifier implements MigrationPostconditionVerifierInterface
{
    public const TABLES=['forms_defs'=>['form_key','draft_json','published_json','lock_version','published_revision','created_at','updated_at','updated_by'],'forms_revs'=>['form_key','revision','definition_json','fingerprint','published_at','published_by']];
    public function contractVersion(): string { return 'webadmin-forms-v1'; }
    public function verify(PDO $pdo,MigrationScope $scope): bool { return $this->issueCodes($pdo,$scope)===[]; }
    public function issueCodes(PDO $pdo,MigrationScope $scope): array
    {
        return $this->issueCodesForCalendarSchema($pdo,$scope);
    }
    /** Default stays v1; an explicit superseder proves the exact newer prerequisite. */
    public function issueCodesForCalendarSchema(PDO $pdo,MigrationScope $scope,?array $calendarStatements=null): array
    {
        try {
            $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);$issues=(new CalendarMigrationVerifier())->issueCodesForSchema($pdo,$scope,$calendarStatements);
            if(!(new FormsSchemaInspector())->verify($pdo,$scope,$driver))$issues[]='webadmin.forms.schema_contract_invalid';
            foreach(self::TABLES as $suffix=>$expected){$rows=$pdo->query($driver==='sqlite'?'PRAGMA table_info('.$scope->quotedTable($suffix,$driver).')':'SHOW COLUMNS FROM '.$scope->quotedTable($suffix,$driver))->fetchAll(PDO::FETCH_ASSOC);if(array_column($rows,$driver==='sqlite'?'name':'Field')!==$expected)$issues[]='webadmin.forms.schema_invalid';}
            $keys=$pdo->query($driver==='sqlite'?'PRAGMA table_info('.$scope->quotedTable('forms_revs',$driver).')':'SHOW KEYS FROM '.$scope->quotedTable('forms_revs',$driver)." WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
            if($driver==='sqlite'){$primary=[];foreach($keys as $column)if((int)$column['pk']>0)$primary[(int)$column['pk']]=$column['name'];ksort($primary);if(array_values($primary)!==['form_key','revision'])$issues[]='webadmin.forms.primary_invalid';}
            elseif(array_column($keys,'Column_name')!==['form_key','revision'])$issues[]='webadmin.forms.primary_invalid';
            $rows=$pdo->query('SELECT code,module_id,label_key,is_delegable FROM '.$scope->quotedTable('capabilities',$driver)." WHERE code LIKE 'webadmin.forms.%' ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);$wanted=[];foreach(['manage','publish','view'] as $cap)$wanted[]=['code'=>'webadmin.forms.'.$cap,'module_id'=>'webadmin','label_key'=>'webadmin.capabilities.forms_'.$cap,'is_delegable'=>1];foreach($rows as &$row)$row['is_delegable']=(int)$row['is_delegable'];unset($row);if($rows!==$wanted)$issues[]='webadmin.forms.seed_invalid';
            if($driver==='sqlite'){
                $fks=$pdo->query('PRAGMA foreign_key_list('.$scope->quotedTable('forms_revs',$driver).')')->fetchAll(PDO::FETCH_ASSOC);if(count($fks)!==1||$fks[0]['from']!=='form_key'||$fks[0]['to']!=='form_key'||$fks[0]['table']!==$scope->tableName('forms_defs')||$fks[0]['on_delete']!=='RESTRICT')$issues[]='webadmin.forms.foreign_keys_invalid';
                if($pdo->query('PRAGMA foreign_key_check')->fetch()!==false)$issues[]='webadmin.forms.foreign_keys_invalid';
            }else{
                $q=$pdo->prepare('SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table AND REFERENCED_TABLE_NAME IS NOT NULL');$q->execute(['table'=>$scope->tableName('forms_revs')]);$fks=$q->fetchAll(PDO::FETCH_ASSOC);if(count($fks)!==1||$fks[0]['COLUMN_NAME']!=='form_key'||$fks[0]['REFERENCED_TABLE_NAME']!==$scope->tableName('forms_defs')||$fks[0]['REFERENCED_COLUMN_NAME']!=='form_key')$issues[]='webadmin.forms.foreign_keys_invalid';
            }
            return array_values(array_unique($issues));
        }catch(Throwable){return ['webadmin.forms.schema_unavailable'];}
    }
}
