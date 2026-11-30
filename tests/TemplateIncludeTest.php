<?php

/**
 * RZ-11: INCLUDE resolution — `@layout/` shared layouts across modules, and a
 * missing INCLUDE throws instead of rendering nothing.
 *
 * This file is part of Razy.
 */

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Exception\ConfigurationException;
use Razy\Exception\TemplateException;
use Razy\Template;
use Razy\Template\Block;
use Razy\Template\BranchSlots;
use Razy\Template\Entity;
use Razy\Template\IncludeResolver;
use Razy\Template\Source;
use ReflectionProperty;

#[CoversClass(IncludeResolver::class)]
#[CoversClass(Source::class)]
class TemplateIncludeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = \sys_get_temp_dir() . '/razy-include-test-' . \uniqid();
        \mkdir($this->dir . '/dist/layout/part', 0o755, true);
        \mkdir($this->dir . '/dist/mod_a/view/include', 0o755, true);
        \mkdir($this->dir . '/dist/mod_b/view', 0o755, true);
        Template::addPluginFolder(SYSTEM_ROOT . '/src/plugins/Template');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function badConfig(): iterable
    {
        yield 'not an array' => ['layout'];
        yield 'unknown key' => [['layouts' => 'x']];
        yield 'empty layout path' => [['layout_path' => ' ']];
        yield 'layout path not a string' => [['layout_path' => 1]];
        yield 'strict not a bool' => [['strict_include' => 'no']];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function crossingClosers(): iterable
    {
        $block = "\n<!-- START BLOCK: row -->\n<i>row</i>\n<!-- END BLOCK: row -->\n";

        yield 'plain text' => [
            "{@if \$x}\n{@each source=\$items as='i'}a{/if}\nb\n{/each}",
            '{/if} at %s:2 closes {@if} opened at %s:1 while {@each} opened at %s:2 is still open',
        ];
        yield 'multiline opener keeps its first line' => [
            "{@if\n \$x}\n{@each source=\$items as='i'}a{/if}\nb\n{/each}",
            '{/if} at %s:3 closes {@if} opened at %s:1 while {@each} opened at %s:3 is still open',
        ];
        yield 'before a block' => [
            "{@if \$x}\n{@each source=\$items as='i'}a{/if}" . $block . '{/each}',
            '{/if} at %s:2 closes {@if} opened at %s:1 while {@each} opened at %s:2 is still open',
        ];
        yield 'each closer crosses an if' => [
            "{@each source=\$items as='i'}\n{@if \$x}a{/each}" . $block . '{/if}',
            '{/each} at %s:2 closes {@each} opened at %s:1 while {@if} opened at %s:2 is still open',
        ];
        yield 'each closer inside two ifs' => [
            "{@if \$x}\n{@each source=\$items as='i'}\n{@if \$x}a{/each}\n{/if}\n" . $block . '{/if}',
            '{/each} at %s:3 closes {@each} opened at %s:2 while {@if} opened at %s:3 is still open',
        ];
        yield 'two potential targets' => [
            "{@if \$x}\n{@if \$x}\n{@each source=\$items as='i'}a{/if}{/if}" . $block . '{/each}',
            '{/if} at %s:3 closes {@if} opened at %s:2 while {@each} opened at %s:3 is still open',
        ];
        yield 'crosses the inner tag and a block boundary' => [
            "{@if \$x}\n<!-- START BLOCK: row -->\n{@each source=\$items as='i'}a{/if}\n<!-- END BLOCK: row -->\n{/if}",
            '{/if} at %s:3 closes {@if} opened at %s:1 while {@each} opened at %s:3 is still open',
        ];
    }

    /** @return iterable<string, array{bool}> */
    public static function pairedChildOrders(): iterable
    {
        yield 'start first' => [false];
        yield 'wrapper first' => [true];
    }

    public function testRelativeIncludeStillWorks(): void
    {
        $this->put('dist/mod_a/view/include/alert.tpl', "<b>{\$msg}</b>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "<p>\n<!-- INCLUDE BLOCK: include/alert.tpl -->\n</p>\n");

        $source = $this->template()->load($page);
        $source->getRoot()->assign('msg', 'hi');

        $this->assertSame("<p>\n<b>hi</b>\n</p>\n", $source->output());
    }

    public function testMissingIncludeThrows(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<p>\n<!-- INCLUDE BLOCK: include/nope.tpl -->\n</p>\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('INCLUDE BLOCK: include/nope.tpl does not resolve');
        $this->template()->load($page);
    }

    public function testMissingIncludeIsSkippedWithDeprecationWhenNotStrict(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<p>\n<!-- INCLUDE BLOCK: include/nope.tpl -->\n</p>\n");
        $resolver = IncludeResolver::fromConfig(['templates' => ['strict_include' => false]], 'd', $this->dir . '/dist');

        $notices = [];
        \set_error_handler(static function (int $no, string $msg) use (&$notices): bool {
            $notices[] = [$no, $msg];

            return true;
        });
        try {
            $source = (new Template())->setIncludeResolver($resolver)->load($page);
        } finally {
            \restore_error_handler();
        }

        $this->assertSame("<p>\n</p>\n", $source->output());
        $this->assertCount(1, $notices);
        $this->assertSame(E_USER_DEPRECATED, $notices[0][0]);
        $this->assertStringContainsString('include/nope.tpl', $notices[0][1]);
    }

    public function testTwoModulesShareOneLayout(): void
    {
        $this->put('dist/layout/head.tpl', "<head>{\$title}</head>\n<!-- INCLUDE BLOCK: @layout/part/nav.tpl -->\n");
        $this->put('dist/layout/part/nav.tpl', "<nav></nav>\n");
        $a = $this->put('dist/mod_a/view/page.tpl', "<!-- INCLUDE BLOCK: @layout/head.tpl -->\nA\n");
        $b = $this->put('dist/mod_b/view/page.tpl', "<!-- INCLUDE BLOCK: @layout/head.tpl -->\nB\n");

        $template = $this->template();
        $sa = $template->load($a);
        $sa->getRoot()->assign('title', 'one');
        $sb = $template->load($b);
        $sb->getRoot()->assign('title', 'two');

        $this->assertSame("<head>one</head>\n<nav></nav>\nA\n", $sa->output());
        $this->assertSame("<head>two</head>\n<nav></nav>\nB\n", $sb->output());
    }

    public function testLayoutBlocksAreBlocksOfThePage(): void
    {
        $this->put('dist/layout/menu.tpl', "<!-- START BLOCK: item -->\n<li>{\$name}</li>\n<!-- END BLOCK: item -->\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "<ul>\n<!-- INCLUDE BLOCK: @layout/menu.tpl -->\n</ul>\n");

        $source = $this->template()->load($page);
        $source->getRoot()->newBlock('item')->assign('name', 'x');

        $this->assertSame("<ul>\n<li>x</li>\n</ul>\n", $source->output());
    }

    public function testLayoutPathCannotLeaveTheLayoutFolder(): void
    {
        $this->put('dist/secret.tpl', "secret\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- INCLUDE BLOCK: @layout/../secret.tpl -->\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('outside the layout folder');
        $this->template()->load($page);
    }

    public function testLayoutSymlinkOutOfTheFolderIsRefused(): void
    {
        $this->put('dist/secret.tpl', "secret\n");
        if (!@\symlink($this->dir . '/dist/secret.tpl', $this->dir . '/dist/layout/link.tpl')) {
            $this->markTestSkipped('symlinks unavailable');
        }
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- INCLUDE BLOCK: @layout/link.tpl -->\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('outside the layout folder');
        $this->template()->load($page);
    }

    public function testLayoutWithoutLayoutFolderThrows(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- INCLUDE BLOCK: @layout/head.tpl -->\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('no layout folder is configured');
        (new Template())->load($page);
    }

    public function testMissingLayoutFolderThrows(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- INCLUDE BLOCK: @layout/head.tpl -->\n");
        $resolver = IncludeResolver::fromConfig(['templates' => ['layout_path' => 'shared']], 'd', $this->dir . '/dist');

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('does not exist');
        (new Template())->setIncludeResolver($resolver)->load($page);
    }

    public function testIncludeCycleThrowsInsteadOfLooping(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "x\n<!-- INCLUDE BLOCK: page.tpl -->\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('More than ' . Source::MAX_INCLUDES . ' INCLUDE BLOCKs');
        $this->template()->load($page);
    }

    public function testResolveLayoutFileForControllers(): void
    {
        $this->put('dist/layout/page.tpl', "page\n");
        $resolver = $this->resolver();

        $this->assertSame(\realpath($this->dir . '/dist/layout/page.tpl'), $resolver->resolveLayoutFile('@layout/page'));
        $this->assertSame(\realpath($this->dir . '/dist/layout/page.tpl'), $resolver->resolveLayoutFile('@layout/page.tpl'));
        $this->assertNull($resolver->resolveLayoutFile('page'));

        $this->expectException(TemplateException::class);
        $resolver->resolveLayoutFile('@layout/missing');
    }

    public function testFromConfigDefaults(): void
    {
        $resolver = IncludeResolver::fromConfig([], 'd', '/srv/sites/d');

        $this->assertSame('/srv/sites/d/layout', \str_replace('\\', '/', (string) $resolver->getLayoutRoot()));
        $this->assertTrue($resolver->isStrict());
        $this->assertTrue((new Template())->getIncludeResolver()->isStrict());
        $this->assertNull((new Template())->getIncludeResolver()->getLayoutRoot());
    }

    public function testFromConfigAbsoluteLayoutPath(): void
    {
        $resolver = IncludeResolver::fromConfig(['templates' => ['layout_path' => '/opt/shared']], 'd', '/srv/sites/d');

        $this->assertSame('/opt/shared', $resolver->getLayoutRoot());
    }

    #[DataProvider('badConfig')]
    public function testFromConfigRejectsBadValues(mixed $templates): void
    {
        $this->expectException(ConfigurationException::class);
        IncludeResolver::fromConfig(['templates' => $templates], 'd', '/srv/sites/d');
    }

    // ── RZ-26 / 1148: structural comments inside a function tag ─────────

    public function testAnIncludeInsideAnIfRendersOnlyWhenTheConditionHolds(): void
    {
        // the repro: a conditional wrapper that holds an include owned by someone else
        $this->put('dist/mod_a/view/side.tpl', "<section class=\"side-panel\">a side panel</section>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "<div class=\"shell\">\n{@if !\$hide_rail='1'}\n    <aside class=\"rail\">\n        <!-- INCLUDE BLOCK: side.tpl -->\n    </aside>\n{/if}\n    <main>{\$body}</main>\n</div>\n");

        $shown = $this->template()->load($page);
        $shown->assign('body', 'b');
        $this->assertSame("<div class=\"shell\">\n\n    <aside class=\"rail\">\n<section class=\"side-panel\">a side panel</section>\n    </aside>\n\n    <main>b</main>\n</div>\n", $shown->output());

        $hidden = $this->template()->load($page);
        $hidden->assign(['body' => 'b', 'hide_rail' => '1']);
        $this->assertSame("<div class=\"shell\">\n\n    <main>b</main>\n</div>\n", $hidden->output());
    }

    public function testBothBranchIncludesCanDefineTheSameBlock(): void
    {
        $this->put('dist/mod_a/view/true.tpl', "<!-- START BLOCK: row -->\n<strong>{\$label}</strong>\n<!-- START BLOCK: detail -->\n<b>{\$text}</b>\n<!-- END BLOCK: detail -->\n<!-- END BLOCK: row -->\n");
        $this->put('dist/mod_a/view/false.tpl', "<!-- START BLOCK: row -->\n<em>{\$label}</em>\n<!-- START BLOCK: detail -->\n<i>{\$text}</i>\n<!-- END BLOCK: detail -->\n<!-- START BLOCK: extra -->\n<u>{\$text}</u>\n<!-- END BLOCK: extra -->\n<!-- END BLOCK: row -->\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- INCLUDE BLOCK: true.tpl -->\n{@else}\n<!-- INCLUDE BLOCK: false.tpl -->\n{/if}\n");
        $source = $this->template()->load($page);
        $root = $source->getRoot();
        $row = $root->newBlock('row', 'one')->assign('label', 'assigned');
        $row->newBlock('detail')->assign('text', 'detail');
        $row->newBlock('extra')->assign('text', 'extra');

        foreach ([true, false, true] as $x) {
            $root->assign('x', $x);
            $this->assertSame($row, $root->newBlock('row', 'one'));
            $this->assertSame($x ? "\n<strong>assigned</strong>\n<b>detail</b>\n\n" : "\n<em>assigned</em>\n<i>detail</i>\n<u>extra</u>\n\n", $source->output());
        }
    }

    public function testPairedBlocksShareDescendantLookupAndDefaultsThroughMultipleLevels(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@if $x}
            <!-- START BLOCK: row -->
            <!-- START BLOCK: detail -->
            T{$shared}
            <!-- START BLOCK: node -->
            first
            <!-- END BLOCK: node -->
            <!-- END BLOCK: detail -->
            <!-- END BLOCK: row -->
            {@else}
            <!-- START BLOCK: row -->
            <!-- START BLOCK: detail -->
            F{$shared}
            <!-- START BLOCK: node -->
            second
            <!-- START BLOCK: leaf -->
            {$text}
            <!-- END BLOCK: leaf -->
            <!-- END BLOCK: node -->
            <!-- END BLOCK: detail -->
            <!-- END BLOCK: row -->
            {/if}
            TPL);
        $source = $this->template()->load($page);
        $source->getRootBlock()->getBlock('row')->getBlock('detail')->assign('shared', 'default');
        $root = $source->getRoot();
        $root->newBlock('row')->newBlock('detail')->newBlock('node')->newBlock('leaf')->assign('text', 'leaf');

        foreach ([true, false, true] as $x) {
            $root->assign('x', $x);
            $this->assertSame($x ? "\nTdefault\nfirst\n" : "\nFdefault\nsecond\nleaf\n", $source->output());
        }
    }

    public function testPairedChildCannotMixADeclarationAndARecursionReference(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            <!-- START BLOCK: node -->
            {@if $x}
            <!-- START BLOCK: row -->
            <!-- START BLOCK: node -->
            real child
            <!-- END BLOCK: node -->
            <!-- END BLOCK: row -->
            {@else}
            <!-- START BLOCK: row -->
            <!-- RECURSION BLOCK: node -->
            <!-- END BLOCK: row -->
            {/if}
            <!-- END BLOCK: node -->
            TPL);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Paired block "/node/row" has incompatible child "node" (START and RECURSION).');
        $this->template()->load($page);
    }

    #[DataProvider('pairedChildOrders')]
    public function testPairedChildCanUseStartAndWrapperInEitherOrder(bool $wrapperFirst): void
    {
        $direct = <<<'TPL'
            <!-- START BLOCK: detail -->
            direct {$value} {$shared}
            <!-- START BLOCK: leaf -->
            direct leaf {$leaf}
            <!-- END BLOCK: leaf -->
            <!-- END BLOCK: detail -->
            TPL;
        $wrapped = <<<'TPL'
            <!-- WRAPPER BLOCK: detail -->
            <div class="{$cls}">
            <!-- START BLOCK: detail -->
            wrapped {$value} {$shared}
            <!-- START BLOCK: leaf -->
            wrapped leaf {$leaf}
            <!-- END BLOCK: leaf -->
            <!-- END BLOCK: detail -->
            </div>
            <!-- END BLOCK: detail -->
            TPL;

        [$first, $second] = $wrapperFirst ? [$wrapped, $direct] : [$direct, $wrapped];
        $page = $this->put('dist/mod_a/view/page.tpl', <<<TPL
            {@if \$x}
            <!-- START BLOCK: row -->
            {$first}
            <!-- END BLOCK: row -->
            {@else}
            <!-- START BLOCK: row -->
            {$second}
            <!-- END BLOCK: row -->
            {/if}
            TPL);
        $source = $this->template()->setAutoEscape(true)->load($page);
        $root = $source->getRoot();
        $row = $root->newBlock('row');
        $firstDetail = $row->newBlock('detail', 'first')->assign('value', '<one>');
        $firstDetail->newBlock('leaf')->assign('leaf', '<nested>');
        $row->newBlock('detail', 'second')->assign('value', 'two');
        $source->getRootBlock()->getBlock('row')->getBlock('detail')->assign(['shared' => 'default', 'cls' => '"<&']);

        $expectedDirect = "\ndirect &lt;one&gt; default\ndirect leaf &lt;nested&gt;\ndirect two default\n";
        $expectedWrapped = "\n<div class=\"&quot;&lt;&amp;\">\nwrapped &lt;one&gt; default\nwrapped leaf &lt;nested&gt;\nwrapped two default\n</div>\n";
        foreach ([!$wrapperFirst, $wrapperFirst, !$wrapperFirst] as $x) {
            $root->assign('x', $x);
            $this->assertSame($x === $wrapperFirst ? $expectedWrapped : $expectedDirect, $source->output());
        }
    }

    public function testPairedWrapperChildKeepsItsSiblingInEitherOrder(): void
    {
        $direct = "<!-- START BLOCK: item -->\nD{\$value}\n<!-- END BLOCK: item -->";
        $wrapped = "<!-- WRAPPER BLOCK: item -->\n<div>\n<!-- START BLOCK: item -->\nW{\$value}\n<!-- END BLOCK: item -->\n</div>\n<!-- END BLOCK: item -->";
        $note = "<!-- START BLOCK: note -->\nNOTE{\$value}\n<!-- END BLOCK: note -->";
        foreach ([[$direct, $wrapped], [$wrapped, $direct]] as [$first, $second]) {
            $page = $this->put('dist/mod_a/view/page.tpl', <<<TPL
                {@if \$x}
                <!-- START BLOCK: row -->
                {$first}
                {$note}
                <!-- END BLOCK: row -->
                {@else}
                <!-- START BLOCK: row -->
                {$second}
                {$note}
                <!-- END BLOCK: row -->
                {/if}
                TPL);
            $source = $this->template()->load($page);
            $root = $source->getRoot();
            $row = $root->newBlock('row');
            $row->newBlock('item')->assign('value', 'ok');
            $row->newBlock('note')->assign('value', ' visible');
            foreach ([true, false] as $x) {
                $root->assign('x', $x);
                $expected = $x === ($first === $direct) ? "\nDok\n" : "\n<div>\nWok\n</div>\n";
                $this->assertSame($expected . "NOTE visible\n", $source->output());
            }
        }
    }

    public function testDuplicateStartsStillFailUnlessTheyAreOppositeBranchesOfTheSameIf(): void
    {
        $row = "<!-- START BLOCK: row -->\nrow\n<!-- END BLOCK: row -->\n";
        $cases = [
            "{@if \$x}\n" . $row . $row . "{/if}\n",
            "{@if \$x}\n" . $row . "{/if}\n{@if \$y}\n{@else}\n" . $row . "{/if}\n",
            "{@if \$x}\n" . $row . "{@else}\n" . $row . $row . "{/if}\n",
            $row . "{@if \$x}\n{@else}\n" . $row . "{/if}\n",
        ];
        foreach ($cases as $markup) {
            $page = $this->put('dist/mod_a/view/page.tpl', $markup);
            try {
                $this->template()->load($page);
                $this->fail('Expected a duplicate START error.');
            } catch (TemplateException $e) {
                $this->assertStringContainsString('row is already exists.', $e->getMessage());
            }
        }
    }

    public function testElseWithArgumentsInsideAnEachIsLiteralEvenWithinAnIf(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}a{@each source=\$items as='i'}{@else don't}{\$i.value}{/each}{@else}b{/if}");

        $this->assertSame("a{@else don't}a{@else don't}b", $this->renderPage($page, ['x' => true, 'items' => ['a', 'b']]));
        $this->assertSame('b', $this->renderPage($page, ['x' => false, 'items' => ['a', 'b']]));
    }

    public function testElseWithArgumentsInABranchBlockStartsInLiteralContext(): void
    {
        foreach (["{@else don't}", "{@else\n  don't}"] as $literal) {
            $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\nB{$literal}C\n<!-- END BLOCK: row -->\n{/if}Z");
            $source = $this->template()->load($page);
            $source->getRoot()->assign('x', true)->newBlock('row');

            $this->assertSame("\nB{$literal}C\nZ", $source->output());
        }
    }

    public function testAnIncludeInEachBranchOfAnElse(): void
    {
        $this->put('dist/mod_a/view/yes.tpl', "<b>yes {\$who}</b>\n");
        $this->put('dist/mod_a/view/no.tpl', "<i>no {\$who}</i>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$ok}\n<!-- INCLUDE BLOCK: yes.tpl -->\n{@else}\n<!-- INCLUDE BLOCK: no.tpl -->\n{/if}\n");

        $this->assertSame("\n<b>yes A</b>\n\n", $this->renderPage($page, ['ok' => true, 'who' => 'A']));
        $this->assertSame("\n<i>no A</i>\n\n", $this->renderPage($page, ['ok' => false, 'who' => 'A']));
    }

    public function testAnIncludeInsideNestedIfs(): void
    {
        $this->put('dist/mod_a/view/part.tpl', "<b>part</b>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$a}A\n{@if \$b}\n<!-- INCLUDE BLOCK: part.tpl -->\n{/if}\n{/if}\nend\n");

        $this->assertSame("A\n\n<b>part</b>\n\n\nend\n", $this->renderPage($page, ['a' => true, 'b' => true]));
        $this->assertSame("A\n\n\nend\n", $this->renderPage($page, ['a' => true, 'b' => false]));
        $this->assertSame("\nend\n", $this->renderPage($page, ['a' => false, 'b' => true]));
    }

    public function testAnIncludedFileWithABlockRendersTheAssignedBlockOnlyWhenTheConditionHolds(): void
    {
        $this->put('dist/mod_a/view/list.tpl', "<ul>\n<!-- START BLOCK: item -->\n<li>{\$label}</li>\n<!-- END BLOCK: item -->\n</ul>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$show}\n<nav>\n<!-- INCLUDE BLOCK: list.tpl -->\n</nav>\n{@else}\n<p>none</p>\n{/if}\n");

        foreach ([true, false] as $show) {
            $source = $this->template()->load($page);
            $root = $source->getRoot();
            $root->assign('show', $show);
            $root->newBlock('item', 'one')->assign('label', 'One');
            $root->newBlock('item', 'two')->assign('label', 'Two');

            $expected = $show ? "\n<nav>\n<ul>\n<li>One</li>\n<li>Two</li>\n</ul>\n</nav>\n\n" : "\n<p>none</p>\n\n";
            $this->assertSame($expected, $source->output(), 'show=' . \var_export($show, true));
        }
    }

    public function testABlockDirectlyInsideAnIfBranch(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\n<i>{\$n}</i>\n<!-- END BLOCK: row -->\n{@else}\nempty\n{/if}\n");

        foreach ([true => "\n<i>1</i>\n\n", false => "\nempty\n\n"] as $x => $expected) {
            $source = $this->template()->load($page);
            $source->getRoot()->assign('x', (bool) $x);
            $source->getRoot()->newBlock('row')->assign('n', '1');
            $this->assertSame($expected, $source->output());
        }
    }

    public function testARecursionBlockInsideAnIf(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- START BLOCK: node -->\n<li>{\$name}\n{@if \$kids}\n<ul>\n<!-- RECURSION BLOCK: node -->\n</ul>\n{/if}\n</li>\n<!-- END BLOCK: node -->\n");

        $source = $this->template()->load($page);
        $top = $source->getRoot()->newBlock('node')->assign(['name' => 'top', 'kids' => true]);
        $top->newBlock('node')->assign(['name' => 'leaf', 'kids' => false]);

        $this->assertSame("<li>top\n\n<ul>\n<li>leaf\n\n</li>\n</ul>\n\n</li>\n", $source->output());
    }

    public function testAnIncludeInsideAnEachRepeatsItsText(): void
    {
        $this->put('dist/mod_a/view/cell.tpl', "[{\$item.value}]\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@each source=\$items as='item'}\n<!-- INCLUDE BLOCK: cell.tpl -->\n{/each}\n");

        $this->assertSame("\n[a]\n\n[b]\n\n", $this->renderPage($page, ['items' => ['a', 'b']]));
    }

    public function testAValueCannotForgeABlockSlot(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\n<i>row</i>\n<!-- END BLOCK: row -->\n[{\$v}]\n{/if}\n");
        $source = $this->template()->load($page);
        // the real marker of this parse: a value carrying it is substituted after the slots are filled
        $marker = $this->slotPrefix($source) . "row\x1B" . '{@if 1}Z{/if}{$secret}';
        $source->getRoot()->assign(['x' => true, 'v' => $marker, 'secret' => 'hidden']);
        $source->getRoot()->newBlock('row');

        $this->assertSame("\n<i>row</i>\n[{$marker}]\n\n", $source->output());
    }

    public function testTheSlotTokenIsRandomPerParse(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\n<!-- END BLOCK: row -->\n{/if}\n");

        $a = $this->slotPrefix($this->template()->load($page));
        $this->assertMatchesRegularExpression('/^\x1Brz-block:[0-9a-f]{16}:$/', $a);
        $this->assertNotSame($a, $this->slotPrefix($this->template()->load($page)));
    }

    public function testABlockInsideAnEachIsStillAParseErrorNamingBothLines(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<p>\n{@each source=\$items as='item'}\n<!-- START BLOCK: row -->\n<i></i>\n<!-- END BLOCK: row -->\n{/each}\n</p>\n");

        try {
            $this->template()->load($page);
            $this->fail('expected a TemplateException');
        } catch (TemplateException $e) {
            $this->assertStringContainsString("'START BLOCK: row' at {$page}:3 is inside {@each} opened at {$page}:2", $e->getMessage());
            $this->assertStringContainsString('Only {@if} can wrap a block', $e->getMessage());
        }
    }

    public function testAnUnclosedIfAroundAnIncludeIsAParseError(): void
    {
        $this->put('dist/mod_a/view/part.tpl', "<b>part</b>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- INCLUDE BLOCK: part.tpl -->\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{@if} opened at {$page}:1 is never closed, and it wraps 'INCLUDE BLOCK: part.tpl' at {$page}:2");
        $this->template()->load($page);
    }

    public function testACloserInsideABlockNamesTheNearestOuterIf(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@if $x}
            {@if $y}
            <!-- START BLOCK: row -->
            {/if}
            <!-- END BLOCK: row -->
            {/if}
            TPL);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{/if} at {$page}:4 closes {@if} opened at {$page}:2, outside block 'row'. A block inside {@if} must open and close in one branch.");
        $this->template()->load($page);
    }

    public function testABlockThatClosesTheOuterIfIsAParseError(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\n<i></i>\n{/if}\n<!-- END BLOCK: row -->\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{/if} at {$page}:4 closes {@if} opened at {$page}:1, outside block 'row'");
        $this->template()->load($page);
    }

    public function testABlockThatHoldsTheOuterElseIsAParseError(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\na\n{@else}\nb\n<!-- END BLOCK: row -->\n{/if}\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{@else} at {$page}:4 belongs to {@if} opened at {$page}:1, outside block 'row'");
        $this->template()->load($page);
    }

    public function testMultilineBareElseCannotSplitAnOuterIfFromAChildBlock(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\na\n{@else\n  \n}\nb\n<!-- END BLOCK: row -->\n{/if}\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{@else} at {$page}:4 belongs to {@if} opened at {$page}:1, outside block 'row'");
        $this->template()->load($page);
    }

    public function testTemplateCommentCannotHideAMultilineBareElseFromAChildBlock(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\n{@else\n{# c }\n}\n<!-- END BLOCK: row -->\n{/if}\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{@else} at {$page}:3 belongs to {@if} opened at {$page}:1, outside block 'row'");
        $this->template()->load($page);
    }

    public function testCommentsInMultilineElseOfLocalAndTopLevelIf(): void
    {
        $body = "{@if \$x}yes{@else\n{# ignore {/if} {# ignore\nmore }\n}no{/if}";
        foreach ([false, true] as $inBlock) {
            $markup = $inBlock ? "<!-- START BLOCK: row -->\n{$body}\n<!-- END BLOCK: row -->" : $body;
            $page = $this->put('dist/mod_a/view/page.tpl', $markup);
            $source = $this->template()->load($page);
            $root = $source->getRoot();
            $entity = $inBlock ? $root->newBlock('row') : $root;
            foreach ([true => 'yes', false => 'no'] as $x => $expected) {
                $entity->assign('x', (bool) $x);
                $this->assertSame($expected . ($inBlock ? "\n" : ''), $source->output());
            }
        }
    }

    public function testContinuedDividerCommentCanEndBeforeAnIfCloserOnTheSameLine(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}YES{@else\n{# example closer:\n{/if} }NO{/if}TAIL");

        $this->assertSame('YESTAIL', $this->renderPage($page, ['x' => true]));
        $this->assertSame('NOTAIL', $this->renderPage($page, ['x' => false]));
    }

    public function testNestedIfCannotConsumeTheOnlyCloserAfterASwallowedCommentCloser(): void
    {
        $body = "{@if \$outer}OUT{@if \$inner}YES{@else\n{# example\n{/if} }NO{/if}";
        $page = $this->put('dist/mod_a/view/page.tpl', $body);
        try {
            $this->template()->load($page);
            $this->fail('Expected the unclosed outer if to be rejected.');
        } catch (TemplateException $e) {
            $this->assertStringContainsString("Unexpected '{' in {@else} opened at {$page}:1, at {$page}:2", $e->getMessage());
        }

        $page = $this->put('dist/mod_a/view/balanced.tpl', $body . '{/if}TAIL');
        $this->assertSame('OUTNOTAIL', $this->renderPage($page, ['outer' => true, 'inner' => false]));
        $this->assertSame('TAIL', $this->renderPage($page, ['outer' => false, 'inner' => false]));
    }

    public function testSwallowedCloserAtBlockEndNamesTheCommentBeforeThePendingDivider(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- START BLOCK: row -->\n{@if \$x}YES{@else\n{# never\n{/if}\n<!-- END BLOCK: row -->");
        try {
            $this->template()->load($page);
            $this->fail('Expected the swallowed closer to be rejected.');
        } catch (TemplateException $e) {
            $this->assertStringContainsString("Unexpected '{' in {@else} opened at {$page}:2, at {$page}:3", $e->getMessage());
        }

        $page = $this->put('dist/mod_a/view/pending.tpl', "<!-- START BLOCK: row -->\n{@if \$x}YES{@else\nstill pending\n<!-- END BLOCK: row -->");
        try {
            $this->template()->load($page);
            $this->fail('Expected the pending divider to be rejected.');
        } catch (TemplateException $e) {
            $this->assertStringContainsString("'END BLOCK: row' at {$page}:4 interrupts {@else} started at {$page}:2", $e->getMessage());
        }
    }

    public function testUnterminatedCommentInElseNamesTheCommentLine(): void
    {
        $tails = ['NO{/if}TAIL', "NO{/if}\n}", '{/if} }', '{/if} }{@if $x}nested{/if}', 'still open'];
        foreach ($tails as $tail) {
            $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}YES{@else\n{# never\n{$tail}");
            try {
                $this->template()->load($page);
                $this->fail('Expected the incomplete divider to be rejected.');
            } catch (TemplateException $e) {
                $this->assertStringContainsString("Unexpected '{' in {@else} opened at {$page}:1, at {$page}:2", $e->getMessage());
            }
        }
    }

    public function testUnterminatedDividerCommentAfterAClosedOneNamesItsOwnLine(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}YES{@else\n{# first }\n{# second\nNO{/if}");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("Unexpected '{' in {@else} opened at {$page}:1, at {$page}:3");
        $this->template()->load($page);
    }

    public function testUnterminatedDividerCommentNamesItsLineInsideAnIfWithAnInclude(): void
    {
        $this->put('dist/mod_a/view/part.tpl', "part\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- INCLUDE BLOCK: part.tpl -->\n{@if \$y}YES{@else\n{# never\n{/if} }NO");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("Unexpected '{' in {@else} opened at {$page}:3, at {$page}:4");
        $this->template()->load($page);
    }

    public function testElseCommentContinuesAcrossIncludeWithoutFinalNewline(): void
    {
        $this->put('dist/mod_a/view/divider.tpl', '{@else {# note');
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}YES\n<!-- INCLUDE BLOCK: divider.tpl -->\ncontinued }}NO{/if}");

        $this->assertSame("YES\n", $this->renderPage($page, ['x' => true]));
        $this->assertSame('NO', $this->renderPage($page, ['x' => false]));
    }

    public function testDirectiveCannotInterruptAMultilineBareElseCandidate(): void
    {
        $this->put('dist/mod_a/view/empty.tpl', "\n");
        $cases = [
            ["<!-- START BLOCK: child -->\nchild\n<!-- END BLOCK: child -->", "'START BLOCK: child'"],
            ['<!-- INCLUDE BLOCK: empty.tpl -->', "'INCLUDE BLOCK: empty.tpl'"],
        ];
        foreach ($cases as [$directive, $kind]) {
            $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- START BLOCK: row -->\n{@else\n{$directive}\n}\n<!-- END BLOCK: row -->\n{/if}\n");
            try {
                $this->template()->load($page);
                $this->fail('Expected the unfinished divider to be rejected.');
            } catch (TemplateException $e) {
                $this->assertStringContainsString("{$kind} at {$page}:4 interrupts a possible {@else} begun at {$page}:3", $e->getMessage());
            }
        }
    }

    public function testABlockEndingInsideItsOwnOpenIfIsAParseError(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- START BLOCK: row -->\n{@if \$x}\n<!-- INCLUDE BLOCK: part.tpl -->\n<!-- END BLOCK: row -->\n{/if}\n");
        $this->put('dist/mod_a/view/part.tpl', "<b>part</b>\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("'END BLOCK: row' at {$page}:4 is inside {@if} opened at {$page}:2");
        $this->template()->load($page);
    }

    public function testTwoDifferentBlocksUnderOneNameInTwoBranchesIsAParseError(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- START BLOCK: alpha -->\nA\n<!-- END BLOCK: alpha -->\n<!-- START BLOCK: bravo -->\nB\n<!-- END BLOCK: bravo -->\n<!-- START BLOCK: list -->\n{@if \$x}\n<!-- USE alpha BLOCK: item -->\n{@else}\n<!-- USE bravo BLOCK: item -->\n{/if}\n<!-- END BLOCK: list -->\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("'USE bravo BLOCK: item' at {$page}:11 names a different block than the 'item' already in /list");
        $this->template()->load($page);
    }

    public function testOneRecursionInBothBranchesIsFine(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "<!-- START BLOCK: node -->\n{\$name}\n{@if \$ul}\n<ul>\n<!-- RECURSION BLOCK: node -->\n</ul>\n{@else}\n<ol>\n<!-- RECURSION BLOCK: node -->\n</ol>\n{/if}\n<!-- END BLOCK: node -->\n");

        foreach ([true => "top\n\n<ul>\nleaf\n\n<ol>\n</ol>\n\n</ul>\n\n", false => "top\n\n<ol>\nleaf\n\n<ol>\n</ol>\n\n</ol>\n\n"] as $ul => $expected) {
            $source = $this->template()->load($page);
            $top = $source->getRoot()->newBlock('node')->assign(['name' => 'top', 'ul' => (bool) $ul]);
            $top->newBlock('node')->assign(['name' => 'leaf', 'ul' => false]);
            $this->assertSame($expected, $source->output());
        }
    }

    public function testAMissingEndBlockIsAParseError(): void
    {
        foreach (["{@if \$x}\n<!-- START BLOCK: row -->\n<i></i>\n" => 2, "a\n<!-- START BLOCK: row -->\nb\n" => 2] as $tpl => $line) {
            $page = $this->put('dist/mod_a/view/p' . \md5($tpl) . '.tpl', $tpl);
            try {
                $this->template()->load($page);
                $this->fail('expected a TemplateException');
            } catch (TemplateException $e) {
                $this->assertStringContainsString("'START BLOCK: row' at {$page}:{$line} has no 'END BLOCK: row'", $e->getMessage());
            }
        }
    }

    public function testAClosingTagInsideAQuotedArgumentDoesNotCloseTheIf(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}{@def \"label\" \"{/if}\"}\n<!-- START BLOCK: row -->\n<i>row</i>\n<!-- END BLOCK: row -->\n{/if}\nend\n");

        foreach ([true, false] as $x) {
            $source = $this->template()->load($page);
            $source->getRoot()->assign('x', $x);
            $source->getRoot()->newBlock('row');
            $this->assertSame($x ? 1 : 0, \substr_count($source->output(), '<i>row</i>'), 'x=' . \var_export($x, true));
        }
    }

    public function testACloserThatCrossesAnOpenTagAroundAnIncludeIsAParseError(): void
    {
        $this->put('dist/mod_a/view/part.tpl', "<b>part</b>\n");
        $cases = [
            "{@if \$x}\n{@each source=\$items as='i'}\n<!-- INCLUDE BLOCK: part.tpl -->\n{/if}\n" => '{/if} at %s:4 closes {@if} opened at %s:1 while {@each} opened at %s:2 is still open',
            "{@each source=\$items as='i'}\n{@if \$x}\n<!-- INCLUDE BLOCK: part.tpl -->\n{/each}\n" => '{/each} at %s:4 closes {@each} opened at %s:1 while {@if} opened at %s:2 is still open',
        ];
        foreach ($cases as $tpl => $message) {
            $page = $this->put('dist/mod_a/view/p' . \md5($tpl) . '.tpl', $tpl);
            try {
                $this->template()->load($page);
                $this->fail('expected a TemplateException');
            } catch (TemplateException $e) {
                $this->assertStringContainsString(\sprintf($message, $page, $page, $page), $e->getMessage());
            }
        }
    }

    #[DataProvider('crossingClosers')]
    public function testCrossingClosersAreParseErrors(string $markup, string $message): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', $markup);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage(\sprintf($message, $page, $page, $page));
        $this->template()->load($page);
    }

    public function testACrossingCloserReportsBothFilesWhenItIsInAnInclude(): void
    {
        $part = $this->put('dist/mod_a/view/part.tpl', "{@each source=\$items as='i'}a\n{/if}\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n<!-- INCLUDE BLOCK: part.tpl -->\nz{/each}\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{/if} at {$part}:2 closes {@if} opened at {$page}:1 while {@each} opened at {$part}:1 is still open");
        $pageWithDotSegment = \dirname($page) . '/./' . \basename($page);
        $this->template()->load($pageWithDotSegment);
    }

    public function testUnknownTagWithUnquotedBraceCannotRunAQuotedEnclosure(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@foo "{@each source=$items as='i'}" {
            [{$i.value}]{@if $x}
            <!-- START BLOCK: row -->
            <i>row</i>
            <!-- END BLOCK: row -->
            {/if}
            {/each}
            TPL);
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("'START BLOCK: row' at {$page}:3 is inside {@each} opened at {$page}:1");
        $this->template()->load($page);
    }

    public function testUnknownMalformedTagDoesNotSupplyAnEachToTheRenderer(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@if $x}{@foo "{@each source=$items as='i'}" {a{/if}{/each}
            TPL);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{/if} at {$page}:1 closes {@if} opened at {$page}:1 while {@each} opened at {$page}:1 is still open");
        $this->template()->load($page);
    }

    public function testUnknownTagWithAnApostropheIsLiteral(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "a {@foo don't} b\n{@if \$x}t{/if}");

        $this->assertSame("a {@foo don't} b\nt", $this->renderPage($page, ['x' => true]));
    }

    public function testUnknownIncludeTextCannotHideACloserAcrossAFileBoundary(): void
    {
        $this->put('dist/mod_a/view/part.tpl', '{@foo "');
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@each source=$items as='i'}
            <!-- INCLUDE BLOCK: part.tpl -->
            {/each}"}{@if $x}
            <!-- START BLOCK: row -->
            <i>row</i>
            <!-- END BLOCK: row -->
            {/if}
            {/each}
            TPL);
        $source = $this->template()->load($page);
        $source->getRoot()->assign(['x' => true, 'items' => ['a', 'b', 'c']]);
        $source->getRoot()->newBlock('row');

        $this->assertSame(1, \substr_count($source->output(), '<i>row</i>'));
    }

    public function testElseWithArgumentsOutsideAnIfStaysLiteral(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "a {@else don't} b\n{@if \$x}t{/if}");

        $this->assertSame("a {@else don't} b\nt", $this->renderPage($page, ['x' => true]));
    }

    public function testEscapedQuoteBeforeProseWhitespaceStaysInTheArgument(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@def "l" "say \"hi\" there"}[{$l}]{@def "m" "say \"true\""}[{$m}]
            TPL);

        $this->assertSame('[say \"hi\" there][say \"true\"]', $this->renderPage($page, []));
    }

    public function testBraceImmediatelyAfterTheQuoteEndsTheTag(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@def "l" "a\"}"}[{$l}]
            TPL);

        $this->assertSame('"}[a\]', $this->renderPage($page, []));
    }

    public function testUnknownTagWithAnApostropheInsideNestedRepeatsTerminates(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@repeat length=2}{$y}'">{@repeat length=2}{@foo it's}{/repeat}{/repeat}'">
            TPL);

        $this->assertSame("0'\">{@foo it's}{@foo it's}0'\">{@foo it's}{@foo it's}'\">", $this->renderPage($page, ['y' => 0]));
    }

    public function testAQuotedValueCanEndInASingleBackslash(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@def "p" "C:\"}[{$p}]{@if $x}t{/if} "tail"
            TPL);

        $this->assertSame('[C:\]t "tail"', $this->renderPage($page, ['x' => true]));
    }

    public function testAnEscapedQuoteKeepsACloserInsideTheArgument(): void
    {
        $tag = '{@def "l" "a\"{/if}"}';
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}{$tag}\n<!-- START BLOCK: row -->\n<i>row</i>\n<!-- END BLOCK: row -->\n{/if}\nend\n");

        $source = $this->template()->load($page);
        $source->getRoot()->assign('x', 0);
        $source->getRoot()->newBlock('row');

        $this->assertSame("\nend\n", $source->output());

        $source->getRoot()->assign('x', 1);
        $this->assertSame("\n<i>row</i>\n\nend\n", $source->output());
        $this->assertSame('a\"{/if}', $source->getRoot()->getValue('l'));
    }

    public function testAQuotedCloserOnTheNextLineDoesNotCloseTheIf(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@if $x}{@def name='label' value='before
            {/if} after'}
            <!-- START BLOCK: row -->
            <i>row</i>
            <!-- END BLOCK: row -->
            {/if}
            end
            TPL);

        foreach ([true, false] as $x) {
            $source = $this->template()->load($page);
            $source->getRoot()->assign('x', $x);
            $source->getRoot()->newBlock('row');
            $this->assertSame($x ? 1 : 0, \substr_count($source->output(), '<i>row</i>'));
            $this->assertSame($x ? "before\n{/if} after" : null, $source->getRoot()->getValue('label'));
        }
    }

    public function testAMultilineNamedArgumentKeepsEqualsInItsValue(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@def name="label" value="before
            x=y"}[{$label}]
            TPL);

        $this->assertSame("[before\nx=y]", $this->renderPage($page, []));
    }

    public function testAMultilineArgumentCannotHideAnEachAroundABlock(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@each source=$items as='i'}{@def name='label' value='before
            {/each} after'}
            {@if $x}
            <!-- START BLOCK: row -->
            <i>row</i>
            <!-- END BLOCK: row -->
            {/if}
            {/each}
            TPL);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("'START BLOCK: row' at {$page}:4 is inside {@each} opened at {$page}:1");
        $this->template()->load($page);
    }

    public function testMalformedQuotedArgumentsCannotExposeACloser(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@each source=$items as='i'}{@def "l" "a\" "{/each}"}
            {@if $x}
            <!-- START BLOCK: row -->
            <i>row</i>
            <!-- END BLOCK: row -->
            {/if}
            {/each}
            TPL);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("'START BLOCK: row' at {$page}:3 is inside {@each} opened at {$page}:1");
        $this->template()->load($page);
    }

    public function testAnUnterminatedQuotedArgumentNamesTheFunctionTagAndItsLocation(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@def name='label' value='before\n{/if} after\n");

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("Unterminated quoted argument in {@def} started at {$page}:1");
        $this->template()->load($page);
    }

    public function testABlockCannotInterruptAQuotedArgument(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@def name='label' value='before
            <!-- START BLOCK: row -->
            content
            <!-- END BLOCK: row -->
            after'}
            TPL);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("'START BLOCK: row' at {$page}:2 interrupts {@def} started at {$page}:1");
        $this->template()->load($page);
    }

    public function testAnEscapedQuoteKeepsAnElseInsideTheArgument(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@if $x}{@def name="label" value="a\"{@else}"}yes{@else}no{/if}
            TPL);

        $this->assertSame('yes', $this->renderPage($page, ['x' => true]));
        $this->assertSame('no', $this->renderPage($page, ['x' => false]));
    }

    public function testAQuotedCloserAloneLeavesTheIfUnclosed(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', <<<'TPL'
            {@if $x}{@def name="label" value="{/if}"}tail
            TPL);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage("{@if} opened at {$page}:1 is never closed. The quoted {/if} at {$page}:1 is argument text.");
        $this->template()->load($page);
    }

    public function testPushesFromABlockInAKeptBranchRegisterInTemplateOrder(): void
    {
        $page = $this->put('dist/mod_a/view/page.tpl', "{@anchor name=\"s\"}\n{@if \$x}\n{@push to=\"s\" key=\"k\"}[page-early]{/push}\n<!-- START BLOCK: row -->\n{@push to=\"s\" key=\"k\"}[block-k]{/push}{@push to=\"s\" key=\"m\"}[block-m]{/push}\n<!-- END BLOCK: row -->\n{@push to=\"s\" key=\"m\"}[page-late]{/push}\n{/if}\n");
        $source = $this->template()->load($page);
        $source->getRoot()->assign('x', true);
        $source->getRoot()->newBlock('row');

        // same key: the push written first wins, also across a block in the branch
        $this->assertStringStartsWith('[page-early][block-m]', $source->output());
    }

    public function testACommentMentioningAClosingTagDoesNotCloseTheIf(): void
    {
        $this->put('dist/mod_a/view/part.tpl', "<b>part</b>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}\n{# old: {/if} }\n<!-- INCLUDE BLOCK: part.tpl -->\n{/if}\n");

        $this->assertSame("\n", $this->renderPage($page, ['x' => false]));
        // the comment ends at its first "}", as everywhere (the " }" is text)
        $this->assertSame("\n }\n<b>part</b>\n\n", $this->renderPage($page, ['x' => true]));
    }

    public function testACommentedOutIfDoesNotMakeALaterIncludeAnError(): void
    {
        $this->put('dist/mod_a/view/part.tpl', "<b>part</b>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{# {@if \$x} was here\nand continued }\n<!-- INCLUDE BLOCK: part.tpl -->\n");

        // the engine ends a {#comment} at the first '}' (here: the one of "{@if $x}"); no parse error
        $this->assertStringContainsString('<b>part</b>', $this->template()->load($page)->output());
    }

    public function testAClosedIfBeforeAnIncludeIsFine(): void
    {
        $this->put('dist/mod_a/view/part.tpl', "<b>part</b>\n");
        $page = $this->put('dist/mod_a/view/page.tpl', "{@if \$x}x{/if}\n{@unknown}\n<!-- INCLUDE BLOCK: part.tpl -->\n");

        $source = $this->template()->load($page);
        $source->assign('x', true);

        $this->assertSame("x\n{@unknown}\n<b>part</b>\n", $source->output());
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function renderPage(string $page, array $vars): string
    {
        $source = $this->template()->load($page);
        $source->getRoot()->assign($vars);

        return $source->output();
    }

    private function slotPrefix(Source $source): string
    {
        $block = (new ReflectionProperty(Entity::class, 'block'))->getValue($source->getRoot());
        $slots = (new ReflectionProperty(Block::class, 'slots'))->getValue($block);

        return (new ReflectionProperty(BranchSlots::class, 'prefix'))->getValue($slots);
    }

    private function resolver(): IncludeResolver
    {
        return IncludeResolver::fromConfig([], 'd', $this->dir . '/dist');
    }

    private function template(): Template
    {
        return (new Template())->setIncludeResolver($this->resolver());
    }

    private function put(string $relative, string $content): string
    {
        $path = $this->dir . '/' . $relative;
        \file_put_contents($path, $content);

        return \realpath($path) ?: $path;
    }

    private function rmdir(string $dir): void
    {
        if (!\is_dir($dir) || \is_link($dir)) {
            @\unlink($dir);

            return;
        }
        foreach (\scandir($dir) as $item) {
            if ('.' !== $item && '..' !== $item) {
                $this->rmdir($dir . '/' . $item);
            }
        }
        \rmdir($dir);
    }
}
