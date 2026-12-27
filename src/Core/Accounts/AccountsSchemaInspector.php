<?php
declare(strict_types=1);
namespace App\Core\Accounts;
use App\Core\Accounts\Persistence\AccountsTableNames;
use App\Core\Database\SqlCheckExpressionCanonicalizer;
use PDO;
use Throwable;

/** Read-only: never creates, adopts, repairs or populates a namespace. */
final class AccountsSchemaInspector
{
    private const COLUMNS=['accounts'=>['id'=>['text',false],'email_canonical'=>['text',false],'display_name'=>['text',false],'status'=>['text',false],'auth_version'=>['integer',false],'created_at'=>['integer',false],'updated_at'=>['integer',false]],'credentials'=>['account_id'=>['text',false],'password_hash'=>['text',true],'legacy_bcrypt'=>['integer',false],'password_set_at'=>['integer',true]],'external_links'=>['account_id'=>['text',false],'provider'=>['text',false],'external_id'=>['text',false],'source_fingerprint'=>['text',true],'admitted_at'=>['integer',false]],'permissions'=>['account_id'=>['text',false],'permission'=>['text',false]],'action_tokens'=>['token_hash'=>['text',false],'account_id'=>['text',false],'auth_version'=>['integer',false],'created_at'=>['integer',false],'expires_at'=>['integer',false],'consumed_at'=>['integer',true]],'sessions'=>['token_hash'=>['text',false],'account_id'=>['text',true],'csrf_hash'=>['text',false],'auth_version'=>['integer',true],'created_at'=>['integer',false],'last_seen_at'=>['integer',false],'idle_expires_at'=>['integer',false],'absolute_expires_at'=>['integer',false],'revoked_at'=>['integer',true]],'rate_limits'=>['bucket_hash'=>['text',false],'window_start'=>['integer',false],'attempts'=>['integer',false]]];
    private const MYSQL_COLUMNS=['accounts'=>['id'=>'char(36)','email_canonical'=>'varchar(254)','display_name'=>'varchar(240)','status'=>'varchar(16)','auth_version'=>'bigint unsigned','created_at'=>'bigint unsigned','updated_at'=>'bigint unsigned',],'credentials'=>['account_id'=>'char(36)','password_hash'=>'varchar(255)','legacy_bcrypt'=>'tinyint unsigned','password_set_at'=>'bigint unsigned',],'external_links'=>['account_id'=>'char(36)','provider'=>'varchar(64)','external_id'=>'varchar(190)','source_fingerprint'=>'char(64)','admitted_at'=>'bigint unsigned',],'permissions'=>['account_id'=>'char(36)','permission'=>'varchar(64)',],'action_tokens'=>['token_hash'=>'char(64)','account_id'=>'char(36)','auth_version'=>'bigint unsigned','created_at'=>'bigint unsigned','expires_at'=>'bigint unsigned','consumed_at'=>'bigint unsigned',],'sessions'=>['token_hash'=>'char(64)','account_id'=>'char(36)','csrf_hash'=>'char(64)','auth_version'=>'bigint unsigned','created_at'=>'bigint unsigned','last_seen_at'=>'bigint unsigned','idle_expires_at'=>'bigint unsigned','absolute_expires_at'=>'bigint unsigned','revoked_at'=>'bigint unsigned',],'rate_limits'=>['bucket_hash'=>'char(64)','window_start'=>'bigint unsigned','attempts'=>'int unsigned',],];
    private const PRIMARY=[
        'activation'=>['account_id'],
        'accounts'=>['id'],'credentials'=>['account_id'],'external_links'=>['provider','external_id'],
        'permissions'=>['account_id','permission'],'action_tokens'=>['token_hash'],'sessions'=>['token_hash'],'rate_limits'=>['bucket_hash']
    ];
    private const UNIQUE=['accounts'=>[['email_canonical']],'external_links'=>[['account_id','provider']]];
    private const CHECKS=[
        'activation'=>['c_acceptance'=>'(accepted_at IS NULL AND accepted_version IS NULL) OR (accepted_at IS NOT NULL AND accepted_version IS NOT NULL AND LENGTH(accepted_version) BETWEEN 1 AND 64)'],
        'external_links'=>['c_link_fingerprint'=>'source_fingerprint IS NULL OR LENGTH(source_fingerprint)=64'],
        'accounts'=>['c_account_status'=>"status IN ('pending','active','suspended')",'c_account_version'=>'auth_version > 0','c_account_uuid'=>'LENGTH(id) = 36','c_account_email'=>'email_canonical = LOWER(email_canonical)'],
        'credentials'=>['c_cred_legacy'=>'legacy_bcrypt IN (0,1)','c_cred_pair'=>'(password_hash IS NULL AND password_set_at IS NULL AND legacy_bcrypt=0) OR (password_hash IS NOT NULL AND password_set_at IS NOT NULL)'],
        'action_tokens'=>['c_token_expiry'=>'expires_at > created_at','c_token_hash'=>'LENGTH(token_hash)=64','c_token_version'=>'auth_version > 0'],
        'sessions'=>['c_session_expiry'=>'idle_expires_at > created_at AND absolute_expires_at >= idle_expires_at','c_session_hash'=>'LENGTH(token_hash)=64 AND LENGTH(csrf_hash)=64','c_session_shape'=>'(account_id IS NULL AND auth_version IS NULL) OR (account_id IS NOT NULL AND auth_version IS NOT NULL AND auth_version > 0)'],
        'rate_limits'=>['c_rate_attempts'=>'attempts >= 0','c_rate_hash'=>'LENGTH(bucket_hash)=64']
    ];
    private const ACTIVATION_COLUMNS = [
        'account_id' => ['text', false], 'admin_alias' => ['text', false],
        'accepted_at' => ['integer', true], 'accepted_version' => ['text', true], 'last_login_at' => ['integer', true]
    ];
    private const MYSQL_ACTIVATION_COLUMNS = [
        'account_id' => 'char(36)', 'admin_alias' => 'varchar(120)', 'accepted_at' => 'bigint unsigned',
        'accepted_version' => 'varchar(64)', 'last_login_at' => 'bigint unsigned'
    ];

    /** 0003 is independent of the legacy 0001 and 0002 postconditions. */
    public function isActivationReady(PDO $pdo, string $prefix = 'ls_accounts_'): bool
    {
        try {
            $names = new AccountsTableNames($pdo, $prefix);
            if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) return false;
            if ($names->driver() === 'sqlite') {
                if ((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1
                    || (int) $pdo->query('PRAGMA ignore_check_constraints')->fetchColumn() !== 0) return false;
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM sqlite_temp_master WHERE name=? OR tbl_name=?');
                $stmt->execute([$prefix.'activation', $prefix.'activation']);
                if ((int) $stmt->fetchColumn() !== 0) return false;
                $metadata = [];
            } else {
                $metadata = MySqlSchemaMetadata::readActivation($pdo, $names);
            }
            return $this->tableReady($pdo, $names, 'activation', self::ACTIVATION_COLUMNS, $metadata[$prefix.'activation'] ?? []);
        } catch (Throwable) {
            return false;
        }
    }

    public function isReady(PDO $pdo,string $prefix='ls_accounts_'):bool
    {
        try {
            return $this->inspectBase($pdo, new AccountsTableNames($pdo, $prefix), false) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /** @internal Validate 0001 and pass any remaining metadata to the 0002 inspector. */
    public function inspectBase(PDO $pdo, AccountsTableNames $names, bool $includeRoles): ?array
    {
        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            return null;
        }
        if ($names->driver() === 'sqlite' && ((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1
            || (int) $pdo->query('PRAGMA ignore_check_constraints')->fetchColumn() !== 0)) {
            return null;
        }
        $metadata = $names->driver() === 'mysql' ? MySqlSchemaMetadata::read($pdo, $names, $includeRoles) : [];
        foreach (self::COLUMNS as $table => $expected) {
            if (!$this->tableReady($pdo, $names, $table, $expected, $metadata[$names->prefix() . $table] ?? [])) {
                return null;
            }
        }
        return $metadata;
    }

    private function tableReady(PDO $pdo,AccountsTableNames $names,string $table,array $expected,array $metadata):bool
    {
        $full=$names->prefix().$table;$columns=[];$primary=[];$unique=[];$allIndexes=[];
        if($names->driver()==='sqlite'){
            foreach($pdo->query('PRAGMA table_info('.$names->table($table).')')->fetchAll(PDO::FETCH_ASSOC)as$row){
                $columns[$row['name']]=[strtolower($row['type']),!(bool)$row['notnull']];
                if((int)$row['pk']>0){$primary[(int)$row['pk']]=$row['name'];}
            }
            foreach($pdo->query('PRAGMA index_list('.$names->table($table).')')->fetchAll(PDO::FETCH_ASSOC)as$index){
                $safe='"'.str_replace('"','""',$index['name']).'"';
                $parts=array_column($pdo->query('PRAGMA index_info('.$safe.')')->fetchAll(PDO::FETCH_ASSOC),'name');
                $allIndexes[]=$parts;if((bool)$index['unique']){$unique[]=$parts;}
            }
            $stmt=$pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");$stmt->execute([$full]);$ddl=$stmt->fetchColumn();
            if(!is_string($ddl)||str_contains($ddl,'--')||str_contains($ddl,'/*')){return false;}
            preg_match_all('/\bCHECK\s*\(/i',$ddl,$checkCount);
            if(count($checkCount[0])!==count(self::CHECKS[$table]??[])){return false;}
            foreach(self::CHECKS[$table]??[]as$name=>$clause){
                $actual=$this->sqliteCheck($ddl,$names->prefix().$name);
                if ($actual === null || SqlCheckExpressionCanonicalizer::canonicalize($actual)
                    !== SqlCheckExpressionCanonicalizer::canonicalize($clause)) {
                    return false;
                }
            }
            $stmt=$pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger' AND tbl_name=?");$stmt->execute([$full]);if((int)$stmt->fetchColumn()!==0){return false;}
            $rows=$pdo->query('PRAGMA foreign_key_list('.$names->table($table).')')->fetchAll(PDO::FETCH_ASSOC);
            if(!$this->foreignKeysReady($table,$rows,$names->prefix().'accounts','table','from','to','on_delete')){return false;}
        }else{
            foreach($metadata['columns'] as $row){
                $type=in_array(strtolower($row['DATA_TYPE']),['bigint','int','tinyint'],true)?'integer':'text';
                $columns[$row['COLUMN_NAME']]=[$type,$row['IS_NULLABLE']==='YES'];
                $physical=preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/','$1',strtolower($row['COLUMN_TYPE']));
                $physicalColumns = $table === 'activation' ? self::MYSQL_ACTIVATION_COLUMNS : self::MYSQL_COLUMNS[$table];
                if($physical!==($physicalColumns[$row['COLUMN_NAME']]??null)){return false;}
                $wide = in_array($row['COLUMN_NAME'], ['display_name', 'admin_alias'], true);
                if($wide&&$row['CHARACTER_SET_NAME']!=='utf8mb4'){return false;}
                if($type==='text'&&!$wide
                    &&($row['CHARACTER_SET_NAME']!=='ascii'||$row['COLLATION_NAME']!=='ascii_bin')){return false;}
            }
            $primary = $metadata['primary'];
            $unique = $metadata['unique'];
            $allIndexes = $metadata['indexes'];
            if(!$this->foreignKeysReady($table,$metadata['foreign'],$names->prefix().'accounts','REFERENCED_TABLE_NAME','COLUMN_NAME','REFERENCED_COLUMN_NAME','DELETE_RULE')){return false;}
            $checks = $metadata['checks'];
            if(count($checks)!==count(self::CHECKS[$table]??[])){return false;}
            foreach(self::CHECKS[$table]??[]as$name=>$clause){
                $actual=$checks[$names->prefix().$name]??null;
                if (!is_string($actual)
                    || SqlCheckExpressionCanonicalizer::canonicalizeMySql($actual)
                    !== SqlCheckExpressionCanonicalizer::canonicalizeMySql($clause)) {
                    return false;
                }
            }
        }
        if($columns!==$expected){return false;}
        ksort($primary);if(array_values($primary)!==self::PRIMARY[$table]){return false;}
        foreach(self::UNIQUE[$table]??[]as$parts){if(!in_array($parts,$unique,true)){return false;}}
        $required=['action_tokens'=>['account_id','consumed_at'],'sessions'=>['account_id','revoked_at']][$table]??null;
        if($required!==null&&!in_array($required,$allIndexes,true)){return false;}
        return true;
    }
    private function sqliteCheck(string $ddl,string $name):?string
    {
        $pattern='/\bCONSTRAINT\s+["'.chr(96).']?'.preg_quote($name,'/').'["'.chr(96).']?\s+CHECK\s*\(/i';
        if(preg_match($pattern,$ddl,$match,PREG_OFFSET_CAPTURE)!==1){return null;}
        $start=$match[0][1]+strlen($match[0][0]);$depth=1;$quoted=false;
        for($i=$start;$i<strlen($ddl);$i++){
            $char=$ddl[$i];
            if($char==="'"){if($quoted&&($ddl[$i+1]??'')==="'"){$i++;continue;}$quoted=!$quoted;continue;}
            if($quoted){continue;}if($char==='('){$depth++;}elseif($char===')'&&--$depth===0){return substr($ddl,$start,$i-$start);}
        }
        return null;
    }
    private function foreignKeysReady(string $table,array $rows,string $target,string $tableKey,string $from,string $to,string $delete):bool
    {
        if(in_array($table,['accounts','rate_limits'],true)){return $rows===[];}
        return count($rows)===1&&$rows[0][$tableKey]===$target&&$rows[0][$from]==='account_id'&&$rows[0][$to]==='id'&&strtoupper($rows[0][$delete])==='CASCADE';
    }
}
