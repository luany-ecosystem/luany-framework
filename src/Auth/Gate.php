<?php

namespace Luany\Framework\Auth;

use Luany\Framework\Exceptions\HttpException;

/**
 * Who may do what.
 *
 *   gate()->define('see-reports', fn (User $user) => $user->role === 'manager');
 *   can('see-reports');
 *
 *   can('update', $post);         // App\Policies\PostPolicy::update($user, $post)
 *   can('create', Post::class);   // App\Policies\PostPolicy::create($user)
 *   authorize('update', $post);   // 403 when it is not allowed
 *
 * Only a rule that returns true allows. A guest is refused without asking,
 * unless the rule accepts one (?User $user). A rule that does not exist is an
 * error, so a wrong name never passes unnoticed.
 */
final class Gate
{
    /** @var array<string, \Closure> */
    private array $rules = [];
    /** @var array<string, object|string> */
    private array $policies = [];
    /** @var list<\Closure> */
    private array $before = [];

    /**
     * @param \Closure(): ?object        $user   who is asking
     * @param \Closure(string): object   $make   builds a policy (the container)
     */
    public function __construct(
        private \Closure $user,
        private readonly \Closure $make,
        private readonly string $namespace = 'App\\Policies\\',
    ) {}

    /** @param callable $rule receives the user and what was given to can() */
    public function define(string $ability, callable $rule): self
    {
        $this->rules[$ability] = \Closure::fromCallable($rule);

        return $this;
    }

    /**
     * The policy of a model, when it is not App\Policies\{Model}Policy.
     *
     * @param class-string        $model
     * @param class-string|object $policy
     */
    public function policy(string $model, string|object $policy): self
    {
        $this->policies[$model] = $policy;

        return $this;
    }

    /**
     * Asked before every rule, for signed-in users: true allows and false
     * refuses; null leaves it to the rule.
     *
     *   gate()->before(fn (User $user) => $user->role === 'admin' ? true : null);
     *
     * @param callable $rule receives the user and the name of the ability
     */
    public function before(callable $rule): self
    {
        $this->before[] = \Closure::fromCallable($rule);

        return $this;
    }

    public function allows(string $ability, mixed ...$arguments): bool
    {
        $arguments = array_values($arguments);
        $rule      = $this->rule($ability, $arguments); // first: a wrong name is an error for everyone
        $user      = ($this->user)();

        if ($user === null) {
            return self::acceptsGuests($rule) && $rule(null, ...$arguments) === true;
        }
        foreach ($this->before as $before) {
            $answer = $before($user, $ability, ...$arguments);
            if ($answer !== null) {
                return $answer === true;
            }
        }

        return $rule($user, ...$arguments) === true;
    }

    public function denies(string $ability, mixed ...$arguments): bool
    {
        return !$this->allows($ability, ...$arguments);
    }

    /** @throws HttpException 403 */
    public function authorize(string $ability, mixed ...$arguments): void
    {
        if (!$this->allows($ability, ...$arguments)) {
            throw new HttpException(403, 'This action is not allowed.');
        }
    }

    /** The same rules for another user, such as in a job; null is a guest. */
    public function forUser(?object $user): self
    {
        $gate       = clone $this;
        $gate->user = static fn (): ?object => $user;

        return $gate;
    }

    /** @param list<mixed> $arguments without the class name, when that is what chose the policy */
    private function rule(string $ability, array &$arguments): \Closure
    {
        $subject = $arguments[0] ?? null;
        $class   = is_object($subject) ? $subject::class : (is_string($subject) && class_exists($subject) ? $subject : null);
        $policy  = $class === null ? null : $this->policyOf($class);
        if ($policy !== null) {
            $method = lcfirst(str_replace(' ', '', ucwords(strtr($ability, '-_.', '   '))));
            if (preg_match('/^[a-z]\w*$/i', $method) === 1 && method_exists($policy, $method) && (new \ReflectionMethod($policy, $method))->isPublic()) {
                if (is_string($subject)) {
                    array_shift($arguments);
                }

                return \Closure::fromCallable([$policy, $method]);
            }
        }

        return $this->rules[$ability] ?? throw new \LogicException($class === null
            ? "There is no rule [{$ability}]. Define it in a provider: gate()->define('{$ability}', fn (\$user) => …)."
            : "There is no rule [{$ability}] for [{$class}]. " . ($policy === null
                ? "Create {$this->conventionFor($class)}, or register its policy: gate()->policy()."
                : 'Add the method to ' . $policy::class . '.'));
    }

    private function policyOf(string $class): ?object
    {
        foreach ([$class, ...array_values(class_parents($class) ?: []), ...array_values(class_implements($class) ?: [])] as $type) {
            $policy = $this->policies[$type] ?? null;
            if ($policy === null && class_exists($this->conventionFor($type))) {
                $policy = $this->conventionFor($type);
            }
            if ($policy !== null) {
                return is_object($policy) ? $policy : ($this->make)($policy);
            }
        }

        return null;
    }

    private function conventionFor(string $class): string
    {
        // App\Models\Shop\Order → App\Policies\Shop\OrderPolicy
        $name = str_contains($class, '\\Models\\') ? explode('\\Models\\', $class, 2)[1] : substr((string) strrchr('\\' . $class, '\\'), 1);

        return $this->namespace . $name . 'Policy';
    }

    private static function acceptsGuests(\Closure $rule): bool
    {
        $user = (new \ReflectionFunction($rule))->getParameters()[0] ?? null;

        // It must say so: a parameter without a type, or mixed, does not count.
        return $user !== null && !in_array((string) $user->getType(), ['', 'mixed'], true) && $user->allowsNull();
    }
}
