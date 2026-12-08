<?php

use App\Inventory\Exceptions\ReservationException;
use App\Inventory\Models\Event;
use App\Inventory\Reservations\RedisReservationStore;
use App\Inventory\Services\InventoryService;
use App\Models\User;
use App\Orders\Models\Order;
use App\Orders\Payments\PaymentGateway;
use App\Orders\Saga\PurchaseFailed;
use App\Orders\Saga\PurchaseSaga;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\FakePaymentGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::flushdb();
    $this->payments = new FakePaymentGateway;
    $this->app->instance(PaymentGateway::class, $this->payments);

    $this->inventory = app(InventoryService::class);
    $this->user = User::factory()->create();
    $this->event = Event::factory()->create(['available_tickets' => 10, 'price' => 280.00, 'status' => 'active']);
    $this->token = $this->inventory->reserve($this->event->id, $this->user->id)->token;
    $this->saga = app(PurchaseSaga::class);
});

function outboxTypes(): array
{
    return DB::table('outbox_messages')->orderBy('id')->pluck('type')->all();
}

it('caminho feliz: cobra, emite ingresso, confirma e grava o evento no outbox na mesma transação', function () {
    $order = $this->saga->execute($this->token, $this->user->id, '4242424242424242');

    expect($order->status)->toBe('confirmed')
        ->and($order->ticket_id)->not->toBeNull()
        ->and($order->payment_id)->toBe('pay-1')
        ->and($this->payments->charges[0])->toMatchArray(['key' => $order->uuid, 'cents' => 28000])
        ->and($this->event->fresh()->available_tickets)->toBe(9)
        ->and($this->inventory->getAvailableStock($this->event->id))->toBe(9)
        ->and(app(RedisReservationStore::class)->held($this->event->id))->toBe(0)
        ->and(outboxTypes())->toBe(['order.confirmed']);
});

it('cartão recusado: compensa — pedido failed, ingresso volta ao estoque, evento order.failed', function () {
    $this->payments->mode = 'decline';

    expect(fn () => $this->saga->execute($this->token, $this->user->id, '4000000000000002'))
        ->toThrow(PurchaseFailed::class, 'Pagamento recusado (cartão recusado)');

    $order = Order::firstWhere('reservation_token', $this->token);
    expect($order->status)->toBe('failed')
        ->and($order->failure_reason)->toBe('payment_declined')
        ->and($order->ticket_id)->toBeNull()
        ->and($this->inventory->getAvailableStock($this->event->id))->toBe(10)
        ->and($this->event->fresh()->available_tickets)->toBe(10)
        ->and(outboxTypes())->toBe(['order.failed']);
});

it('payment fora: NÃO compensa; reserva continua válida e a nova tentativa usa a MESMA idempotency key', function () {
    $this->payments->mode = 'unavailable';

    try {
        $this->saga->execute($this->token, $this->user->id, '4242424242424242');
        $this->fail('deveria falhar');
    } catch (PurchaseFailed $e) {
        expect($e->canRetry())->toBeTrue()
            ->and($e->getMessage())->toContain('reserva continua garantida');
    }

    expect(Order::firstWhere('reservation_token', $this->token)->status)->toBe('pending')
        ->and($this->inventory->getAvailableStock($this->event->id))->toBe(9) // segue reservado
        ->and(outboxTypes())->toBe([]);

    // payment volta: usuário tenta de novo
    $this->payments->mode = 'approve';
    $order = $this->saga->execute($this->token, $this->user->id, '4242424242424242');

    expect($order->status)->toBe('confirmed')
        ->and(Order::count())->toBe(1)
        ->and($this->payments->charges[0]['key'])->toBe($order->uuid);
});

it('falha DEPOIS de cobrar (MySQL recusa a venda): estorna, cancela e libera — compensação completa', function () {
    // Redis e MySQL divergem: o MySQL não tem mais ingresso (última linha de defesa)
    $this->event->forceFill(['available_tickets' => 0])->saveQuietly();

    expect(fn () => $this->saga->execute($this->token, $this->user->id, '4242424242424242'))
        ->toThrow(PurchaseFailed::class, 'estornado');

    expect($this->payments->refunds)->toBe(['pay-1'])
        ->and(Order::first()->status)->toBe('failed')
        ->and(Order::first()->failure_reason)->toBe('sale_not_recorded')
        ->and(DB::table('tickets')->count())->toBe(0)
        ->and(outboxTypes())->toBe(['order.failed']);
});

it('se o estorno também falhar, ele vai para o outbox e é refeito de forma assíncrona', function () {
    $this->event->forceFill(['available_tickets' => 0])->saveQuietly();
    $this->payments->refundFails = true;

    try {
        $this->saga->execute($this->token, $this->user->id, '4242424242424242');
    } catch (PurchaseFailed) {
    }

    expect(outboxTypes())->toBe(['payment.refund_requested', 'order.failed'])
        ->and(json_decode(DB::table('outbox_messages')->first()->payload, true)['payment_id'])->toBe('pay-1');
});

it('a mesma reserva não é comprada duas vezes (duplo clique)', function () {
    $this->saga->execute($this->token, $this->user->id, '4242424242424242');

    $this->saga->execute($this->token, $this->user->id, '4242424242424242');
})->throws(ReservationException::class);

it('o outbox só é gravado se a transação do pedido commitar', function () {
    // Se a gravação do pedido falhar, nenhum evento "fantasma" fica no outbox.
    Order::saving(function (Order $order) {
        if ($order->status === 'confirmed') {
            throw new RuntimeException('MySQL caiu no meio');
        }
    });

    try {
        $this->saga->execute($this->token, $this->user->id, '4242424242424242');
    } catch (PurchaseFailed) {
    }

    expect(outboxTypes())->not->toContain('order.confirmed')
        ->and(DB::table('tickets')->count())->toBe(0); // ticket do rollback também sumiu
});
