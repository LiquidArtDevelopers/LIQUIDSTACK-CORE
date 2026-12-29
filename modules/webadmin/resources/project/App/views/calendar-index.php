<?php require __DIR__.'/../app/_moduleCalendarPublicIndex.php'; ?>
<!doctype html><html lang="<?= $escape($lang) ?>"><head>
<?php include __DIR__.'/../includes/_globalHead.php'; ?>
<style data-calendar-category-colors<?php if(isset($calendarData['collection']['key'])): ?> data-calendar-color-owner="<?= $escape($calendarData['collection']['key']) ?>"<?php endif; ?> nonce="<?= $escape($cspNonce) ?>"><?= $calendarCategoryCss ?></style>
</head><body><?php include __DIR__.'/../includes/_globalBody.php'; include __DIR__.'/../includes/_nav.php'; ?>
<div id="smooth-wrapper"><div id="smooth-content"><?= $calendarHero ?><main id="main-content">
<?php $calendarInstance = (int) ($calendarData['collection']['instance'] ?? 0); ?>
<?php if (($calendarData['visible'] ?? true) === true): ?>
<?= controller('sectionCalendarSlider01',$calendarInstance,['items_data'=>$calendarUpcoming,'labels'=>$calendarLabels,'collection'=>$calendarData['collection']??[]]) ?>
<?= controller('sectionCalendar01',$calendarInstance,['calendar'=>$calendarData,'{grid}'=>controller('moduleCalendarGrid01',$calendarInstance,['calendar'=>$calendarData])]) ?>
<?php endif; ?>
</main><?php include __DIR__.'/../includes/_footer.php'; ?></div></div></body></html>
