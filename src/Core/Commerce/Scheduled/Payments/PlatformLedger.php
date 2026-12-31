<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

use PDO;
use PDOException;
use RuntimeException;
use InvalidArgumentException;

/** Isolated database on the platform. Never store a secret, payment method or person here. */
final class PlatformLedger
{
    public function __construct(private readonly PDO $db, private readonly string $deployment)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if (!in_array($db->getAttribute(PDO::ATTR_DRIVER_NAME),['mysql','sqlite'],true)) {
            throw new InvalidArgumentException('platform_database');
        }
    }

    /** Explicit CLI initialization, never called when handling HTTP. */
    public function install(): void
    {
        $options=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
        foreach ([
            'deployment'=>'id INTEGER PRIMARY KEY, profile VARCHAR(64) NOT NULL',
            'tenants'=>'tenant VARCHAR(40) PRIMARY KEY, origin VARCHAR(265) UNIQUE NOT NULL, account VARCHAR(120) UNIQUE',
            'nonces'=>'id VARCHAR(64) PRIMARY KEY, expires BIGINT NOT NULL',
            'orders'=>'intent_id VARCHAR(150) PRIMARY KEY, tenant VARCHAR(40) NOT NULL, account_ref VARCHAR(120) NOT NULL,
                id VARCHAR(128) NOT NULL, amount INTEGER NOT NULL, currency VARCHAR(3) NOT NULL, expires_at BIGINT NOT NULL,
                UNIQUE (tenant,id), FOREIGN KEY(tenant) REFERENCES sp_tenants(tenant)',
            'refunds'=>'refund_id VARCHAR(150) PRIMARY KEY, intent_id VARCHAR(150) NOT NULL,
                FOREIGN KEY(intent_id) REFERENCES sp_orders(intent_id)',
        ] as $table=>$definition) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS sp_{$table} ($definition)$options");
        }
        $this->run('INSERT INTO sp_deployment (id,profile) SELECT 1,? WHERE NOT EXISTS (SELECT 1 FROM sp_deployment WHERE id=1)',[$this->deployment]);
        $this->check();
    }

    public function check(): void
    {
        if ($this->run('SELECT profile FROM sp_deployment WHERE id=1')->fetchColumn()!==$this->deployment) {
            throw new RuntimeException('platform_database_identity');
        }
    }

    private function run(string $query,array $params=[]): \PDOStatement
    {
        $s=$this->db->prepare($query);
        $s->execute($params);
        return $s;
    }

    public function provision(string $tenant,string $origin,string $account): void
    {
        $this->run('INSERT INTO sp_tenants (tenant,origin) SELECT ?,? WHERE NOT EXISTS (SELECT 1 FROM sp_tenants WHERE tenant=?)',[$tenant,$origin,$tenant]);
        $this->account($tenant,$origin);
        if ($account!=='') $this->bind($tenant,$account);
    }

    public function bind(string $tenant,string $account): void
    {
        $this->run('UPDATE sp_tenants SET account=? WHERE tenant=? AND account IS NULL',[$account,$tenant]);
        if ($this->tenant($account)!==$tenant) throw new RuntimeException('platform_account_conflict');
    }

    public function account(string $tenant,string $origin): string
    {
        $row=$this->run('SELECT origin,account FROM sp_tenants WHERE tenant=?',[$tenant])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['origin']!==$origin) throw new RuntimeException('platform_not_provisioned');
        return $row['account']??'';
    }

    public function tenant(string $account): string
    {
        return (string)$this->run('SELECT tenant FROM sp_tenants WHERE account=?',[$account])->fetchColumn();
    }

    public function claim(string $tenant,string $nonce): void
    {
        $this->run('DELETE FROM sp_nonces WHERE expires<?',[time()]);
        try {
            $this->run('INSERT INTO sp_nonces (id,expires) VALUES (?,?)',[
                hash('sha256',$tenant.':'.$nonce),time()+2*PlatformProtocol::TTL+1
            ]);
        } catch (PDOException $e) {
            if ($e->getCode()==='23000') throw new InvalidArgumentException('platform_replay');
            throw $e;
        }
    }

    public function remember(string $tenant,string $account,string $intent,array $offer): void
    {
        try {
            $this->run('INSERT INTO sp_orders (intent_id,tenant,account_ref,id,amount,currency,expires_at) VALUES (?,?,?,?,?,?,?)',
                [$intent,$tenant,$account,$offer['holdId'],$offer['amount'],$offer['currency'],$offer['expiresAt']]);
        } catch (PDOException $e) {
            if ($e->getCode()!=='23000') throw $e;
            // Another request may have already persisted this exact Stripe idempotency key.
            $this->order($tenant,$account,$intent,$offer);
        }
    }

    public function order(string $tenant,string $account,string $intent,array $offer=[]): array
    {
        $order=$this->run('SELECT * FROM sp_orders WHERE tenant=? AND account_ref=? AND intent_id=?',[$tenant,$account,$intent])->fetch(PDO::FETCH_ASSOC);
        if (!$order || ($offer && ($order['id']!==$offer['holdId'] || (int)$order['amount']!==$offer['amount']
            || $order['currency']!==$offer['currency'] || (int)$order['expires_at']!==$offer['expiresAt']))) {
            throw new InvalidArgumentException('platform_order_scope');
        }
        // Preserve the adapter's no-second-refund guard even if Stripe's list is temporarily empty.
        $order['refund_id']=$this->run('SELECT refund_id FROM sp_refunds WHERE intent_id=? LIMIT 1',[$intent])->fetchColumn()?:null;
        return $order;
    }

    public function knows(string $tenant,string $account,string $intent): bool
    {
        return (bool)$this->run('SELECT 1 FROM sp_orders WHERE tenant=? AND account_ref=? AND intent_id=?',[$tenant,$account,$intent])->fetchColumn();
    }

    public function rememberRefund(string $intent,string $refund): void
    {
        try {
            $this->run('INSERT INTO sp_refunds (refund_id,intent_id) VALUES (?,?)',[$refund,$intent]);
        } catch (PDOException $e) {
            if ($e->getCode()!=='23000') throw $e;
            $this->checkRefund($intent,$refund);
        }
    }

    public function checkRefund(string $intent,string $refund): void
    {
        if (!$this->run('SELECT 1 FROM sp_refunds WHERE intent_id=? AND refund_id=?',[$intent,$refund])->fetchColumn()) {
            throw new InvalidArgumentException('platform_refund_scope');
        }
    }
}
