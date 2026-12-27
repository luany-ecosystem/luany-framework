<?php

namespace Luany\Framework\Testing;

/**
 * What StateLeakDetector found: every place whose state depended on the
 * previous request after Kernel::reset().
 */
final class LeakReport implements \Stringable
{
    /**
     * @param array<string, array{0: string, 1: string}> $leaks path => [value after one round, value after the other]
     */
    public function __construct(public readonly array $leaks)
    {
    }

    public function isClean(): bool
    {
        return $this->leaks === [];
    }

    /**
     * The leaking roots, e.g. ['App\Cart::$items', 'container[auth]'].
     *
     * @return list<string>
     */
    public function roots(): array
    {
        $roots = [];
        foreach (array_keys($this->leaks) as $path) {
            $roots[preg_replace('/^((?:container\[[^\]]+\])|(?:[^:]+::(?:\w+\(\)::)?\$\w+)).*$/', '$1', $path)] = true;
        }

        return array_keys($roots);
    }

    public function __toString(): string
    {
        if ($this->isClean()) {
            return 'No state leaked between requests.';
        }

        $lines = ['State leaked between requests: after Kernel::reset() these still depended on the previous visitor.'];
        foreach (array_slice($this->leaks, 0, 25, true) as $path => [$one, $two]) {
            $lines[] = sprintf('  - %s: %s ≠ %s', $path, $one, $two);
        }
        if (count($this->leaks) > 25) {
            $lines[] = sprintf('  … and %d more.', count($this->leaks) - 25);
        }
        $lines[] = 'Reset it after each request: $app->scoped() for container services, ResetsAfterRequest, or $app->resetting(fn () => ...). '
            . 'If it is meant to live for the whole process (a cache), pass it in $ignore.';

        return implode("\n", $lines);
    }
}
