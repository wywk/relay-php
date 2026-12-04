<?php

/**
 * Zero-dependency documentation link checker.
 *
 * Scans every *.md file in the repository and validates relative links:
 *   - ./docs/agent.md          -> file must exist
 *   ./docs/agent.md#section    -> file must exist (anchor existence optional)
 *   directory links           -> directory must exist
 *
 * Skips absolute URLs (http/https), mailto, and pure #anchors — those are
 * network/external concerns and out of scope for an offline CI check.
 *
 * Usage:  php tools/check-doc-links.php [repo-root]
 * Exit:   0 on success, 1 if any broken link is found.
 */

$root = isset($argv[1]) ? realpath($argv[1]) : realpath(__DIR__.'/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve repository root.\n");
    exit(1);
}

$skipDirs = ['.git', 'vendor', 'node_modules', '.workbuddy'];
$broken = [];
$checked = 0;

// 1. Collect markdown files.
$files = [];
$it = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        function ($current) use ($skipDirs) {
            if ($current->isDir()) {
                return !in_array($current->getFilename(), $skipDirs, true);
            }

            return true;
        }
    )
);
foreach ($it as $file) {
    if ($file->isFile() && strtolower($file->getExtension()) === 'md') {
        $files[] = $file->getPathname();
    }
}
sort($files);

// 2. Extract and validate relative links from each file.
$mdPattern = '/!?\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/';          // [text](target) / ![alt](target)
$htmlPattern = '/(?:src|href)\s*=\s*"([^"]+)"/i';                    // <img src="..."> / <a href="...">

foreach ($files as $file) {
    $content = file_get_contents($file);
    if ($content === false) {
        continue;
    }
    // Strip fenced code blocks so code samples are not scanned.
    $content = preg_replace('/```.*?```/s', '', $content);
    if ($content === null) {
        continue;
    }

    $matches = [];
    preg_match_all($mdPattern, $content, $mdMatches);
    preg_match_all($htmlPattern, $content, $htmlMatches);
    $matches[1] = array_merge($mdMatches[1], $htmlMatches[1]);
    if (count($matches[1]) === 0) {
        continue;
    }

    $baseDir = dirname($file);
    foreach ($matches[1] as $target) {
        $target = trim($target);
        if ($target === '' || $target[0] === '#') {
            continue;
        }
        // Skip external schemes.
        if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $target)) {
            continue;
        }

        // Drop the anchor part; an anchor-only mismatch is not a broken file.
        $path = preg_replace('/#.*$/', '', $target);
        if ($path === '') {
            continue; // pure #anchor, already handled above
        }

        ++$checked;
        // Resolve relative to the markdown file's directory, not the repo root.
        $full = $baseDir.'/'.$path;
        $real = realpath($full);
        if ($real === false) {
            $broken[] = [
                'file' => substr($file, strlen($root) + 1),
                'link' => $target,
            ];
        }
    }
}

$rel = function ($path) use ($root) {
    return substr($path, strlen($root) + 1);
};

if ($broken) {
    fwrite(STDERR, sprintf("Broken documentation links (%d of %d checked):\n", count($broken), $checked));
    foreach ($broken as $b) {
        fwrite(STDERR, sprintf("  %s -> %s\n", $b['file'], $b['link']));
    }
    exit(1);
}

printf("OK: checked %d relative links across %d markdown files, no broken links.\n", $checked, count($files));
exit(0);
