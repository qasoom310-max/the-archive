<?php

declare(strict_types=1);

/**
 * Writes phpunit.shard.xml: phpunit.xml with its test suites replaced by one
 * part of the test files, so CI can run the suite on several machines at once.
 *
 *   php scripts/ci-shard.php <part> <parts>      e.g. 2 4 = the second of four
 *   php scripts/ci-shard.php --check <parts>     prove every file is in one part
 *
 * Files are sorted largest first and dealt out one at a time, so the parts are
 * about the same weight. A file is in exactly one part: nothing is skipped and
 * nothing runs twice. A new test file needs no entry anywhere.
 */

$root = dirname(__DIR__);

/** @return list<string> */
function testFiles(string $root): array
{
    $files = [];
    foreach (['tests/Unit', 'tests/Feature'] as $dir) {
        if (! is_dir($root . '/' . $dir)) {
            continue;
        }
        $walker = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($walker as $file) {
            if ($file instanceof SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $file->getSize();
            }
        }
    }

    // Largest first, name as the tie-break, so every machine deals the same hand.
    uksort($files, static fn (string $a, string $b): int => [$files[$b], $a] <=> [$files[$a], $b]);

    return array_keys($files);
}

/** @return list<string> */
function part(array $files, int $part, int $parts): array
{
    return array_values(array_filter($files, static fn (int $i): bool => $i % $parts === $part - 1, ARRAY_FILTER_USE_KEY));
}

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

$files = testFiles($root);
if ($files === []) {
    fail('No test files found.');
}

if (($argv[1] ?? '') === '--check') {
    $parts = (int) ($argv[2] ?? 0);
    if ($parts < 1) {
        fail('Usage: php scripts/ci-shard.php --check <parts>');
    }
    $seen = [];
    for ($p = 1; $p <= $parts; $p++) {
        foreach (part($files, $p, $parts) as $file) {
            $seen[$file] = ($seen[$file] ?? 0) + 1;
        }
    }
    if (count($seen) !== count($files) || array_filter($seen, static fn (int $n): bool => $n !== 1) !== []) {
        fail('The parts do not cover every test file exactly once.');
    }
    echo count($files) . " test files, each in exactly one of {$parts} parts." . PHP_EOL;
    exit(0);
}

$part = (int) ($argv[1] ?? 0);
$parts = (int) ($argv[2] ?? 0);
if ($parts < 1 || $part < 1 || $part > $parts) {
    fail('Usage: php scripts/ci-shard.php <part> <parts>');
}

$mine = part($files, $part, $parts);
if ($mine === []) {
    fail("Part {$part} of {$parts} has no test files.");
}

$xml = new DOMDocument();
$xml->preserveWhiteSpace = false;
$xml->formatOutput = true;
if (! $xml->load($root . '/phpunit.xml')) {
    fail('Could not read phpunit.xml.');
}

$suites = $xml->getElementsByTagName('testsuites')->item(0);
if (! $suites instanceof DOMElement) {
    fail('phpunit.xml has no <testsuites>.');
}
while ($suites->firstChild !== null) {
    $suites->removeChild($suites->firstChild);
}

$suite = $xml->createElement('testsuite');
$suite->setAttribute('name', "Part {$part} of {$parts}");
foreach ($mine as $file) {
    $suite->appendChild($xml->createElement('file', $file));
}
$suites->appendChild($suite);

if ($xml->save($root . '/phpunit.shard.xml') === false) {
    fail('Could not write phpunit.shard.xml.');
}

echo "Part {$part} of {$parts}: " . count($mine) . ' of ' . count($files) . ' test files.' . PHP_EOL;
