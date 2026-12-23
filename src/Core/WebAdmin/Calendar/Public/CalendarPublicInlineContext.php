<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Public;

use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\CalendarInlineCopyInput;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use InvalidArgumentException;

/** Public routing/version metadata only. Authorization and CSRF stay in Admin. */
final class CalendarPublicInlineContext
{
    public function __construct(private readonly string $adminPath)
    {
        if(preg_match('~\A/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\z~',$adminPath)!==1)throw new InvalidArgumentException('calendar.inline.path_invalid');
    }
    public static function forProject(ModuleRuntimeContext $context):?self
    {
        $config=(new WebAdminConfigLoader())->load($context->projectRoot(),$context->environment());
        $path=(new WebAdminRoutePolicy())->resolve($context->projectRoot(),$config->basePath(),$context->languages())->registeredPath();
        return $path===null?null:new self($path);
    }
    public function metadata(array $event,string $locale):?array
    {
        $id=$event['public_id']??null;$revision=$event['lock_version']??null;
        if(!is_string($id)||preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',$id)!==1
            || !is_int($revision)||$revision<1||!in_array($event['status']??null,['published','cancelled'],true)
            ||!is_array($event['localizations'][$locale]??null))return null;
        $hash=$event['_calendar_copy_hash']??CalendarInlineCopyInput::fingerprint($event);if(!is_string($hash)||preg_match('/\A[a-f0-9]{64}\z/',$hash)!==1)return null;
        return ['provider'=>'calendar','owner'=>'admin','event_id'=>$id,'locale'=>$locale,'revision'=>$revision,'hash'=>$hash,
            'context'=>$this->adminPath.'/calendar/inline/context','save'=>$this->adminPath.'/calendar/inline'];
    }
}
