<?php

declare(strict_types=1);

use App\Core\Composer\ManagedFileRegistry;
use PHPUnit\Framework\TestCase;

final class ManagedFileRegistryTest extends TestCase
{
    public function testConsumerReadmeIsManagedByCore(): void
    {
        self::assertSame(
            ManagedFileRegistry::POLICY_MANAGED,
            ManagedFileRegistry::policyForSource(
                'stubs/README.LIQUIDSTACK.md'
            )
        );
        self::assertNull(
            ManagedFileRegistry::groupForSource(
                'stubs/README.LIQUIDSTACK.md'
            )
        );
    }

    public function testDevelopmentRuntimeUpdatesAtomically(): void
    {
        foreach ([
            'stubs/App/tools/liquidstack-dev.mjs',
            'stubs/App/tools/php-dev-router.php',
        ] as $sourceId) {
            self::assertSame(
                ManagedFileRegistry::POLICY_MANAGED,
                ManagedFileRegistry::policyForSource($sourceId)
            );
            self::assertSame(
                'runtime:development',
                ManagedFileRegistry::groupForSource($sourceId)
            );
        }
    }

    public function testMailRuntimeUpdatesByHashButKeepsOtherSeedsProtected(): void
    {
        foreach ([
            'stubs/App/app/_phpmailer.php',
            'stubs/App/app/formContact.php',
            'stubs/App/templates/_formContactAdmin.html',
            'stubs/App/templates/_formContactUser.html',
        ] as $sourceId) {
            self::assertSame(
                ManagedFileRegistry::POLICY_MANAGED,
                ManagedFileRegistry::policyForSource($sourceId)
            );
            self::assertSame(
                'runtime:mail',
                ManagedFileRegistry::groupForSource($sourceId)
            );
        }

        self::assertSame(
            ManagedFileRegistry::POLICY_INSTALL_IF_MISSING,
            ManagedFileRegistry::policyForSource(
                'stubs/App/class/_comprobaciones.php'
            )
        );
    }

    public function testFooterControllerAndTemplateUpdateAsOneManagedResource(): void
    {
        foreach ([
            'stubs/App/controllers/footerInfo01.php',
            'stubs/App/templates/_footerInfo01.html',
        ] as $sourceId) {
            self::assertSame(
                ManagedFileRegistry::POLICY_MANAGED,
                ManagedFileRegistry::policyForSource($sourceId)
            );
            self::assertSame(
                'resource:footerInfo01',
                ManagedFileRegistry::groupForSource($sourceId)
            );
        }
    }

    public function testMegamenuSniperIsAProjectOwnedSeed(): void
    {
        $sourceId = 'stubs/App/includes/_navMegamenu01.php';

        self::assertSame(
            ManagedFileRegistry::POLICY_INSTALL_IF_MISSING,
            ManagedFileRegistry::policyForSource($sourceId)
        );
        self::assertNull(ManagedFileRegistry::groupForSource($sourceId));
    }

    public function testLegalRuntimeUpdatesByHashWhileStylesRemainASeed(): void
    {
        self::assertSame(
            ManagedFileRegistry::POLICY_MANAGED,
            ManagedFileRegistry::policyForSource('resources/js/_terminos.js')
        );
        self::assertSame(
            'resource:terminos',
            ManagedFileRegistry::groupForSource('resources/js/_terminos.js')
        );
        self::assertSame(
            ManagedFileRegistry::POLICY_INSTALL_IF_MISSING,
            ManagedFileRegistry::policyForSource(
                'resources/scss/_moduleTerminos.scss'
            )
        );
    }

    public function testTextFingerprintsIgnoreOnlyTrailingEofWhitespace(): void
    {
        $path = 'resources/scss/_sample.scss';
        $withoutNewline = ".sample {\n  color: red;\n}";
        $withNewline = $withoutNewline . "\n";
        $withBlankLines = $withoutNewline . "\r\n \r\n\t\r\n";

        $shared = array_intersect(
            ManagedFileRegistry::fingerprintContents(
                $path,
                $withoutNewline
            ),
            ManagedFileRegistry::fingerprintContents(
                $path,
                $withNewline
            ),
            ManagedFileRegistry::fingerprintContents(
                $path,
                $withBlankLines
            )
        );

        self::assertSame(
            [
                'sha256:' . hash('sha256', $withNewline),
            ],
            array_values($shared)
        );
    }

    public function testTextFingerprintsKeepRealContentChangesDistinct(): void
    {
        $path = 'resources/scss/_sample.scss';
        $original = ".sample {\n\n  color: red;\n}";
        $changed = ".sample {\n  color: red;\n}";

        self::assertSame(
            [],
            array_intersect(
                ManagedFileRegistry::fingerprintContents(
                    $path,
                    $original
                ),
                ManagedFileRegistry::fingerprintContents(
                    $path,
                    $changed
                )
            )
        );
    }
}
