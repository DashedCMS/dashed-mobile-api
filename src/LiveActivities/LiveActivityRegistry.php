<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\LiveActivities;

/** Container singleton behind LiveActivities. */
class LiveActivityRegistry
{
    /** @var array<string, LiveActivityDefinition> */
    private array $definitions = [];

    public function register(string $type, LiveActivityDefinition $definition): void
    {
        $this->definitions[$type] = $definition;
    }

    public function get(string $type): ?LiveActivityDefinition
    {
        return $this->definitions[$type] ?? null;
    }

    /** @return array<int, string> */
    public function types(): array
    {
        return array_keys($this->definitions);
    }
}
