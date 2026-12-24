<?php

declare(strict_types=1);

require __DIR__ . '/../app/_moduleBlogPublicArticle.php';
?>
<!DOCTYPE html>
<html lang="<?= $escape($lang) ?>"<?php if ($blogArticle->analyticsEnabled()): ?>
      data-blog-analytics-enabled="true"
      data-blog-analytics-retention-days="<?= $escape($blogArticle->analyticsRetentionDays()) ?>"
      data-blog-analytics-session-timeout="<?= $escape($blogArticle->analyticsSessionTimeoutSeconds()) ?>"
      data-blog-analytics-page-grant="<?= $escape($blogArticle->analyticsPageGrant()) ?>"<?php endif ?>>

<head>
    <?php include_once __DIR__ . '/../includes/_globalHead.php' ?>
    <?php if ($articleCustomCss !== ''): ?>
        <style nonce="<?= $escape($cspNonce) ?>"><?= $articleCustomCss ?></style>
    <?php endif ?>
    <script nonce="<?= $escape($cspNonce) ?>"
            defer
            src="<?= $escape($blogPublicRuntimeUrl) ?>"></script>
</head>

<body class="blog-article-page">
    <?php include_once __DIR__ . '/../includes/_globalBody.php' ?>
    <?php include __DIR__ . '/../includes/_nav.php' ?>

    <div id="smooth-wrapper">
        <div id="smooth-content">
            <?= $articleHero ?>

            <main class="blogArticleMain blog-article artBlogArticle01 artBlogArticle01--<?= $escape($articleModifier) ?>">
                <?= $articleTaxonomiesHtml ?>
                <?= $articleMain ?>

                <?php
                // sectionBlogRelated01 and moduleButtonType04 share the article navigation.
                $articleNavigationLabels = $blogArticleShell->navigationLabels($lang, $GLOBALS);
                echo controller('sectionBlogRelated01', 0, [
                    'items_data' => $relatedArticles,
                    'items' => count($relatedArticles),
                    'header_level' => 2,
                    'header_text' => $articleNavigationLabels['related'],
                    'header_lang' => 'blog_article_related_heading',
                ]);
                ?>

                <div class="artBlogArticle01-footer artBlogArticle01-footer--newsIndex">
                    <?php
                    echo controller('moduleButtonType04', 0, [
                        '{classVar}' => 'artBlogArticle01-backAction artBlogArticle01-newsIndexAction',
                        '{cta-link-dl}' => 'blog_article_all_news_label',
                        '{cta-link-href}' => $escape($indexPath),
                        '{cta-link-title}' => $escape($articleNavigationLabels['index']),
                        '{cta-link-span-dl}' => 'blog_article_all_news_label',
                        '{cta-link-span-text}' => $escape($articleNavigationLabels['index']),
                        '{cta-link-attributes}' => ' rel="up"',
                    ]);
                    ?>
                </div>
            </main>

            <?php include __DIR__ . '/../includes/_footer.php' ?>
        </div>
    </div>
</body>

</html>
