<?php

namespace Luany\Framework\Tests\Queue;

use Luany\Framework\Cache\ArrayStore;
use Luany\Framework\Cache\Cache;
use Luany\Framework\Schedule\Cron;
use Luany\Framework\Schedule\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase
{
    /** @return array<int, array{string, string, bool}> */
    public static function times(): array
    {
        return [ // 2026-12-28 is a Monday
            ['* * * * *', '2026-12-28 10:07', true],
            ['*/5 * * * *', '2026-12-28 10:07', false],
            ['*/5 * * * *', '2026-12-28 10:10', true],
            ['2-59/5 * * * *', '2026-12-28 10:07', true],
            ['7 10 * * *', '2026-12-28 10:07', true],
            ['7 11 * * *', '2026-12-28 10:07', false],
            ['0,7,9 9-11 * * 1-5', '2026-12-28 10:07', true],
            ['7 10 * * 0', '2026-12-28 10:07', false],
            ['0 0 * * 7', '2026-12-27 00:00', true],
            ['0 0 * * 0', '2026-12-27 00:00', true],
            ['0 0 13 * 5', '2026-11-13 00:00', true],
            ['0 0 13 * 5', '2026-12-13 00:00', true],  // the 13th, a Sunday: either is enough
            ['0 0 13 * 5', '2026-12-18 00:00', true],
            ['0 0 13 * 5', '2026-12-17 00:00', false],
            ['0 0 31 12 *', '2026-12-31 00:00', true],
            ['0 0 1 1 *', '2026-12-31 00:00', false],
            ['0/20 * * * *', '2026-12-28 10:40', true],
            ['0-1/30 * * * *', '2026-12-28 10:01', false],
        ];
    }

    #[DataProvider('times')]
    public function test_cron_expressions(string $expression, string $time, bool $due): void
    {
        $this->assertSame($due, (new Cron($expression))->matches(new \DateTimeImmutable($time)));
    }

    public function test_the_next_time(): void
    {
        $now = new \DateTimeImmutable('2026-12-28 10:07:30', new \DateTimeZone('Europe/Lisbon'));
        foreach (['* * * * *' => '2026-12-28 10:08', '7 10 * * *' => '2026-12-29 10:07', '0 8 1 * *' => '2027-01-01 08:00', '30 6 29 2 *' => '2028-02-29 06:30', '30 1 28 3 *' => '2028-03-28 01:30'] as $expression => $next) {
            $this->assertSame($next, (new Cron($expression))->next($now)?->format('Y-m-d H:i'), $expression);
        }
        $this->assertNull((new Cron('0 0 31 2 *'))->next($now));
    }

    public function test_mistakes(): void
    {
        foreach (['', '* * * *', '60 * * * *', '* 24 * * *', '* * 0 * *', '* * * 13 *', '* * * * 8', '5-1 * * * *', '*/0 * * * *', 'a * * * *', '1, * * * *', "* * * * *\n*"] as $expression) {
            try {
                new Cron($expression);
                $this->fail($expression);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $task = (new Schedule(fn () => throw new \Exception(), fn () => null))->call('x', fn () => 1);
        foreach ([fn () => $task->daily('25:00'), fn () => $task->daily('8'), fn () => $task->everyMinutes(7), fn () => $task->monthly(32), fn () => $task->weekly(9)] as $wrong) {
            try {
                $wrong();
                $this->fail();
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_running(): void
    {
        $cache  = new Cache(new ArrayStore());
        $resets = 0;
        $ran    = [];
        $schedule = new Schedule(fn () => $cache, function () use (&$resets): void {
            $resets++;
        }, function (\Throwable $e) use (&$ran): void {
            $ran[] = 'log ' . $e->getMessage();
        });
        $schedule->call('eight', function () use (&$ran) { $ran[] = 'eight'; })->daily('08:00');
        $schedule->call('broken', fn () => throw new \DomainException('x'))->everyMinute();
        $schedule->call('luanda', function () use (&$ran) { $ran[] = 'luanda'; })->daily('09:00')->timezone('Africa/Luanda');
        $schedule->call('never', function () use (&$ran) { $ran[] = 'never'; })->when(fn () => false);
        $schedule->call('nine', function () use (&$ran) { $ran[] = 'nine'; })->daily('09:00')->timezone('UTC');
        $schedule->call('alone', function () use (&$ran, $schedule) {
            $ran[] = 'alone';
            if (count(array_keys($ran, 'alone', true)) < 3) { // another process, a minute later
                $schedule->run(new \DateTimeImmutable('2026-12-28 08:01 UTC'), function (string $event, $task) use (&$ran): void {
                    $ran[] = "{$task->name} {$event}";
                });
            }
        })->withoutOverlapping();
        date_default_timezone_set('UTC');
        $events = [];
        $failed = $schedule->run(new \DateTimeImmutable('2026-12-28 08:00:20 UTC'), function (string $event, $task) use (&$events): void {
            $events[] = "{$task->name} {$event}";
        });
        $this->assertSame(1, $failed);
        $this->assertSame(['eight done', 'broken failed', 'luanda done', 'never skipped', 'alone done'], $events);
        $this->assertSame(['eight', 'log x', 'luanda', 'alone', 'log x', 'broken failed', 'never skipped', 'alone running'], $ran);
        $this->assertGreaterThanOrEqual(5, $resets);
        $this->assertTrue($cache->lock('luany.schedule.alone', 5)->acquire(), 'released');
        $this->expectException(\InvalidArgumentException::class);
        $schedule->call('eight', fn () => 1);
    }
}
