<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the page-script tests in tests/js with Node, so they are part of the
 * one suite everybody runs before uploading.
 *
 * They cover what no PHP test can see: what the trip-number button does in the
 * browser after it is pressed. It asks the server on every press, copies only
 * what the server answered, says "Not copied" when there is no connection or
 * the clipboard refuses, and the screens that opt in draw themselves again
 * after Back. A browser's own rules (whether a tap may write to the clipboard)
 * are not something these can check; that is done by hand on a phone.
 */
final class PageScriptTest extends TestCase
{
    public function test_the_page_scripts_pass_their_own_tests(): void
    {
        $root = dirname(__DIR__, 2);
        $node = (new ExecutableFinder())->find('node');

        if ($node === null) {
            // CI builds the front end with Node before the suite runs, so there
            // it is a fault for Node to be missing; on a machine without it the
            // tests are left to CI.
            if (getenv('CI') !== false) {
                self::fail('Node is not installed, so the page-script tests cannot run.');
            }
            self::markTestSkipped('Node is not installed here; CI runs the page-script tests.');
        }

        $files = glob($root . '/tests/js/*.test.mjs') ?: [];
        self::assertNotSame([], $files, 'tests/js holds no tests.');

        $process = new Process([$node, '--test', '--test-reporter=tap', ...$files], $root);
        $process->setTimeout(120);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        self::assertMatchesRegularExpression('/^# pass [1-9]\d*$/m', $process->getOutput());
        self::assertMatchesRegularExpression('/^# fail 0$/m', $process->getOutput());
    }
}
