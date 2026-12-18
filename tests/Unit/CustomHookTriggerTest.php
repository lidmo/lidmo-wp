<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Lidmo\Triggers\CustomHookTrigger;
use PHPUnit\Framework\TestCase;

final class CustomHookTriggerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Monkey\Functions\stubTranslationFunctions();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function make(): CustomHookTrigger
    {
        return new CustomHookTrigger([
            'id' => 'custom_signup',
            'hook' => 'my_plugin_signup',
            'arg_count' => 3,
            'labels' => [0 => 'Nome', 1 => 'E-mail', 2 => 'Telefone'],
        ]);
    }

    public function testMetadataFromConfig(): void
    {
        $t = $this->make();
        $this->assertSame('custom_signup', $t->id());
        $this->assertSame('my_plugin_signup', $t->hook());
        $this->assertSame(3, $t->argCount());
        $this->assertTrue($t->isAvailable());
        $this->assertSame(['arg.0' => 'Nome', 'arg.1' => 'E-mail', 'arg.2' => 'Telefone'], $t->variables());
        $this->assertSame('index', $t->phoneSources()['arg']['needs']);
        $this->assertSame('number', $t->phoneSources()['fixed']['needs']);
    }

    public function testUnavailableWithoutHook(): void
    {
        $this->assertFalse((new CustomHookTrigger(['id' => 'x', 'hook' => '', 'arg_count' => 1]))->isAvailable());
        $this->assertFalse((new CustomHookTrigger([]))->isAvailable());
    }

    public function testMissingLabelFallsBackToDefault(): void
    {
        $t = new CustomHookTrigger(['id' => 'x', 'hook' => 'h', 'arg_count' => 2, 'labels' => [1 => 'B']]);
        $this->assertSame(['arg.0' => 'Argument 0', 'arg.1' => 'B'], $t->variables());
    }

    public function testExtractMapsPositionalArgs(): void
    {
        $out = $this->make()->extract(['Maria Teste', 42, ['x' => 1]]);

        $this->assertSame('Maria Teste', $out['variables']['arg.0']);
        $this->assertSame('42', $out['variables']['arg.1']);
        $this->assertSame('{"x":1}', $out['variables']['arg.2']);
        $this->assertSame(['Maria Teste', '42', '{"x":1}'], $out['context']['args']);
    }

    public function testDistinctFiringsHaveDistinctContext(): void
    {
        $t = $this->make();
        $this->assertNotSame(
            $t->extract(['a', 'b', 'c'])['context'],
            $t->extract(['a', 'b', 'd'])['context']
        );
    }

    public function testExtractIgnoresExtraArgsAndHandlesNullAndObjects(): void
    {
        $out = $this->make()->extract(['a', null, new \stdClass(), 'extra']);
        $this->assertSame('a', $out['variables']['arg.0']);
        $this->assertSame('', $out['variables']['arg.1']);
        $this->assertSame('stdClass', $out['variables']['arg.2']);
        $this->assertArrayNotHasKey('arg.3', $out['variables']);
    }

    public function testResolvePhone(): void
    {
        $t = $this->make();
        $ctx = ['args' => ['Maria', 'm@example.test', '11900000000']];

        $this->assertSame('11900000000', $t->resolvePhone('arg', ['index' => 2], $ctx));
        $this->assertSame('11900000000', $t->resolvePhone('arg', ['index' => '2'], $ctx));
        $this->assertNull($t->resolvePhone('arg', ['index' => 9], $ctx));
        $this->assertNull($t->resolvePhone('arg', [], $ctx));
        $this->assertSame('5511900000000', $t->resolvePhone('fixed', ['number' => '5511900000000'], $ctx));
        $this->assertNull($t->resolvePhone('fixed', [], $ctx));
    }

    public function testDistinctObjectArgsGiveDistinctContext(): void
    {
        $t = $this->make();
        $p1 = (object) ['ID' => 123];
        $p2 = (object) ['ID' => 124];
        $a = $t->extract(['publish', 'draft', $p1])['context']['args'];
        $b = $t->extract(['publish', 'draft', $p2])['context']['args'];

        $this->assertSame('stdClass#123', $a[2]);
        $this->assertNotSame($a, $b);
    }

    public function testObjectIdentityPrefersGetIdThenIdThenClass(): void
    {
        $withGetId = new class { public function get_id() { return 9; } };
        $withLower = (object) ['id' => 5];
        $out = $this->make()->extract([$withGetId, $withLower, new \stdClass()]);
        $this->assertStringEndsWith('#9', $out['variables']['arg.0']);
        $this->assertSame('stdClass#5', $out['variables']['arg.1']);
        $this->assertSame('stdClass', $out['variables']['arg.2']);
    }
}
