<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Calendar\Http;
use App\Core\Http\Request;
use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\CalendarInlineCopyInput;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;

/** Shape/transport boundary; domain validation remains in CalendarService. */
final class CalendarRequestPolicy
{
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
    private const EVENT = ['public_id','lock_version','status','timezone','starts_local','ends_local','end_mode','all_day','category_ids','organizer_id','venue_id','phone','website','featured_media_id','featured_alt','localizations','recurrence'];
    private const DIRECTORY = ['public_id','lock_version','name','slug','color','phone','email','website','address','city','country','latitude','longitude','localizations'];
    public function accepts(string $operation, Request $request): bool
    {
        if (!$request->isValid() || !$request->hasValidHeaders() || $request->uploadedFiles() !== []) return false;
        if ($operation === 'days') {
            $query = $request->queryParams();
            $scope = $query['scope'] ?? '';
            return in_array($request->method(), ['GET', 'HEAD'], true) && !$request->formParams()
                && $this->keys($query, ['scope']) && is_string($scope)
                && ($scope === '' || CalendarPublicConfig::validSlug($scope));
        }
        if ($operation === 'saveDays') {
            $form = $request->formParams();
            $length = $request->header('Content-Length');
            return $request->method() === 'POST' && !$request->queryParams() && !$request->isMultipartFormData()
                && strtolower(explode(';', (string) $request->header('Content-Type'))[0]) === 'application/x-www-form-urlencoded'
                && strtolower((string) $request->header('Sec-Fetch-Site')) !== 'cross-site'
                && ($length === null || (preg_match('/\A[0-9]+\z/', $length) && (int) $length <= Request::MAX_BODY_BYTES))
                && $this->keys($form, ['csrf', 'plan']) && is_string($form['csrf'] ?? null)
                && strlen($form['csrf']) >= 32 && strlen($form['csrf']) <= 128
                && is_string($form['plan'] ?? null) && $form['plan'] !== '' && strlen($form['plan']) <= CalendarDayPlan::MAX_BYTES;
        }
        if($operation==='inlineContext'){
            $query=$request->queryParams();
            return in_array($request->method(),['GET','HEAD'],true)&&$request->formParams()===[]&&$this->keys($query,['id','locale'])
                &&is_string($query['id']??null)&&preg_match(self::UUID,$query['id'])===1
                &&is_string($query['locale']??null)&&preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/D',$query['locale'])===1;
        }
        if($operation==='inline'){
            $form=$request->formParams();
            if($request->method()!=='POST'||$request->queryParams()!==[]||$request->isMultipartFormData()||strtolower(explode(';',(string)$request->header('Content-Type'))[0])!=='application/x-www-form-urlencoded'||strtolower((string)$request->header('Sec-Fetch-Site'))==='cross-site')return false;
            if(count($form)!==7||!$this->keys($form,['csrf','id','locale','field','value','expected_revision','expected_hash']))return false;
            foreach($form as $value)if(!is_string($value))return false;
            $length=$request->header('Content-Length');if($length!==null&&(preg_match('/\A[0-9]+\z/D',$length)!==1||(int)$length>262144))return false;
            return strlen($form['csrf'])>=32&&strlen($form['csrf'])<=128&&preg_match(self::UUID,$form['id'])===1
                &&preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/D',$form['locale'])===1
                &&in_array($form['field'],CalendarInlineCopyInput::FIELDS,true)&&preg_match('/\A[1-9][0-9]{0,8}\z/D',$form['expected_revision'])===1
                &&preg_match('/\A[0-9a-f]{64}\z/D',$form['expected_hash'])===1&&$this->bounded($form,0);
        }
        if (in_array($operation, ['index','edit','new'], true)) {
            if (!in_array($request->method(), ['GET','HEAD'], true) || $request->formParams() !== []) return false;
            $query = $request->queryParams();
            if (!$this->keys($query, ['q','page','tab','id','saved'])) return false;
            foreach ($query as $value) if (!is_string($value) || strlen($value) > 200 || preg_match('//u', $value) !== 1) return false;
            return (!isset($query['page']) || preg_match('/\A[1-9][0-9]{0,3}\z/', $query['page']) === 1 && (int)$query['page']<=2001)
                && (!isset($query['id']) || preg_match(self::UUID, $query['id']) === 1)
                && (!isset($query['tab']) || in_array($query['tab'], ['events','categories','organizers','venues'], true))
                && (!isset($query['saved']) || $query['saved'] === '1');
        }
        if (!in_array($operation, ['saveEvent','saveDirectory','saveException'], true) || $request->method() !== 'POST' || $request->queryParams() !== [] || $request->isMultipartFormData()) return false;
        if (strtolower(explode(';', (string) $request->header('Content-Type'))[0]) !== 'application/x-www-form-urlencoded') return false;
        $length = $request->header('Content-Length');
        if ($length !== null && (preg_match('/\A[0-9]+\z/', $length) !== 1 || (int) $length > 262144)) return false;
        if (strtolower((string) $request->header('Sec-Fetch-Site')) === 'cross-site') return false;
        $form = $request->formParams();
        $keys = match ($operation) { 'saveEvent' => self::EVENT, 'saveDirectory' => array_merge(self::DIRECTORY,['kind']), default => ['event_public_id','lock_version','occurrence_key','action','starts_local','ends_local','end_mode'] };
        if (!$this->keys($form, array_merge(['csrf'], $keys)) || !is_string($form['csrf'] ?? null) || strlen($form['csrf']) > 128 || strlen($form['csrf']) < 32) return false;
        foreach ($form as $key=>$value) if (!in_array($key,['localizations','recurrence','category_ids'],true) && !is_string($value)) return false;
        if (isset($form['all_day']) && !in_array($form['all_day'],['0','1'],true)) return false;
        if (isset($form['end_mode']) && !in_array($form['end_mode'],['known','unknown'],true)) return false;
        foreach (['public_id','event_public_id','organizer_id','venue_id','featured_media_id'] as $key) if (isset($form[$key]) && $form[$key]!=='' && (!is_string($form[$key]) || preg_match(self::UUID,$form[$key])!==1)) return false;
        if (isset($form['category_ids'])) {
            if (!is_array($form['category_ids']) || !array_is_list($form['category_ids'])) return false;
            foreach ($form['category_ids'] as $value) if (!is_string($value) || $value!=='' && preg_match(self::UUID,$value)!==1) return false;
        }
        if ($operation==='saveDirectory' && !in_array($form['kind']??null,['categories','organizers','venues'],true)) return false;
        if (isset($form['category_ids']) && (!is_array($form['category_ids']) || !array_is_list($form['category_ids']))) return false;
        if (isset($form['localizations'])) {
            if (!is_array($form['localizations']) || count($form['localizations']) > 20) return false;
            foreach ($form['localizations'] as $locale=>$copy) {
                if (!is_string($locale) || preg_match('/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/', $locale)!==1 || !is_array($copy) || !$this->keys($copy,$operation==='saveDirectory'?['name']:['title','slug','description','description_format'])) return false;
                foreach ($copy as $value) if (!is_string($value)) return false;
                if (isset($copy['description_format']) && !in_array($copy['description_format'],['plain','html'],true)) return false;
            }
        }
        if (isset($form['recurrence'])) {
            if (!is_array($form['recurrence']) || !$this->keys($form['recurrence'],['frequency','interval','weekdays','until','count'])) return false;
            foreach ($form['recurrence'] as $key=>$value) if ($key==='weekdays' ? !is_array($value)||!array_is_list($value) : !is_string($value)) return false;
            foreach ($form['recurrence']['weekdays'] ?? [] as $value) if (!is_string($value)) return false;
        }
        return $this->bounded($form, 0);
    }
    public function sameOrigin(Request $request, string $origin): bool
    {
        $submitted = $request->header('Origin');
        return $request->method() !== 'POST' || $submitted === null || hash_equals($origin, $submitted);
    }
    public function input(string $operation, Request $request): array
    {
        $input = $request->formParams(); unset($input['csrf'], $input['kind']);
        $endMode=$input['end_mode']??null;unset($input['end_mode']);
        if (in_array($operation,['saveEvent','saveException'],true) && $endMode==='unknown') $input['ends_local']=null;
        $input['lock_version'] = $this->integer($input['lock_version'] ?? '0');
        foreach (['organizer_id','venue_id','phone','website','featured_media_id','featured_alt','latitude','longitude','email','slug','color','address','city','country'] as $key) if (array_key_exists($key, $input) && $input[$key] === '') $input[$key] = null;
        if ($operation === 'saveEvent') {
            $input['all_day'] = ($input['all_day'] ?? '0') === '1';
            $input['category_ids'] = array_values(array_filter($input['category_ids'] ?? [], static fn ($value): bool => $value !== ''));
            $localizations = $input['localizations'] ?? [];
            foreach ($localizations as $locale => $copy) {
                $format=$copy['description_format']??null; unset($copy['description_format']);
                if (count(array_filter($copy, static fn ($value): bool => !is_string($value) || trim($value) !== '')) === 0) { unset($localizations[$locale]); continue; }
                if ($format==='plain') {
                    $copy['description']=self::encodePlainText((string)($copy['description']??''));
                }
                $localizations[$locale]=$copy;
            }
            $input['localizations'] = $localizations;
            $recurrence = $input['recurrence'] ?? ['frequency' => 'none'];
            if (is_array($recurrence)) {
                $recurrence['interval'] = $this->integer($recurrence['interval'] ?? '1');
                $recurrence['weekdays'] = array_map(fn ($value) => $this->integer($value), is_array($recurrence['weekdays'] ?? null) ? $recurrence['weekdays'] : []);
                $recurrence['count'] = ($recurrence['count'] ?? '') === '' ? null : $this->integer($recurrence['count']);
                $recurrence['until'] = ($recurrence['until'] ?? '') === '' ? null : $recurrence['until'];
                if (($recurrence['frequency'] ?? 'none') !== 'weekly') $recurrence['weekdays'] = [];
                if (($recurrence['frequency'] ?? 'none') === 'none') $recurrence = ['frequency'=>'none'];
            }
            $input['recurrence'] = $recurrence;
        }
        if ($operation==='saveDirectory' && isset($input['localizations'])) foreach ($input['localizations'] as $locale=>$copy) if (trim((string)($copy['name']??''))==='') unset($input['localizations'][$locale]);
        foreach (['latitude','longitude'] as $key) if (isset($input[$key]) && is_string($input[$key]) && is_numeric($input[$key])) $input[$key] = (float) $input[$key];
        return $input;
    }
    public static function encodePlainText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if ($text === '') return '';
        $paragraphs = array_map(static fn(string $paragraph): string =>
            nl2br(htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false),
            preg_split('/\n{2,}/', $text)
        );
        return '<p>'.implode('</p><p>', $paragraphs).'</p>';
    }

    private function integer(mixed $value): mixed { return is_string($value) && preg_match('/\A[0-9]{1,9}\z/', $value) === 1 ? (int) $value : $value; }
    private function keys(array $data, array $allowed): bool { foreach (array_keys($data) as $key) if (!is_string($key) || !in_array($key, $allowed, true)) return false; return true; }
    private function bounded(mixed $value, int $depth): bool
    {
        if (is_string($value)) return strlen($value) <= 65536 && preg_match('//u', $value) === 1 && !str_contains($value, "\0");
        if (!is_array($value) || $depth > 4 || count($value) > 100) return false;
        foreach ($value as $key => $item) if (!(is_int($key) || is_string($key) && strlen($key) <= 64) || !$this->bounded($item, $depth + 1)) return false;
        return true;
    }
}
