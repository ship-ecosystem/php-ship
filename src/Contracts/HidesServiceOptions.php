<?php

declare(strict_types=1);

namespace Ship\Contracts;

/** A framework adapter can hide service choices from the init menus. */
interface HidesServiceOptions
{
    /** @return list<string> Service keys to hide for new selections. */
    public function hiddenServiceOptions(string $projectRoot): array;
}
