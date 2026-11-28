<?php

declare(strict_types=1);

namespace Ship\Console;

use Symfony\Component\Console\Style\SymfonyStyle;

final class ShipStyle extends SymfonyStyle
{
    public function passed(string $message): void
    {
        $this->block($message, 'OK', 'fg=green');
    }

    public function failed(string $message): void
    {
        $this->block($message, 'ERROR', 'fg=red');
    }

    public function warn(string $message): void
    {
        $this->block($message, 'WARNING', 'fg=yellow');
    }
}
