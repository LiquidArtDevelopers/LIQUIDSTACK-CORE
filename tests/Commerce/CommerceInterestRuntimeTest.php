<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class CommerceInterestRuntimeTest extends TestCase
{
    public function testTheOptionalBasketKeepsTheNativeInquiryContract(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js is not available.');
        }
        $test = new Process(['node', '--test', __DIR__ . '/fixtures/commerce-basket.test.mjs']);
        $test->run();
        self::assertTrue($test->isSuccessful(), $test->getErrorOutput() . $test->getOutput());
    }

    public function testTheQueryStringOnlyAffectsDevelopmentFixtures(): void
    {
        $node = new Process(['node', '--version']);
        $node->run();
        if (!$node->isSuccessful()) {
            self::markTestSkipped('Node.js is not available.');
        }
        $test = new Process(['node', __DIR__ . '/fixtures/commerce-interest.mjs']);
        $test->run();
        self::assertTrue($test->isSuccessful(), $test->getErrorOutput() . $test->getOutput());
    }
}
