<?php
declare(strict_types=1);
require_once __DIR__.'/_calendarResources.php';
/** Section/H2: calendar title 2–10 words; intro 10–35; labels 1–8. SSR owns 0/N days, no querying. */
function controller_sectionCalendar01(int $i=0,array $params=[]):string
{
    $data=$params['calendar']??null;if(!is_array($data)||($data['visible']??true)!==true||!is_array($data['labels']??null))return '';
    $labels=$data['labels'];$e='liquidstack_calendar_escape';$index=liquidstack_calendar_url($data['index_url']??null);if($index==='')return '';
    $levels=resolve_header_levels($params,'{header-primary}',2);$level=max(2,$levels['base']);$id='sectionCalendar01-'.sprintf('%02d',max(0,$i));
    $collection=is_array($data['collection']??null)?$data['collection']:[];$collectionKey=$collection['key']??'';$copy=is_array($collection['copy']??null)?$collection['copy']:[];
    $introBinding=liquidstack_calendar_copy_binding($copy['intro']??null);$intro=is_string($data['intro']??null)?$data['intro']:'';
    $introHtml=$intro!==''||$introBinding!==''?'<p'.$introBinding.'>'.$e($intro).'</p>':'';
    $inlineGroup=filter_var($_ENV['DEV_MODE']??false,FILTER_VALIDATE_BOOLEAN)&&$introBinding!==''?' data-inline-group="calendar-heading-'.sprintf('%02d',max(0,$i)).'"':'';
    $collectionAttribute='';$filterAttribute='';
    if(is_string($collectionKey)&&preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',$collectionKey)===1){$id='calendario-'.$collectionKey.'-'.sprintf('%02d',max(0,$i));$endpoint=liquidstack_calendar_url($collection['endpoint']??null);if($endpoint===''||!str_starts_with($endpoint,'/'))return '';$collectionAttribute=' data-calendar-collection="'.$e($collectionKey).'" data-calendar-endpoint="'.$e($endpoint).'"';if(($collection['show_category_filter']??false)!==true)$filterAttribute=' hidden';}
    $links='';foreach(['previous','today','next'] as $kind){$href=liquidstack_calendar_url($data['navigation'][$kind]??null);if($href!=='')$links.='<a data-calendar-nav href="'.$e($href).'">'.$e($labels[$kind]??$kind).'</a>';}
    $tabs='';foreach(['year','month','week'] as $view){$href=liquidstack_calendar_url($data['views'][$view]??null);if($href!=='')$tabs.='<a data-calendar-nav href="'.$e($href).'"'.(($data['view']??'')===$view?' aria-current="page"':'').'>'.$e($labels[$view]??$view).'</a>';}
    $allBinding = liquidstack_calendar_copy_binding($copy['all'] ?? null);
    $options = '<option value=""' . $allBinding . '>' . $e($labels['all'] ?? '') . '</option>';
    $hasOptionBinding = $allBinding !== '';
    foreach ($data['categories'] ?? [] as $category) {
        if (!is_array($category) || !is_string($category['slug'] ?? null)
            || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $category['slug'])) continue;
        $binding = liquidstack_calendar_copy_binding($category['name_copy'] ?? null);
        $hasOptionBinding = $hasOptionBinding || $binding !== '';
        $options .= '<option value="' . $e($category['slug']) . '"'
            . (($data['category'] ?? null) === $category['slug'] ? ' selected' : '')
            . $binding . '>' . $e($category['name'] ?? '') . '</option>';
    }
    // A native select popup consumes double-clicks. The visible label is the other entry point.
    if ($filterAttribute === '' && $hasOptionBinding && filter_var($_ENV['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        $filterAttribute = ' data-inline-group="' . $id . '-filter"';
    }
    return render('App/templates/_sectionCalendar01.html', [
        '{id}' => $id,
        '{collection-attributes}' => $collectionAttribute,
        '{inline-group}' => $inlineGroup,
        '{filter-hidden}' => $filterAttribute,
        '{heading}' => '<h' . $level . ' id="' . $id . '-heading"' . liquidstack_calendar_copy_binding($copy['heading'] ?? null)
            . '>' . $e($data['heading'] ?? $labels['title'] ?? '') . '</h' . $level . '>',
        '{intro}' => $introHtml,
        '{navigation}' => $links,
        '{views}' => $tabs,
        '{index-url}' => $e($index . ($collectionAttribute !== '' ? '#' . $id : '')),
        '{view}' => $e($data['view'] ?? 'month'),
        '{date}' => $e($data['date'] ?? ''),
        '{category-label}' => $e($labels['category'] ?? ''),
        '{category-options}' => $options,
        '{filter-label}' => $e($labels['filter'] ?? ''),
        '{loading}' => $e($labels['loading'] ?? ''),
        '{error}' => $e($labels['error'] ?? ''),
        '{grid}' => is_string($params['{grid}'] ?? null) ? $params['{grid}'] : '',
    ]);
}
