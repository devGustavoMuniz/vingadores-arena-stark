# 0010. CQRS: read model de pedidos no Redis

- Status: aceito
- Data: 2026-12-07

## Contexto

"Minhas compras" e o painel de vendas precisam de dados de pedido, ingresso e evento,
que vêm de contextos diferentes. Ler direto das tabelas transacionais acopla as telas
ao modelo de escrita e compete com as compras no MySQL durante o pico.

## Decisão

- **Lado de escrita:** tabelas `orders`/`tickets` (MySQL), alteradas só pela SAGA.
- **Lado de leitura:** projeção no Redis, alimentada pelos eventos `order.confirmed`
  e `order.failed` (consumer group `order-history`):
  - `readmodel:user:{id}:orders` (hash) + `...:idx` (ZSET por data) → "Minhas compras";
  - `readmodel:event:{id}:sales` e `readmodel:stats` → painel de vendas.
- **Idempotente e atômica:** um script Lua faz `SADD` do message_id e aplica a mudança.
  Mensagem repetida não conta duas vezes.
- **Descartável:** `php artisan readmodel:rebuild` apaga tudo e reconstrói
  reprocessando o stream desde o início (replay).

## Consequências

- "Minhas compras" não faz nenhuma consulta ao MySQL (teste confirma 0 consultas).
- **Consistência eventual:** uma compra aparece no histórico ~0,3s depois (outbox →
  relay → projeção). A tela avisa isso.
- Com o Redis fora, o histórico fica indisponível, mas a página abre e avisa.
