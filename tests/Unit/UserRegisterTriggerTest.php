<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Lidmo\Triggers\UserRegisterTrigger;
use PHPUnit\Framework\TestCase;

final class UserRegisterTriggerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testMetadata(): void
    {
        $t = new UserRegisterTrigger();
        $this->assertSame('user_register', $t->hook());
        $this->assertSame(1, $t->argCount());
        $this->assertTrue($t->isAvailable());
        $this->assertSame(['user.display_name', 'user.email', 'user.login'], array_keys($t->variables()));
        $this->assertSame('number', $t->phoneSources()['fixed']['needs']);
        $this->assertSame('meta_key', $t->phoneSources()['user_meta']['needs']);
    }

    public function testExtractFillsVariables(): void
    {
        $user = (object) ['display_name' => 'Maria Teste', 'user_email' => 'maria@example.test', 'user_login' => 'maria'];
        Functions\when('get_userdata')->alias(function ($id) use ($user) {
            return 42 === $id ? $user : false;
        });

        $out = (new UserRegisterTrigger())->extract([42]);

        $this->assertSame([
            'user.display_name' => 'Maria Teste',
            'user.email' => 'maria@example.test',
            'user.login' => 'maria',
        ], $out['variables']);
        $this->assertSame(42, $out['context']['user_id']);
    }

    public function testExtractWithMissingUser(): void
    {
        Functions\when('get_userdata')->justReturn(false);

        $out = (new UserRegisterTrigger())->extract([7]);

        $this->assertSame([], $out['variables']);
        $this->assertSame(7, $out['context']['user_id']);
    }

    public function testResolvePhone(): void
    {
        Functions\when('get_user_meta')->alias(function ($id, $key, $single) {
            return 42 === $id && 'phone' === $key && true === $single ? '11999990000' : '';
        });
        $t = new UserRegisterTrigger();

        $this->assertSame('11999990000', $t->resolvePhone('user_meta', ['meta_key' => 'phone'], ['user_id' => 42]));
        $this->assertSame('5511988887777', $t->resolvePhone('fixed', ['number' => '5511988887777'], ['user_id' => 42]));
        $this->assertNull($t->resolvePhone('nope', [], ['user_id' => 42]));
    }
}
