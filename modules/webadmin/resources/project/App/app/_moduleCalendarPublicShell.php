<?php
declare(strict_types=1);

use App\Core\WebAdmin\Calendar\Public\CalendarPublicPage;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicSecurity;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicText;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicAssetSet;

// Managed presentation-only support. The native provider owns HTTP, data and CSP.
if(!isset($calendarPage,$calendarSecurity)||!$calendarPage instanceof CalendarPublicPage||!$calendarSecurity instanceof CalendarPublicSecurity)throw new RuntimeException('calendar.public.page_unavailable');
require_once \App\Core\Support\Paths::projectRoot().'/App/controllers/_calendarResources.php';
$lang=$calendarPage->locale;$url=$calendarPage->canonicalPath;$resources='calendar';$content='calendar';$languageReactive=true;$languageDocumentCache=false;$languagePreserveQuery=false;$cspNonce=$calendarSecurity->nonce;
$calendarLabels=$calendarPage->data['labels']??CalendarPublicText::labels($lang);$calendarData=$calendarPage->data;$calendarEvent=$calendarPage->event;$calendarUpcoming=$calendarPage->upcoming;$calendarCategoryCss=$calendarPage->categoryCss();$escape=CalendarPublicText::escape(...);
$root=isset($calendarContext)?$calendarContext->projectRoot():\App\Core\Support\Paths::projectRoot();
$calendarAssets=CalendarPublicAssetSet::forProject($root,isset($calendarContext)?$calendarContext->environment():$_ENV);$css=$calendarAssets->stylesheets();$js=$calendarAssets->script();
foreach(['global','calendar'] as $catalogName){$catalogFile=$root.'/App/config/languages/'.$catalogName.'/'.$lang.'.json';if(!is_file($catalogFile)||is_link($catalogFile))continue;$catalog=json_decode((string)file_get_contents($catalogFile));if(!is_object($catalog))continue;foreach(get_object_vars($catalog) as $key=>$value)$GLOBALS[$key]=$value;}
$GLOBALS['calendar_dynamic_h1']=(object)['text'=>$calendarPage->title];
$calendarMetadata=is_array($calendarPage->data['metadata']??null)?$calendarPage->data['metadata']:[];$calendarSeoTitle=is_string($calendarMetadata['title']??null)?$calendarMetadata['title']:$calendarPage->title;$calendarSeoDescription=is_string($calendarMetadata['description']??null)?$calendarMetadata['description']:$calendarPage->description;
$title=(object)['text'=>$calendarSeoTitle];$description=(object)['content'=>$calendarSeoDescription,'text'=>$calendarSeoDescription];$GLOBALS['title']=$title;$GLOBALS['description']=$description;
$pageMeta=['type'=>'website','title'=>$calendarSeoTitle,'headline'=>$calendarPage->title,'description'=>$calendarSeoDescription,'canonical'=>$calendarSecurity->origin.$calendarPage->canonicalPath,'image'=>isset($calendarEvent['media']['src'])?$calendarSecurity->origin.$calendarEvent['media']['src']:null,'alternates'=>[]];
$languageAlternates=[];foreach($calendarPage->alternates as $locale=>$path){$pageMeta['alternates'][$locale]=$calendarSecurity->origin.$path;$languageAlternates[$locale]=$path;}
$robots=(object)['content'=>$calendarSecurity->noindex?'noindex,nofollow':'index,follow'];
$calendarSchema=$calendarPage->structuredData;if($calendarSchema!==null){$calendarSchema['url']=$pageMeta['canonical'];if(isset($calendarSchema['image'])&&str_starts_with($calendarSchema['image'],'/'))$calendarSchema['image']=$calendarSecurity->origin.$calendarSchema['image'];}
$calendarInlineTitle=liquidstack_calendar_inline_field($calendarEvent['inline']??null,'title');if($calendarInlineTitle==='')$calendarInlineTitle=' data-lang="calendar_dynamic_h1" data-lang-format="ssr"';
$calendarHero=controller('heroCalendar01',90,[
    'media'=>$calendarEvent['media']??null,
    'inline'=>$calendarEvent['inline']??null,
    'fallback'=>$calendarPage->kind === 'event' ? 'arc' : 'text',
    '{content}'=>controller('moduleH1Type04',90,['{eyebrow}'=>'','{intro}'=>'','{header-primary}'=>'<h1 class="moduleH1Type04-title"'.$calendarInlineTitle.'>'.$escape($calendarPage->title).'</h1>']),
]);
unset($root,$catalogName,$catalogFile,$catalog,$key,$value,$locale,$path,$calendarAssets,$calendarMetadata,$calendarSeoTitle,$calendarSeoDescription);
