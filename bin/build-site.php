#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use SsgLab\SiteBuilder;

/**
 * CLI entry point for local development: builds a static site from a
 * Collectives-style Markdown export.
 *
 *   bin/build-site.php <pages-dir> <out-dir> [site-title] [layout] [theme]
 */

// PHP defines $argv only on the command line.
if (!isset($argv)) {
    fwrite(STDERR, "Run bin/build-site.php from the command line.\n");
    exit(1);
}

[, $pagesDir, $outDir] = [...$argv, null, null, null];
$siteTitle = $argv[3] ?? 'Collectives lab';
$layout = $argv[4] ?? null;
$theme = $argv[5] ?? null;

if ($pagesDir === null || $outDir === null) {
    fwrite(STDERR, "Usage: bin/build-site.php <pages-dir> <out-dir> [site-title] [layout] [theme]\n");
    fwrite(STDERR, "  [layout]  wiki (default) or topnav\n");
    fwrite(STDERR, "  [theme]   greyscale (default), blue, red, green, orange, pink, rainbow or high-contrast\n");
    fwrite(STDERR, "Example: bin/build-site.php examples/pages examples/output \"Sample Site\" topnav rainbow\n");
    exit(1);
}

// An argument that wasn't given is left out rather than passed as null, so the
// builder's own defaults are what fills it in.
$renderOptions = array_filter([
    'layout' => $layout,
    'theme' => $theme,
], static fn (?string $value): bool => $value !== null);

try {
    $count = (new SiteBuilder())->build($pagesDir, $outDir, $siteTitle, $renderOptions);
    echo "Rendered {$count} pages to {$outDir}\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
