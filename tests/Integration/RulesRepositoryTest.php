<?php

declare(strict_types=1);

namespace Lidmo\Tests\Integration;

use Lidmo\Persistence\RulesRepository;
use Lidmo\Plugin;
use WP_UnitTestCase;

final class RulesRepositoryTest extends WP_UnitTestCase
{
    /** @var RulesRepository */
    private $repo;

    public function set_up(): void
    {
        parent::set_up();
        delete_option('lidmo_schema_version');
        Plugin::activate();
        $this->repo = new RulesRepository();
    }

    private function rule(array $over = []): array
    {
        return array_merge([
            'trigger_id'         => 'wc_order_paid',
            'template_name'      => 'order_paid',
            'template_language'  => 'pt_BR',
            'recipient_source'   => ['type' => 'field', 'key' => 'billing_phone'],
            'bindings'           => ['1' => '{order.id}', '2' => '{order.total}'],
            'sender_external_id' => 'sender-1',
            'active'             => 1,
        ], $over);
    }

    public function test_save_and_find_round_trip_with_json_arrays(): void
    {
        $id = $this->repo->save($this->rule());

        $this->assertGreaterThan(0, $id);
        $found = $this->repo->find($id);
        $this->assertSame($id, $found['id']);
        $this->assertSame('order_paid', $found['template_name']);
        $this->assertSame(['type' => 'field', 'key' => 'billing_phone'], $found['recipient_source']);
        $this->assertSame(['1' => '{order.id}', '2' => '{order.total}'], $found['bindings']);
        $this->assertTrue($found['active']);
    }

    public function test_save_with_id_updates(): void
    {
        $id = $this->repo->save($this->rule());
        $same = $this->repo->save($this->rule(['id' => $id, 'template_name' => 'changed', 'active' => 0]));

        $this->assertSame($id, $same);
        $this->assertCount(1, $this->repo->all());
        $this->assertSame('changed', $this->repo->find($id)['template_name']);
        $this->assertFalse($this->repo->find($id)['active']);
    }

    public function test_active_for_trigger_returns_only_active_of_that_trigger(): void
    {
        $a = $this->repo->save($this->rule());
        $this->repo->save($this->rule(['active' => 0]));
        $this->repo->save($this->rule(['trigger_id' => 'other']));

        $rows = $this->repo->activeForTrigger('wc_order_paid');

        $this->assertCount(1, $rows);
        $this->assertSame($a, $rows[0]['id']);
        $this->assertCount(3, $this->repo->all());
    }

    public function test_delete_and_missing_find(): void
    {
        $id = $this->repo->save($this->rule());
        $this->repo->delete($id);

        $this->assertNull($this->repo->find($id));
        $this->assertSame([], $this->repo->all());
    }

    public function test_values_with_quotes_are_stored_literally(): void
    {
        $id = $this->repo->save($this->rule(['template_name' => "x'; DROP TABLE y;--"]));
        $this->assertSame("x'; DROP TABLE y;--", $this->repo->find($id)['template_name']);
    }

    public function test_save_throws_on_unencodable_json(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->repo->save($this->rule(['bindings' => ['x' => NAN]]));
    }

    public function test_save_throws_when_insert_fails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->repo->save($this->rule(['trigger_id' => str_repeat('t', 500)]));
    }
}
