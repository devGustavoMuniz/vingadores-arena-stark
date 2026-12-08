<?php

namespace App\Shared\Cache;

final readonly class CacheResult
{
    public function __construct(
        public mixed $data,
        public string $status,
        public bool $degraded = false,
    ) {}
}
