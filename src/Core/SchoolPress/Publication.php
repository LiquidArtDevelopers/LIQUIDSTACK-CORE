<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

final class Publication
{
    /** Render the public text before enhancement, without editor scripts or a reader session. */
    public static function render(array $data, string $template, string $canonical, array $navigation = []): string
    {
        $identity = $data['identity'];
        $number = $data['issue']['number'] ?? null;
        $description = $data['stories'][0]['lead'] ?? '';
        if ($description === '') $description = $identity['tagline'] ?: $identity['school'];
        ob_start();
        try {
            self::body($data, $template, $canonical, $identity, $number, $description, $navigation);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private static function body(array $data, string $template, string $canonical, array $identity, ?int $number, string $description, array $navigation): void
    {
        $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $issue = $data['issue'] ?? null;
        $badge = $identity['logo'] ?: $identity['drawnBadge'];
        $title = $issue ? $issue['number'] . '. zenbakia' . ($issue['title'] !== '' ? ' · ' . $issue['title'] : '') : 'Hemeroteka';
        // Comparte tipografías, hojas de estilo y filtros de lápiz. El acceso y los scripts de edición se quedan fuera.
        [$head, $rest] = explode('<!-- studio:start -->', $template, 2);
        [, $common] = explode('<!-- studio:end -->', $rest, 2);
        $head = str_replace(['<html lang="eu">', 'href="/assets/egunkaria/art/notebook.svg"'], [
            '<html lang="eu" data-theme="' . $h($identity['theme']) . '">', 'href="' . $h($badge ?: '/assets/egunkaria/art/notebook.svg') . '"',
        ], $head);
        $head = strtr($head, [
            'noindex,nofollow' => 'index,follow',
            '<!-- site:head -->' => $navigation['head'] ?? '',
        ]);
        echo $head, '<link rel="canonical" href="', $h($canonical), '">',
            '<meta name="description" content="', $h(mb_substr($description, 0, 170)), '">',
            '<meta property="og:url" content="', $h($canonical), '">',
            '<meta property="og:title" content="', $h($title . ' · ' . $identity['name']), '">', '<title>', $h($title), ' · ', $h($identity['name']), '</title>';
        if ($issue || !empty($data['books'])) {
            echo '<script type="module" src="/assets/egunkaria/reader.js"></script>';
        }
        echo explode('<div id="press">', $common, 2)[0];
        ?>
        <div id="press" class="public-paper">
          <header id="bar"><div class="top">
            <a class="mark" href="/egunkaria/">
              <?php if ($badge): ?><img src="<?= $h($badge) ?>" width="95" height="42" alt="<?= $h($identity['shortName']) ?>">
              <?php else: ?><b class="paper-initials"><?= $h($identity['shortName']) ?></b><?php endif ?>
              <span class="paper-id"><strong><?= $h($identity['name']) ?></strong>
                <span><?= $h($identity['tagline'] ?: $identity['school']) ?></span></span></a>
            <?php if ($number !== null): ?><a href="/egunkaria/" class="issue-archive">Hemeroteka</a><?php else: ?><a href="/" class="issue-archive">Eskolara itzuli</a><?php endif ?>
            <?= $navigation['menu'] ?? '' ?>
          </div></header>
          <?php if ($issue): ?>
            <main id="stage" class="edition" tabindex="-1">
              <section class="public-copy">
                <h1><?= $h($title) ?></h1>
                <time datetime="<?= $h($issue['date']) ?>"><?= $h($issue['date']) ?></time>
                <?php foreach ($data['stories'] as $s): ?>
                  <article>
                    <?php if ($s['kind'] === 'chapter'): ?><strong><?= $h($s['bookTitle']) ?></strong><?php endif ?>
                    <h2><?= $h($s['title']) ?></h2>
                    <p><?= $h($s['lead']) ?></p>
                    <?php if ($s['kind'] === 'interview'): ?>
                      <?php foreach ($s['pairs'] as $pair): ?>
                        <p><strong><?= $h($pair['question']) ?></strong></p><p><?= $h($pair['answer']) ?></p>
                      <?php endforeach ?>
                      <p><?= $h($s['farewell']) ?></p>
                    <?php else: ?>
                      <p><?= $h($s['body']) ?></p>
                    <?php endif ?>
                  </article>
                <?php endforeach ?>
              </section>
              <noscript>Aktibatu JavaScript orriz aldatzeko eta jolasteko.</noscript>
            </main>
          <?php else: ?>
            <main id="stage" class="archive">
              <h1>Hemeroteka</h1>
              <?php if ($data['issues']): ?>
                <div class="archive-list">
                  <?php foreach ($data['issues'] as $item): ?>
                    <a href="<?= $h($item['url']) ?>">
                      <?php if ($identity['logo']): ?>
                        <img class="paper-logo" src="<?= $h($identity['logo']) ?>" alt="">
                      <?php endif ?>
                      <?php if ($identity['drawnTitle']): ?><img src="<?= $h($identity['drawnTitle']) ?>" alt="<?= $h($identity['name']) ?>">
                      <?php else: ?><span class="archive-name"><?= $h($identity['name']) ?></span><?php endif ?>
                      <strong><?= $item['number'] ?>. zenbakia</strong>
                      <?php if ($item['title'] !== ''): ?><b><?= $h($item['title']) ?></b><?php endif ?>
                      <small><time datetime="<?= $h($item['date']) ?>"><?= str_replace('-', '/', $h($item['date'])) ?></time>
                        · <?= $item['pageCount'] ?> orri</small>
                      <span>Irakurri</span>
                    </a>
                  <?php endforeach ?>
                </div>
                <?php if (!empty($data['books'])): ?>
                  <section class="library-archive"><h2>Gure liburuak</h2><div data-library></div>
                    <noscript>Aktibatu JavaScript liburuak irakurtzeko.</noscript>
                  </section>
                <?php endif ?>
              <?php else: ?>
                <div class="archive-empty"><img src="/assets/egunkaria/art/notebook.svg" alt="">
                  <p>Laster ikusiko duzu hemen gure lehen zenbakia!</p>

                </div>
              <?php endif ?>
            </main>
          <?php endif ?>
          <?php if ($issue || !empty($data['books'])): ?>
            <script type="application/json" id="issue-data"><?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG |
                JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
            <dialog id="popup" aria-labelledby="modal-heading"></dialog>
            <div id="notice" role="status" aria-live="polite"></div>
          <?php endif ?>
          <footer id="colophon"><span>LiquidStack · Liquid Art Developers</span><span><?= $h($identity['school']) ?></span></footer>
        </div>
        </body></html>
        <?php
    }
}
