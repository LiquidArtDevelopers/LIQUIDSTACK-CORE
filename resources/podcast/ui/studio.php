<?php
declare(strict_types=1);
namespace App\Core\Podcast;
if (!isset($school, $mode, $lang, $base, $title)) return;
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$schoolSkin = $school && $mode !== 'admin';
?>
<!doctype html>
<html lang="<?= $lang ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow,noarchive">
  <title><?= $escape($title) ?></title>
  <link rel="icon" href="data:,">
  <link rel="stylesheet" href="/podcast/ui/studio.css">
  <script type="module" src="/podcast/ui/studio.js"></script>
</head>
<body data-base="<?= $escape($base) ?>" data-mode="<?= $escape($mode) ?>" data-school="<?= (int)$school ?>" class="<?= $schoolSkin?'paper':'panel' ?>">
  <header id="bar"></header>
  <main>
    <div id="status" role="status" aria-live="polite"></div>
    <div id="workspace" aria-busy="true">
      <div class="studio-loader" role="status">
        <span><?= $mode==='public'
            ? ($lang==='eu'?'Podcastak kargatzen…':'Cargando pódcasts…')
            : ($lang==='eu'?'Estudioa irekitzen…':'Abriendo el estudio…') ?></span>
      </div>
    </div>
    <noscript><?= $lang==='eu'?'Aktibatu JavaScript podcastak erabiltzeko.':'Activa JavaScript para usar los pódcasts.' ?></noscript>
  </main>
  <dialog id="modal" aria-labelledby="modal-heading"></dialog>
</body>
</html>
