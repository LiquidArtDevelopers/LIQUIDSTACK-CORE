<?php

declare(strict_types=1);

use App\Core\Modules\Diagnostics\PublicHeadScriptInspector;
use PHPUnit\Framework\TestCase;

final class PublicHeadScriptInspectorTest extends TestCase
{
    public function testTheOptionalBaseAttributeAndDirectEscapedValuesAreRecognized(): void
    {
        $head = <<<'PHP'
<?php
$headCspNonce = isset($cspNonce) && is_string($cspNonce)
    && preg_match('/\A[A-Za-z0-9+\/_=-]+\z/D', $cspNonce) === 1
    ? $cspNonce : null;
$headScriptNonceAttribute = $headCspNonce === null
    ? '' : ' nonce="' . $escapeMeta($headCspNonce) . '"';
?>
<script<?= $headScriptNonceAttribute ?> async src="https://example.invalid/widget.js"></script>
<script<?= $headScriptNonceAttribute ?>>window.example = [];</script>
<script type="application/ld+json" nonce="<?= $escapeMeta($cspNonce) ?>">{}</script>
<script <?php echo $headScriptNonceAttribute; ?> src="<?= $asset ?>"></script>
PHP;
        $report = (new PublicHeadScriptInspector())->inspect($head);
        self::assertTrue($report['ready']);
        self::assertSame(4, $report['count']);
        self::assertSame([], $report['issues']);
    }

    public function testProjectionHonoursSourceOrderAndNeverReportsCodeOrAttributeValues(): void
    {
        $head = <<<'PHP'
<!--
<script>comment</script>
-->
<script<?= $attribute ?> src="https://secret.invalid/a.js?token=redacted"></script>
<?php
// $attribute = ' nonce="' . $cspNonce . '"';
$attribute = ' nonce="' . htmlspecialchars($cspNonce) . '"';
?>
<script<?= $attribute ?>>valid()</script>
<script src="private-token"></script>
<script>private_inline_content()</script>
<?php $attribute = ''; ?>
<script<?= $attribute ?>>invalid()</script>
PHP;
        $report = (new PublicHeadScriptInspector())->inspect(str_replace("\n", "\r\n", $head));
        self::assertFalse($report['ready']);
        self::assertSame(5, $report['count']);
        self::assertSame([4, 10, 11, 13], array_column($report['issues'], 'line'));
        self::assertSame(['external', 'external', 'inline', 'inline'], array_column($report['issues'], 'type'));
        self::assertSame('public_head.nonce_before_assignment', $report['issues'][0]['code']);
        self::assertSame('public_head.script_nonce_missing', $report['issues'][1]['code']);
        self::assertStringNotContainsString('secret.invalid', json_encode($report, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testACommentOrLookalikeAttributeDoesNotFulfilTheContract(): void
    {
        $head = <<<'PHP'
<?php
$bad = ' data-nonce="' . $cspNonce . '"';
$unrelated = '<script src="fake.js"></script>';
?>
<script nonce="fixed"></script>
<script data-nonce="<?= $cspNonce ?>"></script>
<script title='nonce="<?= $cspNonce ?>" src="fake"' ></script>
<script<?= $bad ?>></script>
<script nonce="<?= $_GET['nonce'] ?>"></script>
PHP;
        $report = (new PublicHeadScriptInspector())->inspect($head);
        self::assertSame(5, $report['count']);
        self::assertCount(5, $report['issues']);
        self::assertSame(['inline'], array_values(array_unique(array_column($report['issues'], 'type'))));
    }

    public function testNoScriptsIsDistinctFromAnUnparseableTemplate(): void
    {
        $inspector = new PublicHeadScriptInspector();
        self::assertTrue($inspector->inspect('<meta charset="utf-8">')['ready']);
        self::assertFalse($inspector->inspect('<?php $broken = ; ?>')['ready']);
    }
}
