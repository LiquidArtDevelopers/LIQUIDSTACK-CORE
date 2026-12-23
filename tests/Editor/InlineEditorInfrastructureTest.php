<?php

declare(strict_types=1);

use App\Core\Composer\ManagedFileRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class InlineEditorInfrastructureTest extends TestCase
{
    private string $fixtureRoot;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->fixtureRoot = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'liquidstack-inline-editor-'
            . bin2hex(random_bytes(8));

        $languageDir = $this->fixtureRoot
            . '/App/config/languages/templates';
        $this->filesystem->mkdir([
            $this->fixtureRoot . '/App/app',
            $languageDir,
        ]);
        $this->filesystem->copy(
            dirname(__DIR__, 2) . '/stubs/App/app/updateLanguage.php',
            $this->fixtureRoot . '/App/app/updateLanguage.php'
        );
        $this->filesystem->dumpFile(
            $languageDir . '/es.json',
            "{\n    \"existing\": {\n        \"text\": \"Antes\"\n    }\n}\n"
        );
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->fixtureRoot);
    }

    public function testLanguageEndpointSupportsSingleAndBatchUpdates(): void
    {
        $singleResponse = $this->runEndpoint([
            'lang'   => 'es',
            'scope'  => 'templates',
            'key'    => 'single_key',
            'values' => ['text' => 'Actualizado'],
        ]);

        self::assertSame('ok', $singleResponse['status']);
        self::assertSame('single_key', $singleResponse['key']);
        self::assertSame(['text' => 'Actualizado'], $singleResponse['data']);

        $batchResponse = $this->runEndpoint([
            'lang'    => 'es',
            'scope'   => 'templates',
            'updates' => [
                [
                    'key'    => 'moduleList01_00_a_li_text',
                    'values' => ['text' => 'Primera línea'],
                ],
                [
                    'key'    => 'moduleList01_00_marker_icon',
                    'values' => 'star',
                ],
            ],
        ]);

        self::assertSame('ok', $batchResponse['status']);
        self::assertCount(2, $batchResponse['updates']);

        $language = json_decode(
            (string) file_get_contents(
                $this->fixtureRoot
                . '/App/config/languages/templates/es.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame('Antes', $language['existing']['text']);
        self::assertSame('Actualizado', $language['single_key']['text']);
        self::assertSame(
            'Primera línea',
            $language['moduleList01_00_a_li_text']['text']
        );
        self::assertSame('star', $language['moduleList01_00_marker_icon']);
    }

    public function testLanguageEndpointPreservesAnInvalidCatalog(): void
    {
        $languagePath = $this->fixtureRoot
            . '/App/config/languages/templates/es.json';
        $invalidJson = "{\n    \"broken\":\n";
        $this->filesystem->dumpFile($languagePath, $invalidJson);

        $response = $this->runEndpoint([
            'lang'   => 'es',
            'scope'  => 'templates',
            'key'    => 'must_not_be_written',
            'values' => ['text' => 'No escribir'],
        ]);

        self::assertSame('error', $response['status']);
        self::assertStringContainsString(
            'invalid JSON',
            $response['message']
        );
        self::assertSame($invalidJson, file_get_contents($languagePath));
    }

    public function testLanguageEndpointRemainsDisabledOutsideDevelopment(): void
    {
        $response = $this->runEndpoint([
            'lang'   => 'es',
            'scope'  => 'templates',
            'key'    => 'must_not_be_written',
            'values' => ['text' => 'No escribir'],
        ], false);

        self::assertSame('error', $response['status']);
        self::assertStringContainsString(
            'only available in development mode',
            $response['message']
        );
    }

    public function testInlineEditorPrioritizesCollectionsAndEditableBackgrounds(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/js/_inlineEditor.js'
        );

        self::assertStringContainsString(
            'const saveBatchValues = async',
            $source
        );
        self::assertStringContainsString(
            "event.target.closest('[data-inline-collection=\"lines\"]')",
            $source
        );
        self::assertStringContainsString(
            'resolveInlineBackgroundContainer(eventTarget, targets.length)',
            $source
        );
        self::assertStringContainsString(
            'if (!event.ctrlKey)',
            $source
        );
        self::assertStringContainsString(
            'event.stopImmediatePropagation()',
            $source
        );
        self::assertStringContainsString(
            'const hasIconControl = iconKey !== "" && iconOptions.length > 0',
            $source
        );
        self::assertStringContainsString(
            'document.addEventListener("dblclick", handleInlineEditorDoubleClick, true);',
            $source
        );
        self::assertLessThan(
            strpos(
                $source,
                'resolveInlineBackgroundContainer(eventTarget, targets.length)'
            ),
            strpos(
                $source,
                "event.target.closest('[data-inline-collection=\"lines\"]')"
            )
        );
    }

    public function testInlineEditorSupportsOptInGroupsWithoutDuplicatingHmrHandlers(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/js/_inlineEditor.js'
        );

        self::assertStringContainsString(
            'event.target.closest("[data-inline-group]")',
            $source
        );
        self::assertStringContainsString(
            'group.querySelectorAll("[data-lang]")',
            $source
        );
        self::assertStringContainsString(
            'const INLINE_EDITOR_HANDLER_KEY =',
            $source
        );
        self::assertStringContainsString(
            'const previousHandlers = window[INLINE_EDITOR_HANDLER_KEY];',
            $source
        );
        self::assertStringContainsString(
            'removeDoubleClickHandler(previousHandlers.doubleClick);',
            $source
        );
        self::assertStringContainsString(
            'document.removeEventListener("click", previousHandlers.anchorClick, true);',
            $source
        );
        self::assertStringContainsString(
            '"app:languagechange",',
            $source
        );
        self::assertStringContainsString(
            'previousHandlers.languageChange,',
            $source
        );
        self::assertStringContainsString(
            'const handlers = {',
            $source
        );
        self::assertStringContainsString(
            'anchorClick: handleInlineEditorAnchorClick,',
            $source
        );
        self::assertStringContainsString(
            'languageChange: handleInlineEditorLanguageChange,',
            $source
        );
        self::assertStringContainsString(
            'window[INLINE_EDITOR_HANDLER_KEY] = handlers;',
            $source
        );
        self::assertStringContainsString(
            'document.addEventListener("dblclick", handleInlineEditorDoubleClick, true);',
            $source
        );
        self::assertStringContainsString(
            'import.meta.hot.dispose(cleanupHandlers);',
            $source
        );
    }

    public function testInlineEditorDoesNotOfferSvgFiltersAsCssColors(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/js/_inlineEditor.js'
        );

        self::assertStringContainsString(
            'if (!variableName.toUpperCase().endsWith("SVG"))',
            $source
        );
        self::assertStringContainsString(
            '.replace(/\s*!default\s*$/i, "")',
            $source
        );
        self::assertStringContainsString(
            'value: variableValue,',
            $source
        );
        self::assertStringContainsString(
            '{ label: "$color03 · Azul marino", value: "#092F64" }',
            $source
        );
        self::assertStringContainsString(
            '{ label: "$color04 · Azul claro", value: "#E9F5FF" }',
            $source
        );
        self::assertStringNotContainsString(
            '$color05 · Malva',
            $source
        );
    }

    public function testExistingResourcesExposeTheirEditorContracts(): void
    {
        $coreRoot = dirname(__DIR__, 2);
        $art16Controller = (string) file_get_contents(
            $coreRoot . '/stubs/App/controllers/art16.php'
        );
        $hero00Controller = (string) file_get_contents(
            $coreRoot . '/stubs/App/controllers/hero00.php'
        );
        $moduleListController = (string) file_get_contents(
            $coreRoot . '/stubs/App/controllers/moduleList01.php'
        );

        self::assertStringContainsString(
            'data-inline-background-target=".bg"',
            $art16Controller
        );
        self::assertStringContainsString(
            'data-inline-background-desktop-key="',
            $art16Controller
        );
        foreach ([
            'hero00_bg_mobile',
            'hero00_bg_tablet',
            'hero00_bg_desktop',
            'hero00_bg_fallback',
        ] as $key) {
            self::assertStringContainsString(
                "\$GLOBALS['{$key}']->src",
                $hero00Controller
            );
        }
        foreach ([
            'mobile' => '480w',
            'tablet' => '900w',
            'desktop' => '1800w',
        ] as $variant => $descriptor) {
            self::assertStringContainsString(
                "data-inline-background-{$variant}-key=\"hero00_bg_{$variant}\"",
                $hero00Controller
            );
            self::assertStringContainsString(
                "data-inline-background-{$variant}-descriptor=\"{$descriptor}\"",
                $hero00Controller
            );
        }
        self::assertStringContainsString(
            'data-inline-background-fallback-key="hero00_bg_fallback"',
            $hero00Controller
        );
        self::assertStringContainsString(
            'data-inline-background-picture-source=".hero00-picture source"',
            $hero00Controller
        );
        self::assertStringNotContainsString(
            'data-inline-background-image-key=',
            $hero00Controller
        );
        self::assertStringNotContainsString(
            '$GLOBALS[$key]',
            $hero00Controller
        );
        self::assertStringContainsString(
            'data-inline-collection="lines"',
            $moduleListController
        );
        self::assertStringContainsString(
            'data-inline-icon-options="',
            $moduleListController
        );
        foreach ([
            'art17',
            'art18',
            'artPricingGlass01',
            'sectionParallax01',
            'artHeroScroll01',
            'artZipper',
        ] as $resource) {
            $controller = (string) file_get_contents(
                $coreRoot . "/stubs/App/controllers/{$resource}.php"
            );

            self::assertStringContainsString(
                'data-inline-collection="lines"',
                $controller,
                "{$resource} debe declarar su listado editorial"
            );
            self::assertStringContainsString(
                'data-inline-collection-item',
                $controller,
                "{$resource} debe marcar sus textos de lista"
            );
        }
        self::assertStringContainsString(
            '{editor-attributes}',
            (string) file_get_contents(
                $coreRoot . '/stubs/App/templates/_art16.html'
            )
        );
        self::assertStringContainsString(
            '{editor-attributes}',
            (string) file_get_contents(
                $coreRoot . '/stubs/App/templates/_hero00.html'
            )
        );
        self::assertStringContainsString(
            '{editor-attributes}',
            (string) file_get_contents(
                $coreRoot . '/stubs/App/templates/_moduleList01.html'
            )
        );
        self::assertStringContainsString(
            '{list-editor-attributes}',
            (string) file_get_contents(
                $coreRoot . '/stubs/App/templates/_artZipper.html'
            )
        );
    }

    public function testResponsivePictureEditorRefreshesEveryCandidate(): void
    {
        $coreRoot = dirname(__DIR__, 2);
        $inlineEditor = (string) file_get_contents(
            $coreRoot . '/resources/js/_inlineEditor.js'
        );

        self::assertStringContainsString(
            'applyInlineResponsivePicture,',
            $inlineEditor
        );
        self::assertStringContainsString(
            'resolveInlineBackgroundContainer,',
            $inlineEditor
        );
        self::assertStringContainsString(
            'resolveInlineBackgroundContainer(eventTarget, targets.length)',
            $inlineEditor
        );
        self::assertStringContainsString(
            'applyResponsiveBackground(target, container)',
            $inlineEditor
        );
        self::assertStringContainsString(
            'payloadEntries.length !== 4',
            $inlineEditor
        );
        self::assertSame(
            'runtime:inline-editor',
            ManagedFileRegistry::groupForSource(
                'resources/js/_inlineResponsivePicture.js'
            )
        );

        $script = $coreRoot
            . '/tests/Editor/fixtures/inline-responsive-picture-harness.mjs';
        $command = sprintf(
            'node %s %s 2>&1',
            escapeshellarg($script),
            escapeshellarg($coreRoot)
        );
        exec($command, $output, $exitCode);

        self::assertSame(0, $exitCode, implode("\n", $output));
        $result = json_decode(
            implode("\n", $output),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertTrue($result['refreshed']);
        self::assertTrue($result['visualTargetPrioritized']);
        self::assertTrue($result['nestedCopyPreserved']);
        self::assertTrue($result['invalidDescriptorRejected']);
        self::assertTrue($result['missingContractRejected']);
    }

    public function testRelatedHrefEntriesRefreshTheirAnchorWithoutReload(): void
    {
        $inlineEditor = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/js/_inlineEditor.js'
        );

        self::assertStringContainsString(
            'if (lower === "href")',
            $inlineEditor
        );
        self::assertStringContainsString(
            'return { attribute: "href", label: "href" };',
            $inlineEditor
        );
        self::assertStringContainsString(
            'element.setAttribute(meta.attribute, value);',
            $inlineEditor
        );
    }

    public function testResponsivePicturePersistsItsFourSourcesTogether(): void
    {
        $sources = [
            'hero00_bg_mobile' => 'assets/img/hero-mobile.avif',
            'hero00_bg_tablet' => 'assets/img/hero-tablet.avif',
            'hero00_bg_desktop' => 'assets/img/hero-desktop.avif',
            'hero00_bg_fallback' => 'assets/img/hero-fallback.avif',
        ];
        $updates = [];
        foreach ($sources as $key => $source) {
            $updates[] = [
                'key' => $key,
                'values' => ['src' => $source],
            ];
        }

        $response = $this->runEndpoint([
            'lang' => 'es',
            'scope' => 'templates',
            'updates' => $updates,
        ]);

        self::assertSame('ok', $response['status']);
        self::assertCount(4, $response['updates']);
        $catalog = json_decode(
            (string) file_get_contents(
                $this->fixtureRoot
                    . '/App/config/languages/templates/es.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        foreach ($sources as $key => $source) {
            self::assertSame($source, $catalog[$key]['src'] ?? null);
        }
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function testPhotoAttributeRoundtripPreservesNumericBooleanAndNullSourceTypes(): void
    {
        $languageFile = $this->fixtureRoot . '/App/config/languages/templates/es.json';
        $this->filesystem->dumpFile($languageFile, json_encode([
            'photo' => ['src' => 'assets/before.avif', 'alt' => 'Before', 'width' => 1600, 'height' => 900, 'ratio' => 1.5, 'ratio_whole' => 2.0, 'hidden' => false, 'optional' => null],
            'scalar_width' => 1200,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $values = ['src' => 'assets/after.avif', 'alt' => 'Changed ALT', 'width' => '1600', 'height' => '900', 'ratio' => '1.5', 'ratio_whole' => '2', 'hidden' => 'false', 'optional' => ''];
        $result = $this->runEndpoint(['lang' => 'es', 'scope' => 'templates', 'updates' => [
            ['key' => 'photo', 'values' => $values], ['key' => 'scalar_width', 'values' => '1400'],
        ]]);
        self::assertSame('ok', $result['status']);
        $saved = json_decode((string) file_get_contents($languageFile), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1600, $saved['photo']['width']);self::assertSame(900, $saved['photo']['height']);
        self::assertSame(1.5, $saved['photo']['ratio']);self::assertSame(false, $saved['photo']['hidden']);
        self::assertSame(2.0, $saved['photo']['ratio_whole']);
        self::assertNull($saved['photo']['optional']);self::assertSame(1400, $saved['scalar_width']);
        $values['width'] = 'not-a-width';
        $before = file_get_contents($languageFile);
        $invalid = $this->runEndpoint(['lang' => 'es', 'scope' => 'templates', 'updates' => [
            ['key' => 'photo', 'values' => $values], ['key' => 'scalar_width', 'values' => '1500'],
        ]]);
        self::assertSame('error', $invalid['status']);self::assertSame($before, file_get_contents($languageFile));
    }

    public function testTypedAttributesProjectAsNumbersAndBooleanPropertiesWithoutClearingDimensions(): void
    {
        $script = dirname(__DIR__, 2) . '/tests/Editor/fixtures/inline-typed-attributes-harness.mjs';
        exec('node ' . escapeshellarg($script) . ' ' . escapeshellarg(dirname(__DIR__, 2)) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        $result = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($result['dimensions']);self::assertTrue($result['booleanFalse']);self::assertTrue($result['booleanTrue']);self::assertTrue($result['zero']);
        self::assertTrue($result['readonlyDisplay']);
    }

    private function runEndpoint(array $payload, bool $devMode = true): array
    {
        $endpoint = $this->fixtureRoot . '/App/app/updateLanguage.php';
        $bootstrap = '$_ENV["DEV_MODE"] = '
            . var_export($devMode ? 'true' : 'false', true)
            . ';'
            . '$_POST = ' . var_export($payload, true) . ';'
            . 'require ' . var_export($endpoint, true) . ';';

        $process = proc_open(
            [PHP_BINARY, '-r', $bootstrap],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );

        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);

        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    }
}
