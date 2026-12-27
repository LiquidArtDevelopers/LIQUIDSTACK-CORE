<?php
declare(strict_types=1);
namespace App\Core\Accounts\Persistence;

use App\Core\Accounts\Domain\Admission;
use App\Core\Accounts\Domain\AcceptanceRequired;
use App\Core\Accounts\Domain\AdmissionConflict;
use App\Core\Accounts\Domain\AccountsStorageException;
use App\Core\Accounts\Domain\InvalidActionToken;
use App\Core\Accounts\Domain\InvalidCredentials;
use App\Core\Accounts\Domain\RateLimitExceeded;
use App\Core\Accounts\Domain\InvalidCsrf;
use App\Core\Accounts\Support\Clock;
use App\Core\Accounts\Domain\RolesUnavailable;
use App\Core\Accounts\RoleSchemaInspector;
use App\Core\Accounts\Support\AccountsTransaction;
use PDO;
use PDOException;
use Throwable;

/** PDO boundary. Values are bound; no environment or provider I/O lives here. */
final class AccountsRepository
{
    private AccountsTableNames $tables;
    private AccountsActivation $activation;
    private bool $rolesReady = false;
    public function __construct(private readonly PDO $pdo, string $prefix = 'ls_accounts_')
    {
        $this->tables = new AccountsTableNames($pdo, $prefix);
        $this->activation = new AccountsActivation($pdo, $this->tables);
        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || ($this->tables->driver() === 'mysql' && $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES))
            || ($this->tables->driver() === 'sqlite' && (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1)) {
            throw new AccountsStorageException();
        }
    }
    /** Opt-in startup gate, reused only by this repository for this request. */
    public function requireActivationSchema(): void
    {
        $this->activation->requireSchema();
    }

    /** Require 0002 at startup and reuse only its schema verdict in this request. */
    public static function withRoles(PDO $pdo, string $prefix = 'ls_accounts_'): self
    {
        $repository = new self($pdo, $prefix);
        $repository->requireRolesSchema();
        return $repository;
    }

    private function requireRolesSchema(): void
    {
        if (!(new RoleSchemaInspector())->isReady($this->pdo, $this->tables->prefix())) {
            throw new RolesUnavailable();
        }
        $this->rolesReady = true;
    }

    private function t(string $name): string { return $this->tables->table($name); }
    private function lock(): string { return $this->tables->driver() === 'mysql' ? ' FOR UPDATE' : ''; }
    private function query(string $sql, array $parameters = []): \PDOStatement
    {
        try { $stmt=$this->pdo->prepare($sql); $stmt->execute($parameters); return $stmt; }
        catch (PDOException $e) { throw $e; }
    }
    private function one(string $sql,array $parameters=[]): ?array
    {
        try { $row=$this->query($sql,$parameters)->fetch(PDO::FETCH_ASSOC); return $row===false?null:$row; }
        catch(PDOException){throw new AccountsStorageException();}
    }
    /** No callback may perform mail/API I/O: transactions may retry deadlocks. */
    private function transaction(callable $operation): mixed
    {
        if($this->pdo->inTransaction()){throw new AccountsStorageException();}
        for($attempt=0;$attempt<3;$attempt++){
            $started=false;
            try{
                if($this->tables->driver()==='sqlite'){$this->pdo->exec('BEGIN IMMEDIATE');}
                else{$this->pdo->beginTransaction();}
                $started=true;
                $result=$operation();
                if($this->tables->driver()==='sqlite'){$this->pdo->exec('COMMIT');}
                else{$this->pdo->commit();}
                return $result;
            }catch(Throwable $e){
                try{if($started&&$this->tables->driver()==='sqlite'){$this->pdo->exec('ROLLBACK');}elseif($started&&$this->pdo->inTransaction()){$this->pdo->rollBack();}}catch(Throwable){}
                $retry=$e instanceof PDOException && (in_array((string)$e->getCode(),['40001','HY000'],true))
                    && (in_array((int)($e->errorInfo[1]??0),[5,6,1205,1213],true));
                if($retry && $attempt<2){continue;}
                if($e instanceof PDOException){throw new AccountsStorageException();}
                throw $e;
            }
        }
        throw new AccountsStorageException();
    }
    public function credentialByEmail(string $email): ?array
    {
        return $this->one('SELECT a.*,c.password_hash,c.legacy_bcrypt FROM '.$this->t('accounts').' a JOIN '.$this->t('credentials').' c ON c.account_id=a.id WHERE a.email_canonical=?',[$email]);
    }
    public function account(string $id): ?array
    {
        return $this->one('SELECT * FROM '.$this->t('accounts').' WHERE id=?',[$id]);
    }
    public function accountByExternalIdentity(string $provider,string $subject):?array
    {
        return $this->one('SELECT a.* FROM '.$this->t('accounts').' a JOIN '.$this->t('external_links').' e ON e.account_id=a.id WHERE e.provider=? AND e.external_id=?',[$provider,$subject]);
    }
    public function permissions(string $id): array
    {
        try{
            if($this->hasRolesSchema()){
                return $this->query('SELECT permission FROM '.$this->t('permissions').' WHERE account_id=? UNION SELECT p.permission FROM '.$this->t('role_permissions').' p JOIN '.$this->t('account_roles').' a ON a.role_code=p.role_code WHERE a.account_id=? ORDER BY permission',[$id,$id])->fetchAll(PDO::FETCH_COLUMN);
            }
            return $this->query('SELECT permission FROM '.$this->t('permissions').' WHERE account_id=? ORDER BY permission',[$id])->fetchAll(PDO::FETCH_COLUMN);
        }
        catch(PDOException){throw new AccountsStorageException();}
    }
    private function hasRolesSchema():bool
    {
        if($this->rolesReady===true){return true;}
        if (!(new RoleSchemaInspector())->hasAny($this->pdo, $this->tables->prefix())) {
            return false;
        }
        $this->requireRolesSchema();
        return true;
    }
    public function roleCodes(string $id):array
    {
        try{return $this->hasRolesSchema()?$this->query('SELECT role_code FROM '.$this->t('account_roles').' WHERE account_id=? ORDER BY role_code',[$id])->fetchAll(PDO::FETCH_COLUMN):[];}
        catch(PDOException){throw new AccountsStorageException();}
    }
    /** Explicit provisioning port; empty permissions never imply portal admission. */
    public function provision(string $id,string $email,string $displayName,?string $passwordHash,array $permissions,int $now,?Admission $admission=null,bool $legacyBcrypt=false): array
    {
        return $this->transaction(fn()=>$this->provisionRow($id,$email,$displayName,$passwordHash,$permissions,$now,$admission,$legacyBcrypt));
    }
    private function provisionRow(string $id,string $email,string $displayName,?string $passwordHash,array $permissions,int $now,?Admission $admission,bool $legacyBcrypt):array
    {
            $existing=$this->query('SELECT * FROM '.$this->t('accounts').' WHERE email_canonical=?'.$this->lock(),[$email])->fetch(PDO::FETCH_ASSOC);
            if($existing!==false){return $existing;}
            $roles=$admission?->roles()??[];sort($roles);
            if($roles!==[]){
                if(!$this->hasRolesSchema()){throw new \App\Core\Accounts\Domain\RolesUnavailable();}
                foreach($roles as$code){if($this->query('SELECT code FROM '.$this->t('roles').' WHERE code=?'.$this->lock(),[$code])->fetchColumn()===false){throw new \App\Core\Accounts\Domain\RoleConflict();}}
            }
            if($admission!==null){
                $link=$this->query('SELECT account_id FROM '.$this->t('external_links').' WHERE provider=? AND external_id=?'.$this->lock(),[$admission->provider(),$admission->externalId()])->fetchColumn();
                if($link!==false){throw new AdmissionConflict();}
            }
            $this->query('INSERT INTO '.$this->t('accounts').' (id,email_canonical,display_name,status,auth_version,created_at,updated_at) VALUES (?,?,?,?,1,?,?)',[$id,$email,$displayName,$passwordHash===null?'pending':'active',$now,$now]);
            $this->query('INSERT INTO '.$this->t('credentials').' (account_id,password_hash,legacy_bcrypt,password_set_at) VALUES (?,?,?,?)',[$id,$passwordHash,$legacyBcrypt?1:0,$passwordHash===null?null:$now]);
            foreach(array_unique($permissions)as$permission){
                if(!is_string($permission)||preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/',$permission)!==1||str_starts_with($permission,'webadmin.')){throw new AdmissionConflict();}
                $this->query('INSERT INTO '.$this->t('permissions').' (account_id,permission) VALUES (?,?)',[$id,$permission]);
            }
            if($admission!==null){$this->query('INSERT INTO '.$this->t('external_links').' (account_id,provider,external_id,admitted_at) VALUES (?,?,?,?)',[$id,$admission->provider(),$admission->externalId(),$now]);}
            foreach($roles as$code){$this->query('INSERT INTO '.$this->t('account_roles').' (account_id,role_code) VALUES (?,?)',[$id,$code]);}
            return $this->query('SELECT * FROM '.$this->t('accounts').' WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    }
    public function insertSession(array $session): void
    {
        try{$this->query('INSERT INTO '.$this->t('sessions').' (token_hash,account_id,csrf_hash,auth_version,created_at,last_seen_at,idle_expires_at,absolute_expires_at,revoked_at) VALUES (?,?,?,?,?,?,?,?,NULL)',[$session['token_hash'],$session['account_id'],$session['csrf_hash'],$session['auth_version'],$session['created_at'],$session['last_seen_at'],$session['idle_expires_at'],$session['absolute_expires_at']]);}
        catch(PDOException){throw new AccountsStorageException();}
    }
    public function session(string $hash): ?array
    {
        return $this->one('SELECT * FROM '.$this->t('sessions').' WHERE token_hash=?',[$hash]);
    }
    public function touchSession(string $hash,int $now,int $idle):void
    {
        try{$this->query('UPDATE '.$this->t('sessions').' SET last_seen_at=?,idle_expires_at=CASE WHEN absolute_expires_at<? THEN absolute_expires_at ELSE ? END WHERE token_hash=? AND revoked_at IS NULL AND idle_expires_at>? AND absolute_expires_at>?',[$now,$idle,$idle,$hash,$now,$now]);}
        catch(PDOException){throw new AccountsStorageException();}
    }
    public function revokeSession(string $hash,int $now):void
    {
        try{$this->query('UPDATE '.$this->t('sessions').' SET revoked_at=? WHERE token_hash=? AND revoked_at IS NULL',[$now,$hash]);}
        catch(PDOException){throw new AccountsStorageException();}
    }
    public function establishSession(string $accountId,string $expectedHash,string $preauthHash,?string $rehash,array $session,int $now):void
    {
        $this->establishAuthenticatedSession($accountId,(int)$session['auth_version'],$preauthHash,$session,$now,$expectedHash,$rehash);
    }
    /**
     * Compare-and-set session issuer. External authentication requires an
     * explicit subject link, checked again under the account lock. A linked
     * pending identity may activate after that proof; no permission is added.
     */
    public function establishAuthenticatedSession(string $accountId,int $expectedAuthVersion,string $preauthHash,array $session,int $now,?string $expectedHash=null,?string $rehash=null,?array $externalBinding=null,bool $trackActivation=false):void
    {
        $this->transaction(function()use($accountId,$expectedAuthVersion,$expectedHash,$preauthHash,$rehash,$session,$now,$externalBinding,$trackActivation){
            $account=$this->query('SELECT * FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(),[$accountId])->fetch(PDO::FETCH_ASSOC);
            if(!$account||$account['status']==='suspended'||($trackActivation && $account['status'] !== 'active')||(int)$account['auth_version']!==$expectedAuthVersion
                ||$session['account_id']!==$accountId||(int)$session['auth_version']!==$expectedAuthVersion){throw new InvalidCredentials();}
            if($externalBinding!==null){
                if($expectedHash!==null||$rehash!==null||!is_string($externalBinding['provider']??null)||!is_string($externalBinding['subject']??null)){throw new InvalidCredentials();}
                $linked=$this->query('SELECT account_id FROM '.$this->t('external_links').' WHERE account_id=? AND provider=? AND external_id=?'.$this->lock(),[$accountId,$externalBinding['provider'],$externalBinding['subject']])->fetchColumn();
                if($linked!==$accountId){throw new InvalidCredentials();}
            }else{
                $credential=$this->query('SELECT password_hash FROM '.$this->t('credentials').' WHERE account_id=?'.$this->lock(),[$accountId])->fetchColumn();
                if($expectedHash===null||$account['status']!=='active'||!is_string($credential)||!hash_equals($expectedHash,$credential)){throw new InvalidCredentials();}
            }
            $changed=$this->query('UPDATE '.$this->t('sessions').' SET revoked_at=? WHERE token_hash=? AND account_id IS NULL AND revoked_at IS NULL AND idle_expires_at>? AND absolute_expires_at>?',[$now,$preauthHash,$now,$now])->rowCount();
            if($changed!==1){throw new InvalidCredentials();}
            // An automatic cost upgrade is not a user password change.
            if($rehash!==null&&$this->query('UPDATE '.$this->t('credentials').' SET password_hash=?,legacy_bcrypt=0 WHERE account_id=?',[$rehash,$accountId])->rowCount()!==1){throw new InvalidCredentials();}
            if($externalBinding!==null&&$account['status']==='pending'){
                $this->query("UPDATE ".$this->t('accounts')." SET status='active',updated_at=? WHERE id=?",[$now,$accountId]);
            }
            $this->insertSession($session);
            if ($trackActivation) $this->activation->recordLogin($accountId, $now);
        });
    }
    public function issueReset(string $accountId,string $hash,int $now,int $expires): bool
    {
        return $this->transaction(function()use($accountId,$hash,$now,$expires){
            $account=$this->query('SELECT * FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(),[$accountId])->fetch(PDO::FETCH_ASSOC);
            if(!$account||$account['status']==='suspended'){return false;}
            $this->replaceAction($account, $hash, $now, $expires);
            return true;
        });
    }
    /** Inviting an existing pending account never adds or replaces its grants. */
    public function issueInvitation(string $newId, string $email, array $permissions, string $bucket, string $hash, int $now, int $expires, callable $guard, string $alias = '', bool $trackActivation = false): array
    {
        $transaction = new AccountsTransaction($this->pdo, $this->tables->prefix());
        return $transaction->run(function () use ($newId, $email, $permissions, $bucket, $hash, $now, $expires, $alias, $trackActivation) {
            if ($trackActivation) $this->activation->requireSchema();
            if (!$this->reserveAttemptRow($bucket, 5, 3600, $now)) throw new RateLimitExceeded();
            $account = $this->provisionRow($newId, $email, '', null, $permissions, $now, null, false);
            if ($account['status'] !== 'pending') throw new AdmissionConflict();
            if ($account['id'] === $newId && $alias !== '') $this->activation->setAlias($newId, $alias);
            $this->replaceAction($account, $hash, $now, $expires);
            return $account;
        }, $guard);
    }

    /** The caller holds the account lock until both statements have committed. */
    private function replaceAction(array $account, string $hash, int $now, int $expires): void
    {
        $this->query('UPDATE '.$this->t('action_tokens').' SET consumed_at=? WHERE account_id=? AND consumed_at IS NULL',[$now,$account['id']]);
        $this->query('INSERT INTO '.$this->t('action_tokens').' (token_hash,account_id,auth_version,created_at,expires_at,consumed_at) VALUES (?,?,?,?,?,NULL)',[$hash,$account['id'],$account['auth_version'],$now,$expires]);
    }
    public function action(string $hash): ?array
    {
        return $this->one('SELECT t.*,a.status,a.auth_version AS current_auth_version FROM '.$this->t('action_tokens').' t JOIN '.$this->t('accounts').' a ON a.id=t.account_id WHERE t.token_hash=?',[$hash]);
    }
    public function revokeAction(string $hash,int $now):void
    {
        try{$this->query('UPDATE '.$this->t('action_tokens').' SET consumed_at=? WHERE token_hash=? AND consumed_at IS NULL',[$now,$hash]);}
        catch(PDOException){throw new AccountsStorageException();}
    }
    /** Recheck the proof and the originating session under the account lock after hashing. */
    public function changePassword(
        string $accountId,
        int $version,
        #[\SensitiveParameter] string $expectedHash,
        #[\SensitiveParameter] string $sessionHash,
        #[\SensitiveParameter] string $csrfHash,
        #[\SensitiveParameter] string $passwordHash,
        Clock $clock
    ): void {
        $this->transaction(function () use ($accountId, $version, $expectedHash, $sessionHash, $csrfHash, $passwordHash, $clock) {
            $account = $this->query('SELECT status,auth_version FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(), [$accountId])->fetch(PDO::FETCH_ASSOC);
            if (!$account || $account['status'] !== 'active' || (int)$account['auth_version'] !== $version) {
                throw new InvalidCsrf();
            }
            $hash = $this->query('SELECT password_hash FROM '.$this->t('credentials').' WHERE account_id=?'.$this->lock(), [$accountId])->fetchColumn();
            if (!is_string($hash) || !hash_equals($expectedHash, $hash)) {
                throw new InvalidCredentials();
            }
            $session = $this->query('SELECT * FROM '.$this->t('sessions').' WHERE token_hash=?'.$this->lock(), [$sessionHash])->fetch(PDO::FETCH_ASSOC);
            $now = $clock->now()->getTimestamp();
            if (!$session || $session['account_id'] !== $accountId || $session['revoked_at'] !== null
                || (int)$session['auth_version'] !== $version || !hash_equals($session['csrf_hash'], $csrfHash)
                || (int)$session['idle_expires_at'] <= $now || (int)$session['absolute_expires_at'] <= $now) {
                throw new InvalidCsrf();
            }
            $this->replacePassword($accountId, $passwordHash, $now);
        });
    }

    public function completeReset(string $hash,string $passwordHash,int $now,?string $requiredVersion=null,?string $acceptedVersion=null):void
    {
        $this->transaction(function()use($hash,$passwordHash,$now,$requiredVersion,$acceptedVersion){
            // Account first, then tokens/sessions: the same lock order as login.
            $candidate=$this->query('SELECT account_id FROM '.$this->t('action_tokens').' WHERE token_hash=?',[$hash])->fetchColumn();
            if(!is_string($candidate)){throw new InvalidActionToken();}
            $account=$this->query('SELECT * FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(),[$candidate])->fetch(PDO::FETCH_ASSOC);
            $token=$this->query('SELECT * FROM '.$this->t('action_tokens').' WHERE token_hash=?'.$this->lock(),[$hash])->fetch(PDO::FETCH_ASSOC);
            if(!$account||!$token||$account['status']==='suspended'||$token['consumed_at']!==null||(int)$token['expires_at']<=$now||(int)$token['auth_version']!==(int)$account['auth_version']){throw new InvalidActionToken();}
            if ($account['status'] === 'pending' && $requiredVersion !== null) {
                if ($acceptedVersion !== $requiredVersion) throw new AcceptanceRequired();
                $this->activation->recordAcceptance($candidate, $now, $requiredVersion);
            }
            if($this->query('UPDATE '.$this->t('action_tokens').' SET consumed_at=? WHERE token_hash=? AND consumed_at IS NULL AND expires_at>?',[$now,$hash,$now])->rowCount()!==1){throw new InvalidActionToken();}
            $this->replacePassword($candidate, $passwordHash, $now);
        });
    }

    /** Called only in the same transaction that locked and authorized this account. */
    private function replacePassword(string $id, #[\SensitiveParameter] string $passwordHash, int $now): void
    {
        if ($this->query('UPDATE '.$this->t('credentials').' SET password_hash=?,legacy_bcrypt=0,password_set_at=? WHERE account_id=?', [$passwordHash, $now, $id])->rowCount() !== 1) {
            throw new InvalidActionToken();
        }
        $this->query("UPDATE ".$this->t('accounts')." SET status='active',auth_version=auth_version+1,updated_at=? WHERE id=?", [$now, $id]);
        $this->query('UPDATE '.$this->t('sessions').' SET revoked_at=? WHERE account_id=? AND revoked_at IS NULL', [$now, $id]);
        $this->query('UPDATE '.$this->t('action_tokens').' SET consumed_at=? WHERE account_id=? AND consumed_at IS NULL', [$now, $id]);
    }
    /** Atomic fixed-window attempt reservation; stores only keyed bucket digests. */
    /** A link is reusable only for the exact reviewed source row. */
    /** Trusted operator port. No public HTTP endpoint is registered for it. */
    public function suspendAccount(string $id,int $now):void
    {
        $this->transaction(function()use($id,$now){
            $row=$this->query('SELECT status FROM '.$this->t('accounts').' WHERE id=?'.$this->lock(),[$id])->fetch(PDO::FETCH_ASSOC);
            if(!$row){throw new \InvalidArgumentException('Unknown account identity.');}
            if($row['status']!=='suspended'){
                $this->query("UPDATE ".$this->t('accounts')." SET status='suspended',auth_version=auth_version+1,updated_at=? WHERE id=?",[$now,$id]);
            }
            $this->query('UPDATE '.$this->t('action_tokens').' SET consumed_at=? WHERE account_id=? AND consumed_at IS NULL',[$now,$id]);
            $this->query('UPDATE '.$this->t('sessions').' SET revoked_at=? WHERE account_id=? AND revoked_at IS NULL',[$now,$id]);
        });
    }
    public function legacyImportState(string $source,string $externalId,string $email,string $fingerprint,bool $forUpdate=false):string
    {
        $suffix=$forUpdate?$this->lock():'';
        $row=$this->one('SELECT e.source_fingerprint,a.email_canonical,c.account_id AS credential_account FROM '.$this->t('external_links').' e JOIN '.$this->t('accounts').' a ON a.id=e.account_id LEFT JOIN '.$this->t('credentials').' c ON c.account_id=a.id WHERE e.provider=? AND e.external_id=?'.$suffix,[$source,$externalId]);
        if($row!==null){
            if($row['credential_account']===null||!is_string($row['source_fingerprint'])||!hash_equals($fingerprint,$row['source_fingerprint'])||$email!==$row['email_canonical']){throw new \App\Core\Accounts\Domain\InvalidLegacyImport();}
            return 'reuse';
        }
        if($this->one('SELECT id FROM '.$this->t('accounts').' WHERE email_canonical=?'.$suffix,[$email])!==null){throw new \App\Core\Accounts\Domain\InvalidLegacyImport();}
        return 'new';
    }
    /** Entire import commits together, without passwords/sessions/actions being overwritten on retry. */
    public function importLegacyRows(string $source,#[\SensitiveParameter]array $rows,array $permissions,int $now):array
    {
        return $this->transaction(function()use($source,$rows,$permissions,$now){
            $created=0;$reused=0;
            foreach($rows as$row){
                // Stable ordering is supplied by the importer; lock source and email before adoption.
                $link=$this->query('SELECT account_id FROM '.$this->t('external_links').' WHERE provider=? AND external_id=?'.$this->lock(),[$source,$row['external_id']])->fetchColumn();
                $this->query('SELECT id FROM '.$this->t('accounts').' WHERE email_canonical=?'.$this->lock(),[$row['email']])->fetchColumn();
                if($this->legacyImportState($source,$row['external_id'],$row['email'],$row['fingerprint'],true)==='reuse'){$reused++;continue;}
                $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&15)|64);$bytes[8]=chr((ord($bytes[8])&63)|128);
                $hex=bin2hex($bytes);$id=substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
                $admission=new Admission($source,$row['external_id'],$row['display_name'],$permissions);
                $createdAccount=$this->provisionRow($id,$row['email'],$row['display_name'],$row['password_hash'],$permissions,$now,$admission,$row['legacy_bcrypt']);
                // An account may appear between the checked absence and the
                // inner provisioning read under READ COMMITTED. Never adopt
                // that account or report a source row as created without its
                // own identity and reviewed source link.
                if(($createdAccount['id']??null)!==$id){throw new \App\Core\Accounts\Domain\InvalidLegacyImport();}
                if($this->query('UPDATE '.$this->t('external_links').' SET source_fingerprint=? WHERE provider=? AND external_id=?',[$row['fingerprint'],$source,$row['external_id']])->rowCount()!==1){throw new \App\Core\Accounts\Domain\InvalidLegacyImport();}
                $created++;
            }
            return ['created'=>$created,'reused'=>$reused];
        });
    }
    public function reserveAttempt(string $bucket,int $limit,int $window,int $now):bool
    {
        return $this->transaction(fn() => $this->reserveAttemptRow($bucket, $limit, $window, $now));
    }
    private function reserveAttemptRow(string $bucket, int $limit, int $window, int $now): bool
    {
        $start=intdiv($now,$window)*$window;
        $sql=$this->tables->driver()==='mysql'
            ?'INSERT INTO '.$this->t('rate_limits').' (bucket_hash,window_start,attempts) VALUES (?,?,0) ON DUPLICATE KEY UPDATE bucket_hash=bucket_hash'
            :'INSERT INTO '.$this->t('rate_limits').' (bucket_hash,window_start,attempts) VALUES (?,?,0) ON CONFLICT(bucket_hash) DO NOTHING';
        $this->query($sql,[$bucket,$start]);
        $row=$this->query('SELECT window_start,attempts FROM '.$this->t('rate_limits').' WHERE bucket_hash=?'.$this->lock(),[$bucket])->fetch(PDO::FETCH_ASSOC);
        $attempts=(int)$row['window_start']===$start?(int)$row['attempts']:0;
        if($attempts>=$limit){return false;}
        $this->query('UPDATE '.$this->t('rate_limits').' SET window_start=?,attempts=? WHERE bucket_hash=?',[$start,$attempts+1,$bucket]);
        return true;
    }
}
