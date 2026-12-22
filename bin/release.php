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

$notes = ["## [{$tag}] - {$date}", ''];

if ($commits === []) {
    $notes[] = '- Initial release';
} else {
    foreach ($commits as $commit) {
        $notes[] = "- {$commit}";
    }
}

$notes[] = '';
$entry = implode("\n", $notes);

$changelogFile = __DIR__ . '/../CHANGELOG.md';
$existing = file_exists($changelogFile) ? (string) file_get_contents($changelogFile) : "# Changelog\n\n";

if (str_starts_with($existing, "# Changelog\n\n")) {
    $updated = "# Changelog\n\n{$entry}" . substr($existing, strlen("# Changelog\n\n"));
} else {
    $updated = "# Changelog\n\n{$entry}{$existing}";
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
