<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Media\MediaStorageInterface;
use App\Core\WebAdmin\Media\MediaStoredVariant;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PDO;
use RuntimeException;
use Closure;

/** Published Calendar references only. Private storage keys never leave this boundary. */
final class CalendarPublicMediaDelivery
{
    private array $publishedReferences=[];
    private array $variants=[];
    private readonly Closure $storageResolver;
    private ?MediaStorageInterface $storage=null;
    public function __construct(private readonly PDO $pdo,private readonly WebAdminTableNames $tables,MediaStorageInterface|callable $storage,private readonly CalendarPublicConfig $config)
    {
        $this->storageResolver=$storage instanceof MediaStorageInterface?static fn():MediaStorageInterface=>$storage:Closure::fromCallable($storage);
    }
    public function image(string $uuid,string $alt=''):?array
    {
        try{$variants=$this->variants($uuid);if($variants===[])return null;$chosen=$variants[count($variants)-1];foreach($variants as $variant)if($variant->width()>=960){$chosen=$variant;break;}$metadata=$this->storage()->probeVerified($chosen);if($metadata->width()!==$chosen->width()||$metadata->height()!==$chosen->height()||$metadata->bytes()!==$chosen->bytes())return null;
            return ['src'=>$this->config->mediaUrl($uuid,$chosen->width()),'alt'=>$alt,'width'=>$chosen->width(),'height'=>$chosen->height(),'variants'=>array_map(fn(MediaStoredVariant $variant):array=>['url'=>$this->config->mediaUrl($uuid,$variant->width()),'width'=>$variant->width()],$variants)];
        }catch(\Throwable){return null;}
    }
    public function response(Request $request):Response
    {
        if(!in_array($request->method(),['GET','HEAD'],true))return new Response(405,'Method not allowed',['Allow'=>'GET, HEAD','Cache-Control'=>'no-store']);
        $prefix=preg_quote($this->config->mediaPrefix(),'~');if(!preg_match('~\A'.$prefix.'/([0-9a-f-]{36})/([1-9][0-9]{0,3})\.avif\z~',$request->path(),$matches))return $this->notFound();
        try{$variants=$this->variants($matches[1]);$chosen=null;foreach($variants as $variant)if($variant->width()===(int)$matches[2]){$chosen=$variant;break;}if($chosen===null)return $this->notFound();
            $metadata=$this->storage()->probeVerified($chosen);if($metadata->bytes()!==$chosen->bytes()||$metadata->width()!==$chosen->width()||$metadata->height()!==$chosen->height())return $this->notFound();
            $headers=['Content-Type'=>'image/avif','Content-Length'=>(string)$chosen->bytes(),'ETag'=>'"'.$chosen->sha256().'"','Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff','Cross-Origin-Resource-Policy'=>'same-origin','Content-Security-Policy'=>"default-src 'none'; frame-ancestors 'none'; sandbox"];
            if($request->method()==='HEAD')return new Response(200,'',$headers);
            $payload=$this->storage()->readVerified($chosen);if($payload->bytes()!==$chosen->bytes()||$payload->width()!==$chosen->width()||$payload->height()!==$chosen->height())return $this->notFound();
            return new Response(200,$payload->contents(),$headers);
        }catch(\Throwable){return $this->notFound();}
    }
    private function variants(string $uuid):array
    {
        if(!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',$uuid))return [];
        if(!array_key_exists($uuid,$this->publishedReferences)){
            $locales=$this->config->locales();if($locales===[])return [];
            $placeholders=implode(',',array_fill(0,count($locales),'?'));
            $reference=$this->pdo->prepare('SELECT 1 FROM '.$this->tables->table('calendar_events').' e WHERE e.featured_media_id=? AND e.status IN (\'published\',\'cancelled\') AND EXISTS (SELECT 1 FROM '.$this->tables->table('calendar_locales').' l WHERE l.event_public_id=e.public_id AND l.locale IN ('.$placeholders.')) LIMIT 1');
            $reference->execute([$uuid,...$locales]);$this->publishedReferences[$uuid]=$reference->fetchColumn()!==false;
        }
        if(!$this->publishedReferences[$uuid])return [];
        if(isset($this->variants[$uuid]))return $this->variants[$uuid];
        $statement=$this->pdo->prepare('SELECT v.storage_key,v.width,v.height,v.bytes,v.sha256 FROM '.$this->tables->table('media_variants').' v INNER JOIN '.$this->tables->table('media_assets').' a ON a.id=v.asset_id LEFT JOIN '.$this->tables->table('media_quarantines').' q ON q.asset_id=a.id WHERE a.public_id=:uuid AND v.mime=:mime AND q.asset_id IS NULL ORDER BY v.width ASC LIMIT 10');
        $statement->execute(['uuid'=>$uuid,'mime'=>'image/avif']);$rows=$statement->fetchAll(PDO::FETCH_ASSOC);if(count($rows)>9)throw new RuntimeException('calendar.public.media_invalid');$variants=[];
        foreach($rows as $row){foreach(['width','height','bytes'] as $key)if(filter_var($row[$key]??null,FILTER_VALIDATE_INT)===false||(int)$row[$key]<1)throw new RuntimeException('calendar.public.media_invalid');$variants[]=new MediaStoredVariant((string)$row['storage_key'],(int)$row['width'],(int)$row['height'],(int)$row['bytes'],(string)$row['sha256']);}
        return $this->variants[$uuid]=$variants;
    }
    private function notFound():Response{return new Response(404,'Not found',['Content-Type'=>'text/plain; charset=utf-8','Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff']);}
    private function storage():MediaStorageInterface
    {
        if($this->storage!==null)return $this->storage;$storage=($this->storageResolver)();
        if(!$storage instanceof MediaStorageInterface)throw new RuntimeException('calendar.public.media_unavailable');return $this->storage=$storage;
    }
    public function __debugInfo():array{return ['media'=>'[redacted]'];}
}
