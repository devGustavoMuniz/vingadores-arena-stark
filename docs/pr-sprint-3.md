# Sprint 2 + 3: arquitetura distribuída, cache com Redis e resiliência

## Resumo

Leva o Arena Stark do monólito da Sprint 1 até a arquitetura-alvo da disciplina:
SAGA com compensação, outbox, consumidores idempotentes, CQRS, serviço extraído com
banco próprio, gateway, circuit breaker, correlation-id e modo degradado. O tema da
equipe (T09, **cache e desempenho com Redis**) foi aprofundado com medição.

## Checklist da rubrica (slide 16)

| Item | Onde | Prova (teste / demo) |
|---|---|---|
| ≥3 contextos delimitados | `app/Inventory`, `app/Orders`, `app/Notifications` | ADR-0001 |
| ≥2 serviços implantáveis sozinhos | monólito + `payment-service/` (Dockerfile próprio) | `docker compose stop payment` |
| Database per Service | MySQL (monólito) · Postgres (`payment-db`) | ADR-0008 |
| Message broker no ar | Redis Streams + consumer groups | painel: stream, lag, DLQ |
| API Gateway / BFF | nginx (`/api/payments/*`, correlation-id, DNS dinâmico) | `/api/payments/health` |
| 1 SAGA completa com compensação | `Orders/Saga/PurchaseSaga.php` | `PurchaseSagaTest` (5 falhas forçadas) |
| 1 read model CQRS | `Orders/ReadModel/OrderHistory.php` + `readmodel:rebuild` | `MessagingTest` (0 consultas ao MySQL, replay) |
| Outbox transacional | `Shared/Outbox` + container `outbox-relay` | `MessagingTest`, `PurchaseSagaTest` |
| Consumidor idempotente | `processed_messages` + Lua `SADD` | mesma mensagem 3x → 1 notificação |
| Timeout, retry e Circuit Breaker | `Orders/Payments/HttpPaymentGateway`, `Shared/Resilience` | `HttpPaymentGatewayTest` |
| Pipeline de CI verde | `.github/workflows/ci.yml` (monólito, payment-service, compose) | Actions |
| ADRs versionados | `docs/adr/0000` a `0011` | — |
| Correlation-id em todo log | nginx → app → payment → outbox → consumidores | ADR-0011 |
| README que sobe do zero | `docker compose up -d --build` | README |

## Tema T09: cache e desempenho

- Correção dos bugs de cache da Sprint 1 (estoque exibido ≠ estoque reservado,
  chave ausente negava venda, reserva expirada vazava estoque).
- Stale-while-revalidate próprio com lock anti-stampede. Com 20 processos e o cache
  frio, só 1 carga vai ao banco; sem o lock, são 20.
- Estoque atômico em Lua. Com 200 processos reais disputando 50 ingressos, exatamente
  50 conseguem (`inventory:stress`).
- Benchmark com k6 e toxiproxy: ver `docs/benchmark.md`.

## Como testar

```bash
docker compose up -d --build
docker compose exec app php artisan test
cd payment-service && composer install && vendor/bin/phpunit
```

Roteiros: `docs/roteiro-caos.md` e `docs/roteiro-vitrine.md`.

## Decisões registradas

ADRs 0004 a 0011, cada um com contexto, alternativas e consequências.
