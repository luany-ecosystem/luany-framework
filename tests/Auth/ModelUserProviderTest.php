<?php

namespace Luany\Framework\Tests\Auth;

use Luany\Database\Connection;
use Luany\Database\Model;
use Luany\Framework\Auth\ModelUserProvider;
use PHPUnit\Framework\TestCase;

/** With a real luany/database model: FakeUser would not notice a change in its API. */
class ModelUserProviderTest extends TestCase
{
    private ModelUserProvider $users;

    protected function setUp(): void
    {
        $connection = Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection->getPdo()->exec('CREATE TABLE members (id INTEGER PRIMARY KEY, email TEXT, active INTEGER, password TEXT)');
        $connection->getPdo()->exec("INSERT INTO members VALUES (1, 'ana@luany.dev', 1, 'a'), (2, 'rui@luany.dev', 0, 'b')");
        Member::setConnection($connection);
        $this->users = new ModelUserProvider(Member::class);
    }

    public function test_a_user_is_found_by_every_credential_but_the_password(): void
    {
        $ana = $this->users->retrieveByCredentials(['email' => 'ana@luany.dev', 'active' => 1, 'password' => 'anything']);

        $this->assertInstanceOf(Member::class, $ana);
        $this->assertSame(1, (int) $this->users->idOf($ana));
        $this->assertSame('a', $this->users->passwordOf($ana));
        $this->assertNull($this->users->retrieveByCredentials(['email' => 'rui@luany.dev', 'active' => 1]));
        $this->assertNull($this->users->retrieveByCredentials(['email' => ['ana@luany.dev']]));
        $this->assertNull($this->users->retrieveByCredentials(['password' => 'a']));
    }

    public function test_the_password_is_updated(): void
    {
        $this->users->updatePassword($this->users->retrieveById(2), 'new');

        $this->assertSame('new', $this->users->passwordOf($this->users->retrieveById(2)));
        $this->assertSame('a', $this->users->passwordOf($this->users->retrieveById(1)));
    }
}

class Member extends Model
{
    protected string $table = 'members';
    protected bool $timestamps = false;
}
