<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;

/** Run on the operator's private service, independently of any consumer's backend. */
final class PlatformServer
{
    private readonly PlatformLedger $ledger;
    private readonly Closure $send;
    private array $profiles=[];

    public function __construct(
        PDO $db,
        #[\SensitiveParameter] private readonly array $config,
        ?Closure $deliver=null,
    ) {
        $origin=$config['origin']??'';
        $mode=$config['mode']??'';
        if (empty($config['tenants']) || !is_array($config['tenants']) || empty($config['webhook_secret'])
            || !str_starts_with($config['publishable_key']??'', 'pk_'.$mode.'_')) {
            throw new InvalidArgumentException('platform_configuration');
        }
        $this->ledger=new PlatformLedger($db,hash('sha256',$origin.'|'.$mode));
        $this->send=$deliver??PlatformProtocol::post(...);
        $seen=[];
        foreach ($config['tenants'] as $name=>$t) {
            $p=new PlatformProtocol($origin,$name,$mode,$t['key']??'');
            PlatformProtocol::host($t['origin']??'');
            if ($origin===$t['origin'] || !preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+/?$~D',$t['admin']??'')) {
                throw new InvalidArgumentException('platform_return');
            }
            // Restricted keys may use the v1 onboarding link for a known merchant.
            // A previously bound ledger row alone is not an operator assignment.
            if (array_key_exists('link_api',$t) && (!in_array($t['link_api'],['v1','v2'],true)
                || ($t['link_api']==='v1' && empty($t['account_id'])))) {
                throw new InvalidArgumentException('platform_link_api');
            }
            foreach (['key','origin','account_id'] as $field) {
                if ($field==='account_id' && empty($t[$field])) continue;
                if (isset($seen[$field][$t[$field]])) throw new InvalidArgumentException('platform_tenant_collision');
                $seen[$field][$t[$field]]=true;
            }
            $this->profiles[$name]=$p;
            $this->gateway($name,$t['account_id']??''); // Validate test/live consistency before any I/O.
        }
    }

    public function __debugInfo(): array {return ['mode'=>$this->config['mode'],'tenants'=>count($this->profiles)];}

    public function install(): void
    {
        if (PHP_SAPI!=='cli') throw new RuntimeException('platform_cli_only');
        $this->ledger->install();
        foreach ($this->config['tenants'] as $name=>$t) {
            $this->ledger->provision($name,$t['origin'],$t['account_id']??'');
        }
    }

    private function account(string $tenant): string
    {
        $t=$this->config['tenants'][$tenant];
        $id=$this->ledger->account($tenant,$t['origin']);
        if (!empty($t['account_id']) && $t['account_id']!==$id) throw new RuntimeException('platform_binding');
        return $id;
    }

    private function gateway(string $tenant,string $account): StripeConnect
    {
        $t=$this->config['tenants'][$tenant];
        return StripeConnect::fromPlatformProfile([
            'SCHEDULED_STRIPE_ACCOUNT_ID'=>$account,
            'SCHEDULED_STRIPE_SECRET_KEY'=>$this->config['secret_key']??'',
            'SCHEDULED_STRIPE_PUBLISHABLE_KEY'=>$this->config['publishable_key'],
            'SCHEDULED_STRIPE_WEBHOOK_SECRET'=>$this->config['webhook_secret'],
            'SCHEDULED_STRIPE_COUNTRY'=>$t['country']??'ES',
            'SCHEDULED_STRIPE_MERCHANT_EMAIL'=>$t['email']??'',
            'SCHEDULED_STRIPE_MERCHANT_NAME'=>$t['name']??'',
        ], $t['link_api']??'v2');
    }

    /** The path selects the allowlisted profile before any JSON is parsed. */
    public function request(string $path, #[\SensitiveParameter] string $body, #[\SensitiveParameter] string $signature): array
    {
        if (!preg_match('~^/v1/tenants/([a-z][a-z0-9-]{1,39})$~D',$path,$m) || !isset($this->profiles[$m[1]])) {
            throw new InvalidArgumentException('platform_signature');
        }
        $tenant=$m[1];
        $p=$this->profiles[$tenant];
        $nonce=$p->verify('request',$body,$signature);
        $this->ledger->check();
        $this->ledger->claim($tenant,$nonce);
        $req=PlatformProtocol::decode($body);
        if (array_keys($req)!==['action','account','params'] || !is_string($req['action']) || !is_array($req['params'])) {
            throw new InvalidArgumentException('platform_request');
        }
        $params=$req['params'];
        $action=$req['action'];
        $account=$this->account($tenant);
        $t=$this->config['tenants'][$tenant];
        if ($action==='create') {
            if ($req['account']!=='' || $params!==['host'=>PlatformProtocol::host($t['origin'])]) {
                throw new InvalidArgumentException('platform_merchant_scope');
            }
            if ($account==='') {
                $reference='ls.'.hash('sha256',$p->origin.'|'.$p->mode.'|'.$tenant);
                $account=$this->gateway($tenant,'')->createAccount($reference);
                $this->ledger->bind($tenant,$account);
            }
            $data=['account_id'=>$account];
        } else {
            if ($account==='' || $req['account']!==$account) throw new InvalidArgumentException('platform_account');
            $data=$this->dispatch($tenant,$account,$action,$params);
        }
        $raw=json_encode(compact('action','account','data'),JSON_THROW_ON_ERROR);
        return ['status'=>200,'body'=>$raw,'signature'=>$p->sign('response',$raw,$nonce)];
    }

    private function dispatch(string $tenant,string $account,string $action,array $args): array
    {
        $gateway=$this->gateway($tenant,$account);
        $t=$this->config['tenants'][$tenant];
        if ($action==='status' && !$args) return $gateway->status();
        if ($action==='management' && !$args) return $gateway->managementSession();
        if ($action==='onboarding') {
            $back=$t['origin'].$t['admin'];
            $returnUrl=$back.'?stripe=return';
            $refreshUrl=$back.'?stripe=refresh';
            if ($args!==compact('returnUrl','refreshUrl')) throw new InvalidArgumentException('platform_return');
            return ['url'=>$gateway->onboarding($returnUrl,$refreshUrl)];
        }
        $fields=['holdId','amount','currency','expiresAt'];
        if ($action==='intent') {
            if (array_keys($args)!==$fields || $args['currency']!=='eur' || !is_int($args['amount']) || $args['amount']<50) {
                throw new InvalidArgumentException('platform_offer');
            }
            $result=$gateway->intent(...$args);
            $this->ledger->remember($tenant,$account,$result['intent_id'],$args);
            return $result;
        }
        if (!in_array($action,['retrieve','capture','cancel','refund','refundStatus'],true)
            || !StripeEvidence::validIntent($args['intentId']??'')) {
            throw new InvalidArgumentException('platform_action');
        }
        $keys=['intentId'];
        if ($action!=='retrieve' && count($args)>1) array_push($keys,...$fields);
        if ($action==='refundStatus') $keys[]='refundId';
        if (array_keys($args)!==$keys) throw new InvalidArgumentException('platform_order');
        $id=$args['intentId'];
        $order=$this->ledger->order($tenant,$account,$id,isset($args['holdId'])?$args:[]);
        if ($action==='refundStatus') {
            $this->ledger->checkRefund($id,$args['refundId']);
            return $gateway->refundStatus($args['refundId'],$order);
        }
        $result=match ($action) {
            'retrieve'=>$gateway->retrieve($id),
            'capture'=>$gateway->capture($id,$order),
            'cancel'=>$gateway->cancel($id,$order),
            'refund'=>$gateway->refund($id,$order),
        };
        if ($action==='refund') {
            $this->ledger->rememberRefund($id,$result['refund_id']);
        } elseif ($result['intent_id']!==$id || $result['hold_id']!==$order['id']
            || $result['expires_at']!==(int)$order['expires_at'] || $result['currency']!==$order['currency']
            || $result['amount']!==(int)$order['amount']) {
            throw new RuntimeException('platform_order_mismatch');
        }
        return $result;
    }

    /** Return 204 only on ignored events or an acknowledged delivery. Stripe retries failures. */
    public function relay(#[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $signature): void
    {
        if (strlen($raw)>1048576 || $signature==='' || strlen($signature)>4096) throw new InvalidArgumentException('platform_event');
        try {
            $snapshot=Webhook::constructEvent($raw,$signature,$this->config['webhook_secret'])->toArray();
        } catch (SignatureVerificationException|\UnexpectedValueException|\TypeError) {
            throw new InvalidArgumentException('platform_event');
        }
        $account=$snapshot['account']??'';
        if (($snapshot['livemode']??null)!==($this->config['mode']==='live')
            || !is_string($account) || !preg_match('/^acct_[0-9a-zA-Z]+$/D',$account)) return;
        $this->ledger->check();
        $tenant=$this->ledger->tenant($account);
        if ($tenant==='') return; // A different application hosted by the same platform.
        if (!isset($this->profiles[$tenant]) || $this->account($tenant)!==$account) {
            throw new RuntimeException('platform_missing_tenant');
        }
        $item=$snapshot['data']['object']??[];
        $id=match ($item['object']??'') {
            'payment_intent'=>$item['id']??'',
            'refund'=>$item['payment_intent']??'',
            default=>'',
        };
        if (!is_string($id) || !StripeEvidence::validIntent($id) || !$this->ledger->knows($tenant,$account,$id)) return;
        $event=$this->gateway($tenant,$account)->webhook($raw,$signature);
        if ($event['type']==='ignored') return;
        $this->ledger->order($tenant,$account,$event['intent_id'],[
            'holdId'=>$event['hold_id'],'amount'=>$event['amount'],'currency'=>$event['currency'],'expiresAt'=>$event['expires_at']
        ]);
        if ($event['refund_id']) $this->ledger->rememberRefund($event['intent_id'],$event['refund_id']);
        $body=json_encode($event,JSON_THROW_ON_ERROR);
        $header=$this->profiles[$tenant]->sign('event',$body,bin2hex(random_bytes(16)));
        $response=($this->send)($this->config['tenants'][$tenant]['origin'].PlatformProtocol::EVENT_PATH,$body,$header);
        if (($response['status']??null)!==204) throw new RuntimeException('platform_delivery');
    }
}
