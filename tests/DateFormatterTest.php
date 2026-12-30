<?php

namespace Luany\Framework\Tests;

use Luany\Framework\Support\DateFormatter;
use PHPUnit\Framework\TestCase;

class DateFormatterTest extends TestCase
{
    public function test_english_styles(): void
    {
        $en = new DateFormatter('en', new \DateTimeZone('UTC'));

        $this->assertSame('2026-11-23', $en->format('2026-11-23 10:00'));
        $this->assertSame('November 23, 2026', $en->format('2026-11-23', 'long'));
        $this->assertSame('Monday, November 23, 2026', $en->format('2026-11-23', 'full'));
    }

    public function test_other_locales_use_intl_when_it_is_installed(): void
    {
        $text = (new DateFormatter('pt_AO', new \DateTimeZone('Africa/Luanda')))->format('2026-11-23 10:00', 'long');

        $this->assertStringContainsString(class_exists(\IntlDateFormatter::class) ? 'novembro' : 'November', $text);
    }

    public function test_inputs_and_timezone(): void
    {
        $en = new DateFormatter('en', new \DateTimeZone('Africa/Luanda'));
        $this->assertSame('', $en->format(null));
        $this->assertSame('', $en->format(''));
        // 23:30 UTC is already the next day in Luanda (UTC+1).
        $this->assertSame('2026-11-24', $en->format(new \DateTimeImmutable('2026-11-23 23:30', new \DateTimeZone('UTC'))));
        $this->assertSame('1970-01-01 01:00', $en->format(0, 'datetime'));
    }

    public function test_bad_input(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DateFormatter())->format('not a date');
    }

    public function test_unknown_style(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DateFormatter())->format('2026-01-01', 'tiny');
    }
}
