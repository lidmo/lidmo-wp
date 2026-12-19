<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

require_once __DIR__ . '/Stubs/WPCF7_Submission.php';

use Lidmo\Triggers\Cf7MailSentTrigger;
use PHPUnit\Framework\TestCase;

final class Cf7TriggerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Brain\Monkey\setUp();
        \Brain\Monkey\Functions\stubTranslationFunctions();
        \WPCF7_Submission::$instance = null;
    }

    protected function tearDown(): void
    {
        \WPCF7_Submission::$instance = null;
        \Brain\Monkey\tearDown();
        parent::tearDown();
    }

    private function submit(array $posted, ?int $ts = 1700000000): void
    {
        $s = new \WPCF7_Submission();
        $s->posted = $posted;
        $s->meta = null === $ts ? [] : ['timestamp' => $ts];
        \WPCF7_Submission::$instance = $s;
    }

    private function form(int $id): object
    {
        return new class($id) {
            private $id;
            public function __construct(int $id) { $this->id = $id; }
            public function id() { return $this->id; }
        };
    }

    public function testAvailabilityFollowsDetector(): void
    {
        $this->assertTrue((new Cf7MailSentTrigger(static function () { return true; }))->isAvailable());
        $this->assertFalse((new Cf7MailSentTrigger(static function () { return false; }))->isAvailable());
    }

    public function testMetadata(): void
    {
        $t = new Cf7MailSentTrigger();
        $this->assertSame('cf7_mail_sent', $t->id());
        $this->assertSame('wpcf7_mail_sent', $t->hook());
        $this->assertSame(1, $t->argCount());
        $this->assertSame(['form.your-name', 'form.your-email', 'form.your-tel'], array_keys($t->variables()));
        $this->assertSame('field', $t->phoneSources()['form_field']['needs']);
        $this->assertSame('number', $t->phoneSources()['fixed']['needs']);
    }

    public function testExtractPassesThroughAllPostedFieldsAsStrings(): void
    {
        $this->submit([
            'your-name' => 'Maria Teste',
            'your-tel' => '11900000000',
            'interests' => ['a', 'b'],
            'count' => 3,
        ]);

        $out = (new Cf7MailSentTrigger())->extract([$this->form(55)]);

        $this->assertSame('Maria Teste', $out['variables']['form.your-name']);
        $this->assertSame('11900000000', $out['variables']['form.your-tel']);
        $this->assertSame('a, b', $out['variables']['form.interests']);
        $this->assertSame('3', $out['variables']['form.count']);
        $this->assertSame(55, $out['context']['form_id']);
        $this->assertSame('11900000000', $out['context']['posted']['your-tel']);
    }

    public function testExtractFatalSafeWithoutSubmissionOrForm(): void
    {
        $out = (new Cf7MailSentTrigger())->extract([$this->form(5)]);
        $this->assertSame([], $out['variables']);
        $this->assertSame(5, $out['context']['form_id']);

        $out = (new Cf7MailSentTrigger())->extract([]);
        $this->assertSame([], $out['variables']);
        $this->assertNull($out['context']['form_id']);
    }

    public function testResolvePhone(): void
    {
        $t = new Cf7MailSentTrigger();
        $ctx = ['form_id' => 1, 'posted' => ['your-tel' => '11900000000', 'empty' => '']];

        $this->assertSame('11900000000', $t->resolvePhone('form_field', ['field' => 'your-tel'], $ctx));
        $this->assertNull($t->resolvePhone('form_field', ['field' => 'missing'], $ctx));
        $this->assertNull($t->resolvePhone('form_field', ['field' => 'empty'], $ctx));
        $this->assertNull($t->resolvePhone('form_field', [], $ctx));
        $this->assertSame('5511900000000', $t->resolvePhone('fixed', ['number' => '5511900000000'], $ctx));
        $this->assertNull($t->resolvePhone('fixed', [], $ctx));
    }

    public function testSameDataDifferentTimestampGivesDifferentContext(): void
    {
        $t = new Cf7MailSentTrigger();
        $data = ['your-tel' => '11900000000'];

        $this->submit($data, 1700000000);
        $a = $t->extract([$this->form(5)])['context'];
        $this->submit($data, 1700000050);
        $b = $t->extract([$this->form(5)])['context'];
        $this->submit($data, 1700000000);
        $c = $t->extract([$this->form(5)])['context'];

        $this->assertNotSame(json_encode($a), json_encode($b));
        $this->assertSame('1700000000', $a['submitted_at']);
        $this->assertSame(json_encode($a), json_encode($c));
    }

    public function testMissingTimestampFallsBackToNow(): void
    {
        $this->submit(['a' => 'b'], null);
        $ctx = (new Cf7MailSentTrigger())->extract([$this->form(5)])['context'];
        $this->assertGreaterThan(1600000000, (int) $ctx['submitted_at']);
    }
}
