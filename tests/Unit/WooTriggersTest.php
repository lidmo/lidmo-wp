<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Lidmo\Triggers\WooNewOrderTrigger;
use Lidmo\Triggers\WooOrderStatusChangedTrigger;
use PHPUnit\Framework\TestCase;

final class WooTriggersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\stubTranslationFunctions();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function fakeOrder(): object
    {
        return new class {
            public function get_order_number() { return 1001; }
            public function get_total() { return '149.90'; }
            public function get_status() { return 'processing'; }
            public function get_billing_first_name() { return 'Maria'; }
            public function get_billing_last_name() { return 'Teste'; }
            public function get_billing_phone() { return '(11) 90000-0000'; }
        };
    }

    public function testAvailabilityFollowsDetector(): void
    {
        $this->assertTrue((new WooNewOrderTrigger(static function () { return true; }))->isAvailable());
        $this->assertFalse((new WooNewOrderTrigger(static function () { return false; }))->isAvailable());
        $this->assertTrue((new WooOrderStatusChangedTrigger(static function () { return true; }))->isAvailable());
        $this->assertFalse((new WooOrderStatusChangedTrigger(static function () { return false; }))->isAvailable());
    }

    public function testMetadata(): void
    {
        $n = new WooNewOrderTrigger();
        $this->assertSame('woo_new_order', $n->id());
        $this->assertSame('woocommerce_new_order', $n->hook());
        $this->assertSame(1, $n->argCount());
        $this->assertSame(
            ['order.number', 'order.total', 'order.status', 'billing.first_name', 'billing.last_name'],
            array_keys($n->variables())
        );
        $this->assertSame('number', $n->phoneSources()['fixed']['needs']);
        $this->assertSame('none', $n->phoneSources()['order_phone']['needs']);

        $s = new WooOrderStatusChangedTrigger();
        $this->assertSame('woo_order_status_changed', $s->id());
        $this->assertSame('woocommerce_order_status_changed', $s->hook());
        $this->assertSame(4, $s->argCount());
        $this->assertSame(
            ['order.number', 'order.total', 'status.old', 'status.new', 'billing.first_name'],
            array_keys($s->variables())
        );
    }

    public function testNewOrderExtract(): void
    {
        $order = $this->fakeOrder();
        Functions\when('wc_get_order')->alias(function ($id) use ($order) {
            return 7 === $id ? $order : false;
        });

        $out = (new WooNewOrderTrigger())->extract([7]);

        $this->assertSame([
            'order.number' => '1001',
            'order.total' => '149.90',
            'order.status' => 'processing',
            'billing.first_name' => 'Maria',
            'billing.last_name' => 'Teste',
        ], $out['variables']);
        $this->assertSame(['order_id' => 7], $out['context']);
    }

    public function testNewOrderExtractFatalSafeWhenOrderMissing(): void
    {
        Functions\when('wc_get_order')->justReturn(false);
        $out = (new WooNewOrderTrigger())->extract([9]);
        $this->assertSame([], $out['variables']);
        $this->assertSame(['order_id' => 9], $out['context']);

        $out = (new WooNewOrderTrigger())->extract([]);
        $this->assertSame([], $out['variables']);
    }

    public function testNewOrderResolvePhone(): void
    {
        $order = $this->fakeOrder();
        Functions\when('wc_get_order')->alias(function ($id) use ($order) {
            return 7 === $id ? $order : false;
        });
        $t = new WooNewOrderTrigger();

        $this->assertSame('(11) 90000-0000', $t->resolvePhone('order_phone', [], ['order_id' => 7]));
        $this->assertNull($t->resolvePhone('order_phone', [], ['order_id' => 8]));
        $this->assertNull($t->resolvePhone('order_phone', [], []));
        $this->assertSame('5511900000000', $t->resolvePhone('fixed', ['number' => '5511900000000'], []));
        $this->assertNull($t->resolvePhone('fixed', [], []));
        $this->assertNull($t->resolvePhone('bogus', [], ['order_id' => 7]));
    }

    public function testStatusChangedExtractUsesArgsAndOrder(): void
    {
        $order = $this->fakeOrder();
        $out = (new WooOrderStatusChangedTrigger())->extract([7, 'pending', 'completed', $order]);

        $this->assertSame([
            'order.number' => '1001',
            'order.total' => '149.90',
            'status.old' => 'pending',
            'status.new' => 'completed',
            'billing.first_name' => 'Maria',
        ], $out['variables']);
        $this->assertSame(7, $out['context']['order_id']);
        $this->assertSame('completed', $out['context']['new_status']);
    }

    public function testStatusChangedContextDiffersPerTransition(): void
    {
        $order = $this->fakeOrder();
        $t = new WooOrderStatusChangedTrigger();
        $a = $t->extract([7, 'pending', 'processing', $order])['context'];
        $b = $t->extract([7, 'processing', 'completed', $order])['context'];

        $this->assertNotSame($a, $b);
        $this->assertNotSame(json_encode($a), json_encode($b));
    }

    public function testStatusChangedFallsBackToWcGetOrderAndIsFatalSafe(): void
    {
        $order = $this->fakeOrder();
        Functions\when('wc_get_order')->alias(function ($id) use ($order) {
            return 7 === $id ? $order : false;
        });
        $t = new WooOrderStatusChangedTrigger();

        $out = $t->extract([7, 'a', 'b']);
        $this->assertSame('Maria', $out['variables']['billing.first_name']);
        $this->assertSame('b', $out['variables']['status.new']);

        $out = $t->extract([99, 'a', 'b', null]);
        $this->assertSame([], $out['variables']);
        $this->assertSame(['order_id' => 99, 'new_status' => 'b', 'old_status' => 'a', 'changed_at' => ''], $out['context']);

        $out = $t->extract([]);
        $this->assertSame([], $out['variables']);
    }

    public function testStatusChangedResolvePhone(): void
    {
        $order = $this->fakeOrder();
        Functions\when('wc_get_order')->alias(function ($id) use ($order) {
            return 7 === $id ? $order : false;
        });
        $t = new WooOrderStatusChangedTrigger();
        $this->assertSame('(11) 90000-0000', $t->resolvePhone('order_phone', [], ['order_id' => 7, 'new_status' => 'x']));
        $this->assertSame('5511900000000', $t->resolvePhone('fixed', ['number' => '5511900000000'], []));
        $this->assertNull($t->resolvePhone('order_phone', [], ['order_id' => 1]));
    }

    public function testRepeatTransitionToSameStatusGivesDifferentContext(): void
    {
        $mk = function (int $ts): object {
            return new class($ts) {
                private $ts;
                public function __construct(int $ts) { $this->ts = $ts; }
                public function get_date_modified()
                {
                    $ts = $this->ts;
                    return new class($ts) {
                        private $ts;
                        public function __construct(int $ts) { $this->ts = $ts; }
                        public function getTimestamp() { return $this->ts; }
                    };
                }
            };
        };
        $t = new WooOrderStatusChangedTrigger();
        $first = $t->extract([7, 'refunded', 'completed', $mk(1700000000)])['context'];
        $second = $t->extract([7, 'refunded', 'completed', $mk(1700009999)])['context'];
        $dup = $t->extract([7, 'refunded', 'completed', $mk(1700000000)])['context'];

        $this->assertSame('1700000000', $first['changed_at']);
        $this->assertNotSame(json_encode($first), json_encode($second));
        $this->assertSame(json_encode($first), json_encode($dup));
    }
}
