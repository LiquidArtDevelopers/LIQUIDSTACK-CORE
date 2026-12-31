<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Commerce\Scheduled\Communications\{Communications,Push,Recipients};
use App\Core\Commerce\Scheduled\Realtime\Hub;
use App\Core\Commerce\Scheduled\Payments\{PaymentGateway,RemoteGateway,StripeConnect};
use PDO;
use App\Core\Commerce\Scheduled\Simulation\SimulatorGateway;

final class Kernel
{
    public readonly Store $s;
    public readonly Schedule $plan;
    public readonly Inventory $seats;
    public readonly Communications $comm;
    public readonly Recipients $recipients;
    public readonly Push $push;
    public readonly Hub $hub;
    public readonly Realtime\Outbox $outbox;
    public readonly \Closure $notify;
    public readonly array $config;

    public static function connect(string $root,array $env): PDO {
        $config=require $root.'/App/config/modules/commerce.php';
        return (new ConfiguredPdoConnectionFactoryResolver())->resolve($config['database']['connection'],$env)->connect();
    }
    public function __construct(
        public readonly PDO $db,public readonly string $root,#[\SensitiveParameter] private array $env,?\Closure $gate=null
    ) {
        $this->config=require $root.'/App/config/scheduled.php';
        $this->hub=Hub::fromEnvironment($env);
        $this->notify=fn(int $id)=>$this->hub->notify($id);
        $this->outbox=new Realtime\Outbox($db);
        $this->s=new Store($db,null,fn()=>$this->outbox->flush($this->hub,$this->s->deadlines(...)), $gate,
            fn(int $id)=>$this->outbox->availability($id));
        $this->plan=new Schedule($this->s,new \DateTimeZone($this->config['timezone']));
        $this->seats=new Inventory($this->s,$this->plan);
        $this->recipients=Recipients::fromProject($db,$root,$env);
        $this->comm=new Communications($db,null,$this->config['country_code'],$gate,recipients:$this->recipients);
        $this->push=new Push($db,null,$gate,recipients:$this->recipients);
    }
    public function schema(bool $includeExistingIndexes = false): array {
        return [...$this->s->schema($includeExistingIndexes),...$this->comm->schema(),...$this->outbox->schema()];
    }
    public function simulation(): bool {
        return ($this->env['SCHEDULED_SIMULATION']??'')==='1' && !$this->s->mysql()
            && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && $this->s->scalar("SELECT value FROM sc_settings WHERE name='simulation_workspace'")==='scheduled-simulation-v1'
            && $this->inventoryMode()==='test';
    }
    public function stripeTest(): bool {
        return ($this->env['SCHEDULED_STRIPE_TEST']??'')==='1'
            && ($this->env['SCHEDULED_SIMULATION']??'')!=='1'
            && ($this->env['SCHEDULED_PLATFORM_MODE']??'')==='test'
            && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && $this->s->scalar("SELECT value FROM sc_settings WHERE name='stripe_test_workspace'")==='scheduled-stripe-test-v1'
            && $this->inventoryMode()==='test';
    }
    public function remote(): bool {
        foreach (array_keys($this->env) as $key) if (str_starts_with((string)$key,'SCHEDULED_PLATFORM_')) return true;
        return false;
    }
    public function configured(bool $requiresWebhook=true): bool {
        if (($this->env['SCHEDULED_SIMULATION']??'')==='1') return $this->simulation();
        if (($this->env['SCHEDULED_STRIPE_TEST']??'')==='1' && !$this->stripeTest()) return false;
        if ($this->remote()) return RemoteGateway::configured($this->env);
        return !empty($this->env['SCHEDULED_STRIPE_SECRET_KEY']) && !empty($this->env['SCHEDULED_STRIPE_PUBLISHABLE_KEY'])
            && (!$requiresWebhook || !empty($this->env['SCHEDULED_STRIPE_WEBHOOK_SECRET']));
    }
    public function accountSetting(): string {
        $profile=$this->remote()
            ? ['platform',$this->env['SCHEDULED_PLATFORM_TENANT']??'', $this->env['SCHEDULED_PLATFORM_MODE']??'', $this->env['SCHEDULED_PLATFORM_URL']??'']
            : ['direct',$this->env['SCHEDULED_STRIPE_PUBLISHABLE_KEY']??''];
        return 'stripe:'.substr(hash('sha256',json_encode($profile,JSON_THROW_ON_ERROR)),0,48);
    }
    public function accountId(): string {
        if ($this->simulation()) return SimulatorGateway::ACCOUNT;
        return trim($this->env['SCHEDULED_STRIPE_ACCOUNT_ID']??'')?:(string)$this->s->scalar('SELECT value FROM sc_settings WHERE name=?',[$this->accountSetting()]);
    }
    public function stripe(): PaymentGateway {
        if (($this->env['SCHEDULED_SIMULATION']??'')==='1') {
            if (!$this->simulation()) throw new \DomainException('inventory_mode');
            return new SimulatorGateway($this->db);
        }
        if (($this->env['SCHEDULED_STRIPE_TEST']??'')==='1' && !$this->stripeTest()) {
            throw new \DomainException('inventory_mode');
        }
        $env=['SCHEDULED_STRIPE_ACCOUNT_ID'=>$this->accountId()]+$this->env;
        return $this->remote()?RemoteGateway::fromEnvironment($env,$this->db):StripeConnect::fromEnvironment($env);
    }
    /** A deployment may inspect a sandbox merchant without lending it live capacity. */
    public function inventoryMode(): string {
        return (string)$this->s->scalar("SELECT value FROM sc_settings WHERE name='inventory_mode'");
    }
    public function bindInventory(string $mode): void {
        if (!in_array($mode,['test','live'],true)) throw new \DomainException('inventory_mode');
        $this->s->transaction(function() use ($mode) {
            $current=$this->inventoryMode();
            if ($current===$mode) return;
            if ($current!=='' || $this->s->scalar('SELECT 1 FROM sc_holds LIMIT 1')
                || ($mode==='test' && ($this->s->scalar('SELECT 1 FROM sc_groups LIMIT 1')
                    || ($this->env['LIQUIDSTACK_SHARED_PRODUCTION']??'')==='1'))) {
                throw new \DomainException('inventory_in_use');
            }
            $this->s->run("INSERT INTO sc_settings(name,value) VALUES ('inventory_mode',?)",[$mode]);
        });
    }
    public function acceptsPayments(): bool {
        if (!$this->configured() || $this->accountId()==='') return false;
        try {
            return $this->inventoryMode()===$this->stripe()->mode();
        } catch (\InvalidArgumentException|\TypeError) {
            return false;
        }
    }
    public function billing(): Billing {
        $gateway=$this->stripe();
        if ($gateway->mode()!==$this->inventoryMode()) throw new \DomainException('inventory_mode');
        return new Billing($this->s,$this->seats,$gateway,$this->notify);
    }
    public function restore(): bool {
        $deadlines=[];
        foreach ($this->s->rows("SELECT id FROM sc_groups WHERE state='open'") as $g) {
            $deadlines[(int)$g['id']]=$this->s->deadlines((int)$g['id']);
        }
        return !$deadlines || $this->hub->restore($deadlines);
    }
}
