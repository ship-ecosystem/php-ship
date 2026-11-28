<?php

declare(strict_types=1);

namespace Ship\Contracts;

/** Framework-specific instructions for preparing selected services. */
interface SuggestsServiceSetup
{
    /**
     * A step is a prose note or a group of commands. beforeUp also shows the instructions at startup.
     *
     * @param array<string, string> $services
     * @return list<array{warning?: string, beforeUp: bool, steps: list<string|list<string>>}>
     */
    public function serviceSetup(string $projectRoot, array $services): array;
}
