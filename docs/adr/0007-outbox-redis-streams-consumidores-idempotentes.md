# 0007. Outbox transacional, Redis Streams como broker e consumidores idempotentes

- Status: aceito (substitui a publicação direta do ADR-0003, item 3)
- Data: 2026-12-07

## Contexto

Na Sprint 1 o evento era publicado no Redis Streams **dentro** da transação do pedido.
Isso permite dois erros: evento publicado de um pedido que depois deu rollback, ou
pedido salvo sem evento (Redis fora no momento do XADD).

## Decisão

- **Outbox:** o evento é gravado na tabela `outbox_messages` **na mesma transação**
  que muda o pedido (`App\Shared\Outbox\Outbox::record` recusa rodar fora de transação).
- **Relay** (`outbox:relay`, container próprio): lê as pendentes com
  `FOR UPDATE SKIP LOCKED` (vários relays não pegam a mesma linha), publica com `XADD`
  e marca `published_at`. Se o broker estiver fora, a mensagem fica e sai na próxima
  rodada, na ordem.
- **Broker: Redis Streams** (já é dependência; permitido pela disciplina). Cada
  consumidor é um **consumer group** — todos recebem todos os eventos.
- **Entrega "pelo menos uma vez":** o relay pode publicar duas vezes (caiu entre XADD e
  UPDATE) e o consumidor pode receber duas vezes (caiu antes do XACK). Por isso:
  - `XACK` só depois de processar; na subida, o consumidor relê os seus pendentes;
  - **idempotência no consumidor**:
    - notificações: `processed_messages (consumer, message_id)` UNIQUE, gravado **na
      mesma transação** que a notificação;
    - read model: script Lua com `SADD` do message_id + atualização, atômicos no Redis;
  - após 5 falhas, a mensagem vai para a **DLQ** (`stream:orders:dlq`) e não trava o fluxo.
- **Payload autocontido** (event-carried state transfer): o evento leva nome do evento,
  código do ingresso etc. Os consumidores não consultam o banco do Orders.

## Alternativas

- RabbitMQ/Kafka: mais recursos (roteamento, retenção), mas um serviço a mais para
  operar no Compose e na máquina de 8 GB. Redis Streams cobre consumer groups, ACK e
  pendentes, que é o que precisamos.
- CDC (Debezium) em vez de relay: infraestrutura pesada demais para o escopo.

## Consequências

- O mesmo evento processado 3 vezes gera 1 notificação (teste).
- Latência extra de até ~250ms entre o commit e a publicação (intervalo do relay).
- O stream é limitado a ~100 mil eventos (`MAXLEN ~`). O replay do read model cobre
  essa janela.
