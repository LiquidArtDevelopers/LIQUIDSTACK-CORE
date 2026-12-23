<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms;

use App\Core\Forms\FormDefinition;
use App\Core\Forms\FormDefinitionProviderInterface;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizedActor;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

/** Only definitions and immutable publication snapshots: never submission PII. */
final class PdoFormsRepository implements FormDefinitionProviderInterface
{
    public function __construct(private readonly PDO $pdo, private readonly WebAdminTableNames $tables)
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== $tables->driver() || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || ($tables->driver()==='mysql' && !in_array($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),[false,0,'0'],true))
            || ($tables->driver()==='sqlite' && !in_array($pdo->query('PRAGMA foreign_keys')->fetchColumn(),[1,'1'],true))) throw new FormsException('forms.storage');
    }
    public function transaction(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) throw new FormsException('forms.storage');
        try { $this->pdo->beginTransaction(); $result=$callback(); $this->pdo->commit(); return $result; }
        catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($error instanceof FormsException) throw $error;
            if ($error instanceof PDOException && in_array((string)$error->getCode(),['23000','23505','19','40001'],true)) throw new FormsException('forms.conflict');
            throw new FormsException('forms.storage');
        }
    }
    public function owns(string $key): bool { return $this->record($key)!==null; }
    public function owner(string $key): string { return $this->owns($key)?'admin':''; }
    public function get(string $key): ?FormDefinition { $record=$this->record($key); return $record===null || $record['published']===null ? null : FormDefinition::fromArray($record['published']); }
    public function all(): array { $out=[]; foreach ($this->records() as $record) if ($record['published']!==null) $out[]=FormDefinition::fromArray($record['published']); return $out; }
    public function records(): array
    {
        return $this->read(function():array { $rows=$this->pdo->query('SELECT * FROM '.$this->table('forms_defs').' ORDER BY form_key LIMIT 501')->fetchAll(PDO::FETCH_ASSOC); if(count($rows)>500)throw new FormsException('forms.limit'); return array_map($this->hydrate(...),$rows); });
    }
    public function record(string $key, bool $lock=false): ?array
    {
        self::key($key); if($lock && !$this->pdo->inTransaction())throw new FormsException('forms.storage');
        return $this->read(function()use($key,$lock):?array { $q=$this->pdo->prepare('SELECT * FROM '.$this->table('forms_defs').' WHERE form_key=:key'.($lock && $this->tables->driver()==='mysql'?' FOR UPDATE':'')); $q->execute(['key'=>$key]); $row=$q->fetch(PDO::FETCH_ASSOC); return $row===false?null:$this->hydrate($row); });
    }
    public function history(string $key): array
    {
        self::key($key);
        return $this->read(function()use($key):array { $q=$this->pdo->prepare('SELECT revision,fingerprint,published_at FROM '.$this->table('forms_revs').' WHERE form_key=:key ORDER BY revision DESC LIMIT 100'); $q->execute(['key'=>$key]); return $q->fetchAll(PDO::FETCH_ASSOC); });
    }
    public function revision(string $key,int $revision): ?array
    {
        self::key($key); if($revision<1)throw new FormsException('forms.validation');
        return $this->read(function()use($key,$revision):?array { $q=$this->pdo->prepare('SELECT definition_json FROM '.$this->table('forms_revs').' WHERE form_key=:key AND revision=:revision'); $q->execute(['key'=>$key,'revision'=>$revision]); $value=$q->fetchColumn(); return $value===false?null:json_decode($value,true,64,JSON_THROW_ON_ERROR); });
    }
    /** Caller has already authorized and locked the record in this transaction. */
    public function put(string $key,int $expected,array $definition, bool $publish,WebAdminAuthorizedActor $actor,DateTimeImmutable $now): array
    {
        if(!$this->pdo->inTransaction())throw new FormsException('forms.storage');
        self::key($key); $old=$this->record($key,true);
        if(($old['lock_version']??0)!==$expected)throw new FormsException('forms.conflict');
        $publication=(int)($old['published_revision']??0); $definition['revision']=$publication+1;
        $canonical=FormDefinition::fromArray($definition); $definition=$canonical->toArray();
        $json=json_encode($definition,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $timestamp=$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $values=['draft'=>$json,'version'=>$expected+1,'updated'=>$timestamp,'actor'=>$actor->userPublicId(),'key'=>$key];
        if($old===null) {
            $sql='INSERT INTO '.$this->table('forms_defs').' (form_key,draft_json,published_json,lock_version,published_revision,created_at,updated_at,updated_by) VALUES (:key,:draft,NULL,:version,0,:created,:updated,:actor)'; $values['created']=$timestamp;
        } else { $sql='UPDATE '.$this->table('forms_defs').' SET draft_json=:draft,lock_version=:version,updated_at=:updated,updated_by=:actor WHERE form_key=:key AND lock_version=:expected'; $values['expected']=$expected; }
        $q=$this->pdo->prepare($sql);$q->execute($values);if($q->rowCount()!==1)throw new FormsException('forms.conflict');
        if($publish) {
            $q=$this->pdo->prepare('UPDATE '.$this->table('forms_defs').' SET published_json=:json,published_revision=:revision WHERE form_key=:key'); $q->execute(['json'=>$json,'revision'=>$publication+1,'key'=>$key]);
            $q=$this->pdo->prepare('INSERT INTO '.$this->table('forms_revs').' (form_key,revision,definition_json,fingerprint,published_at,published_by) VALUES (:key,:revision,:json,:hash,:at,:actor)');
            $q->execute(['key'=>$key,'revision'=>$publication+1,'json'=>$json,'hash'=>$canonical->hash(),'at'=>$timestamp,'actor'=>$actor->userPublicId()]);
        }
        $target=hash('sha256','webadmin.forms.definition:'.$key);$target=substr($target,0,8).'-'.substr($target,8,4).'-4'.substr($target,13,3).'-8'.substr($target,17,3).'-'.substr($target,20,12);
        $q=$this->pdo->prepare('INSERT INTO '.$this->tables->table('audit_log').' (request_id,actor_user_id,actor_session_public_id,event_code,outcome,target_type,target_public_id,occurred_at) VALUES (:request,:actor,:session,:event,\'success\',\'form_definition\',:target,:at)');
        $q->execute(['request'=>(new RandomUuidV4Generator())->generateV4(),'actor'=>$actor->userId(),'session'=>$actor->sessionPublicId(),'event'=>$publish?'webadmin.forms.published':'webadmin.forms.draft.saved','target'=>$target,'at'=>$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')]);
        return $this->record($key,true)??throw new FormsException('forms.storage');
    }
    public static function contentHash(array $definition): string { unset($definition['revision']);return hash('sha256',json_encode($definition,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); }
    public static function key(string $key): void { if(preg_match('/\A[a-z][a-z0-9_]{0,63}\z/',$key)!==1)throw new FormsException('forms.validation',['key'=>'invalid']); }
    private function hydrate(array $row): array
    {
        $draft=json_decode($row['draft_json'],true,64,JSON_THROW_ON_ERROR); $published=$row['published_json']===null?null:json_decode($row['published_json'],true,64,JSON_THROW_ON_ERROR);
        return ['key'=>$row['form_key'],'owner'=>'admin','draft'=>$draft,'published'=>$published,'lock_version'=>(int)$row['lock_version'],'published_revision'=>(int)$row['published_revision'],'updated_at'=>$row['updated_at'],'dirty'=>$published===null||self::contentHash($draft)!==self::contentHash($published)];
    }
    private function read(callable $callback): mixed { try{return $callback();}catch(FormsException $error){throw $error;}catch(Throwable){throw new FormsException('forms.storage');} }
    private function table(string $suffix): string { return $this->tables->table($suffix); }
}
