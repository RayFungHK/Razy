<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The bootstrap helpers (env/xcopy) were moved INSIDE the Razy namespace in
 * the Phase 2.5 refactor, but the `\env()` / `\xcopy()` global-form call
 * sites were never updated — so the package-extract path of `compose` has
 * been dead since (undefined function), and the RAZY_ALLOW_INSECURE_TRANSPORT
 * operator switch silently never fired there. Live playground `compose`
 * dogfood (manual/12 tutorial prep) surfaced both as red CLI lines. The switch
 * has since moved to one shared reader (ArchiveSafety::insecureTransportOptIn).
 *
 * Pins (positive-form only — the repaired files' own comments legitimately
 * MENTION the legacy form): the call sites must keep the fully-qualified
 * `\Razy\…` shape. Bare words would be re-globalized by the cs fixer's
 * native_function_invocation rule — this fix has already been silently
 * undone by the tool once, so the pin is load-bearing.
 */
final class PackageManagerNamespaceTest extends TestCase
{
    public function testExtractUsesTheFullyQualifiedNamespacedXcopy(): void
    {
        $source = (string) \file_get_contents(SYSTEM_ROOT . '/src/library/Razy/PackageManager.php');

        self::assertStringContainsString(
            '\Razy\xcopy(PathUtil::append($temporaryExtractPath',
            $source,
            'fully-qualified call reaches Razy\xcopy (bootstrap.inc.php defines it there)',
        );
    }

    public function testInsecureTransportSwitchGoesThroughTheOneStrictReader(): void
    {
        $path = SYSTEM_ROOT . '/src/library/Razy/PackageManager.php';
        $source = (string) \file_get_contents($path);
        $code = \php_strip_whitespace($path);

        self::assertStringContainsString(
            'ArchiveSafety::isSecureUrl($distUrl, PackageVerifier::insecureTransportAllowed())',
            $source,
            'the dist-URL gate takes its answer from the shared opt-in',
        );
        self::assertDoesNotMatchRegularExpression(
            '/[\'"]RAZY_ALLOW_INSECURE_TRANSPORT[\'"]/',
            $code,
            'no lookup of its own: a second reader would not be strict',
        );
        self::assertStringNotContainsString('getenv(', $code);
        self::assertStringNotContainsString('Razy\env', $code);
    }

    public function testPackAssetsCopyUsesTheFullyQualifiedNamespacedXcopy(): void
    {
        $source = (string) \file_get_contents(SYSTEM_ROOT . '/src/system/terminal/pack.inc.php');

        self::assertStringContainsString(
            '\Razy\xcopy($assetsPath, $assetsOutputPath)',
            $source,
            'same global-form trap: pack assets copy must reach the namespaced helper',
        );
    }
}
