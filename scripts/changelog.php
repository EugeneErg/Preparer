<?php

declare(strict_types=1);

/**
 * Puts what stands under "Unreleased" of CHANGELOG.md under the versions it came out in: the first tag that has the entry.
 *
 *     git fetch --tags && php scripts/changelog.php
 *
 * An entry is known by its first words, so one that was worded anew after it came out goes to the version of its new words.
 */

/** @param list<string> $arguments */
$git = static function (array $arguments): string {
    $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    $output = is_resource($process) ? (string) stream_get_contents($pipes[1]) : '';

    return is_resource($process) && proc_close($process) === 0 ? $output : throw new RuntimeException('git ' . implode(' ', $arguments));
};
$inLine = static fn (string $text): string => trim((string) preg_replace('/\s+/', ' ', $text));

$file = dirname(__DIR__) . '/CHANGELOG.md';

if (preg_match('/^(.*?## Unreleased\n)(.*?)(?=^## |\z)(.*)$/ms', (string) file_get_contents($file), $parts) !== 1) {
    throw new RuntimeException('CHANGELOG.md has no "## Unreleased".');
}

[, $head, $unreleased, $rest] = $parts;
$tags = array_filter(explode("\n", $git(['tag', '--merged', 'HEAD'])), static fn (string $tag): bool => preg_match('/^\d+\.\d+\.\d+$/', $tag) === 1);
usort($tags, version_compare(...));
$texts = [];

foreach ($tags as $tag) {
    $texts[$tag] = $inLine($git(['show', "$tag:CHANGELOG.md"]));
}

$versions = [];
$waiting = '';

foreach (preg_split('/^(?=- )/m', $unreleased, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
    if (trim($entry) === '') {
        continue;
    }

    $start = substr($inLine($entry), 0, 60);
    $entry = trim($entry) . "\n";

    foreach ($texts as $tag => $text) {
        if (str_contains($text, $start)) {
            $versions[$tag] = ($versions[$tag] ?? '') . $entry;

            continue 2;
        }
    }

    $waiting .= $entry;
}

uksort($versions, static fn (string $a, string $b): int => version_compare($b, $a));
$written = $head . ($waiting === '' ? '' : "\n" . $waiting);

foreach ($versions as $tag => $entries) {
    $written .= "\n## $tag — " . trim($git(['log', '-1', '--format=%cs', $tag])) . "\n\n" . $entries;
}

file_put_contents($file, $written . "\n" . $rest);
echo count($versions), " versions\n";
