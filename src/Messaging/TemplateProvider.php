<?php

declare(strict_types=1);

namespace Lidmo\Messaging;

interface TemplateProvider
{
    /**
     * @return array<string, mixed>|null template definition, or null when unavailable
     */
    public function find(string $name): ?array;
}
