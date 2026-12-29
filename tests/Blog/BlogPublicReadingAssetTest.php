<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class BlogPublicReadingAssetTest extends TestCase
{
    public function testArticleNavigationAndImageDialogLifecycle(): void
    {
        $process = new Process([
            'node',
            __DIR__ . '/fixtures/blog-public-reading-harness.mjs',
            dirname(__DIR__, 2) . '/modules/blog/published/assets/blog-public.js',
        ]);
        $process->mustRun();
        self::assertSame('ok', $process->getOutput());
    }
}
