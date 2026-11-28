<?php

declare(strict_types=1);

namespace Ship\Contracts;

/** A framework adapter can provide services that Ship offers to projects it detects. */
interface ProvidesServices
{
    /** @return list<ServiceDefinition> */
    public function services(): array;
}
