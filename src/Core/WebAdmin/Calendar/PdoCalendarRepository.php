<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar;

use App\Core\WebAdmin\Authorization\WebAdminAuthorizedActor;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Media\Usage\MediaUsageProviderInterface;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

/** Project-scoped persistence; mutations must run through CalendarService. */
final class PdoCalendarRepository implements MediaUsageProviderInterface
{
    public function __construct(private readonly PDO $pdo,private readonly WebAdminTableNames $tables)
    {
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!==$tables->driver() || $pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION
            || ($tables->driver()==='mysql' && !in_array($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),[false,0,'0'],true))
            || ($tables->driver()==='sqlite' && !in_array($pdo->query('PRAGMA foreign_keys')->fetchColumn(),[1,'1'],true))) throw new CalendarException('calendar.storage');
    }
    public function transaction(callable $operation): mixed
    {
        if($this->pdo->inTransaction()) throw new CalendarException('calendar.storage');
        try {
            $this->pdo->beginTransaction(); $result=$operation(); $this->pdo->commit(); return $result;
        }catch(Throwable $error){
            if($this->pdo->inTransaction()) $this->pdo->rollBack();
            if($error instanceof CalendarException) throw $error;
            if($error instanceof PDOException && in_array((string)$error->getCode(),['23000','23505','19','40001'],true)) throw new CalendarException('calendar.conflict');
            throw new CalendarException('calendar.storage');
        }
    }
    public function listEvents(string $q='',int $limit=50,int $offset=0): array
    {
        if($limit<1||$limit>200||$offset<0||$offset>100000||strlen($q)>200) throw new CalendarException('calendar.query_limit');
        return $this->read(function()use($q,$limit,$offset):array{
            $sql='SELECT e.* FROM '.$this->table('events').' e WHERE 1=1'; $bindings=[];
            if($q!=='') {
                $sql.=' AND EXISTS(SELECT 1 FROM '.$this->table('event_localizations').' l WHERE l.event_public_id=e.public_id AND l.title LIKE :query)';
                $bindings['query']='%'.str_replace(['!','%','_'],['!!','!%','!_'],$q).'%';
                // Portable explicit escaping, with no SQL interpolation of input.
                $sql=str_replace('l.title LIKE :query','l.title LIKE :query ESCAPE \'!\'',$sql);
            }
            $sql.=' ORDER BY e.starts_at DESC,e.public_id ASC LIMIT '.$limit.' OFFSET '.$offset;
            return $this->hydrateMany($this->rows($sql,$bindings));
        });
    }
    public function event(string $uuid): ?array
    {
        CalendarEventInput::uuid($uuid);
        return $this->read(function()use($uuid):?array{
            $row=$this->one('SELECT * FROM '.$this->table('events').' WHERE public_id=:id',['id'=>$uuid]);
            return $row===null?null:$this->hydrate($row);
        });
    }
    public function lockEvent(string $uuid): ?array
    {
        $this->active();
        $row=$this->one('SELECT * FROM '.$this->table('events').' WHERE public_id=:id'.$this->forUpdate(),['id'=>$uuid]);
        return $row===null?null:$this->hydrate($row)+['_fingerprint'=>$row['fingerprint']];
    }
    public function directories(string $kind): array
    {
        CalendarEventInput::kind($kind);
        return $this->read(function()use($kind):array{$rows=$this->rows('SELECT * FROM '.$this->table($kind).' ORDER BY name,public_id LIMIT 2001');if(count($rows)>2000)throw new CalendarException('calendar.query_limit');return array_map(fn(array $row):array=>$this->directoryRow($row),$rows);});
    }
    /**
     * Keyset pagination, one editorial locale at a time. Avoid the UI limit and
     * fetching descriptions, media, organizers or every recurring occurrence.
     */
    public function sitemapEvents(string $locale): iterable
    {
        if (!preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/D', $locale)) {
            throw new CalendarException('calendar.validation');
        }
        $after = '';
        do {
            $rows = $this->read(fn (): array => $this->rows(
                'SELECT e.public_id,e.status,l.title,l.slug FROM ' . $this->table('events') . ' e JOIN '
                . $this->table('event_localizations') . ' l ON l.event_public_id=e.public_id'
                . " WHERE e.status IN ('published','cancelled') AND l.locale=:locale AND e.public_id>:cursor"
                . ' ORDER BY e.public_id LIMIT 500', ['locale' => $locale, 'cursor' => $after]
            ));
            if (!$rows) return;
            [$in, $binds] = $this->in(array_column($rows, 'public_id'));
            $categories = [];
            foreach ($this->read(fn (): array => $this->rows(
                'SELECT event_public_id,category_public_id FROM ' . $this->table('event_categories')
                . ' WHERE event_public_id IN (' . $in . ')', $binds
            )) as $link) {
                $categories[$link['event_public_id']][] = $link['category_public_id'];
            }
            foreach ($rows as $row) {
                $after = $row['public_id'];
                yield [
                    'public_id' => $after, 'status' => $row['status'], 'locale' => $locale,
                    'localizations' => [$locale => ['title' => $row['title'], 'slug' => $row['slug']]],
                    'category_ids' => $categories[$after] ?? [],
                ];
            }
        } while (count($rows) === 500);
    }

    public function publishedEvents(string $locale,?string $category=null): array
    {
        return $this->read(fn():array=>$this->localizeMany($this->publicRows($locale,$category),$locale));
    }
    public function findPublished(string $locale,string $slug): ?array
    {
        return $this->read(function()use($locale,$slug):?array{
            $row=$this->one('SELECT e.* FROM '.$this->table('events').' e JOIN '.$this->table('event_localizations')." l ON l.event_public_id=e.public_id WHERE e.status IN ('published','cancelled') AND l.locale=:locale AND l.slug=:slug",['locale'=>$locale,'slug'=>$slug]);
            if($row===null) return null;
            $event=$this->hydrate($row); return array_replace($event,$event['localizations'][$locale],['locale'=>$locale]);
        });
    }
    public function occurrences(DateTimeImmutable $from,DateTimeImmutable $to,string $locale,?string $category=null,int $limit=2000,?string $fallbackLocale=null): array
    {
        CalendarRecurrenceExpander::window($from,$to,$limit);
        $events=$this->read(fn():array=>$this->localizeMany($this->publicRows($locale,$category,$from,$to,null,$fallbackLocale),$locale,$fallbackLocale));
        return $this->expandPublicOccurrences($events,$from,$to,$limit);
    }
    public function occurrencesInCategories(DateTimeImmutable $from,DateTimeImmutable $to,string $locale,array $categoryIds,int $limit=2000,?string $fallbackLocale=null): array
    {
        CalendarRecurrenceExpander::window($from,$to,$limit);
        if(!array_is_list($categoryIds)||$categoryIds===[]||count($categoryIds)>32)throw new CalendarException('calendar.validation');
        foreach($categoryIds as $id)CalendarEventInput::uuid($id);
        $events=$this->read(fn():array=>$this->localizeMany($this->publicRows($locale,null,$from,$to,array_values(array_unique($categoryIds)),$fallbackLocale),$locale,$fallbackLocale));
        return $this->expandPublicOccurrences($events,$from,$to,$limit);
    }
    private function expandPublicOccurrences(array $events,DateTimeImmutable $from,DateTimeImmutable $to,int $limit): array
    {
        $out=[]; $expander=new CalendarRecurrenceExpander();
        foreach($events as $event) {
            foreach($expander->occurrences($event,$from,$to,$limit) as $row) {
                $row['_calendar_copy_hash']=CalendarInlineCopyInput::fingerprint($event);
                $out[]=$row; if(count($out)>$limit) throw new CalendarException('calendar.query_limit');
            }
        }
        usort($out,static fn(array $a,array $b):int=>[$a['starts_at'],$a['event_public_id'],$a['occurrence_key']]<=>[$b['starts_at'],$b['event_public_id'],$b['occurrence_key']]);
        return $out;
    }
    public function usedPublicIds(array $mediaPublicIds): array
    {
        if(count($mediaPublicIds)>1000) throw new CalendarException('calendar.query_limit');
        if($mediaPublicIds===[]) return [];
        return $this->read(function()use($mediaPublicIds):array{
            $parameters=[]; $holders=[];
            foreach(array_values(array_unique($mediaPublicIds)) as $i=>$id){CalendarEventInput::uuid($id);$parameters['m'.$i]=$id;$holders[]=':m'.$i;}
            return array_column($this->rows('SELECT DISTINCT featured_media_id FROM '.$this->table('events').' WHERE featured_media_id IN ('.implode(',',$holders).')',$parameters),'featured_media_id');
        });
    }
    public function putEvent(array $data,WebAdminAuthorizedActor $actor,DateTimeImmutable $now,string $requestId): array
    {
        $this->active(); $id=$data['public_id']; $old=$this->lockEvent($id); $fingerprint=self::fingerprint($data);
        if($old!==null && $data['lock_version']===0 && hash_equals($old['_fingerprint'],$fingerprint)) {unset($old['_fingerprint']);return $old;}
        if(($old===null&&$data['lock_version']!==0)||($old!==null&&$old['lock_version']!==$data['lock_version'])) throw new CalendarException('calendar.conflict');
        if(($old['first_published_at']??null)!==null) foreach($old['localizations'] as $locale=>$localization) {
            if(($data['localizations'][$locale]['slug']??null)!==$localization['slug']) throw new CalendarException('calendar.validation',['localizations.'.$locale.'.slug'=>'published_slug_immutable']);
        }
        $this->references($data);
        $version=($old['lock_version']??0)+1; $stamp=CalendarEventInput::utc($now);
        $payload=$data; $payload['lock_version']=$version;
        $fields=['status'=>$data['status'],'timezone'=>$data['timezone'],'starts_at'=>$data['starts_at'],'ends_at'=>$data['ends_at'],'starts_local'=>$data['starts_local'],'ends_local'=>$data['ends_local'],
            'all_day'=>(int)$data['all_day'],'first_published_at'=>$old['first_published_at']??(in_array($data['status'],['published','cancelled'],true)?$stamp:null),
            'series_ends_at'=>(new CalendarRecurrenceExpander())->seriesEndsAt($data),'organizer_id'=>$data['organizer_id'],'venue_id'=>$data['venue_id'],'featured_media_id'=>$data['featured_media_id'],
            'payload_json'=>self::json($payload),'fingerprint'=>$fingerprint,'lock_version'=>$version,'updated_at'=>$stamp];
        $this->persist('events',$id,$fields,$old===null,$data['lock_version'],$stamp);
        // Unique(locale,slug) is authoritative for concurrent editorial collisions.
        $this->execute('DELETE FROM '.$this->table('event_localizations').' WHERE event_public_id=:id',['id'=>$id]);
        foreach($data['localizations'] as $locale=>$localization) $this->execute('INSERT INTO '.$this->table('event_localizations').' (event_public_id,locale,slug,title,description) VALUES (:event,:locale,:slug,:title,:description)',array_merge(['event'=>$id,'locale'=>$locale],$localization));
        $this->execute('DELETE FROM '.$this->table('event_categories').' WHERE event_public_id=:id',['id'=>$id]);
        foreach($data['category_ids'] as $category) $this->execute('INSERT INTO '.$this->table('event_categories').' (event_public_id,category_public_id) VALUES (:event,:category)',['event'=>$id,'category'=>$category]);
        $this->audit($actor,$now,$requestId,'event',$id);
        return $this->event($id)??throw new CalendarException();
    }
    public function putDirectory(string $kind,array $data,WebAdminAuthorizedActor $actor,DateTimeImmutable $now,string $requestId): array
    {
        $this->active(); CalendarEventInput::kind($kind); $id=$data['public_id'];
        $old=$this->one('SELECT * FROM '.$this->table($kind).' WHERE public_id=:id'.$this->forUpdate(),['id'=>$id]);
        $fingerprint=self::fingerprint($data);
        if($old!==null&&$data['lock_version']===0&&hash_equals($old['fingerprint'],$fingerprint)) return $this->directoryRow($old);
        if(($old===null&&$data['lock_version']!==0)||($old!==null&&(int)$old['lock_version']!==$data['lock_version'])) throw new CalendarException('calendar.conflict');
        $version=(int)($old['lock_version']??0)+1; $data['lock_version']=$version; $stamp=CalendarEventInput::utc($now);
        $this->persist($kind,$id,['name'=>$data['name'],'slug'=>$data['slug']??null,'color'=>$data['color']??null,'payload_json'=>self::json($data),'fingerprint'=>$fingerprint,'lock_version'=>$version,'updated_at'=>$stamp],$old===null,$version-1,$stamp);
        $this->audit($actor,$now,$requestId,$kind,$id);
        return $this->directoryRow($this->one('SELECT * FROM '.$this->table($kind).' WHERE public_id=:id',['id'=>$id])??throw new CalendarException());
    }
    public function putException(array $input,WebAdminAuthorizedActor $actor,DateTimeImmutable $now,string $requestId,string $newId): array
    {
        $this->active();
        $old=$this->one('SELECT * FROM '.$this->table('exceptions').' WHERE event_public_id=:event AND occurrence_key=:key'.$this->forUpdate(),['event'=>$input['event_public_id'],'key'=>$input['occurrence_key']]);
        $fingerprint=self::fingerprint($input);
        if($old!==null&&$input['lock_version']===0&&hash_equals($old['fingerprint'],$fingerprint)) return $this->exceptionRow($old);
        if(($old===null&&$input['lock_version']!==0)||($old!==null&&(int)$old['lock_version']!==$input['lock_version'])) throw new CalendarException('calendar.conflict');
        $id=$old['public_id']??$newId; $stamp=CalendarEventInput::utc($now);
        $this->persist('exceptions',$id,['event_public_id'=>$input['event_public_id'],'occurrence_key'=>$input['occurrence_key'],'action'=>$input['action'],
            'starts_local'=>$input['starts_local'],'ends_local'=>$input['ends_local'],'starts_at'=>$input['starts_at'],'ends_at'=>$input['ends_at'],'fingerprint'=>$fingerprint,'lock_version'=>(int)($old['lock_version']??0)+1,'updated_at'=>$stamp],$old===null,$input['lock_version'],$stamp);
        $this->audit($actor,$now,$requestId,'exception',$id);
        return $this->exceptionRow($this->one('SELECT * FROM '.$this->table('exceptions').' WHERE public_id=:id',['id'=>$id])??throw new CalendarException());
    }
    private function references(array $data): void
    {
        foreach(['organizer_id'=>'organizers','venue_id'=>'venues'] as $field=>$kind) if($data[$field]!==null && $this->one('SELECT public_id FROM '.$this->table($kind).' WHERE public_id=:id'.$this->forUpdate(),['id'=>$data[$field]])===null) throw new CalendarException('calendar.validation',[$field=>'not_found']);
        foreach($data['category_ids'] as $id) if($this->one('SELECT public_id FROM '.$this->table('categories').' WHERE public_id=:id'.$this->forUpdate(),['id'=>$id])===null) throw new CalendarException('calendar.validation',['category_ids'=>'not_found']);
        if($data['featured_media_id']===null) return;
        // Lock the original asset, sharing the same lock as quarantine/deletion.
        $asset=$this->one('SELECT id FROM '.$this->tables->table('media_assets').' WHERE public_id=:id'.$this->forUpdate(),['id'=>$data['featured_media_id']]);
        if($asset===null || $this->one('SELECT id FROM '.$this->tables->table('media_variants').' WHERE asset_id=:id LIMIT 1',['id'=>(int)$asset['id']])===null
            || $this->one('SELECT id FROM '.$this->tables->table('media_quarantines').' WHERE asset_id=:id',['id'=>(int)$asset['id']])!==null) throw new CalendarException('calendar.validation',['featured_media_id'=>'not_ready']);
    }
    private function persist(string $kind,string $id,array $fields,bool $insert,int $expected,string $stamp): void
    {
        if($insert) {
            $fields['public_id']=$id; $fields['created_at']=$stamp;
            $this->execute('INSERT INTO '.$this->table($kind).' ('.implode(',',array_keys($fields)).') VALUES (:'.implode(',:',array_keys($fields)).')',$fields);
        } else {
            $sets=[];foreach(array_keys($fields) as $field)$sets[]=$field.'=:'.$field;
            $changed=$this->execute('UPDATE '.$this->table($kind).' SET '.implode(',',$sets).' WHERE public_id=:public_id AND lock_version=:expected',$fields+['public_id'=>$id,'expected'=>$expected]);
            if($changed!==1) throw new CalendarException('calendar.conflict');
        }
    }
    private function hydrate(array $row): array
    {
        return $this->hydrateMany([$row])[0];
    }
    /** One candidates query plus five bounded batch queries; never N+1. */
    private function hydrateMany(array $rows): array
    {
        if($rows===[])return [];
        [$in,$bindings]=$this->in(array_column($rows,'public_id'));
        $copies=[];
        foreach($this->rows('SELECT event_public_id,locale,title,slug,description FROM '.$this->table('event_localizations').' WHERE event_public_id IN ('.$in.') ORDER BY locale',$bindings) as $copy){$id=$copy['event_public_id'];$locale=$copy['locale'];unset($copy['event_public_id'],$copy['locale']);$copies[$id][$locale]=$copy;}
        $categories=[];
        foreach($this->rows('SELECT c.*,ec.event_public_id AS calendar_event_public_id FROM '.$this->table('categories').' c JOIN '.$this->table('event_categories').' ec ON ec.category_public_id=c.public_id WHERE ec.event_public_id IN ('.$in.') ORDER BY c.name,c.public_id',$bindings) as $category)$categories[$category['calendar_event_public_id']][]=$this->directoryRow($category);
        $directories=[];
        foreach(['organizer'=>'organizers','venue'=>'venues'] as $single=>$plural){
            $ids=array_values(array_unique(array_filter(array_column($rows,$single.'_id'),static fn($id):bool=>is_string($id)&&$id!=='')));
            $directories[$single]=[];
            if($ids!==[]){[$directoryIn,$directoryBindings]=$this->in($ids);foreach($this->rows('SELECT * FROM '.$this->table($plural).' WHERE public_id IN ('.$directoryIn.')',$directoryBindings) as $directory)$directories[$single][$directory['public_id']]=$this->directoryRow($directory);}
        }
        $exceptions=[];
        foreach($this->rows('SELECT * FROM '.$this->table('exceptions').' WHERE event_public_id IN ('.$in.') ORDER BY occurrence_key',$bindings) as $exception)$exceptions[$exception['event_public_id']][]=$this->exceptionRow($exception);
        $out=[];
        foreach($rows as $row){
            $id=$row['public_id'];$event=$this->decode($row['payload_json']);
            $event=array_replace($event,['public_id'=>$id,'lock_version'=>(int)$row['lock_version'],'status'=>$row['status'],'first_published_at'=>$row['first_published_at'],'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at'],
                'localizations'=>$copies[$id]??[],'categories'=>$categories[$id]??[],'organizer'=>$directories['organizer'][$row['organizer_id']??'']??null,'venue'=>$directories['venue'][$row['venue_id']??'']??null,'exceptions'=>$exceptions[$id]??[]]);
            $event['category_ids']=array_column($event['categories'],'public_id');sort($event['category_ids']);$out[]=$event;
        }
        return $out;
    }
    private function localizeMany(array $rows,string $locale,?string $fallbackLocale=null): array
    {
        return array_map(static function(array $event)use($locale,$fallbackLocale):array{
            $selected=isset($event['localizations'][$locale])?$locale:$fallbackLocale;
            if($selected===null||!isset($event['localizations'][$selected]))throw new CalendarException('calendar.storage');
            return array_replace($event,$event['localizations'][$selected],['locale'=>$selected]);
        },$this->hydrateMany($rows));
    }
    private function publicRows(string $locale,?string $category,?DateTimeImmutable $from=null,?DateTimeImmutable $to=null,?array $categoryIds=null,?string $fallbackLocale=null): array
    {
        if(preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/D',$locale)!==1)throw new CalendarException('calendar.validation',['locale'=>'invalid']);
        if($fallbackLocale!==null&&preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/D',$fallbackLocale)!==1)throw new CalendarException('calendar.validation',['locale'=>'invalid']);
        $localeCondition='l.locale=:locale';$bind=['locale'=>$locale];
        if($fallbackLocale!==null&&$fallbackLocale!==$locale){$localeCondition.=' OR l.locale=:fallback_locale';$bind['fallback_locale']=$fallbackLocale;}
        // EXISTS selects each event once even when both editorial variants exist.
        $sql='SELECT e.* FROM '.$this->table('events')." e WHERE e.status IN ('published','cancelled') AND EXISTS(SELECT 1 FROM ".$this->table('event_localizations').' l WHERE l.event_public_id=e.public_id AND ('.$localeCondition.'))';
        if($category!==null&&$category!==''){
            $sql.=' AND EXISTS(SELECT 1 FROM '.$this->table('event_categories').' ec JOIN '.$this->table('categories').' c ON c.public_id=ec.category_public_id WHERE ec.event_public_id=e.public_id AND (c.slug=:slug OR c.public_id=:category))';$bind['slug']=$category;$bind['category']=$category;
        }
        if($categoryIds!==null){
            if($categoryIds===[])throw new CalendarException('calendar.validation');
            $holders=[];foreach($categoryIds as $i=>$id){$name='scope_category_'.$i;$holders[]=':'.$name;$bind[$name]=$id;}
            $sql.=' AND EXISTS(SELECT 1 FROM '.$this->table('event_categories').' scoped WHERE scoped.event_public_id=e.public_id AND scoped.category_public_id IN ('.implode(',',$holders).'))';
        }
        if($from!==null&&$to!==null){
            $upper=$to->format('u')==='000000'?$to:$to->modify('+1 second');
            $sql.=' AND ((e.starts_at<:window_to AND (e.series_ends_at IS NULL OR e.series_ends_at>:window_from OR (e.series_ends_at=:series_point_from AND (e.ends_at IS NULL OR e.ends_at=e.starts_at)))) OR ((e.ends_at IS NULL OR e.ends_at=e.starts_at) AND e.starts_at>=:point_from AND e.starts_at<:point_to) OR EXISTS(SELECT 1 FROM '.$this->table('exceptions')." x WHERE x.event_public_id=e.public_id AND x.action='move' AND x.starts_at<:moved_to AND (x.ends_at>:moved_from OR ((x.ends_at IS NULL OR x.ends_at=x.starts_at) AND x.starts_at>=:moved_point_from))))";
            $bind['window_to']=CalendarEventInput::utc($upper);$bind['window_from']=CalendarEventInput::utc($from);$bind['moved_to']=$bind['window_to'];$bind['moved_from']=$bind['window_from'];
            $bind['series_point_from']=$bind['window_from'];$bind['point_from']=$bind['window_from'];$bind['point_to']=$bind['window_to'];$bind['moved_point_from']=$bind['window_from'];
        }
        $rows=$this->rows($sql.' ORDER BY e.starts_at,e.public_id LIMIT 2001',$bind);if(count($rows)>2000)throw new CalendarException('calendar.query_limit');return $rows;
    }
    private function in(array $ids): array { $placeholders=[];$bindings=[];foreach(array_values($ids) as $i=>$id){$placeholders[]=':batch'.$i;$bindings['batch'.$i]=$id;}return [implode(',',$placeholders),$bindings]; }
    private function directoryRow(array $row): array { return array_replace($this->decode($row['payload_json']),['public_id'=>$row['public_id'],'lock_version'=>(int)$row['lock_version'],'name'=>$row['name'],'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at']]); }
    private function exceptionRow(array $row): array { unset($row['id'],$row['fingerprint']);$row['lock_version']=(int)$row['lock_version'];return $row; }
    private function audit(WebAdminAuthorizedActor $actor,DateTimeImmutable $now,string $requestId,string $kind,string $id): void
    {
        $this->execute('INSERT INTO '.$this->tables->table('audit_log').' (request_id,actor_user_id,actor_session_public_id,event_code,outcome,target_type,target_public_id,occurred_at) VALUES (:request,:actor,:session,:event,\'success\',:type,:target,:at)',[
            'request'=>$requestId,'actor'=>$actor->userId(),'session'=>$actor->sessionPublicId(),'event'=>'webadmin.calendar.'.$kind.'.saved','type'=>'calendar_'.$kind,'target'=>$id,'at'=>$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')]);
    }
    private static function fingerprint(array $input): string { unset($input['public_id'],$input['lock_version']); return hash('sha256',self::json($input)); }
    private static function json(array $value): string { return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
    private function decode(string $json): array { $out=json_decode($json,true,64,JSON_THROW_ON_ERROR); if(!is_array($out))throw new CalendarException();return $out; }
    private function active(): void { if(!$this->pdo->inTransaction())throw new CalendarException('calendar.storage'); }
    private function table(string $suffix): string { return $this->tables->table(['events'=>'calendar_events','categories'=>'calendar_cats','organizers'=>'calendar_orgs','venues'=>'calendar_venues','event_localizations'=>'calendar_locales','event_categories'=>'calendar_links','exceptions'=>'calendar_except'][$suffix]??throw new CalendarException()); }
    private function forUpdate(): string { return $this->tables->driver()==='mysql'?' FOR UPDATE':''; }
    private function read(callable $operation): mixed { try{return $operation();}catch(CalendarException $error){throw $error;}catch(Throwable){throw new CalendarException('calendar.storage');} }
    private function rows(string $sql,array $bindings=[]): array { $statement=$this->pdo->prepare($sql);$statement->execute($bindings);return $statement->fetchAll(PDO::FETCH_ASSOC); }
    private function one(string $sql,array $bindings=[]): ?array { $rows=$this->rows($sql,$bindings);return $rows[0]??null; }
    private function execute(string $sql,array $bindings): int { $statement=$this->pdo->prepare($sql);foreach($bindings as $name=>$value)$statement->bindValue(':'.$name,$value,is_int($value)?PDO::PARAM_INT:($value===null?PDO::PARAM_NULL:PDO::PARAM_STR));$statement->execute();return $statement->rowCount(); }
}
