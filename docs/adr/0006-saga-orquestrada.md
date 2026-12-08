# 0006. SAGA orquestrada para a compra

- Status: aceito
- Data: 2026-12-07

## Contexto

A compra atravessa três "bancos" sem transação comum: Redis (reserva), payment-service
(Postgres próprio) e MySQL (pedido e ingresso). Não existe ROLLBACK entre eles. Cada
falha precisa de uma ação de desfazer explícita.

## Decisão

**SAGA orquestrada** pelo contexto Orders (`App\Orders\Saga\PurchaseSaga`):

| # | Passo | Compensação |
|---|---|---|
| 1 | `claim` da reserva (Redis) | `release` — devolve o ingresso |
| 2 | pedido `pending` (MySQL) | pedido `failed` + evento `order.failed` |
| 3 | cobrança (payment-service, `Idempotency-Key` = uuid do pedido) | `refund` (idempotente) |
| 4 | ingresso + pedido `confirmed` + outbox, **numa transação local** | — |
| 5 | `finalize` da reserva | — |

Três desfechos de falha, tratados de forma diferente:

- **Cartão recusado** (resultado de negócio) → compensa 2 e 1; o ingresso volta à venda na hora.
- **Payment indisponível** (falha técnica: timeout, 5xx, circuito aberto) → **não compensa**:
  `unclaim` devolve a reserva ao prazo original e o usuário tenta de novo. A nova
  tentativa reaproveita o mesmo pedido e, portanto, a mesma `Idempotency-Key`: nunca
  cobra duas vezes. Se ele desistir, o reaper libera o estoque e `orders:expire-pending`
  fecha o pedido.
- **Falha depois de cobrar** (ex.: MySQL recusa a venda) → compensa 3, 2 e 1 (estorna,
  cancela, libera). Se o estorno falhar, ele vai para o outbox
  (`payment.refund_requested`) e o consumidor `refunds` insiste até conseguir.

## Por que orquestrada e não coreografada

- O fluxo tem um ator natural (o pedido) e uma decisão síncrona que o usuário espera
  ver na tela ("aprovado" ou "recusado"). Na coreografia, a resposta viria por polling.
- Os passos e as compensações ficam **numa classe só**, lida de cima para baixo e
  testável com um dublê do pagamento (`tests/Feature/Orders/PurchaseSagaTest.php`).
- Custo aceito: o Orders conhece os outros participantes (acoplamento no orquestrador).
  Os efeitos colaterais posteriores (notificação, read model) continuam coreografados
  via eventos.

## Consequências

- Cada desfecho tem teste que **força a falha**: recusa, payment fora seguido de nova
  tentativa, falha após cobrança, falha do estorno e rollback sem evento fantasma.
- O pedido pode ficar `pending` por até 10 minutos se o payment cair. É um estado
  visível e tem dono (o job de expiração).
