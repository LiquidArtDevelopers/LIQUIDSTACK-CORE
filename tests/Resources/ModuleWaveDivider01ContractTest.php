<?php
declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

use function App\Core\Support\controller;

final class ModuleWaveDivider01ContractTest extends TestCase
{
    private function renderDivider(int $index, array $params = []): string
    {
        $root = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
        try {
            return controller('moduleWaveDivider01', $index, $params);
        } finally {
            Paths::setProjectRoot($root);
        }
    }

    public function testInstancesAreDecorativeAndReferenceOnlyTheirOwnPath(): void
    {
        foreach ([0, 1, 10, 123] as $i) {
            $id = sprintf('moduleWaveDivider01-%02d-path', $i);
            $html = $this->renderDivider($i);
            self::assertStringContainsString('class="moduleWaveDivider01" aria-hidden="true"', $html);
            self::assertStringContainsString('<svg focusable="false"', $html);
            self::assertSame(1, substr_count($html, 'id="' . $id . '"'));
            self::assertSame(3, substr_count($html, '<use href="#' . $id . '"'));
            self::assertDoesNotMatchRegularExpression('/\{|data-lang|<h[1-6]|<section|<script/', $html);
        }
    }

    public function testOnlyTypedOptionsAndASingleClassCanModifyTheMarkup(): void
    {
        $html = $this->renderDivider(2, [
            'reverse' => true, 'animated' => false, '{classVar}' => 'theme-light',
        ]);
        self::assertStringContainsString(' theme-light ', $html);
        self::assertStringContainsString('moduleWaveDivider01--reverse', $html);
        self::assertStringContainsString('moduleWaveDivider01--static', $html);
        foreach (['bad" onclick="oops', ['a'], 'one two'] as $bad) {
            self::assertSame($this->renderDivider(2), $this->renderDivider(2, [
                '{classVar}' => $bad, '{classes}' => 'other', '{path-id}' => 'other',
                'reverse' => 'false', 'animated' => 'true',
            ]));
        }
    }

    public function testTheCommonShowroomIncludesOneExampleAndItsStyles(): void
    {
        $root = dirname(__DIR__, 2);
        $php = file_get_contents($root . '/stubs/App/views/showroom/_common.php');
        $scss = file_get_contents($root . '/src/scss/showroom/common.scss');
        self::assertSame(1, substr_count($php, "controller('moduleWaveDivider01'"));
        self::assertSame(1, substr_count($scss, "@use '../resources/moduleWaveDivider01'"));
    }
}
