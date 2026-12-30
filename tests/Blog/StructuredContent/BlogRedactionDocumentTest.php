<?php

declare(strict_types=1);

use App\Core\Blog\BlogDraft;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\Http\BlogPublicHtmlRenderer;
use App\Core\Blog\Preview\BlogPreviewAssetContext;
use App\Core\Blog\Preview\BlogPreviewAssetSet;
use App\Core\Blog\StructuredContent\Document\BlogDocument;
use App\Core\Blog\StructuredContent\Document\BlogDocumentCodec;
use App\Core\Blog\StructuredContent\Document\BlogDocumentException;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTemplateRegistry;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTextProjector;
use App\Core\Blog\StructuredContent\Editing\BlogStructuredDraft;
use App\Core\Blog\StructuredContent\Rendering\BlogArticleReadingLayout;
use App\Core\Blog\StructuredContent\Rendering\BlogDocumentHtmlRenderer;
use App\Core\Blog\StructuredContent\Rendering\BlogImageResolverInterface;
use App\Core\Blog\StructuredContent\Rendering\BlogResolvedImage;
use App\Core\Blog\StructuredContent\Rendering\BlogResolvedImageCandidate;
use App\Core\Blog\StructuredContent\Rendering\BlogStructuredPrivateHtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlogRedactionDocumentTest extends TestCase
{
    private const PRESENTATION = ['width' => 'full', 'align' => 'start', 'text_align' => 'start'];

    public function testMediaTextAndMeasurementsRoundTripWithCoverAndAnOpenSingleEntryIndex(): void
    {
        $raw = $this->fixture();
        $raw['template'] = BlogDocumentTemplateRegistry::ARTICLE_COVER;
        $raw['header'] = ['hero' => 'hero07', 'h1_module' => 'moduleH1Type04'];
        array_unshift($raw['blocks'], $this->image(20, 120, 'cover'));
        $raw['redaction']['photos'][] = ['id' => $this->id(120), 'width' => 2560];
        $codec = new BlogDocumentCodec();
        $canonical = $codec->encode(BlogDocument::fromArray($raw));
        $document = $codec->decode($canonical);
        self::assertSame($raw['redaction'], $document->redaction());
        self::assertSame($raw['header'], $document->headerSelectionData());
        self::assertSame($canonical, $codec->encode($codec->decodeDraft($canonical)));
        $draft = new BlogStructuredDraft('Albistea', $document);
        self::assertSame([$this->id(120), $this->id(110), $this->id(111)], $draft->mediaAssetPublicIds());
        self::assertSame((new BlogDocumentTextProjector())->project($document), $draft->compatibilityDraft()->bodyText());
        self::assertNull($draft->compatibilityDocument()->redaction());

        $resolver = $this->resolver();
        $renderer = new BlogDocumentHtmlRenderer($resolver);
        $date = new DateTimeImmutable('2026-01-01T10:00:00Z');
        $variant = new BlogPostVariant(
            $this->id(31), $this->id(32), 'eu',
            new BlogDraft('Albistea', 'Gorputza', 'albistea', 'SEO', 'Deskribapena', 'Sarrera'),
            BlogPostVariant::PUBLISHED, $date, 1, $this->id(34), $this->id(34), $date, $date
        );
        $nonce = 'test-redaction-sheet-01';
        $public = (new BlogPublicHtmlRenderer())->renderStructured(
            $variant, 'https://example.test/eu/albistea/', $document, $resolver, styleNonce: $nonce
        );
        $preview = (new BlogStructuredPrivateHtmlRenderer($renderer))->preview(
            '/admin/blog', $variant, $document, null,
            BlogPreviewAssetSet::standalone(new BlogPreviewAssetContext(dirname(__DIR__, 3), false)),
            styleNonce: $nonce
        );
        $main = $renderer->renderMain($document);
        $css = $renderer->renderScopedCss($document);
        $reading = (new BlogArticleReadingLayout($main, 'eu', $css))->html();
        self::assertStringContainsString('--ls-blog-redaction-width:900px;', $css);
        self::assertStringContainsString('--ls-blog-redaction-toc:225px;', $css);
        self::assertStringContainsString('#blog-container-' . $this->id(6) . '{--ls-blog-redaction-columns:'
            . 'minmax(0,5400fr) minmax(0,2800fr) minmax(0,1800fr);--ls-blog-redaction-gap:32px;}', $css);
        self::assertStringContainsString('<details class="artBlogArticle01-contents" open>', $reading);
        self::assertSame(1, substr_count($reading, 'data-step="01"'));
        self::assertStringContainsString('Lurra &amp; ura', $reading);
        self::assertStringContainsString('id="blog-container-' . $this->id(1) . '"', $main);
        self::assertStringNotContainsString(' style=', $main);
        self::assertStringNotContainsString('aria-labelledby=""', $main);
        foreach ([$public, $preview] as $html) {
            self::assertStringContainsString($reading, $html);
            self::assertStringContainsString('<style nonce="' . $nonce . '">' . $css . '</style>', $html);
            self::assertSame(1, substr_count($html, 'alt="Irudia 20"'));
            self::assertSame(1, substr_count($html, 'alt="Irudia 10"'));
            self::assertSame(1, substr_count($html, 'alt="Irudia 11"'));
            self::assertStringNotContainsString('2560px', $html);
        }
    }

    public function testSubheadingsUseTheEditorNumberingAndResetAtTheNextHeading(): void
    {
        $raw = $this->fixture();
        $flow = &$raw['blocks'][0]['children'][1]['layout']['columns'][0]['children'][0]['content'];
        foreach ([3, 3, 2, 3] as $level) {
            $flow[] = ['level' => $level] + $flow[0];
        }
        $doc = BlogDocument::fromArray($raw);
        $main = (new BlogDocumentHtmlRenderer($this->resolver()))->renderMain($doc);
        $html = (new BlogArticleReadingLayout($main, 'eu'))->html();
        preg_match_all('/data-step="([^"]+)"/', $html, $numbers);
        self::assertSame(['01', '1.1', '1.2', '02', '2.1'], $numbers[1]);
        self::assertSame(3, substr_count($html, 'artBlogArticle01-subheading'));
    }

    public function testAnArticleCanBeginWithPlainTextAndTheIndexCanBeDisabled(): void
    {
        $raw = $this->fixture();
        $raw['show_index'] = false;
        $doc = BlogDocument::fromArray($raw);
        $renderer = new BlogDocumentHtmlRenderer($this->resolver());
        $main = $renderer->renderMain($doc);
        self::assertFalse($doc->showIndex());
        self::assertStringNotContainsString('<aside', (new BlogArticleReadingLayout($main, 'es', '', $doc->showIndex()))->html());
        unset($raw['show_index']);
        array_pop($raw['redaction']['rows']);
        array_pop($raw['blocks'][0]['children']);
        $raw['redaction']['photos'] = [];
        $doc = BlogDocument::fromArray($raw);
        $main = $renderer->renderMain($doc);
        self::assertStringContainsString('Kaixo', $main);
        self::assertStringNotContainsString('aria-labelledby=', $main);
        self::assertStringNotContainsString('<aside', (new BlogArticleReadingLayout($main, 'eu'))->html());
        self::assertSame('Kaixo', (new BlogStructuredDraft('H1', $doc))->compatibilityDraft()->bodyText());
    }

    public function testBlankParagraphCanBeSavedButCannotBePublished(): void
    {
        $raw = $this->fixture();
        $raw['blocks'][0]['children'][0]['layout']['columns'][0]['children'][0]['content'][0]['content'] = [];
        $codec = new BlogDocumentCodec();
        $draft = $codec->decodeDraft(json_encode($raw, JSON_THROW_ON_ERROR));
        self::assertSame($raw['redaction'], (new BlogStructuredDraft('H1', $draft))->document()->redaction());
        $this->expectException(BlogDocumentException::class);
        $codec->decode($codec->encode($draft));
    }

    public function testRichCellCanContainOnlyAnImageAndExplicitBoundsArePreserved(): void
    {
        $raw = $this->fixture();
        array_shift($raw['blocks'][0]['children'][1]['layout']['columns'][0]['children']);
        foreach ([[680, 164, 16], [1120, 360, 128]] as [$width, $toc, $gap]) {
            $raw['redaction']['width'] = $width;
            $raw['redaction']['toc_width'] = $toc;
            $raw['redaction']['rows'][1]['gap'] = $gap;
            $document = BlogDocument::fromArray($raw);
            self::assertSame($raw['redaction'], $document->redaction());
        }
    }

    public function testBlankLinesRemainInTheSameRichCellWithoutChangingTheTextProjection(): void
    {
        $raw = $this->fixture();
        $blank = ['type' => 'paragraph', 'content' => []];
        $flow = &$raw['blocks'][0]['children'][0]['layout']['columns'][0]['children'][0]['content'];
        $flow = [$blank, $flow[0], $blank, $blank, [
            'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Agur', 'marks' => []]],
        ], $blank];
        $codec = new BlogDocumentCodec();
        $doc = $codec->decode($codec->encode(BlogDocument::fromArray($raw)));
        $draft = new BlogStructuredDraft('Albistea', $doc);
        self::assertStringStartsWith("Kaixo\n\nAgur", $draft->compatibilityDraft()->bodyText());
        self::assertSame($flow, $doc->blocks()[0]['children'][0]['layout']['columns'][0]['children'][0]['content']);
        $html = (new BlogDocumentHtmlRenderer($this->resolver()))->renderMain($doc);
        self::assertSame(4, substr_count($html, '<p class="blogDocument__textParagraph"></p>'));

        $flow = [$blank, $blank];
        $this->expectException(BlogDocumentException::class);
        BlogDocument::fromArray($raw);
    }

    public function testRichCellPreservesBothQuoteShapesAndNeutralCalloutsAcrossDraftAndPublication(): void
    {
        $raw = $this->fixture();
        $flow = &$raw['blocks'][0]['children'][0]['layout']['columns'][0]['children'][0]['content'];
        $text = static fn (string $value): array => [['type' => 'text', 'text' => $value, 'marks' => ['strong']]];
        $flow = [
            ['type' => 'quote', 'content' => $text('Kaixo & agur')],
            ['type' => 'quote', 'content' => $text('Bigarren aipua'), 'author' => null, 'source' => null, 'preset' => 'default'],
            ['type' => 'callout', 'content' => $text('Oharra <test>'), 'tone' => 'neutral'],
            [
                'type' => 'quote', 'content' => $text('Hirugarrena'), 'author' => 'A & B',
                'source' => 'Iturria <test>', 'preset' => 'default',
            ],
        ];
        $codec = new BlogDocumentCodec();
        $draft = $codec->decodeDraft(json_encode($raw, JSON_THROW_ON_ERROR));
        $published = $codec->decode($codec->encode($draft));
        self::assertSame($flow, $published->blocks()[0]['children'][0]['layout']['columns'][0]['children'][0]['content']);
        self::assertSame($codec->encode($published), $codec->encode($codec->decodeDraft($codec->encode($published))));
        $textProjection = (new BlogStructuredDraft('Albistea', $published))->compatibilityDraft()->bodyText();
        self::assertStringStartsWith("Kaixo & agur\n\nBigarren aipua\n\nOharra <test>", $textProjection);
        self::assertStringContainsString("Hirugarrena\nA & B, Iturria <test>", $textProjection);
        $html = (new BlogDocumentHtmlRenderer($this->resolver()))->renderMain($published);
        self::assertStringContainsString('<blockquote class="blogDocument__textQuote">', $html);
        self::assertStringContainsString('<blockquote class="blogDocument__textQuote blogDocument__quote--preset-default">', $html);
        self::assertSame(1, substr_count($html, 'blogDocument__quoteFooter'));
        self::assertStringContainsString('<span class="blogDocument__quoteAuthor">A &amp; B</span>', $html);
        self::assertStringContainsString('<cite class="blogDocument__quoteSource">Iturria &lt;test&gt;</cite>', $html);
        self::assertStringContainsString('<aside class="blogDocument__textCallout blogDocument__callout--neutral" role="note">', $html);
        self::assertStringContainsString('<strong>Kaixo &amp; agur</strong>', $html);
        self::assertStringContainsString('<strong>Oharra &lt;test&gt;</strong>', $html);
    }

    #[DataProvider('blankRichLines')]
    public function testEmptyQuotesAndCalloutsCannotBePublished(array $line): void
    {
        $raw = $this->fixture();
        $raw['blocks'][0]['children'][0]['layout']['columns'][0]['children'][0]['content'][] = $line;
        $this->expectException(BlogDocumentException::class);
        BlogDocument::fromArray($raw);
    }

    public static function blankRichLines(): iterable
    {
        yield 'quote' => [['type' => 'quote', 'content' => []]];
        yield 'note' => [['type' => 'callout', 'tone' => 'neutral', 'content' => [['type' => 'break']]]];
    }

    public function testRichCellAllowsExistingTypedModulesBetweenEditableParagraphs(): void
    {
        $raw = $this->fixture();
        $modules = &$raw['blocks'][0]['children'][0]['layout']['columns'][0]['children'];
        $before = $modules[0];
        $after = ['id' => $this->id(25)] + $before;
        $after['content'][0]['content'][0]['text'] = 'Amaiera';
        $link = [
            'id' => $this->id(21), 'type' => 'link', 'label' => 'Esteka', 'href' => '/test',
            'title' => 'Esteka & argibideak', 'target' => 'new', 'presentation' => self::PRESENTATION,
        ];
        $cta = ['id' => $this->id(22), 'type' => 'cta', 'label' => 'Irakurri', 'variant' => 'type03'] + $link;
        $custom = [
            'id' => $this->id(23), 'type' => 'paragraph', 'html' => '<p>Argibideak</p>', 'css' => 'color:#123;',
            'presentation' => ['width' => '80', 'align' => 'center'] + self::PRESENTATION,
        ];
        $modules = [$before, $link, $cta, $custom, $this->separator(), $after];
        $flow = &$raw['blocks'][0]['children'][1]['layout']['columns'][0]['children'][0]['content'];
        $flow[0]['preset'] = 'accent-block';
        $flow[] = ['type' => 'paragraph', 'content' => [[
            'type' => 'link', 'text' => 'Info', 'marks' => [], 'href' => '/info',
            'title' => 'Info <test>', 'target' => 'same',
        ]]];
        $codec = new BlogDocumentCodec();
        $draft = $codec->decodeDraft(json_encode($raw, JSON_THROW_ON_ERROR));
        $document = $codec->decode($codec->encode($draft));
        $saved = $document->blocks()[0]['children'][0]['layout']['columns'][0]['children'];
        self::assertSame(array_column($modules, 'id'), array_column($saved, 'id'));
        self::assertSame(array_column($modules, 'type'), array_column($saved, 'type'));
        self::assertSame($custom, $saved[3]);
        self::assertSame($flow, $document->blocks()[0]['children'][1]['layout']['columns'][0]['children'][0]['content']);
        self::assertSame($codec->encode($draft), $codec->encode($document));
        $renderer = new BlogDocumentHtmlRenderer($this->resolver());
        $html = $renderer->renderMain($document);
        self::assertStringContainsString('blogDocument__heading--preset-accent-block', $html);
        self::assertStringContainsString('title="Info &lt;test&gt;"', $html);
        self::assertStringContainsString('title="Esteka &amp; argibideak"', $html);
        self::assertStringContainsString('blogDocument__separator--dashed', $html);
        self::assertStringContainsString('<p class="blogDocument__textParagraph">Argibideak</p>', $html);
        self::assertStringContainsString('[data-ls-blog-custom="' . $this->id(23) . '"]', $renderer->renderScopedCss($document));
        $text = (new BlogStructuredDraft('Albistea', $document))->compatibilityDraft()->bodyText();
        foreach (['Kaixo', 'Esteka', 'Irakurri', 'Argibideak', 'Amaiera'] as $label) {
            self::assertStringContainsString($label, $text);
        }
    }

    public function testSeparatorMayHaveItsOwnCellButCannotPublishAnEmptyArticle(): void
    {
        $raw = $this->fixture();
        $raw['blocks'][0]['children'][0]['layout']['columns'][0]['children'] = [$this->separator()];
        $document = BlogDocument::fromArray($raw);
        $html = (new BlogDocumentHtmlRenderer($this->resolver()))->renderMain($document);
        self::assertStringContainsString('<hr id=', $html);
        self::assertStringStartsWith('Lurra & ura', (new BlogDocumentTextProjector())->project($document));
        array_pop($raw['redaction']['rows']);
        array_pop($raw['blocks'][0]['children']);
        $raw['redaction']['photos'] = [];
        $codec = new BlogDocumentCodec();
        $draft = $codec->decodeDraft(json_encode($raw, JSON_THROW_ON_ERROR));
        $this->expectException(BlogDocumentException::class);
        $codec->decode($codec->encode($draft));
    }

    private function separator(): array
    {
        return [
            'id' => $this->id(24), 'type' => 'separator', 'line_style' => 'dashed',
            'thickness' => 'medium', 'color' => 'rgba(20, 40, 60, 0.5)', 'presentation' => self::PRESENTATION,
        ];
    }

    public function testChangingWidthPreservesHeadingLevelsAndStyledFlowWithinTheExistingV2Policy(): void
    {
        $raw = $this->fixture();
        $flow = &$raw['blocks'][0]['children'][1]['layout']['columns'][0]['children'][0]['content'];
        $text = $flow[0]['content'];
        foreach ([3, 4, 5, 6] as $level) {
            $flow[] = ['type' => 'heading', 'level' => $level, 'content' => $text];
        }
        $flow[] = ['type' => 'break'];
        $flow[] = ['type' => 'quote', 'content' => $text, 'author' => null, 'source' => null, 'preset' => 'accent'];
        $flow[] = ['type' => 'callout', 'content' => $text, 'tone' => 'info'];
        $codec = new BlogDocumentCodec();
        $copy = $codec->decodeDraft(json_encode($raw, JSON_THROW_ON_ERROR))->toArray();
        $copy['redaction']['width'] = 980;
        $document = $codec->decode($codec->encode(BlogDocument::fromArray($copy)));
        self::assertSame(980, $document->redaction()['width']);
        self::assertSame($flow, $document->blocks()[0]['children'][1]['layout']['columns'][0]['children'][0]['content']);
        $html = (new BlogDocumentHtmlRenderer($this->resolver()))->renderMain($document);
        foreach (range(2, 6) as $level) {
            self::assertStringContainsString('<h' . $level . ' ', $html);
        }
        self::assertStringContainsString('blogDocument__quote--preset-accent', $html);
        self::assertStringContainsString('blogDocument__callout--info', $html);
        self::assertStringContainsString('blogDocument__flowBreak', $html);
        self::assertSame(2, substr_count((new BlogArticleReadingLayout($html, 'es'))->html(), 'data-step="'));
    }

    public function testFlowBreaksAloneAreNotContent(): void
    {
        $raw = $this->fixture();
        $raw['blocks'][0]['children'][0]['layout']['columns'][0]['children'][0]['content'] = [['type' => 'break']];
        $this->expectException(BlogDocumentException::class);
        BlogDocument::fromArray($raw);
    }

    public function testBlankHeadingIsNeverAPublishableLineBreak(): void
    {
        $raw = $this->fixture();
        $raw['blocks'][0]['children'][1]['layout']['columns'][0]['children'][0]['content'][0]['content'] = [];
        $this->expectException(BlogDocumentException::class);
        BlogDocument::fromArray($raw);
    }

    public function testBlankLinesNeverRelaxValidationOfAnotherDocumentOnTheSameCodec(): void
    {
        $raw = $this->fixture();
        $codec = new BlogDocumentCodec();
        $codec->decode(json_encode($raw, JSON_THROW_ON_ERROR));
        $block = $raw['blocks'][0]['children'][1]['layout']['columns'][0]['children'][0];
        $block['content'][] = ['type' => 'paragraph', 'content' => []];
        unset($raw['redaction']);
        $raw['blocks'][0]['children'] = [$block];
        $this->expectException(BlogDocumentException::class);
        $codec->decode(json_encode($raw, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalid')]
    public function testMalformedMetadataAndAmbiguousContentAreRejectedEvenForDrafts(array $path, mixed $value): void
    {
        $raw = $this->fixture();
        $slot = &$raw;
        foreach ($path as $key) {
            $slot = &$slot[$key];
        }
        $slot = $value;
        $this->expectException(BlogDocumentException::class);
        (new BlogDocumentCodec())->decodeDraft(json_encode($raw, JSON_THROW_ON_ERROR));
    }

    public static function invalid(): iterable
    {
        $ext = ['redaction'];
        $row = ['redaction', 'rows', 1];
        $section = ['blocks', 0];
        $div = [...$section, 'children', 1];
        $rich = [...$div, 'layout', 'columns', 0, 'children'];
        $img = [...$div, 'layout', 'columns', 1, 'children'];
        $photo = ['redaction', 'photos', 0];
        yield 'legacy' => [['version'], 1];
        yield 'null' => [$ext, null];
        yield 'unknown' => [[...$ext, 'css'], 'html{}'];
        foreach ([660, 681, 1140, '900', true] as $i => $width) {
            yield 'width ' . $i => [[...$ext, 'width'], $width];
        }
        foreach ([163, 361, 180.5] as $toc) {
            yield 'toc ' . $toc => [[...$ext, 'toc_width'], $toc];
        }
        foreach ([15, 129, '22', 22.5] as $gap) {
            yield 'gap ' . $gap => [[...$row, 'gap'], $gap];
        }
        foreach ([[5400, 2800, 1801], [5500, 2800, 1700], [10000], ['5400', 2800, 1800]] as $i => $widths) {
            yield 'columns ' . $i => [[...$row, 'widths'], $widths];
        }
        yield 'row key' => [[...$row, 'html'], 'x'];
        yield 'missing rows' => [[...$ext, 'rows'], []];
        yield 'missing cells' => [[...$row, 'cells'], ['rich']];
        yield 'unknown cell' => [[...$row, 'cells', 0], 'raw'];
        yield 'extra modules in img' => [[...$row, 'cells', 0], 'img'];
        yield 'video in text' => [[...$row, 'cells', 2], 'rich'];
        yield 'bad media' => [[...$row, 'cells', 1], 'video'];
        yield 'section style' => [[...$section, 'presentation'], ['padding' => 'none']];
        yield 'container style' => [[...$div, 'presentation'], ['padding' => 'none']];
        yield 'unrelated section' => [['blocks', 1], []];
        yield 'missing item' => [$img, []];
        yield 'cover in body' => [[...$img, 0, 'display'], 'cover'];
        yield 'wide' => [[...$img, 0, 'display'], 'wide'];
        yield 'invalid level' => [[...$rich, 0, 'content', 0, 'level'], 7];
        yield 'reserved H1' => [[...$rich, 0, 'content', 0, 'level'], 1];
        yield 'unknown heading preset' => [[...$rich, 0, 'content', 0, 'preset'], 'custom-class'];
        $line = [...$rich, 0, 'content', 0];
        $text = [['type' => 'text', 'text' => 'Test', 'marks' => []]];
        $quote = ['type' => 'quote', 'content' => $text, 'author' => null, 'source' => null, 'preset' => 'default'];
        yield 'long quote credit' => [$line, ['author' => str_repeat('x', 256)] + $quote];
        yield 'multiline quote source' => [$line, ['source' => "Source\nSource"] + $quote];
        yield 'unknown quote preset' => [$line, ['preset' => 'custom-class'] + $quote];
        yield 'quote with html' => [$line, $quote + ['html' => '<b>Test</b>']];
        yield 'unknown callout tone' => [$line, ['type' => 'callout', 'content' => $text, 'tone' => 'custom-class']];
        $link = ['type' => 'link', 'text' => 'Test', 'marks' => [], 'href' => 'javascript:alert(1)', 'title' => null, 'target' => 'same'];
        yield 'unsafe quote link' => [$line, ['type' => 'quote', 'content' => [$link]]];
        yield 'unsafe callout link' => [$line, ['type' => 'callout', 'tone' => 'neutral', 'content' => [$link]]];
        $module = [...$rich, 0];
        $base = ['id' => '00000000-0000-4000-8000-000000000022', 'presentation' => self::PRESENTATION];
        $badLink = ['label' => 'Test', 'href' => 'javascript:alert(1)', 'title' => null, 'target' => 'same'] + $base;
        yield 'unsafe standalone link' => [$module, ['type' => 'link'] + $badLink];
        yield 'unsafe standalone cta' => [$module, ['type' => 'cta', 'variant' => 'primary'] + $badLink];
        $advanced = ['type' => 'paragraph', 'html' => '<p>Test</p>', 'css' => ''] + $base;
        yield 'unsafe custom HTML' => [$module, ['html' => '<p onclick="alert(1)">Test</p>'] + $advanced];
        yield 'unsafe custom CSS' => [$module, ['css' => 'background:url(https://example.test/a);'] + $advanced];
        yield 'ambiguous advanced content' => [$module, ['content' => $text] + $advanced];
        yield 'custom text in image cell' => [[...$img, 0], $advanced];
        yield 'invalid separator style' => [$module, [
            'type' => 'separator', 'line_style' => 'none', 'thickness' => 'medium', 'color' => 'color01',
        ] + $base];
        yield 'no text flow' => [[...$rich, 0, 'content'], [['type' => 'text', 'text' => 'Foo', 'marks' => []]]];
        yield 'duplicate ID' => [[...$rich, 0, 'id'], '00000000-0000-4000-8000-000000000001'];
        yield 'missing photo' => [[...$photo, 'id'], '00000000-0000-4000-8000-000000000799'];
        yield 'invalid photo' => [[...$photo, 'id'], 'bad'];
        yield 'photo extra key' => [[...$photo, 'url'], '/media.jpg'];
        yield 'duplicate photo' => [[...$ext, 'photos', 1], ['id' => '00000000-0000-4000-8000-000000000110', 'width' => 900]];
        foreach ([0, 2561, '300'] as $width) {
            yield 'photo width ' . $width => [[...$photo, 'width'], $width];
        }
    }

    private function fixture(): array
    {
        $text = static fn (string $value): array => [['type' => 'text', 'text' => $value, 'marks' => ['strong', 'underline']]];
        $rich = fn (int $id, array $flow): array => [
            'id' => $this->id($id), 'type' => 'paragraph', 'presentation' => self::PRESENTATION, 'content' => $flow,
        ];
        $column = fn (int $id, array $modules): array => ['id' => $this->id($id), 'children' => $modules];
        $row = fn (int $id, string $preset, array $columns): array => [
            'id' => $this->id($id), 'type' => 'div', 'layout' => ['preset' => $preset, 'columns' => $columns],
        ];
        return [
            'schema' => BlogDocument::SCHEMA,
            'version' => BlogDocument::LAYOUT_VERSION,
            'template' => BlogDocumentTemplateRegistry::ARTICLE_BASIC,
            'redaction' => [
                'width' => 900, 'toc_width' => 225,
                'rows' => [
                    ['widths' => [10000], 'gap' => null, 'cells' => ['rich']],
                    ['widths' => [5400, 2800, 1800], 'gap' => 32, 'cells' => ['rich', 'img', 'video']],
                ],
                'photos' => [['id' => $this->id(110), 'width' => 1]],
            ],
            'blocks' => [[
                'id' => $this->id(1), 'type' => 'section', 'children' => [
                    $row(2, '1', [
                        $column(3, [$rich(4, [['type' => 'paragraph', 'content' => $text('Kaixo')]])]),
                    ]),
                    $row(6, '3', [
                        $column(7, [
                            $rich(8, [
                                ['type' => 'heading', 'level' => 2, 'content' => $text('Lurra & ura')],
                                ['type' => 'list', 'ordered' => false, 'items' => [['content' => $text('Gorria')]]],
                            ]),
                            $this->image(10, 110),
                        ]),
                        $column(9, [$this->image(11, 111)]),
                        $column(12, [[
                            'id' => $this->id(13), 'type' => 'video', 'provider' => 'youtube',
                            'video_id' => 'abcdefghijk', 'title' => 'Bideoa', 'start_seconds' => 1,
                            'presentation' => self::PRESENTATION,
                        ]]),
                    ]),
                ],
            ]],
        ];
    }

    private function image(int $id, int $assetId, string $display = 'content'): array
    {
        return [
            'id' => $this->id($id), 'type' => 'image', 'media_asset_public_id' => $this->id($assetId),
            'alt' => 'Irudia ' . $id, 'title' => null, 'caption' => null, 'decorative' => false,
            'display' => $display, 'presentation' => self::PRESENTATION,
        ];
    }

    private function resolver(): BlogImageResolverInterface
    {
        return new class implements BlogImageResolverInterface {
            public function resolve(string $mediaAssetPublicId): BlogResolvedImage
            {
                return new BlogResolvedImage(
                    $mediaAssetPublicId, [new BlogResolvedImageCandidate('/media/960.avif', 960)], 960, 640
                );
            }
        };
    }

    private function id(int $id): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $id);
    }
}
