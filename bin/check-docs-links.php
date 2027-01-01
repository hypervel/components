<?php

declare(strict_types=1);

/*
 * Check that documentation links point at pages and anchors that exist.
 *
 * Covers links between the pages in src/docs and the literal Link::docs() calls in package
 * sources. An anchor counts only when the page declares it with <a name="...">, because the
 * site's automatic heading IDs cannot be reproduced here.
 */

$root = dirname(__DIR__);
$pages = [];
$anchors = [];

foreach (glob($root . '/src/docs/*.md') as $path) {
    $page = basename($path, '.md');

    if ($page === 'README') {
        continue;
    }

    // Links and anchors inside fenced code are examples. Blank them out and keep the line numbers.
    $pages[$page] = preg_replace_callback(
        '/^```.*?^```/ms',
        static fn (array $block): string => str_repeat("\n", substr_count($block[0], "\n")),
        file_get_contents($path),
    );

    // The sidebar index and the license are scanned for links but are not pages to link to.
    if ($page !== 'documentation' && $page !== 'LICENSE') {
        preg_match_all('/<a name="([^"]+)"/', $pages[$page], $matches);
        $anchors[$page] = array_flip($matches[1]);
    }
}

$failures = [];

$check = static function (string $file, int $line, string $page, ?string $anchor) use ($root, $anchors, &$failures): void {
    $location = substr($file, strlen($root) + 1) . ':' . $line;

    if (! isset($anchors[$page])) {
        $failures[] = "{$location} links to the missing page [{$page}].";
    } elseif ($anchor !== null && ! isset($anchors[$page][$anchor])) {
        $failures[] = "{$location} links to [{$page}#{$anchor}], which has no <a name=\"{$anchor}\"> anchor.";
    }
};

$lineAt = static fn (string $contents, int $offset): int => substr_count($contents, "\n", 0, $offset) + 1;

foreach ($pages as $page => $contents) {
    $file = "{$root}/src/docs/{$page}.md";

    preg_match_all('~\]\((?:/docs/\{\{version\}\}/([^)#\s]+))?(?:#([^)\s]+))?\)~', $contents, $links, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

    foreach ($links as $link) {
        if ($link[1][0] === null && ($link[2][0] ?? null) === null) {
            continue;
        }

        $check($file, $lineAt($contents, $link[0][1]), $link[1][0] ?? $page, $link[2][0] ?? null);
    }
}

foreach (glob($root . '/src/*/src', GLOB_ONLYDIR) as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $contents = file_get_contents($file->getPathname());

        if (! str_contains($contents, 'Link::docs(')) {
            continue;
        }

        preg_match_all("/Link::docs\\(\\s*'([^']+)'(?:\\s*,\\s*'([^']+)')?/", $contents, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        foreach ($calls as $call) {
            $check($file->getPathname(), $lineAt($contents, $call[0][1]), $call[1][0], $call[2][0] ?? null);
        }
    }
}

if ($failures === []) {
    echo "Documentation links are valid.\n";

    exit(0);
}

echo implode("\n", $failures) . "\n\n" . count($failures) . " broken documentation links.\n";

exit(1);
