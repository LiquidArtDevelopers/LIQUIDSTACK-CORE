<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use DomainException;
use App\Core\Commerce\Scheduled\Simulation\{Cart, PublicAccess};

final class Portal
{
    private readonly Directory $dir;
    private readonly ?array $profile;
    private readonly ?int $user;
    public function __construct(private readonly Kernel $k, private readonly ?Accounts $auth,
        private readonly ?AdminGate $admin,private readonly string $owner,private readonly string $origin,
        #[\SensitiveParameter] private array $env,private readonly bool $publicPractice=false) {
        if (($env['SCHEDULED_STRIPE_TEST']??'')==='1' && (!$k->stripeTest() || $publicPractice)) throw new DomainException('disabled');
        if ($publicPractice && ($admin || !$auth || !$k->simulation())) throw new DomainException('disabled');
        $this->dir=new Directory($k->s,$k->recipients,$k->comm,$k->notify);
        $this->profile=$auth?->id()?$k->s->one('SELECT id,name,phone FROM sc_users WHERE account_id=?',[$auth->id()]):null;
        $this->user=$this->profile?(int)$this->profile['id']:null;
    }
    private function sales(): bool {
        return ($this->env['SCHEDULED_SALES_ENABLED']??'')==='1' && $this->k->hub->enabled()
            && ($this->k->stripeTest() || $this->k->acceptsPayments());
    }
    public function state(): array {
        $k=$this->k;
        // Claim anonymous lines before describing groups so duplicate releases appear immediately.
        $cart=$this->publicPractice?(new Cart($k))->items($this->owner,$this->user,$this->auth->member()):null;
        $groups=(new Catalog($k->db,$k->root,$this->env))->titles($k->plan->listing((bool)$this->admin));
        $state=['now'=>$k->s->now(),'settings'=>$this->admin?->settings??false,'sales'=>$this->sales(),
            'unread'=>($this->admin||$this->user)?$k->comm->unread($this->user,$this->admin?->id):0,
            'userId'=>$this->user,'groups'=>$groups,'bookings'=>($this->admin||$this->user)?$this->dir->bookings($this->user):[],
            'pushKey'=>($this->env['SCHEDULED_PUSH_ENABLED']??'')==='1'?($this->env['SCHEDULED_PUSH_PUBLIC_KEY']??''):''];
        if ($k->stripeTest()) $state['testPayments']=StripeTestPortal::payments($k);
        if ($this->admin) {
            if ($k->stripeTest()) {
                $state['testOpen']=StripeTestPortal::isOpen($k->db,$k->config);
            }
            if ($k->simulation()) $state['practiceOpen']=PublicAccess::isOpen($k->db,$k->config['simulation']);
            $revisions=Transfers::revisions($groups,$state['bookings']);
            $drafts=$k->plan->removableDrafts();
            $state['options']=(new CourseOptions($k->s,$k->config))->listing($groups);
            foreach ($groups as $index=>$g) {
                $state['groups'][$index]['merge_revision']=$revisions[$g['id']];
                $state['groups'][$index]['can_delete']=$this->admin->canPublish && isset($drafts[$g['id']]);
            }
            return $state+['people'=>$this->dir->people(bookings:$state['bookings']),'canPublish'=>$this->admin->canPublish,
                'mailEnabled'=>($this->env['SCHEDULED_MAIL_ENABLED']??'')==='1'];
        }
        $state['authenticated']=$this->auth->id()!==null;
        $state['member']=$this->auth->member();
        if ($home=$this->auth->memberHome()) $state['memberHome']=$home;
        $state['name']=$this->auth->display();
        $state['profile']=$this->profile;
        $h=$cart===null?$k->seats->active($this->owner,$this->user):null;
        if ($h && $h['status']==='held' && $this->user && !$h['user_id']) {
            try {
                $h=$k->seats->claim($h['id'],$this->owner,$this->user,$state['member']);
            } catch (DomainException $e) {
                if ($e->getMessage()==='duplicate') $k->seats->release($h['id'],$this->owner,$this->user);
                else throw $e;
                $h=null;
            }
        }
        $fields=['id','amount','group_id','currency','expires_at','status'];
        if ($k->stripeTest()) $fields[]='member_amount';
        if ($cart!==null) {
            $fields[]='member_amount';
            $state['cartEnabled']=true;
            $state['cartLimit']=Inventory::CART_LIMIT;
            $state['cart']=array_map(static fn(array $line)=>array_intersect_key($line,array_flip($fields)),$cart);
            $state['hold']=$state['cart'][0]??null;
        } else {
            $state['hold']=$h?array_intersect_key($h,array_flip($fields)):null;
        }
        foreach ($state['groups'] as &$g) unset($g['held'],$g['paid'],$g['retained'],$g['offered'],$g['predecessor'],$g['request_id'],$g['version']);
        return $state;
    }
    public function action(string $action,#[\SensitiveParameter] array $data): array {
        $k=$this->k;
        if ($k->stripeTest() && !$this->admin && !StripeTestPortal::allows($action)) throw new DomainException('disabled');
        if ($this->publicPractice && !PublicAccess::allows($action)) throw new DomainException('disabled');
        if ($action==='state') return $this->state();
        if ($action==='catalog' && !$this->admin && !$k->simulation()) {
            // Embedded views need the schedule and the user's seat markers, never profile or payment details.
            $view=array_intersect_key($this->state(),array_flip(['now','sales','groups','member','bookings','hold']));
            $view['bookings']=array_map(static fn(array $b)=>[
                'group_id'=>$b['group_id'],'status'=>$b['status'],
                ...($b['status']==='paid' && !empty($b['destination']) ? ['destination'=>(int)$b['destination']] : []),
            ],array_values(array_filter($view['bookings'],static fn(array $b)=>
                in_array($b['status'],['paid','capturing','refunding'],true))));
            if ($view['hold']) $view['hold']=['group_id'=>$view['hold']['group_id']];
            return $view;
        }
        if ($action==='ticket') return $k->hub->client($this->user,(bool)$this->admin);
        if (($action==='chat.queue'||$action==='merge') && ($this->env['SCHEDULED_MAIL_ENABLED']??'')!=='1') throw new DomainException('mail_disabled');
        if ($action==='chat.subscribe' && ($this->env['SCHEDULED_PUSH_ENABLED']??'')!=='1') throw new DomainException('push_disabled');
        if (str_starts_with($action,'chat.')) return $this->dir->chat($action,$data,$this->user,$this->admin?->id,$k->push);
        if ($this->admin) return $this->staff($action,$data);
        if ($action==='practice-login' && ($this->publicPractice || $k->stripeTest())) {
            if (!is_bool($data['member']??null) || count($data)!==1) throw new DomainException('invalid');
            $name=$this->auth->practiceLogin($this->owner,$data['member']);
            return ['id'=>$k->seats->customer($this->auth->id(),$name,'000000000')];
        }
        if ($action==='logout' && $k->stripeTest()) {
            $active=$k->seats->active($this->owner,$this->user);
            if ($active && $active['status']==='held') {
                $k->seats->release($active['id'],$this->owner,$this->user);
                if ($active['intent_id']) $this->settle($k->seats->get($active['id']));
            }
        }
        if ($action==='logout' && $this->publicPractice) {
            foreach ((new Cart($k))->clear($this->owner,$this->user) as $cancelled) $this->settle($cancelled);
        }
        if (in_array($action,['login','register','verify','logout'],true)) return $this->auth->auth($action,$data);
        if ($action==='profile' && $this->auth->id()) {
            if (($data['consent']??null)!==true) throw new DomainException('consent');
            return ['id'=>$k->seats->customer($this->auth->id(),$data['name']??'',$data['phone']??'')];
        }
        if ($action==='hold') {
            if (!$this->sales()||!$k->hub->healthy()) throw new DomainException('offline');
            $h=$k->seats->hold(Schedule::number($data['group']??0,PHP_INT_MAX),$this->owner,$this->user,
                $this->user && $this->auth->member(),$_SERVER['REMOTE_ADDR']??'',$this->publicPractice);
            return ['id'=>$h['id'],'expires_at'=>$h['expires_at']];
        }
        $id=$data['id']??'';
        if ($action==='release') {
            $k->seats->release($id,$this->owner,$this->user);
            $h=$k->seats->get($id);
            if ($h['intent_id']) $this->settle($h);
            return ['ok'=>true];
        }
        if (!$this->user) throw new DomainException('profile');
        if ($this->publicPractice && $action==='cart-pay') {
            if (!$this->sales()) throw new DomainException('offline');
            if (!is_array($data['ids']??null) || !is_string($data['scenario']??null) || count($data)!==2) {
                throw new DomainException('invalid');
            }
            return (new Cart($k))->pay($this->owner,$this->user,$this->auth->member(),$data['ids'],$data['scenario']);
        }
        if ($this->publicPractice && $action==='intent'
            && array_column($k->seats->cart($this->owner,$this->user),'id')!==[$id]) throw new DomainException('cart_changed');
        if ($action==='intent'&&$this->sales()) {
            if ($k->stripeTest() && !StripeTestPortal::payments($k)) throw new DomainException('disabled');
            $intent=$k->billing()->start($id,$this->owner,$this->user,$this->auth->member());
            if ($k->stripeTest() && (!str_starts_with($intent['publishable_key']??'','pk_test_')
                || ($intent['account_id']??null)!==$k->accountId())) throw new DomainException('inventory_mode');
            return $intent;
        }
        if ($action==='simulate' && $k->simulation() && $this->sales()) {
            if ($this->publicPractice) {
                return (new Cart($k))->pay($this->owner,$this->user,$this->auth->member(),[$id],$data['scenario']??'');
            }
            $gateway=$k->stripe();
            if (!$gateway instanceof Simulation\SimulatorGateway) throw new DomainException('inventory_mode');
            $h=$k->seats->claim($id,$this->owner,$this->user,$this->auth->member());
            if (!$h['intent_id'] || $h['account_ref']!==Simulation\SimulatorGateway::ACCOUNT) throw new DomainException('payment');
            $gateway->simulate($h['intent_id'],$data['scenario']??'');
            return ['status'=>$k->billing()->check($h)['status']];
        }
        if ($action==='check') {
            $h=$k->seats->get($id);
            if ((int)$h['user_id']!==$this->user) throw new DomainException('owner');
            if ($h['intent_id'] && in_array($h['status'],['held','capturing'],true)) $k->billing()->check($h);
            return ['status'=>$k->seats->bookingStatus($id)];
        }
        if ($action==='move' && is_bool($data['accept']??null)) {
            $h=(new Transfers($k->s,$k->plan))->decide(Schedule::number($id,PHP_INT_MAX),$this->user,$data['accept']);
            if (!$data['accept']) $this->settle($h);
            ($k->notify)($this->user);
            return ['ok'=>true];
        }
        throw new DomainException('action');
    }
    private function settle(array $h): void {
        try {$this->k->billing()->settle($h);} catch (\Throwable) {error_log('scheduled.payment.reconcile_required');}
    }
    private function staff(string $action,array $data): array {
        $k=$this->k;$actor=$this->admin->id;
        if ($action==='stripe-test-access' && $this->admin->settings && $k->stripeTest()) {
            if (!is_bool($data['open']??null)) throw new DomainException('invalid');
            $payments=$data['payments']??false;
            if (!is_bool($payments)) throw new DomainException('invalid');
            StripeTestPortal::change($k,$actor,$data['open'],$payments);
            return ['testOpen'=>$data['open'],'testPayments'=>StripeTestPortal::payments($k)];
        }
        if ($action==='practice-access' && $k->simulation() && $this->admin->settings) {
            if (!is_bool($data['open']??null)) throw new DomainException('invalid');
            PublicAccess::change($k,$actor,$data['open']);
            return ['practiceOpen'=>$data['open']];
        }
        $options=new CourseOptions($k->s,$k->config);
        if (in_array($action,['options.save','options.delete'],true)) {
            return $options->change($action,$data,$actor);
        }
        if ($action==='delete-draft') {
            $k->plan->removeDraft(Schedule::number($data['id']??null,PHP_INT_MAX),
                Schedule::number($data['version']??null,PHP_INT_MAX),$actor,$options);
            return ['ok'=>true];
        }
        if ($action==='save') {
            $g=$data['group']??[];
            $options->check($g);
            $k->plan->validate(['product_id'=>'validation']+$g);
            $k->s->transaction(static fn()=>true);
            $g=(new Catalog($k->db,$k->root,$this->env))->product($g,$g['request_id']??'');
            return ['id'=>$k->plan->save($g,$actor,$options)];
        }
        if ($action==='cancel-enrolment') {
            $cancelled=$k->seats->cancel(Schedule::text($data['id']??'',64),$actor,
                Schedule::number($data['group_id']??null,PHP_INT_MAX),Schedule::text($data['seat_action']??'',8));
            ($k->notify)($cancelled['user_id']);
            unset($cancelled['user_id']);
            return $cancelled;
        }
        if ($action==='refund') {
            $h=$k->seats->refund($data['id']??'',$actor);
            $this->settle($h);
            ($k->notify)((int)$h['user_id']);
            return ['status'=>$k->seats->get($h['id'])['status']];
        }
        if ($action==='merge') {
            $from=Schedule::number($data['from']??null,PHP_INT_MAX);
            $to=Schedule::number($data['to']??null,PHP_INT_MAX);
            $review=[$from=>$data['from_revision']??null,$to=>$data['to_revision']??null];
            $moves=(new Transfers($k->s,$k->plan,$k->comm))->propose($from,$to,$actor,$review,
                function(array $moves,array $source,array $dest) use ($k,$actor) {
            $paths=$k->stripeTest()?$k->config['stripe_test']['paths']:($k->simulation()?$k->config['simulation']['paths']:$k->config['paths']);
            $bilingual=isset($paths['eu']);
            $subject='Propuesta de cambio de grupo'.($bilingual?' · Talde aldaketa':'');
            $text=$source['title'].' · '.$source['label'].' → '.$dest['label'].' · '.$dest['venue'].' · '.$dest['room']."\n\n".
                'Consulta la propuesta y decide si aceptas el nuevo horario o solicitas el reembolso. Tu plaza original sigue reservada hasta que decidas.'."\n".
                ($bilingual?'Kontsultatu proposamena. Ordutegi berria onartu edo dirua itzultzeko eska dezakezu. Erabaki arte zure jatorrizko plaza gordeko dugu.'."\n":'').
                implode("\n",array_map(fn(string $path)=>$this->origin.$path.'#mine',array_values($paths)));
            $people=$this->dir->people(['user_ids'=>array_keys($moves)]);
            if (count($people)!==count($moves)) throw new DomainException('recipient');
            foreach ($moves as $user=>$move) $k->comm->send((int)$user,$actor,$text,'transfer-'.$move);
            $k->comm->queue($actor,'transfer-batch-'.min($moves),$people,$subject,$text);
            });
            foreach (array_keys($moves) as $user) ($k->notify)((int)$user);
            return ['count'=>count($moves)];
        }
        if ($action==='withdraw') {
            $id=Schedule::number($data['id']??null,PHP_INT_MAX);
            $user=(new Transfers($k->s,$k->plan,$k->comm))->withdraw($id,$actor,
                static function(int $user,array $group) use ($k,$actor,$id) {
                    $text=$group['title'].' · '.$group['label']."\n".
                        'Hemos retirado la propuesta de cambio. Conservas tu plaza y el horario original.'.
                        (isset($k->config['paths']['eu'])?"\n".'Aldaketa proposamena bertan behera utzi dugu. Zure lekua eta jatorrizko ordutegia mantenduko dituzu.':'');
                    $k->comm->send($user,$actor,$text,'withdraw-'.$id);
                });
            ($k->notify)($user);
            return ['ok'=>true];
        }
        if ($k->simulation()) throw new DomainException('action');
        if ($action==='connect-status') {
            if (!$k->configured(false)) return ['configured'=>false,'account_id'=>null];
            $gateway=$k->stripe();
            $info=['configured'=>true,'mode'=>$gateway->mode(),'inventory_mode'=>$k->inventoryMode()];
            return !$k->accountId()?$info+['account_id'=>null]:$gateway->status()+$info;
        }
        if ($action==='connect-create') {
            $k->s->transaction(static fn()=>true);
            if ($k->accountId()) return ['account_id'=>$k->accountId()];
            $acct=$k->stripe()->createAccount(parse_url($this->origin,PHP_URL_HOST));
            $k->s->transaction(function(int $now) use ($k,$acct,$actor) {
                if (!$k->accountId()) $k->s->run('INSERT INTO sc_settings(name,value) VALUES (?,?)',[$k->accountSetting(),$acct]);
                $k->s->audit($actor,'stripe.connect','account',$now);
            });
            return ['account_id'=>$k->accountId()];
        }
        if ($action==='connect-session') {
            $k->s->transaction(static fn()=>true);
            $session=$k->stripe()->managementSession();
            if ($k->stripeTest() && !str_starts_with($session['publishable_key']??'','pk_test_')) throw new DomainException('inventory_mode');
            return $session;
        }
        throw new DomainException('action');
    }
}
