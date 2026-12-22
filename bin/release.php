#!/usr/bin/env php
<?php

declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "Usage: php bin/release.php <version>\n");
    exit(1);
}

$version = ltrim($argv[1], 'v');

if (!preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version)) {
    fwrite(STDERR, "Invalid semantic version: {$version}\n");
    exit(1);
}

$tag = "v{$version}";
$date = date('Y-m-d');

exec('git describe --tags --abbrev=0 2>/dev/null', $lastTagOutput, $exitCode);
$lastTag = $exitCode === 0 && isset($lastTagOutput[0]) ? trim($lastTagOutput[0]) : null;

$range = $lastTag !== null ? "{$lastTag}..HEAD" : 'HEAD';
exec("git log {$range} --no-merges --grep=\"^chore(release):\" --invert-grep --pretty=format:\"%s (%h)\"", $commits);

$features = [];
$fixes = [];
$other = [];

foreach ($commits as $commit) {
    if (preg_match('/^feat(?:\(([^)]+)\))?:\s*(.+)$/', $commit, $m)) {
        $features[] = $m[1] !== '' ? "- **{$m[1]}**: {$m[2]}" : "- {$m[2]}";
    } elseif (preg_match('/^fix(?:\(([^)]+)\))?:\s*(.+)$/', $commit, $m)) {
        $fixes[] = $m[1] !== '' ? "- **{$m[1]}**: {$m[2]}" : "- {$m[2]}";
    } else {
        $other[] = "- {$commit}";
    }
}

$notes = ["## [{$tag}] - {$date}", ''];

if ($features !== []) {
    $notes[] = '### Features';
    $notes[] = '';
    array_push($notes, ...$features, '');
}

if ($fixes !== []) {
    $notes[] = '### Bug Fixes';
    $notes[] = '';
    array_push($notes, ...$fixes, '');
}

if ($other !== []) {
    $notes[] = '### Documentation & Tooling';
    $notes[] = '';
    array_push($notes, ...$other, '');
}

if ($features === [] && $fixes === [] && $other === []) {
    $notes[] = '- Maintenance release';
    $notes[] = '';
}

$entry = implode("\n", $notes);

$changelogFile = __DIR__ . '/../CHANGELOG.md';
$header = "# Changelog\n\nAll notable changes to this project will be documented in this file.\n\n";
$existing = file_exists($changelogFile) ? (string) file_get_contents($changelogFile) : $header;

if (str_starts_with($existing, $header)) {
    $updated = $header . $entry . substr($existing, strlen($header));
} elseif (str_starts_with($existing, "# Changelog\n\n")) {
    $updated = "# Changelog\n\n{$entry}" . substr($existing, strlen("# Changelog\n\n"));
} else {
    $updated = "{$header}{$entry}{$existing}";
}

file_put_contents($changelogFile, $updated);

passthru('git add CHANGELOG.md', $addCode);
passthru(sprintf('git commit -m %s', escapeshellarg("chore(release): {$tag}")), $commitCode);
passthru(sprintf('git tag -a %s -m %s', escapeshellarg($tag), escapeshellarg("Release {$tag}")), $tagCode);
passthru('git push', $pushCode);
passthru(sprintf('git push origin %s', escapeshellarg($tag)), $pushTagCode);

if ($addCode !== 0 || $commitCode !== 0 || $tagCode !== 0 || $pushCode !== 0 || $pushTagCode !== 0) {
    fwrite(STDERR, "Release failed during git operations.\n");
    exit(1);
}

fwrite(STDOUT, "Released {$tag} successfully.\n");
