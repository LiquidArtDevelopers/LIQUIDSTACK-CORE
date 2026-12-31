<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Accounts\AccountsService;
use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Accounts\Domain\{AccountsPolicy,AccountsSession,AdmissionProvider,InvalidActionToken,MailDelivery,ResetMessage};
use App\Core\Accounts\Http\{AccountsProjectLoader,AccountsProviderContext};
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\WebAdmin\Mail\{WebAdminMailTransportFactory,WebAdminMailMessage};
use DomainException;
use App\Core\Commerce\Scheduled\Simulation\Practice;
use App\Core\Accounts\Http\AccountsProviderSet;
use PDO;

final class Accounts
{
    private readonly AccountsService $service;
    private readonly AccountsPolicy $policy;
    private readonly string $cookie;
    private readonly string $memberHome;
    private readonly string $client;
    private ?AccountsSession $session;
    public readonly AccountsRepository $repo;
    private readonly ?Practice $practice;

    public function __construct(PDO $db,string $root,#[\SensitiveParameter] array $env,
        private readonly array $config,private readonly string $origin,private readonly string $locale,
        private readonly bool $local,?MailDelivery $delivery=null,?AdmissionProvider $membership=null,
        private readonly ?\Closure $writeCookie=null) {
        $cfg=(new AccountsConfigLoader())->load($root,$env);
        $this->memberHome=$cfg->publicPath($locale,'home');
        $context=new AccountsProviderContext($root,$env,$cfg);
        $loader=new AccountsProjectLoader();
        $this->practice=(($env['SCHEDULED_SIMULATION']??'')==='1'
            || ($env['SCHEDULED_STRIPE_TEST']??'')==='1')?new Practice():null;
        if ($this->practice && $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite') throw new DomainException('inventory_mode');
        $bindings=$this->practice?new AccountsProviderSet($this->practice,$this->practice):$loader->providers($root)->create($context);
        $this->cookie=$this->practice?($local?'':'__Host-').'sc_practice_'.($config['actor_scope']??throw new DomainException('admin')):$cfg->cookieName();
        $this->repo=new AccountsRepository($db,$cfg->tablePrefix());
        $this->client=$_SERVER['REMOTE_ADDR']??'';
        $mail=$this->practice??$delivery??new class($env,$origin,$config,$local) implements MailDelivery {
            public function __construct(#[\SensitiveParameter] private array $env,private string $origin,private array $cfg, private bool $local) {}
            public function deliver(ResetMessage $message): void {
                $language=isset($this->cfg['paths'][$message->locale()])?$message->locale():'es';
                $subject=$language==='eu'?'Ikastaroak · Egiaztatu helbide elektronikoa':'Cursos · Verifica tu correo';
                $url=$this->origin.$this->cfg['paths'][$language].'#verify='.$message->token();
                $intro=$language==='eu'?'Ezarri pasahitza zure kontuan sartzeko. Zuk eskatu ez baduzu, ez erabili esteka.':'Establece tu contraseña para acceder. Si no lo has pedido, ignora el mensaje.';
                $settings=($this->cfg['mail'])($this->env,$this->local);
                if (!$this->local && !$settings->isProductionSmtp()) throw new \RuntimeException('smtp');
                $transport=(new WebAdminMailTransportFactory())->create($settings);
                $transport->send(new WebAdminMailMessage($message->email(),null,$subject,$intro."\n\n".$url,
                    '<p>'.$intro.'</p><p><a href="'.htmlspecialchars($url,ENT_QUOTES).'">'.$subject.'</a></p>'));
            }
        };
        // The same admission policy serves native sign-up and the in-checkout form.
        // A denied or ambiguous identity must never fall back to a second account.
        $admission=$membership??$bindings->admission;
        $this->policy=$loader->policy($context);
        $this->service=new AccountsService($this->repo,$bindings->credentials,$admission,$mail,$this->policy,authentication:$bindings->authentication);
        $cookie=$_COOKIE[$this->cookie]??null;
        $this->session=$this->service->sessionReadonly(is_string($cookie)?$cookie:null);
    }
    public function id(): ?string {return $this->session?->principal()?->id();}
    public function requestToken(string $path,#[\SensitiveParameter] string $visitor): string {
        // Keep the five-minute seat owner stable while binding mutations to
        // the exact session that rendered the page, including across tabs.
        return hash_hmac('sha256',"courses\0".$path."\0".($this->session?->csrfToken()??'guest'),$visitor);
    }
    /** Recheck after acquiring the seat/chat lock. The session may have been
     * revoked or the member rate lost while the request was waiting to write. */
    public function verify(): void {
        if (!$this->session) return;
        $fresh=$this->service->sessionReadonly($this->session->token())?->principal();
        if (!$fresh || $fresh->id()!==$this->id() || (!$this->practice && $fresh->hasRole($this->config['member_role'])!==$this->member())) {
            throw new DomainException('csrf');
        }
    }
    public function display(): string {return $this->session?->principal()?->displayName()??'';}
    public function memberHome(): ?string {
        return !$this->practice && $this->session?->principal()?->hasPermission('portal') ? $this->memberHome : null;
    }
    public function member(): bool {
        $actor=$this->session?->principal();
        if (!$actor) return false;
        return $this->practice?Practice::member($actor->email()):$actor->hasRole($this->config['member_role']);
    }
    /** A public exercise never accepts a password, address or an account identifier.
     * The two profiles belong to this visitor's opaque cookie, across both languages.
     * Only the isolated Accounts store handles the synthetic email confirmation. */
    public function practiceLogin(string $owner,bool $member): string {
        if (!$this->practice || empty($this->config['public_practice']) || $this->session) throw new DomainException('disabled');
        $role=$member?'socio':'alumno';
        $suffix=substr($this->policy->digest('practice-address',$owner),0,24);
        $email=$role.'.demo.'.$suffix.'@example.test';
        $password='Demo.1-'.$this->policy->digest('practice-login',$role."\0".$owner);
        $credentials=['email'=>$email,'password'=>$password];
        if (!empty($this->repo->credentialByEmail($email)['password_hash'])) {
            $this->authenticate('login',$credentials);
        } else {
            $registration=$this->authenticate('register',['email'=>$email,'consent'=>true]);
            $this->authenticate('verify',$credentials+['repeat'=>$password,
                'code'=>$registration['verification']??throw new DomainException('limit')]);
        }
        return ucfirst($role).' · '.strtoupper(substr($suffix,0,6));
    }

    public function auth(string $action,#[\SensitiveParameter] array $data): array {
        // A staff rehearsal must never issue a reset for a public device's account.
        if ($this->practice && $action!=='logout' && (!empty($this->config['public_practice']) ||
            preg_match('/\A(?:socio|alumno)\.demo\./i',trim($data['email']??'')))) throw new DomainException('simulation_email');
        return $this->authenticate($action,$data);
    }

    private function authenticate(string $action,#[\SensitiveParameter] array $data): array {
        if ($action==='logout') {
            if ($this->session) $this->service->logout($this->session->token(),$this->session->csrfToken());
            $this->setCookie('',1);
            $this->session=null;
            return ['ok'=>true];
        }
        if ($this->session) throw new DomainException('already');
        if (!in_array($action,['login','register','verify'],true)) throw new DomainException('action');
        if ($action==='register' && ($data['consent']??null)!==true) throw new DomainException('consent');
        $email=AccountsService::canonicalEmail($data['email']??'')??throw new DomainException('email');
        if ($this->practice) Practice::email($email);
        $session=$this->service->beginSession($this->client);
        if ($action==='register') {
            $this->service->requestPasswordReset($session->token(),$session->csrfToken(),$email,$this->client,$this->locale);
            return ['ok'=>true]+($this->practice?->verification()??[]);
        }
        $password=$data['password']??'';
        if ($action==='verify') {
            // Confirm the address before consuming the one-use link. Core rechecks
            // expiry, version, account state and consumption under its own lock.
            $code=$data['code']??'';
            $ticket=is_string($code) && $this->service->resetTokenIsValid($code)
                ? $this->repo->action($this->policy->digest('action',$code)) : null;
            if (!$ticket || ($this->repo->account($ticket['account_id'])['email_canonical']??null)!==$email) {
                throw new InvalidActionToken();
            }
            $this->service->completePasswordReset($session->token(),$session->csrfToken(),$code,$password,$data['repeat']??'',$this->client);
        }
        $auth=$this->service->login($session->token(),$session->csrfToken(),$email,$password,$this->client);
        $this->setCookie($auth->token(),$auth->expiresAt()->getTimestamp());
        $this->session=$auth;
        return ['ok'=>true];
    }
    private function setCookie(#[\SensitiveParameter] string $value,int $expires): void {
        $write=$this->writeCookie??setcookie(...);
        if (!$write($this->cookie,$value,['expires'=>$expires,'path'=>'/','samesite'=>'Strict','secure'=>!$this->local,'httponly'=>true])) {
            throw new \RuntimeException('session_cookie');
        }
    }
}
