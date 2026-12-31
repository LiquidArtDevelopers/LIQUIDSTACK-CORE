<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** A single tenant key. No Stripe platform secret or shared webhook secret on customer sites. */
final class RemoteGateway implements PaymentGateway
{
    private function __construct(
        private readonly PlatformProtocol $profile,
        private readonly string $account,
        private readonly PDO $db,
        private readonly Closure $send,
    ) {}

    private static function profile(#[\SensitiveParameter] array $env): PlatformProtocol
    {
        foreach (['SECRET_KEY','PUBLISHABLE_KEY','WEBHOOK_SECRET'] as $name) {
            if (trim((string)($env['SCHEDULED_STRIPE_'.$name]??''))!=='') {
                throw new InvalidArgumentException('platform_mixed_credentials');
            }
        }
        if (!preg_match('/^(?:acct_[A-Za-z0-9]{1,115})?$/D', $env['SCHEDULED_STRIPE_ACCOUNT_ID']??'')) {
            throw new InvalidArgumentException('platform_account');
        }
        return new PlatformProtocol(
            $env['SCHEDULED_PLATFORM_URL']??'', $env['SCHEDULED_PLATFORM_TENANT']??'',
            $env['SCHEDULED_PLATFORM_MODE']??'', $env['SCHEDULED_PLATFORM_KEY']??''
        );
    }

    public static function configured(#[\SensitiveParameter] array $env): bool
    {
        try {
            self::profile($env);
            return true;
        } catch (InvalidArgumentException|\TypeError) {
            return false;
        }
    }

    public static function fromEnvironment(#[\SensitiveParameter] array $env, PDO $db, ?Closure $send=null): self
    {
        return new self(self::profile($env),$env['SCHEDULED_STRIPE_ACCOUNT_ID']??'',$db,$send??PlatformProtocol::post(...));
    }

    public function mode(): string {return $this->profile->mode;}

    public function __debugInfo(): array
    {
        return ['account_id'=>$this->account,'tenant'=>$this->profile->tenant,'mode'=>$this->profile->mode];
    }

    private function call(string $action, array $params=[]): array
    {
        if ($this->db->inTransaction()) throw new RuntimeException('platform_inside_transaction');
        if (($this->account==='')!==($action==='create')) throw new InvalidArgumentException('platform_account');
        $nonce=bin2hex(random_bytes(16));
        $body=json_encode(['action'=>$action,'account'=>$this->account,'params'=>$params],JSON_THROW_ON_ERROR);
        $p=$this->profile;
        $r=($this->send)($p->origin.$p->path(),$body,$p->sign('request',$body,$nonce));
        if (($r['status']??null)!==200 || $p->verify('response',$r['body'],$r['signature'])!==$nonce) {
            throw new RuntimeException('platform_response');
        }
        $reply=PlatformProtocol::decode($r['body']);
        if (($reply['action']??null)!==$action || !is_array($reply['data']??null)
            || !preg_match('/^acct_[A-Za-z0-9]{1,115}$/D',$reply['account']??'')
            || ($this->account!=='' && $reply['account']!==$this->account)
            || ($reply['data']['account_id']??$reply['account'])!==$reply['account']) {
            throw new RuntimeException('platform_scope');
        }
        return $reply['data'];
    }

    public function createAccount(string $tenant): string
    {
        return $this->call('create',['host'=>$tenant])['account_id'];
    }

    public function status(): array {return $this->call('status');}
    public function managementSession(): array {return $this->call('management');}

    public function onboarding(string $returnUrl, string $refreshUrl): string
    {
        return $this->call('onboarding',compact('returnUrl','refreshUrl'))['url'];
    }

    public function intent(string $holdId,int $amount,string $currency,int $expiresAt): array
    {
        return $this->call('intent',compact('holdId','amount','currency','expiresAt'));
    }

    public function retrieve(string $intentId): array
    {
        return $this->call('retrieve',compact('intentId'));
    }

    private function order(string $intentId, ?array $hold): array
    {
        if (!$hold) return ['intentId'=>$intentId];
        if ($hold['intent_id']!==$intentId || $hold['account_ref']!==$this->account) {
            throw new InvalidArgumentException('platform_order');
        }
        return ['intentId'=>$intentId,'holdId'=>$hold['id'],'amount'=>(int)$hold['amount'],
            'currency'=>$hold['currency'],'expiresAt'=>(int)$hold['expires_at']];
    }

    public function capture(string $intentId,?array $hold=null): array
    {
        return $this->call('capture',$this->order($intentId,$hold));
    }

    public function cancel(string $intentId,?array $hold=null): array
    {
        return $this->call('cancel',$this->order($intentId,$hold));
    }

    public function refund(string $intentId,?array $hold=null): array
    {
        return $this->call('refund',$this->order($intentId,$hold));
    }

    public function refundStatus(string $refundId,array $hold): array
    {
        return $this->call('refundStatus',$this->order($hold['intent_id'],$hold)+['refundId'=>$refundId]);
    }

    public function webhook(#[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $signature): array
    {
        if ($this->account==='') throw new InvalidArgumentException('platform_account');
        $nonce=$this->profile->verify('event',$raw,$signature);
        $e=PlatformProtocol::decode($raw);
        if (($e['account_id']??null)!==$this->account || !StripeEvidence::validHold($e['hold_id']??'')
            || !StripeEvidence::validIntent($e['intent_id']??'') || !preg_match('/^evt_[A-Za-z0-9]{1,128}$/D',$e['event_id']??'')
            || !in_array($e['type']??'', ['authorized','paid','canceled','refunded','refund_pending','refund_failed'],true)) {
            throw new InvalidArgumentException('platform_event');
        }
        // Each delivery has a new nonce. The inventory also deduplicates by stable Stripe event ID.
        $this->db->prepare("DELETE FROM sc_settings WHERE name LIKE 'pay-nonce-%' AND value<?")->execute([(string)time()]);
        $this->db->prepare("INSERT INTO sc_settings(name,value) VALUES (?,?)")->execute([
            'pay-nonce-'.$nonce,(string)(time()+2*PlatformProtocol::TTL+1)
        ]);
        return $e;
    }
}
