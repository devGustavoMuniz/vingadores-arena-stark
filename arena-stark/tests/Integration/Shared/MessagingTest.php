<?php

use App\Models\User;
use App\Notifications\Handlers\OrderNotificationHandler;
use App\Orders\ReadModel\OrderHistory;
use App\Shared\Messaging\MessageHandler;
use App\Shared\Messaging\StreamConsumer;
use App\Shared\Messaging\StreamMessage;
use App\Shared\Outbox\Outbox;
use App\Shared\Outbox\OutboxRelay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::flushdb();
    $this->user = User::factory()->create();
});

function orderPayload(int $userId, string $status = 'confirmed', string $orderId = 'order-1'): array
{
    return [
        'order_id' => $orderId,
        'user_id' => $userId,
        'status' => $status,
        'failure_reason' => $status === 'failed' ? 'payment_declined' : null,
        'amount_cents' => 28000,
        'ticket_code' => 'ABC123',
        'event' => ['id' => 7, 'name' => 'Show', 'venue' => 'Arena', 'starts_at' => '2027-01-01T20:00:00+00:00'],
        'created_at' => '2026-12-07T10:00:00+00:00',
        'updated_at' => '2026-12-07T10:00:05+00:00',
    ];
}

function recordAndRelay(string $type, array $payload): string
{
    $id = DB::transaction(fn () => app(Outbox::class)->record($type, 'order', $payload['order_id'] ?? 'x', $payload));
    app(OutboxRelay::class)->relayBatch();

    return $id;
}

it('outbox recusa gravar fora de transação', function () {
    // RefreshDatabase já envolve o teste numa transação; simulamos "fora" com mock parcial.
    DB::partialMock()->shouldReceive('transactionLevel')->andReturn(0);

    app(Outbox::class)->record('x', 'order', '1', []);
})->throws(LogicException::class);

it('relay publica no stream e marca published_at', function () {
    recordAndRelay('order.confirmed', orderPayload($this->user->id));

    $entries = Redis::xrange(Outbox::ORDERS_STREAM, '-', '+');
    $fields = array_values($entries)[0];

    expect($entries)->toHaveCount(1)
        ->and($fields['type'])->toBe('order.confirmed')
        ->and(json_decode($fields['payload'], true)['ticket_code'])->toBe('ABC123')
        ->and(DB::table('outbox_messages')->whereNull('published_at')->count())->toBe(0);
});

it('relay com broker fora: mensagem fica no outbox e sai na próxima rodada', function () {
    DB::transaction(fn () => app(Outbox::class)->record('order.confirmed', 'order', 'o', orderPayload($this->user->id)));
    Redis::shouldReceive('xadd')->once()->andThrow(new RedisException('Connection refused'));

    expect(app(OutboxRelay::class)->relayBatch())->toBe(0)
        ->and(DB::table('outbox_messages')->whereNull('published_at')->value('last_error'))->toContain('refused');
});

it('relay que perde o MySQL no meio da transação descarta a conexão e não fica preso', function () {
    // Reproduz o caso real: MySQL cai durante a transação do relay, o rollback falha
    // e a conexão fica com uma transação "aberta" que nunca fecha.
    app()->instance(OutboxRelay::class, new class extends OutboxRelay
    {
        public function relayBatch(int $limit = 100): int
        {
            DB::beginTransaction();

            throw new RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });

    // Conexão descartável: o purge do relay não pode apagar o SQLite em memória
    // que os outros testes usam.
    $original = DB::getDefaultConnection();
    config(['database.connections.relay_scratch' => config("database.connections.{$original}")]);
    DB::setDefaultConnection('relay_scratch');
    $stuck = DB::connection();

    try {
        $this->artisan('outbox:relay', ['--error-sleep' => 0])->assertSuccessful();

        // conexão nova, sem transação pendurada: a próxima rodada consegue abrir a sua
        expect(DB::connection())->not->toBe($stuck)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        DB::purge('relay_scratch');
        DB::setDefaultConnection($original);
    }
});

it('consumidor de notificação é idempotente: a mesma mensagem 3x gera 1 notificação', function () {
    recordAndRelay('order.confirmed', orderPayload($this->user->id));
    $message = StreamMessage::fromFields('1-0', array_values(Redis::xrange(Outbox::ORDERS_STREAM, '-', '+'))[0]);
    $handler = app(OrderNotificationHandler::class);

    $handler->handle($message);
    $handler->handle($message); // relay republicou
    $handler->handle($message); // consumidor caiu antes do XACK

    expect(DB::table('user_notifications')->where('user_id', $this->user->id)->count())->toBe(1)
        ->and(DB::table('user_notifications')->value('body'))->toContain('ABC123');
});

it('consumer group entrega, faz XACK e não reentrega', function () {
    recordAndRelay('order.confirmed', orderPayload($this->user->id));
    $consumer = app(StreamConsumer::class);
    $handler = app(OrderNotificationHandler::class);

    expect($consumer->poll($handler, 'c1'))->toBe(1)
        ->and($consumer->poll($handler, 'c1'))->toBe(0)
        ->and(Redis::xpending(Outbox::ORDERS_STREAM, 'notifications')[0])->toBe(0);
});

it('mensagem que falha sempre vai para a DLQ depois de 5 tentativas', function () {
    recordAndRelay('order.confirmed', orderPayload($this->user->id));
    $handler = new class implements MessageHandler
    {
        public function group(): string
        {
            return 'quebrado';
        }

        public function stream(): string
        {
            return Outbox::ORDERS_STREAM;
        }

        public function handle(StreamMessage $message): void
        {
            throw new RuntimeException('bug no consumidor');
        }
    };

    foreach (range(1, StreamConsumer::MAX_ATTEMPTS) as $_) {
        app(StreamConsumer::class)->poll($handler, 'c1');
    }

    expect(Redis::xlen(Outbox::ORDERS_STREAM.':dlq'))->toBe(1)
        ->and(Redis::xpending(Outbox::ORDERS_STREAM, 'quebrado')[0])->toBe(0);
});

it('read model (CQRS): projeção idempotente e consultas sem MySQL', function () {
    recordAndRelay('order.confirmed', orderPayload($this->user->id, 'confirmed', 'o-1'));
    recordAndRelay('order.failed', orderPayload($this->user->id, 'failed', 'o-2'));
    $consumer = app(StreamConsumer::class);
    $history = app(OrderHistory::class);

    $consumer->poll($history, 'p1');
    // reprocessar a mesma mensagem não conta duas vezes
    $history->handle(StreamMessage::fromFields('x', array_values(Redis::xrange(Outbox::ORDERS_STREAM, '-', '+'))[0]));

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    expect($history->forUser($this->user->id))->toHaveCount(2)
        ->and($history->salesByEvent([7])[7])->toBe(['sold' => 1, 'revenue_cents' => 28000, 'failed' => 1])
        ->and($history->stats())->toBe(['confirmed' => 1, 'failed' => 1, 'revenue_cents' => 28000])
        ->and($queries)->toBe(0);
});

it('read model pode ser apagado e reconstruído pelo replay do stream', function () {
    recordAndRelay('order.confirmed', orderPayload($this->user->id, 'confirmed', 'o-1'));
    recordAndRelay('order.confirmed', orderPayload($this->user->id, 'confirmed', 'o-2'));
    app(StreamConsumer::class)->poll(app(OrderHistory::class), 'p1');

    Artisan::call('readmodel:rebuild');

    expect(app(OrderHistory::class)->stats()['confirmed'])->toBe(2)
        ->and(app(OrderHistory::class)->forUser($this->user->id))->toHaveCount(2);
});
