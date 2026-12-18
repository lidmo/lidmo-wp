<?php

declare(strict_types=1);

namespace Lidmo\Tests\Unit;

use Lidmo\Messaging\TemplateMessageBuilder;
use Lidmo\Messaging\ValidationException;
use PHPUnit\Framework\TestCase;

final class TemplateMessageBuilderTest extends TestCase
{
    /** @param array<int, array<string, mixed>> $components */
    private function def(array $components): array
    {
        return ['name' => 'order_update', 'language' => 'pt_BR', 'components' => $components];
    }

    public function test_body_with_two_params_in_order(): void
    {
        $def = $this->def([['type' => 'BODY', 'text' => 'Oi {{1}}, pedido {{2}}.']]);

        $out = TemplateMessageBuilder::build($def, ['body' => ['Ana', '123']]);

        $this->assertSame([
            'name' => 'order_update',
            'language' => 'pt_BR',
            'components' => [
                ['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => 'Ana'],
                    ['type' => 'text', 'text' => '123'],
                ]],
            ],
        ], $out);
    }

    public function test_static_components_emit_nothing(): void
    {
        $def = $this->def([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Titulo'],
            ['type' => 'BODY', 'text' => 'Sem variaveis'],
            ['type' => 'FOOTER', 'text' => 'Rodape'],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'url' => 'https://example.com/fixo'],
                ['type' => 'PHONE_NUMBER', 'phone_number' => '+5511999999999'],
            ]],
        ]);

        $this->assertSame([], TemplateMessageBuilder::build($def, [])['components']);
    }

    public function test_text_header_with_placeholder(): void
    {
        $def = $this->def([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Ola {{1}}'],
        ]);

        $out = TemplateMessageBuilder::build($def, ['header' => 'Ana']);

        $this->assertSame([
            ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => 'Ana']]],
        ], $out['components']);
    }

    public function test_image_header_by_link(): void
    {
        $def = $this->def([['type' => 'HEADER', 'format' => 'IMAGE']]);

        $out = TemplateMessageBuilder::build($def, [
            'header' => ['kind' => 'image', 'link' => 'https://example.com/a.png'],
        ]);

        $this->assertSame([
            ['type' => 'header', 'parameters' => [
                ['type' => 'image', 'image' => ['link' => 'https://example.com/a.png']],
            ]],
        ], $out['components']);
    }

    public function test_media_header_kind_must_match_format(): void
    {
        $def = $this->def([['type' => 'HEADER', 'format' => 'IMAGE']]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, [
            'header' => ['kind' => 'video', 'link' => 'https://example.com/a.mp4'],
        ]);
    }

    public function test_media_header_requires_link(): void
    {
        $def = $this->def([['type' => 'HEADER', 'format' => 'DOCUMENT']]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, ['header' => ['kind' => 'document', 'link' => '']]);
    }

    public function test_missing_header_value_throws(): void
    {
        $def = $this->def([['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Ola {{1}}']]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, []);
    }

    public function test_quick_reply_and_dynamic_url_buttons(): void
    {
        $def = $this->def([
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Sim'],
                ['type' => 'URL', 'text' => 'Ver', 'url' => 'https://example.com/p/{{1}}'],
            ]],
        ]);

        $out = TemplateMessageBuilder::build($def, ['buttons' => [
            ['index' => 0, 'sub_type' => 'quick_reply', 'value' => 'YES'],
            ['index' => 1, 'sub_type' => 'url', 'value' => 'abc'],
        ]]);

        $this->assertSame([
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '0',
                'parameters' => [['type' => 'payload', 'payload' => 'YES']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '1',
                'parameters' => [['type' => 'text', 'text' => 'abc']]],
        ], $out['components']);
    }

    public function test_quick_reply_without_payload_emits_nothing(): void
    {
        $def = $this->def([['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sim']]]]);

        $this->assertSame([], TemplateMessageBuilder::build($def, [])['components']);
    }

    public function test_missing_dynamic_url_button_value_throws(): void
    {
        $def = $this->def([['type' => 'BUTTONS', 'buttons' => [
            ['type' => 'URL', 'url' => 'https://example.com/{{1}}'],
        ]]]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, []);
    }

    public function test_button_value_for_static_button_throws(): void
    {
        $def = $this->def([['type' => 'BUTTONS', 'buttons' => [
            ['type' => 'URL', 'url' => 'https://example.com/fixo'],
        ]]]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, ['buttons' => [['index' => 0, 'sub_type' => 'url', 'value' => 'x']]]);
    }

    public function test_button_wrong_sub_type_throws(): void
    {
        $def = $this->def([['type' => 'BUTTONS', 'buttons' => [
            ['type' => 'URL', 'url' => 'https://example.com/{{1}}'],
        ]]]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, ['buttons' => [['index' => 0, 'sub_type' => 'quick_reply', 'value' => 'x']]]);
    }

    public function test_body_count_mismatch_throws(): void
    {
        $def = $this->def([['type' => 'BODY', 'text' => 'Oi {{1}}, pedido {{2}}.']]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, ['body' => ['Ana']]);
    }

    public function test_extra_body_values_throw(): void
    {
        $def = $this->def([['type' => 'BODY', 'text' => 'Sem variaveis']]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, ['body' => ['x']]);
    }

    public function test_unknown_component_type_throws(): void
    {
        $def = $this->def([['type' => 'CAROUSEL']]);

        $this->expectException(ValidationException::class);
        TemplateMessageBuilder::build($def, []);
    }
}
