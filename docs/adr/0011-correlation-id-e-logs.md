# 0011. Correlation-id ponta a ponta e logs estruturados

- Status: aceito
- Data: 2026-12-07

## Contexto

Uma compra passa por nginx, monólito, payment-service, outbox, relay e três
consumidores, em processos e containers diferentes. Sem um identificador comum,
investigar uma falha exige adivinhar pelos horários.

## Decisão

- O **nginx** reaproveita o `X-Correlation-Id` do cliente ou gera um (`$request_id`).
  Ele aparece no access log (`cid=`) e é repassado ao destino.
- O **monólito** (`AssignCorrelationId`, primeiro middleware) coloca o id em
  `Log::shareContext`: todo log da request sai com `correlation_id`. O id volta no
  header da resposta.
- O **cliente HTTP** do payment envia o header. O payment-service loga em JSON com o
  mesmo id.
- O **outbox** grava o id junto do evento, e o **relay** e os **consumidores**
  restauram o id no contexto de log ao processar cada mensagem.

## Consequências

- `docker compose logs | grep <id>` mostra a jornada completa de uma compra, do
  gateway à notificação (demonstrado no roteiro da vitrine).
- Jobs em lote (ex.: `orders:expire-pending`) usam um id por execução.
