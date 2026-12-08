<?php

namespace App\Inventory\Models;

use App\Inventory\Services\CatalogService;
use Database\Factories\Inventory\EventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    use HasFactory;

    /** Factories ficam em Database\Factories\<Contexto>, fora da convenção App\Models. */
    protected static function newFactory(): EventFactory
    {
        return EventFactory::new();
    }

    protected $table = 'events';

    protected $fillable = [
        'name',
        'description',
        'venue',
        'starts_at',
        'total_tickets',
        'available_tickets',
        'price',
        'status',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'price' => 'decimal:2',
        'total_tickets' => 'integer',
        'available_tickets' => 'integer',
    ];

    /**
     * Invalidação do cache do catálogo: qualquer escrita via Eloquent no evento
     * descarta as entradas em cache. (A venda decrementa available_tickets via
     * query builder e não dispara isto — o estoque não fica no cache, vem ao vivo do Redis.)
     */
    protected static function booted(): void
    {
        $forget = fn (Event $event) => app(CatalogService::class)->forget($event->id);

        static::saved($forget);
        static::deleted($forget);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function isAvailable(): bool
    {
        return $this->status === 'active' && $this->available_tickets > 0;
    }
}
