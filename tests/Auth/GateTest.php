<?php

namespace Luany\Framework\Tests\Auth;

use Luany\Framework\Auth\Gate;
use Luany\Framework\Exceptions\HttpException;
use PHPUnit\Framework\TestCase;

class GatePost
{
    public function __construct(public int $author = 1) {}
}
class GateDraft extends GatePost {}

/** Found by its name: the namespace of the policies is this one. */
class GatePostPolicy
{
    public function update(FakeUser $user, GatePost $post): bool
    {
        return $user->id === $post->author;
    }

    public function create(FakeUser $user): bool
    {
        return $user->role === 'author';
    }

    public function view(?FakeUser $user, GatePost $post): bool
    {
        return $post->author !== 0;
    }

    public function forceDelete(FakeUser $user, GatePost $post): mixed
    {
        return 'yes';
    }

    protected function hidden(FakeUser $user): bool
    {
        return true;
    }
}

final class GateTest extends TestCase
{
    private function gate(?FakeUser $user): Gate
    {
        return new Gate(fn () => $user, fn (string $class) => new $class(), __NAMESPACE__ . '\\');
    }

    private static function user(int $id, string $role = ''): FakeUser
    {
        return new FakeUser(['id' => $id, 'role' => $role]);
    }

    public function test_rules(): void
    {
        $gate = $this->gate(self::user(1, 'manager'))
            ->define('see-reports', fn (FakeUser $user) => $user->role === 'manager')
            ->define('truthy', fn ($user) => 1)
            ->define('nothing', function ($user) {})
            ->define('transfer', fn ($user, int $amount, string $to) => $amount < 100 && $to === 'x');
        $this->assertTrue($gate->allows('see-reports'));
        $this->assertFalse($gate->forUser(self::user(2))->allows('see-reports'));
        $this->assertFalse($gate->allows('truthy'), 'only true allows');
        $this->assertFalse($gate->allows('nothing'));
        $this->assertTrue($gate->allows('transfer', 50, 'x'));
        $this->assertTrue($gate->denies('transfer', 500, 'x'));
    }

    public function test_policies(): void
    {
        $gate = $this->gate(self::user(1, 'author'));
        $this->assertTrue($gate->allows('update', new GatePost(1)));
        $this->assertFalse($gate->allows('update', new GatePost(2)));
        $this->assertTrue($gate->allows('update', new GateDraft(1)), 'the policy of the parent class');
        $this->assertTrue($gate->allows('create', GatePost::class));
        $this->assertFalse($gate->forUser(self::user(1))->allows('create', GatePost::class));
        $this->assertFalse($gate->allows('force-delete', new GatePost(1)), 'only true allows');

        $gate->policy(GatePost::class, new class () {
            public function update(FakeUser $user, GatePost $post): bool
            {
                return true;
            }
        });
        $this->assertTrue($gate->allows('update', new GatePost(2)), 'the registered one wins');
    }

    public function test_guests_are_refused_unless_the_rule_accepts_them(): void
    {
        $guest = $this->gate(null)
            ->define('open', fn (?FakeUser $user) => true)
            ->define('untyped', fn ($user) => true)
            ->define('mixed', fn (mixed $user) => true)
            ->define('none', fn () => true)
            ->before(fn ($user) => true);
        $this->assertTrue($guest->allows('open'));
        $this->assertTrue($guest->allows('view', new GatePost(1)));
        $this->assertFalse($guest->allows('view', new GatePost(0)));
        $this->assertFalse($guest->allows('update', new GatePost(1)));
        foreach (['untyped', 'mixed', 'none'] as $ability) {
            $this->assertFalse($guest->allows($ability), $ability);
        }
    }

    public function test_before(): void
    {
        $gate = $this->gate(self::user(9, 'admin'))
            ->before(fn (FakeUser $user, string $ability) => $user->role === 'admin' && $ability !== 'create' ? true : null)
            ->before(fn (FakeUser $user) => $user->role === 'banned' ? false : null);
        $this->assertTrue($gate->allows('update', new GatePost(1)));
        $this->assertFalse($gate->allows('create', GatePost::class));
        $this->assertFalse($gate->forUser(self::user(1, 'banned'))->allows('update', new GatePost(1)));
    }

    public function test_a_rule_that_does_not_exist_is_an_error_for_everyone(): void
    {
        foreach ([null, self::user(1, 'admin')] as $user) {
            $gate = $this->gate($user)->before(fn ($user) => true);
            foreach ([['updte', new GatePost(1)], ['hidden', new GatePost(1)], ['__construct', new GatePost(1)], ['nope'], ['update', new \stdClass()], ['view', 'text']] as $arguments) {
                try {
                    $gate->allows(...$arguments);
                    $this->fail($arguments[0]);
                } catch (\LogicException $e) {
                    $this->assertStringContainsString("[{$arguments[0]}]", $e->getMessage());
                }
            }
        }
    }

    public function test_authorize(): void
    {
        $gate = $this->gate(self::user(1));
        $gate->authorize('update', new GatePost(1));
        try {
            $gate->authorize('update', new GatePost(2));
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
