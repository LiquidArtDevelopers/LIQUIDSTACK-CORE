<?php
declare(strict_types=1);
namespace App\Core\Accounts;
use App\Core\Accounts\Domain\{Admission,InvalidLegacyImport,LegacyImportPlan,LegacyImportResult};
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\Support\{Clock,SystemClock};

/**
 * Offline port. The caller supplies an authorized export; this class never
 * connects to an origin database, admits through an API or sends messages.
 */
final class AccountsLegacyImporter
{
    private Clock $clock;
    public function __construct(private readonly AccountsRepository $repository,private readonly array $permissions,?Clock $clock=null)
    {
        // Validate the explicit grant policy without granting anything.
        new Admission('validation','identity','',$permissions);
        $this->clock=$clock??new SystemClock();
    }
    public function plan(#[\SensitiveParameter]array $export):LegacyImportPlan
    {
        [$source,$rows,$excluded,$fingerprint]=$this->normalize($export);$create=0;$reuse=0;
        foreach($rows as$row){
            $state=$this->repository->legacyImportState($source,$row['external_id'],$row['email'],$row['fingerprint']);
            if($state==='new'){$create++;}else{$reuse++;}
        }
        return new LegacyImportPlan($fingerprint,$create,$reuse,$excluded);
    }
    public function apply(#[\SensitiveParameter]array $export,string $expectedFingerprint):LegacyImportResult
    {
        [$source,$rows,$excluded,$fingerprint]=$this->normalize($export);
        if(strlen($expectedFingerprint)!==64||!hash_equals($fingerprint,$expectedFingerprint)){throw new InvalidLegacyImport();}
        // Validate the complete batch before any write. The repository repeats
        // collision checks under its transaction and returns actual counts.
        $this->plan($export);
        $counts=$this->repository->importLegacyRows($source,$rows,$this->permissions,$this->clock->now()->getTimestamp());
        return new LegacyImportResult($fingerprint,$counts['created'],$counts['reused'],$excluded);
    }
    private function normalize(#[\SensitiveParameter]array $export):array
    {
        $exportKeys=array_keys($export);sort($exportKeys);
        if($exportKeys!==['rows','schema','source']||$export['schema']!==1
            ||!is_string($export['source'])||preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/',$export['source'])!==1
            ||!is_array($export['rows'])||!array_is_list($export['rows'])||count($export['rows'])>10000){throw new InvalidLegacyImport();}
        $rows=[];$emails=[];$identities=[];$excluded=0;
        foreach($export['rows']as$row){
            if(!is_array($row)||!isset($row['role'])||!in_array($row['role'],['user','admin'],true)){throw new InvalidLegacyImport();}
            if($row['role']==='admin'){$excluded++;continue;}
            $keys=array_keys($row);sort($keys);
            if($keys!==['display_name','email','external_id','password_hash','role']
                ||!is_string($row['external_id'])||preg_match('/\A[\x21-\x7E]{1,190}\z/',$row['external_id'])!==1
                ||!is_string($row['email'])||!is_string($row['display_name'])||strlen($row['display_name'])>240
                ||preg_match('//u',$row['display_name'])!==1||preg_match('/[\x00-\x1F\x7F]/',$row['display_name'])===1){throw new InvalidLegacyImport();}
            $email=AccountsService::canonicalEmail($row['email']);
            if($email===null||isset($emails[$email])||isset($identities[$row['external_id']])){throw new InvalidLegacyImport();}
            $emails[$email]=true;$identities[$row['external_id']]=true;
            $hash=$row['password_hash'];$legacy=false;
            if($hash!==null){
                if(!is_string($hash)||strlen($hash)>255){throw new InvalidLegacyImport();}
                if(preg_match('/\A\$2[aby]\$(0[4-9]|1[0-4])\$[.\/A-Za-z0-9]{53}\z/',$hash)===1){$legacy=true;}
                elseif(preg_match('/\A\$argon2id\$v=19\$m=([0-9]+),t=([0-9]+),p=([0-9]+)\$[A-Za-z0-9+\/]{22}\$[A-Za-z0-9+\/]{43}\z/',$hash,$parts)===1){
                    if((int)$parts[1]<8192||(int)$parts[1]>262144||(int)$parts[2]<1||(int)$parts[2]>10||(int)$parts[3]<1||(int)$parts[3]>8){throw new InvalidLegacyImport();}
                }else{throw new InvalidLegacyImport();}
            }
            $normalized=['external_id'=>$row['external_id'],'email'=>$email,'display_name'=>$row['display_name'],'password_hash'=>$hash,'legacy_bcrypt'=>$legacy];
            $normalized['fingerprint']=hash('sha256',json_encode([$export['source'],$normalized,$this->permissions],JSON_THROW_ON_ERROR));
            $rows[]=$normalized;
        }
        usort($rows,static fn(array $a,array $b):int=>strcmp($a['external_id'],$b['external_id']));
        $fingerprint=hash('sha256',json_encode(['schema'=>1,'source'=>$export['source'],'rows'=>$rows,'excluded_admin'=>$excluded,'permissions'=>$this->permissions],JSON_THROW_ON_ERROR));
        return [$export['source'],$rows,$excluded,$fingerprint];
    }
}
