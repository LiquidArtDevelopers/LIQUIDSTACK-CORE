<?php
declare(strict_types=1);
namespace App\Core\Accounts;
use App\Core\Accounts\Persistence\AccountsTableNames;
use App\Core\Database\SqlCheckExpressionCanonicalizer;
use PDO;
use Throwable;

/** Read-only 0002 gate. A partially present extension never falls back to 0001. */
final class RoleSchemaInspector
{
    private const FIELDS=['roles'=>['code'=>'text','label'=>'text','revision'=>'integer','created_at'=>'integer','updated_at'=>'integer'],'role_permissions'=>['role_code'=>'text','permission'=>'text'],'account_roles'=>['account_id'=>'text','role_code'=>'text'],'profiles'=>['account_id'=>'text','namespace'=>'text','data_json'=>'text','revision'=>'integer','updated_at'=>'integer']];
    private const MYSQL=['roles'=>['code'=>'varchar(64)','label'=>'varchar(120)','revision'=>'bigint unsigned','created_at'=>'bigint unsigned','updated_at'=>'bigint unsigned'],'role_permissions'=>['role_code'=>'varchar(64)','permission'=>'varchar(64)'],'account_roles'=>['account_id'=>'char(36)','role_code'=>'varchar(64)'],'profiles'=>['account_id'=>'char(36)','namespace'=>'varchar(64)','data_json'=>'longtext','revision'=>'bigint unsigned','updated_at'=>'bigint unsigned']];
    private const PRIMARY=['roles'=>['code'],'role_permissions'=>['role_code','permission'],'account_roles'=>['account_id','role_code'],'profiles'=>['account_id','namespace']];
    private const CHECKS=[
        'roles'=>['c_role_revision'=>'revision > 0','c_role_code'=>'LENGTH(code) BETWEEN 1 AND 64 AND code=LOWER(code)'],
        'role_permissions'=>['c_rp_permission'=>"permission=LOWER(permission) AND permission NOT LIKE 'webadmin.%'"],
        'profiles'=>['c_profile_revision'=>'revision > 0','c_profile_json'=>'JSON_VALID(data_json)']
    ];
    public function hasAny(PDO $pdo,string $prefix='ls_accounts_'):bool
    {
        $names=new AccountsTableNames($pdo,$prefix);$wanted=array_map(static fn(string $name):string=>$prefix.$name,AccountsTableNames::OPTIONAL_TABLES);
        $placeholders=implode(',',array_fill(0,count($wanted),'?'));
        $sql=$names->driver()==='sqlite'
            ?'SELECT COUNT(*) FROM (SELECT name FROM sqlite_master UNION ALL SELECT name FROM sqlite_temp_master) WHERE name IN ('.$placeholders.')'
            :'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$placeholders.')';
        $stmt=$pdo->prepare($sql);$stmt->execute($wanted);return (int)$stmt->fetchColumn()>0;
    }
    public function isReady(PDO $pdo,string $prefix='ls_accounts_'):bool
    {
        try{
            $names = new AccountsTableNames($pdo, $prefix);
            $metadata = (new AccountsSchemaInspector())->inspectBase($pdo, $names, true);
            if ($metadata === null) {
                return false;
            }
            foreach (self::FIELDS as $table => $fields) {
                if (!$this->tableReady($pdo, $names, $table, $fields, $metadata[$prefix . $table] ?? [])) {
                    return false;
                }
            }
            return true;
        }catch(Throwable){return false;}
    }
    private function tableReady(PDO $pdo,AccountsTableNames $names,string $table,array $fields,array $metadata):bool
    {
        $full=$names->prefix().$table;$actual=[];$primary=[];$indexes=[];$checks=[];$expected=self::CHECKS[$table]??[];
        if($table==='profiles'){$expected['c_profile_size']=$names->driver()==='sqlite'?'LENGTH(CAST(data_json AS BLOB))<=65536':'LENGTH(data_json)<=65536';}
        if($names->driver()==='sqlite'){
            foreach($pdo->query('PRAGMA table_info('.$names->table($table).')')->fetchAll(PDO::FETCH_ASSOC)as$row){
                if(!(bool)$row['notnull']){return false;}$actual[$row['name']]=strtolower($row['type']);if((int)$row['pk']>0){$primary[(int)$row['pk']]=$row['name'];}
            }
            $stmt=$pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");$stmt->execute([$full]);$ddl=$stmt->fetchColumn();
            if(!is_string($ddl)||str_contains($ddl,'--')||str_contains($ddl,'/*')){return false;}
            preg_match_all('/\bCHECK\s*\(/i',$ddl,$matches);if(count($matches[0])!==count($expected)){return false;}
            foreach ($expected as $name => $clause) {
                $actualClause = $this->sqliteCheck($ddl, $names->prefix() . $name);
                if ($actualClause === null || SqlCheckExpressionCanonicalizer::canonicalize($actualClause)
                    !== SqlCheckExpressionCanonicalizer::canonicalize($clause)) {
                    return false;
                }
            }
            $foreign=$pdo->query('PRAGMA foreign_key_list('.$names->table($table).')')->fetchAll(PDO::FETCH_ASSOC);
            $links=array_map(static fn(array $r):array=>[$r['from'],$r['table'],$r['to'],strtoupper($r['on_delete'])],$foreign);
            foreach($pdo->query('PRAGMA index_list('.$names->table($table).')')->fetchAll(PDO::FETCH_ASSOC)as$index){
                $quoted='"'.str_replace('"','""',$index['name']).'"';$indexes[]=array_column($pdo->query('PRAGMA index_info('.$quoted.')')->fetchAll(PDO::FETCH_ASSOC),'name');
            }
            $stmt=$pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger' AND tbl_name=?");$stmt->execute([$full]);if((int)$stmt->fetchColumn()!==0){return false;}
        }else{
            foreach($metadata['columns'] as $row){
                $type=preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE']));
                if($row['IS_NULLABLE']!=='NO'||$type!==(self::MYSQL[$table][$row['COLUMN_NAME']]??null)){return false;}
                $actual[$row['COLUMN_NAME']]=str_starts_with($type,'bigint')?'integer':'text';
                if($actual[$row['COLUMN_NAME']]==='text'){
                    $wide=in_array($row['COLUMN_NAME'],['label','data_json'],true);
                    if($row['CHARACTER_SET_NAME']!==($wide?'utf8mb4':'ascii')||(!$wide&&$row['COLLATION_NAME']!=='ascii_bin')){return false;}
                }
            }
            $primary = $metadata['primary'];
            $indexes = $metadata['indexes'];
            $links=array_map(static fn(array $r):array=>[$r['COLUMN_NAME'],$r['REFERENCED_TABLE_NAME'],$r['REFERENCED_COLUMN_NAME'],strtoupper($r['DELETE_RULE'])],$metadata['foreign']);
            $checks = $metadata['checks'];
            if(count($checks)!==count($expected)){return false;}
            foreach ($expected as $name => $clause) {
                $found = $checks[$names->prefix() . $name] ?? null;
                if (!is_string($found)) {
                    return false;
                }
                // MySQL 8 serializes NOT LIKE as NOT((... LIKE ...)).
                // Match only the complete equivalent Accounts exclusion.
                if ($name === 'c_rp_permission' && $this->equivalentMySql(
                    $found,
                    "permission=LOWER(permission) AND NOT((permission LIKE 'webadmin.%'))"
                )) {
                    continue;
                }
                if (!$this->equivalentMySql($found, $clause)) {
                    return false;
                }
            }
        }
        ksort($primary);if($actual!==$fields||array_values($primary)!==self::PRIMARY[$table]){return false;}
        if($table==='account_roles'&&!in_array(['role_code'],$indexes,true)){return false;}
        $expectedLinks=match($table){
            'roles'=>[],
            'role_permissions'=>[['role_code',$names->prefix().'roles','code','CASCADE']],
            'account_roles'=>[['account_id',$names->prefix().'accounts','id','CASCADE'],['role_code',$names->prefix().'roles','code','RESTRICT']],
            'profiles'=>[['account_id',$names->prefix().'accounts','id','CASCADE']]
        };
        sort($links);sort($expectedLinks);return $links===$expectedLinks;
    }
    private function equivalentMySql(string $actual, string $expected): bool
    {
        return SqlCheckExpressionCanonicalizer::canonicalizeMySql($actual)
            === SqlCheckExpressionCanonicalizer::canonicalizeMySql($expected);
    }
    private function sqliteCheck(string $ddl,string $name):?string
    {
        $pattern='/\bCONSTRAINT\s+["'.chr(96).']?'.preg_quote($name,'/').'["'.chr(96).']?\s+CHECK\s*\(/i';
        if(preg_match($pattern,$ddl,$match,PREG_OFFSET_CAPTURE)!==1){return null;}
        $start=$match[0][1]+strlen($match[0][0]);$depth=1;$quoted=false;
        for($i=$start;$i<strlen($ddl);$i++){
            $char=$ddl[$i];if($char==="'"){if($quoted&&($ddl[$i+1]??'')==="'"){$i++;continue;}$quoted=!$quoted;continue;}
            if($quoted){continue;}if($char==='('){$depth++;}elseif($char===')'&&--$depth===0){return substr($ddl,$start,$i-$start);}
        }
        return null;
    }
}
