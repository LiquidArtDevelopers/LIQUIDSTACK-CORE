<?php require __DIR__.'/../app/_moduleCalendarPublicEvent.php'; ?>
<!doctype html><html lang="<?= $escape($lang) ?>"><head>
<?php include __DIR__.'/../includes/_globalHead.php'; ?>
<style data-calendar-category-colors nonce="<?= $escape($cspNonce) ?>"><?= $calendarCategoryCss ?></style>
<?php if($calendarSchema!==null): ?><script type="application/ld+json" nonce="<?= $escape($cspNonce) ?>"><?= json_encode($calendarSchema,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) ?></script><?php endif; ?>
</head><body><?php include __DIR__.'/../includes/_globalBody.php'; include __DIR__.'/../includes/_nav.php'; ?>
<div id="smooth-wrapper"><div id="smooth-content"><?= $calendarHero ?><main id="main-content">
<?= controller('sectionCalendarEvent01',0,['event'=>$calendarEvent,'labels'=>$calendarLabels,'index_url'=>$calendarData['index_url']]) ?>
</main><?php include __DIR__.'/../includes/_footer.php'; ?></div></div></body></html>
