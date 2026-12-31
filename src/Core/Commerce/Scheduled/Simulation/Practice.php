<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Simulation;

use App\Core\Accounts\Domain\{Admission,AdmissionProvider,MailDelivery,ResetMessage};
use DomainException;

/** Isolated identities. No project provider, SMTP, push, payment key or real member data. */
final class Practice implements MailDelivery, AdmissionProvider
{
    private ?string $token=null;

    public static function environment(#[\SensitiveParameter] array $env): array
    {
        $key=$env['LIQUIDSTACK_WEBADMIN_SECURITY_KEY']??'';
        if (!is_string($key)||strlen($key)<32) throw new DomainException('admin');
        $secret=hash_hmac('sha256','scheduled-simulation-accounts-v1',$key,true);
        return [
            'LIQUIDSTACK_ACCOUNTS_SECURITY_KEY'=>rtrim(strtr(base64_encode($secret),'+/','-_'),'='),
            'SCHEDULED_SIMULATION'=>'1','SCHEDULED_SALES_ENABLED'=>'1','SCHEDULED_MAIL_ENABLED'=>'1',
            'SCHEDULED_PUSH_ENABLED'=>'0',
        ] + array_intersect_key($env,array_flip(['RAIZ','DEV_MODE','LIQUIDSTACK_DEV_PROJECT_ID',
            'LIQUIDSTACK_DEV_VITE_ORIGIN','SCHEDULED_WS_URL','SCHEDULED_WS_SECRET','SCHEDULED_WS_PUBLISH']));
    }

    public static function email(string $address): string
    {
        if (!preg_match('/\A[a-z0-9][a-z0-9._-]{0,40}@example\.test\z/D',$address)) {
            throw new DomainException('simulation_email');
        }
        return $address;
    }

    public function admit(string $canonicalEmail): Admission
    {
        self::email($canonicalEmail);
        return new Admission('simulation',bin2hex(random_bytes(16)),self::member($canonicalEmail)?'Socio de prueba':'Alumno de prueba');
    }

    public static function member(string $email): bool
    {
        return str_starts_with(self::email($email),'socio');
    }

    public function deliver(ResetMessage $message): void
    {
        $this->token=$message->token();
    }

    public function verification(): array
    {
        // This one-use credential is returned only to an authorized staff session
        // inside the isolated practice environment. Never persist it in logs or URLs.
        return $this->token ? ['verification'=>$this->token] : [];
    }
}
