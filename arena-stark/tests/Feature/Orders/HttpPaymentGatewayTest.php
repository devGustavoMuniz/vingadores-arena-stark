<?php

use App\Orders\Payments\PaymentGateway;
use App\Orders\Payments\PaymentUnavailableException;
use App\Shared\Observability\CorrelationId;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    Redis::flushdb();
    config([
        'services_internal.payment.url' => 'http://payment.test',
        'services_internal.payment.retry_base_ms' => 1,
    ]);
    $this->gateway = app(PaymentGateway::class);
});

function approvedPayment(array $overrides = []): array
{
    return $overrides + [
        'id' => '0b6f6f3e-6c47-4f43-9b5d-111111111111',
        'idempotency_key' => 'order-1',
        'order_id' => 'order-1',
        'amount_cents' => 1000,
        'status' => 'approved',
        'reason' => null,
        'card_last4' => '4242',
        'correlation_id' => 'cid',
        'created_at' => '2026-12-07T10:00:00+00:00',
        'refunded_at' => null,
    ];
}

it('envia Idempotency-Key e X-Correlation-Id e interpreta aprovado/recusado', function () {
    app(CorrelationId::class)->set('cid-abc-123');
    Http::fake([
        'payment.test/payments' => Http::sequence()
            ->push(approvedPayment(), 201)
            ->push(approvedPayment(['status' => 'declined', 'reason' => 'card_declined']), 201),
    ]);

    $ok = $this->gateway->charge('order-1', 'order-1', 1000, '4242');
    $no = $this->gateway->charge('order-2', 'order-2', 1000, '0002');

    expect($ok->approved)->toBeTrue()
        ->and($no->approved)->toBeFalse()
        ->and($no->reasonLabel())->toBe('cartão recusado');

    Http::assertSent(fn (Request $r) => $r->header('Idempotency-Key')[0] === 'order-1'
        && $r->header('X-Correlation-Id')[0] === 'cid-abc-123');
});

it('retry: 503 seguido de sucesso resolve sem o usuário perceber', function () {
    Http::fake([
        'payment.test/payments' => Http::sequence()
            ->push(['error' => 'service_unavailable'], 503)
            ->push(approvedPayment(), 201),
    ]);

    expect($this->gateway->charge('k', 'o', 1000, '4242')->approved)->toBeTrue();
    Http::assertSentCount(2);
});

it('timeout em todas as tentativas vira PaymentUnavailable (falha técnica)', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

    $this->gateway->charge('k', 'o', 1000, '4242');
})->throws(PaymentUnavailableException::class);

it('4xx não é repetido (erro de contrato, repetir não ajuda) e não abre o circuito', function () {
    Http::fake(['payment.test/payments' => Http::response(['error' => 'invalid_payload'], 422)]);

    expect(fn () => $this->gateway->charge('k', 'o', 0, '4242'))->toThrow(Exception::class);
    Http::assertSentCount(1);
    expect((int) Redis::get('circuit:payment:failures'))->toBe(0);
});

it('circuit breaker: após 3 falhas abre e passa a falhar NA HORA, sem chamar o serviço', function () {
    Http::fake(['payment.test/*' => Http::response(['error' => 'x'], 503)]);

    foreach (range(1, 3) as $_) {
        try {
            $this->gateway->charge('k', 'o', 1000, '4242');
        } catch (PaymentUnavailableException) {
        }
    }
    $callsBefore = count(Http::recorded());

    try {
        $this->gateway->charge('k', 'o', 1000, '4242');
        $this->fail('deveria falhar');
    } catch (PaymentUnavailableException $e) {
        expect($e->circuitOpen)->toBeTrue();
    }

    expect(count(Http::recorded()))->toBe($callsBefore); // nenhuma chamada nova
});

it('circuit breaker: depois do tempo aberto, 1 chamada de teste com sucesso fecha o circuito', function () {
    Http::fake(['payment.test/*' => Http::sequence()
        ->push([], 503)->push([], 503)->push([], 503)
        ->push([], 503)->push([], 503)->push([], 503)
        ->push([], 503)->push([], 503)->push([], 503)
        ->push(approvedPayment(), 201)]);

    foreach (range(1, 3) as $_) {
        try {
            $this->gateway->charge('k', 'o', 1000, '4242');
        } catch (PaymentUnavailableException) {
        }
    }

    $this->travel(config('services_internal.payment.breaker.open_seconds') + 1)->seconds();

    expect($this->gateway->charge('k', 'o', 1000, '4242')->approved)->toBeTrue()
        ->and(Redis::get('circuit:payment:open_until'))->toBeNull();
});

it('contrato: o cliente segue o openapi.yaml do payment-service', function () {
    $path = collect([base_path('../payment-service/openapi.yaml'), '/contracts/payment-service.openapi.yaml'])
        ->first(fn ($p) => is_file($p));
    expect($path)->not->toBeNull('openapi.yaml do payment-service não encontrado');

    $spec = Yaml::parseFile($path);
    $charge = $spec['paths']['/payments']['post'];
    $requiredBody = $spec['components']['schemas']['ChargeRequest']['required'];
    $requiredHeaders = collect($charge['parameters'])
        ->map(fn ($p) => isset($p['$ref']) ? $spec['components']['parameters'][basename($p['$ref'])] : $p)
        ->where('required', true)->pluck('name')->all();
    $paymentSchema = $spec['components']['schemas']['Payment'];

    // resposta de exemplo montada SÓ com o que o contrato garante
    $response = array_intersect_key(approvedPayment(), array_flip($paymentSchema['required']));
    Http::fake(['payment.test/payments' => Http::response($response, 201)]);

    $this->gateway->charge('order-1', 'order-1', 1000, '4242');

    Http::assertSent(function (Request $r) use ($requiredBody, $requiredHeaders) {
        foreach ($requiredBody as $field) {
            expect($r->data())->toHaveKey($field);
        }
        foreach ($requiredHeaders as $header) {
            expect($r->hasHeader($header))->toBeTrue("header obrigatório {$header} ausente");
        }

        return $r->method() === 'POST' && str_ends_with($r->url(), '/payments');
    });

    expect($paymentSchema['properties']['status']['enum'])->toContain('approved', 'declined')
        ->and(array_map('strval', array_keys($charge['responses'])))->toContain('201', '200', '503');
});
