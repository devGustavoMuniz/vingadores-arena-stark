<?php

namespace App\Orders\Payments;

use App\Shared\Observability\CorrelationId;
use App\Shared\Resilience\CircuitBreaker;
use App\Shared\Resilience\CircuitOpenException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cliente HTTP do payment-service com as três camadas de resiliência:
 *
 *  1. TIMEOUT  — connect 1s / total 2s: nunca deixamos o usuário esperando um
 *                serviço travado (falácia "a latência é zero").
 *  2. RETRY    — até 2 novas tentativas com backoff exponencial + jitter, SÓ para
 *                falhas técnicas (conexão, 5xx). Seguro porque a chamada leva
 *                Idempotency-Key: repetir não cobra duas vezes.
 *  3. CIRCUIT BREAKER — depois de N falhas seguidas para de chamar por alguns
 *                segundos e falha na hora (ver App\Shared\Resilience\CircuitBreaker).
 */
class HttpPaymentGateway implements PaymentGateway
{
    public function __construct(
        private readonly CircuitBreaker $breaker,
        private readonly CorrelationId $correlationId,
    ) {}

    public function charge(string $idempotencyKey, string $orderId, int $amountCents, string $cardNumber): PaymentResult
    {
        $body = $this->call(fn () => $this->client()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('/payments', [
                'order_id' => $orderId,
                'amount_cents' => $amountCents,
                'card_number' => $cardNumber,
            ])
            ->throw()
            ->json());

        return new PaymentResult(
            paymentId: (string) $body['id'],
            approved: $body['status'] === 'approved',
            reason: $body['reason'] ?? null,
        );
    }

    public function refund(string $paymentId): void
    {
        $this->call(fn () => $this->client()->post("/payments/{$paymentId}/refund")->throw()->json());
    }

    private function call(\Closure $request): array
    {
        try {
            return $this->breaker->call($request, fn (Throwable $e) => $this->isTechnicalFailure($e));
        } catch (CircuitOpenException $e) {
            throw new PaymentUnavailableException('Pagamento temporariamente indisponível (circuito aberto).', true, $e);
        } catch (Throwable $e) {
            if ($this->isTechnicalFailure($e)) {
                throw new PaymentUnavailableException('Pagamento temporariamente indisponível.', false, $e);
            }
            throw $e;
        }
    }

    private function client(): PendingRequest
    {
        $config = config('services_internal.payment');

        return Http::baseUrl($config['url'])
            ->acceptJson()
            ->withHeaders([CorrelationId::HEADER => $this->correlationId->get()])
            ->connectTimeout($config['connect_timeout'])
            ->timeout($config['timeout'])
            ->retry(
                $config['retries'] + 1,
                fn (int $attempt) => (int) ($config['retry_base_ms'] * 2 ** ($attempt - 1) + random_int(0, 50)),
                fn (Throwable $e) => $this->isTechnicalFailure($e),
            );
    }

    /** Timeout, conexão recusada ou 5xx = falha técnica. 4xx = erro de contrato (não adianta repetir). */
    private function isTechnicalFailure(Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || ($e instanceof RequestException && $e->response->serverError());
    }
}
