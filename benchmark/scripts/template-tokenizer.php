<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * @license MIT
 */

declare(strict_types=1);

// Usage: php benchmark/scripts/template-tokenizer.php [checkout] [bytes] [max-seconds] [max-child-load-seconds]
$root = $argv[1] ?? \dirname(__DIR__, 2);
$bytes = (int) ($argv[2] ?? 2 * 1024 * 1024);
$limit = isset($argv[3]) ? (float) $argv[3] : null;
$childLoadLimit = (float) ($argv[4] ?? 0.5);

require $root . '/tests/bootstrap.php';

\Razy\Template::addPluginFolder($root . '/src/plugins/Template');
$file = \tempnam(\sys_get_temp_dir(), 'razy-tokenizer-');
if (false === $file) {
    throw new \RuntimeException('Could not create the benchmark template.');
}

try {
    foreach (['mixed' => "{@foo it's}{/x {# c }{@if \$x}a{/if}", 'child-else' => '{@else q}a'] as $case => $unit) {
        $count = \intdiv($bytes, \strlen($unit));
        $padding = \str_repeat(' ', $bytes % \strlen($unit));
        $line = \str_repeat($unit, $count) . $padding;
        $child = 'child-else' === $case;
        \file_put_contents($file, $child ? "{@if \$x}\n<!-- START BLOCK: row -->\n" . $line . "\n<!-- END BLOCK: row -->\n{/if}" : $line);
        $start = \hrtime(true);
        $source = (new \Razy\Template())->load($file);
        $loaded = \hrtime(true);
        $rootEntity = $source->getRoot()->assign('x', true);
        if ($child) {
            $rootEntity->newBlock('row');
        }
        $output = $source->output();
        $rendered = \hrtime(true);
        $loadSeconds = ($loaded - $start) / 1e9;
        $seconds = ($rendered - $start) / 1e9;
        \printf(
            "%s: %d bytes, %d fragments: load %.4fs, render %.4fs, total %.4fs\n",
            $case,
            $bytes,
            $count,
            $loadSeconds,
            ($rendered - $loaded) / 1e9,
            $seconds,
        );

        $expected = $child ? "\n" . $line . "\n" : \str_repeat("{@foo it's}{/x a", $count) . $padding;
        if ($expected !== $output) {
            throw new \RuntimeException("The $case benchmark output changed.");
        }
        if ($child ? $loadSeconds > $childLoadLimit : null !== $limit && $seconds > $limit) {
            throw new \RuntimeException(\sprintf('The %s benchmark exceeded %.4fs.', $case, $child ? $childLoadLimit : $limit));
        }
    }
} finally {
    \unlink($file);
}
