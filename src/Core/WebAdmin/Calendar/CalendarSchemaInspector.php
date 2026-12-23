<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use App\Core\Database\MySqlServerCapabilities;
use App\Core\Database\SqlCheckExpressionCanonicalizer;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use PDO;

/** Read-only proof of the exact additive DDL, including empty-table constraints. */
final class CalendarSchemaInspector
{
    public function verify(PDO $pdo,MigrationScope $scope,string $driver,?array $expectedStatements=null): bool
    {
        foreach($expectedStatements??WebAdminCalendarMigrationProvider::statements($driver) as $sql) {
            if(!preg_match('/\ACREATE TABLE IF NOT EXISTS \{\{table:([a-z_]+)\}\} \(/',$sql,$match))continue;
            $suffix=$match[1];$table=$scope->quotedTable($suffix,$driver);
            $body=substr($sql,strpos($sql,'(')+1,strrpos($sql,')')-strpos($sql,'(')-1);
            $columns=[];$unique=[];$foreign=[];
            foreach($this->split($body) as $part) {
                if(preg_match('/\A([a-z_]+) ([A-Z]+(?:\([0-9]+\))?(?: UNSIGNED)?)/',$part,$column)) {
                    $name=$column[1];$type=$this->type($column[2]);$pk=str_contains($part,'PRIMARY KEY');
                    $columns[$name]=['type'=>$type,'required'=>str_contains($part,'NOT NULL')||$pk,'pk'=>$pk,'auto'=>str_contains($part,'AUTO_INCREMENT'),'ascii'=>str_contains($part,'COLLATE ascii_bin')];
                    if($pk)$unique[]=['PRIMARY',[$name]];
                    if(preg_match('/\bUNIQUE\b/',$part))$unique[]=['UNIQUE',[$name]];
                } elseif(preg_match('/\A(PRIMARY KEY|UNIQUE)\(([^)]+)\)/',$part,$key)) {
                    $unique[]=[$key[1]==='PRIMARY KEY'?'PRIMARY':'UNIQUE',explode(',',$key[2])];
                } elseif(preg_match('/\AFOREIGN KEY\(([^)]+)\) REFERENCES \{\{table:([a-z_]+)\}\}\(([^)]+)\) ON DELETE (RESTRICT|CASCADE)/',$part,$fk)) {
                    $foreign[]=[$fk[1],$scope->tableName($fk[2]),$fk[3],$fk[4]];
                }
            }
            $checks=$this->checks($body);
            if($driver==='sqlite') {
                $trigger=$pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger' AND tbl_name=:table");$trigger->execute(['table'=>$scope->tableName($suffix)]);if((int)$trigger->fetchColumn()!==0)return false;
                $actual=$pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC);
                if(array_column($actual,'name')!==array_keys($columns))return false;
                foreach($actual as $column) {
                    $expected=$columns[$column['name']];
                    if($this->type($column['type'])!==$expected['type'] || ((int)$column['notnull']===1||(int)$column['pk']>0)!==$expected['required'] || $column['dflt_value']!==null)return false;
                }
                $actualUnique=[];$primary=[];
                foreach($actual as $column)if((int)$column['pk']>0)$primary[(int)$column['pk']]=$column['name'];
                if($primary!==[]){ksort($primary);$actualUnique[]=['PRIMARY',array_values($primary)];}
                foreach($pdo->query('PRAGMA index_list('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $index) {
                    if(!(int)$index['unique']||$index['origin']==='pk')continue;
                    if((int)$index['partial']!==0)return false;
                    $actualUnique[]=['UNIQUE',array_column($pdo->query('PRAGMA index_info("'.str_replace('"','""',$index['name']).'")')->fetchAll(PDO::FETCH_ASSOC),'name')];
                }
                $actualForeign=[];
                foreach($pdo->query('PRAGMA foreign_key_list('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $fk)$actualForeign[]=[$fk['from'],$fk['table'],$fk['to'],strtoupper($fk['on_delete'])];
                $statement=$pdo->prepare('SELECT sql FROM sqlite_master WHERE type=\'table\' AND name=:table');$statement->execute(['table'=>$scope->tableName($suffix)]);
                $actualChecks=$this->checks((string)$statement->fetchColumn());
            } else {
                $trigger=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=:table');$trigger->execute(['table'=>$scope->tableName($suffix)]);if((int)$trigger->fetchColumn()!==0)return false;
                $actual=$pdo->query('SHOW FULL COLUMNS FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
                if(array_column($actual,'Field')!==array_keys($columns))return false;
                foreach($actual as $column) {
                    $expected=$columns[$column['Field']];
                    if($this->type($column['Type'])!==$expected['type'] || ($column['Null']==='NO')!==$expected['required'] || $column['Default']!==null
                        || str_contains(strtolower($column['Extra']),'auto_increment')!==$expected['auto'] || ($expected['ascii']&&$column['Collation']!=='ascii_bin'))return false;
                }
                $keys=[];
                foreach($pdo->query('SHOW INDEX FROM '.$table)->fetchAll(PDO::FETCH_ASSOC) as $index)if((int)$index['Non_unique']===0) {
                    if($index['Sub_part']!==null)return false;
                    $keys[$index['Key_name']][(int)$index['Seq_in_index']]=$index['Column_name'];
                }
                $actualUnique=[];foreach($keys as $name=>$parts){ksort($parts);$actualUnique[]=[$name==='PRIMARY'?'PRIMARY':'UNIQUE',array_values($parts)];}
                $fkQuery=$pdo->prepare('SELECT k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=:table AND k.REFERENCED_TABLE_NAME IS NOT NULL');
                $fkQuery->execute(['table'=>$scope->tableName($suffix)]);$actualForeign=[];
                foreach($fkQuery->fetchAll(PDO::FETCH_ASSOC) as $fk)$actualForeign[]=[$fk['COLUMN_NAME'],$fk['REFERENCED_TABLE_NAME'],$fk['REFERENCED_COLUMN_NAME'],strtoupper($fk['DELETE_RULE'])];
                $version=(string)$pdo->query('SELECT VERSION()')->fetchColumn();$maria=MySqlServerCapabilities::isMariaDb($version);
                $query=$pdo->prepare('SELECT cc.CHECK_CLAUSE,'.($maria?"'YES'":'tc.ENFORCED').' AS ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME '.($maria?'AND cc.TABLE_NAME=tc.TABLE_NAME ':'')."WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME=:table AND tc.CONSTRAINT_TYPE='CHECK'");
                $query->execute(['table'=>$scope->tableName($suffix)]);$actualChecks=[];
                foreach($query->fetchAll(PDO::FETCH_ASSOC) as $check){if(strtoupper($check['ENFORCED'])!=='YES')return false;$actualChecks[]=SqlCheckExpressionCanonicalizer::canonicalize($check['CHECK_CLAUSE']);}
                $engine=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table');$engine->execute(['table'=>$scope->tableName($suffix)]);if(strtolower((string)$engine->fetchColumn())!=='innodb')return false;
            }
            foreach([[$unique,$actualUnique],[$foreign,$actualForeign],[$checks,$actualChecks]] as [$expected,$actual]){sort($expected);sort($actual);if($expected!==$actual)return false;}
            $requiredIndex=match($suffix){'calendar_events'=>['status','series_ends_at','starts_at'],'calendar_except'=>['starts_at','ends_at','event_public_id'],default=>null};
            if($requiredIndex!==null){
                $found=false;
                if($driver==='sqlite')foreach($pdo->query('PRAGMA index_list('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $index){if((int)$index['partial']!==0|| (int)$index['unique']!==0)continue;$parts=array_column($pdo->query('PRAGMA index_info("'.str_replace('"','""',$index['name']).'")')->fetchAll(PDO::FETCH_ASSOC),'name');if($parts===$requiredIndex)$found=true;}
                else{$indexes=[];foreach($pdo->query('SHOW INDEX FROM '.$table)->fetchAll(PDO::FETCH_ASSOC)as$index)if((int)$index['Non_unique']===1&&$index['Sub_part']===null)$indexes[$index['Key_name']][(int)$index['Seq_in_index']]=$index['Column_name'];foreach($indexes as $parts){ksort($parts);if(array_values($parts)===$requiredIndex)$found=true;}}
                if(!$found)return false;
            }
        }
        return true;
    }
    private function type(string $type): string { $type=strtolower(trim($type));$type=preg_replace('/\binteger\b/','int',$type);return (string)preg_replace('/\b(tinyint|smallint|int|bigint)\([0-9]+\)/','$1',$type); }
    private function split(string $text): array
    {
        $parts=[];$start=0;$depth=0;$quote=null;
        for($i=0,$n=strlen($text);$i<$n;$i++) {
            $c=$text[$i];
            if($quote!==null){if($c===$quote){if(($text[$i+1]??null)===$quote)$i++;else$quote=null;}continue;}
            if($c==="'"||$c==='"'||$c==='`'){$quote=$c;continue;}
            if($c==='(')$depth++;elseif($c===')')$depth--;elseif($c===','&&$depth===0){$parts[]=trim(substr($text,$start,$i-$start));$start=$i+1;}
        }
        $parts[]=trim(substr($text,$start));return $parts;
    }
    private function checks(string $sql): array
    {
        $out=[];$offset=0;
        while(preg_match('/\bCHECK\s*\(/i',$sql,$match,PREG_OFFSET_CAPTURE,$offset)) {
            $start=$match[0][1]+strlen($match[0][0]);$depth=1;$quote=null;
            for($i=$start,$n=strlen($sql);$i<$n;$i++) {
                $c=$sql[$i];if($quote!==null){if($c===$quote){if(($sql[$i+1]??null)===$quote)$i++;else$quote=null;}continue;}
                if($c==="'"||$c==='"'||$c==='`'){$quote=$c;continue;}if($c==='(')$depth++;if($c===')'&&--$depth===0)break;
            }
            if($depth!==0)return ['invalid'];$out[]=SqlCheckExpressionCanonicalizer::canonicalize(substr($sql,$start,$i-$start));$offset=$i+1;
        }
        sort($out);return $out;
    }
}
