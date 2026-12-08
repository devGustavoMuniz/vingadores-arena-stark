<?php

namespace App\Shared\Cache;

/**
 * Registra, por request, o que aconteceu com o cache (HIT, MISS, STALE...).
 * Vira o header X-Cache, usado na demo e no benchmark. Registrado como "scoped".
 */
class CacheStatus
{
    /** @var array<string, string> */
    private array $entries = [];

    public function record(string $name, string $status): void
    {
        $this->entries[$name] = $status;
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->entries;
    }
}
