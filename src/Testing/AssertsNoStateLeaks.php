<?php

namespace Luany\Framework\Testing;

use Luany\Framework\Application;

/**
 * PHPUnit helper for StateLeakDetector:
 *
 *   use AssertsNoStateLeaks;
 *
 *   public function test_no_state_leaks_between_requests(): void
 *   {
 *       $this->assertNoStateLeaks($app, fn (int $round) => [ Visit::as(...), ... ]);
 *   }
 *
 * Run it in a separate process (#[RunInSeparateProcess]): it uses PHP's
 * native session functions.
 */
trait AssertsNoStateLeaks
{
    /**
     * @param callable(int): iterable<Visit> $scenario
     * @param list<string> $ignore path prefixes that are process state
     * @param list<string> $namespaces
     */
    protected function assertNoStateLeaks(Application $app, callable $scenario, array $ignore = [], array $namespaces = ['Luany\\', 'App\\']): void
    {
        $report = (new StateLeakDetector($app, null, $namespaces, $ignore))->check($scenario);

        $this->assertTrue($report->isClean(), (string) $report);
    }
}
