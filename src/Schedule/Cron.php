<?php

namespace Luany\Framework\Schedule;

/**
 * A cron expression: minute, hour, day of the month, month, day of the week
 * (0 or 7 is Sunday). Each field takes *, 5, 1-5, 1,15 and a step: 0-59/10.
 */
final class Cron
{
    private const FIELDS = ['minute' => [0, 59], 'hour' => [0, 23], 'day' => [1, 31], 'month' => [1, 12], 'weekday' => [0, 7]];

    /** @var array<string, array<int, true>> */
    private array $values = [];
    private bool $anyDay;
    private bool $anyWeekday;

    public function __construct(public readonly string $expression)
    {
        $fields = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($fields) !== 5) {
            throw new \InvalidArgumentException("The cron expression [{$expression}] must have 5 fields.");
        }
        foreach (array_keys(self::FIELDS) as $i => $name) {
            $this->values[$name] = $this->parse($fields[$i], ...self::FIELDS[$name]);
        }
        if (isset($this->values['weekday'][7])) {
            $this->values['weekday'][0] = true;
        }
        $this->anyDay     = $fields[2][0] === '*';
        $this->anyWeekday = $fields[4][0] === '*';
    }

    public function matches(\DateTimeInterface $time): bool
    {
        [$minute, $hour, $day, $month, $weekday] = array_map(intval(...), explode(' ', $time->format('i G j n w')));
        $onDay     = isset($this->values['day'][$day]);
        $onWeekday = isset($this->values['weekday'][$weekday]);

        return isset($this->values['minute'][$minute], $this->values['hour'][$hour], $this->values['month'][$month])
            // As cron does: when both are given, either is enough.
            && ($this->anyDay || $this->anyWeekday ? $onDay && $onWeekday : $onDay || $onWeekday);
    }

    /** The next time after $time, within 5 years. */
    public function next(\DateTimeImmutable $time): ?\DateTimeImmutable
    {
        $zone = $time->getTimezone();
        $end  = $time->modify('+5 years');
        $days = new self('* * ' . implode(' ', array_slice(preg_split('/\s+/', trim($this->expression)) ?: [], 2)));
        $time = $time->setTimestamp(intdiv($time->getTimestamp(), 60) * 60 + 60);
        while ($time < $end) {
            if ($this->matches($time)) {
                return $time;
            }
            // Skip whole days that cannot match.
            $time = $days->matches($time->setTime(12, 0))
                ? $time->setTimestamp($time->getTimestamp() + 60)
                : new \DateTimeImmutable($time->modify('+1 day')->format('Y-m-d') . ' 00:00', $zone);
        }

        return null;
    }

    /** @return array<int, true> */
    private function parse(string $field, int $min, int $max): array
    {
        $values = [];
        foreach (explode(',', $field) as $part) {
            if (preg_match('~^(\*|(\d+)(?:-(\d+))?)(?:/(\d+))?$~D', $part, $m) !== 1) {
                throw new \InvalidArgumentException("The cron expression [{$this->expression}] is not valid: [{$part}].");
            }
            $step = (int) ($m[4] ?? 1);
            $from = $m[1] === '*' ? $min : (int) $m[2];
            $to   = $m[1] === '*' ? $max : (($m[3] ?? '') !== '' ? (int) $m[3] : (isset($m[4]) ? $max : $from));
            if ($step < 1 || $from < $min || $to > $max || $from > $to) {
                throw new \InvalidArgumentException("The cron expression [{$this->expression}] is not valid: [{$part}] is not between {$min} and {$max}.");
            }
            foreach (range($from, $to, min($step, max(1, $to - $from))) as $value) {
                if (($value - $from) % $step === 0) {
                    $values[$value] = true;
                }
            }
        }

        return $values;
    }
}
