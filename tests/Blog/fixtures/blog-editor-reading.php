<?php

declare(strict_types=1);

use App\Core\Blog\BlogDraft;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\Http\BlogPublicHtmlRenderer;
use App\Core\Blog\Preview\BlogPreviewAssetContext;
use App\Core\Blog\Preview\BlogPreviewAssetSet;
use App\Core\Blog\StructuredContent\Rendering\BlogDocumentHtmlRenderer;
use App\Core\Blog\StructuredContent\Rendering\BlogImageResolverInterface;
use App\Core\Blog\StructuredContent\Rendering\BlogResolvedImage;
use App\Core\Blog\StructuredContent\Rendering\BlogStructuredPrivateHtmlRenderer;
use App\Core\Blog\StructuredContent\Document\BlogDocument;
use App\Core\Blog\StructuredContent\Document\BlogDocumentCodec;
use App\Core\Blog\StructuredContent\Document\BlogDocumentTextProjector;
use App\Core\Blog\StructuredContent\Rendering\BlogEditorPreviewSandboxPolicy;
use App\Core\Blog\StructuredContent\Rendering\BlogStructuredEditorHtmlRenderer;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$id = static fn (int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
$text = 'La salida de la escuela junto al mar reúne a los participantes de la última jornada.';
$paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text, 'marks' => []]]];
$width = $argv[2] ?? 'full';
$doc = BlogDocument::fromArray([
    'schema' => BlogDocument::SCHEMA,
    'template' => 'article-basic-01',
    'version' => BlogDocument::LAYOUT_VERSION,
    'blocks' => [[
        'id' => $id(1),
        'type' => 'section',
        'children' => [[
            'id' => $id(7),
            'type' => 'paragraph',
            'content' => [[
                'type' => 'heading',
                'level' => 2,
                'content' => [['type' => 'text', 'text' => 'La salida', 'marks' => []]],
            ]],
            'presentation' => ['width' => 'full', 'align' => 'start', 'text_align' => 'start'],
        ], [
            'id' => $id(2),
            'type' => 'paragraph',
            'content' => array_fill(0, 10, $paragraph),
            'presentation' => ['width' => $width, 'align' => 'center', 'text_align' => 'start'],
        ]],
    ]],
]);
$draft = new BlogDraft(
    'Una jornada junto al mar',
    (new BlogDocumentTextProjector())->project($doc),
    'jornada-junto-al-mar',
    'Una jornada junto al mar',
    $text,
    $text
);
$date = new DateTimeImmutable('2026-01-01T10:00:00Z');
if (in_array($argv[1] ?? '', ['preview', 'public'], true)) {
    $reader = new class implements BlogImageResolverInterface {
        public function resolve(string $mediaAssetPublicId): BlogResolvedImage { throw new LogicException(); }
    };
    $live = new BlogPostVariant(
        $id(3), $id(4), 'es', $draft, BlogPostVariant::PUBLISHED, $date, 1, $id(5), $id(6), $date, $date
    );
    echo $argv[1] === 'public'
        ? (new BlogPublicHtmlRenderer())->renderStructured($live, 'https://example.test/test/', $doc, $reader)
        : (new BlogStructuredPrivateHtmlRenderer(new BlogDocumentHtmlRenderer($reader)))->preview(
            '/admin/blog', $live, $doc, null,
            BlogPreviewAssetSet::standalone(new BlogPreviewAssetContext(dirname(__DIR__, 3), false))
        );
    exit;
}
$variant = new BlogPostVariant(
    $id(3), $id(4), 'es', $draft, BlogPostVariant::DRAFT, null, 1, $id(5), $id(6), $date, $date
);
echo (new BlogStructuredEditorHtmlRenderer())->render(
    '/admin/blog',
    'csrf-token-safe_123',
    $variant,
    $doc,
    (new BlogDocumentCodec())->encode($doc),
    layoutEditorReady: true,
    previewSandbox: BlogEditorPreviewSandboxPolicy::random()
);
