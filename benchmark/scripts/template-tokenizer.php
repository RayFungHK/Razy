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

// Usage: php benchmark/scripts/template-tokenizer.php [checkout] [bytes] [max-seconds]
$root = $argv[1] ?? \dirname(__DIR__, 2);
$bytes = (int) ($argv[2] ?? 2 * 1024 * 1024);
$limit = isset($argv[3]) ? (float) $argv[3] : null;

require $root . '/tests/bootstrap.php';

\Razy\Template::addPluginFolder($root . '/src/plugins/Template');
$unit = "{@foo it's}{/x {# c }{@if \$x}a{/if}";
$count = \intdiv($bytes, \strlen($unit));
$padding = \str_repeat(' ', $bytes % \strlen($unit));
$file = \tempnam(\sys_get_temp_dir(), 'razy-tokenizer-');
if (false === $file) {
    throw new \RuntimeException('Could not create the benchmark template.');
}

try {
    \file_put_contents($file, \str_repeat($unit, $count) . $padding);
    $start = \hrtime(true);
    $source = (new \Razy\Template())->load($file);
    $loaded = \hrtime(true);
    $source->getRoot()->assign('x', true);
    $output = $source->output();
    $rendered = \hrtime(true);
    $seconds = ($rendered - $start) / 1e9;
    \printf(
        "%d bytes, %d fragments: load %.4fs, render %.4fs, total %.4fs\n",
        $bytes,
        $count,
        ($loaded - $start) / 1e9,
        ($rendered - $loaded) / 1e9,
        $seconds,
    );

    if (\str_repeat("{@foo it's}{/x a", $count) . $padding !== $output) {
        throw new \RuntimeException('The benchmark output changed.');
    }
    if (null !== $limit && $seconds > $limit) {
        throw new \RuntimeException(\sprintf('Tokenizer benchmark exceeded %.4fs.', $limit));
    }
} finally {
    \unlink($file);
}
