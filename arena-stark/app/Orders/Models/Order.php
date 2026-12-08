<?php

namespace App\Orders\Models;

use App\Inventory\Models\Event;
use App\Inventory\Models\Ticket;
use App\Models\User;
use Database\Factories\Orders\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    use HasFactory;

    /** Factories ficam em Database\Factories\<Contexto>, fora da convenção App\Models. */
    protected static function newFactory(): OrderFactory
    {
        return OrderFactory::new();
    }

    protected $table = 'orders';

    protected $fillable = [
        'uuid',
        'user_id',
        'event_id',
        'ticket_id',
        'status',
        'amount',
        'reservation_token',
        'payment_id',
        'failure_reason',
        'expires_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'expires_at' => 'datetime',
    ];

    /**
     * Status: pending (pagando) -> confirmed | failed. Ver App\Orders\Saga\PurchaseSaga.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }
}
