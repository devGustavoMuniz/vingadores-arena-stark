# Visão de produto — Arena Stark

## Problema

Overselling (venda duplicada do mesmo ingresso) em cenários de alta
concorrência quando um evento popular abre vendas, além de sobrecarga do
banco de dados causada por consultas repetidas ao catálogo de eventos
(listagens, detalhes, disponibilidade).

## Para quem

- **Comprador final**: precisa de uma experiência de compra rápida e
  confiável, sem erro de "ingresso já vendido" depois de finalizar o
  checkout.
- **Organizador do evento / plataforma**: precisa evitar prejuízo com vendas
  duplicadas e evitar queda do sistema sob pico de acesso.

## Transação que atravessa contextos

Usuário solicita compra → Order Service aciona Inventory Service → Inventory
Service faz decremento atômico de estoque no Redis e cria reserva temporária
com TTL → Order Service aciona Payment Service → se aprovado, Order Service
persiste o pedido no banco e publica evento de confirmação (Redis Streams) →
Notification Service consome o evento e notifica o usuário → Inventory
Service confirma baixa definitiva do estoque.

Essa transação atravessa: aplicação (API) → cache/controle de concorrência
(Redis) → banco de dados (persistência) → fila assíncrona (Redis Streams) →
outro serviço consumidor.

## Como a transação ficou implementada (entrega final)

A transação virou uma **SAGA orquestrada** (ADR-0006):

1. O Inventory reserva no Redis, com Lua atômico e TTL.
2. O Orders cobra no **payment-service**, que tem banco próprio, via HTTP com
   timeout, retry e circuit breaker.
3. O Orders grava pedido, ingresso e evento numa transação local, com **outbox**.
4. O relay publica no **Redis Streams**.
5. O Notifications e o read model (**CQRS**) consomem de forma idempotente.

Cada passo tem uma compensação: liberar o estoque, cancelar o pedido, estornar o pagamento.

## Fora de escopo

- Pagamento real: o payment-service simula um gateway de cartão em modo de teste.
- Assentos marcados e múltiplos ingressos por pedido: cada reserva é de 1 ingresso.
- Deploy em nuvem e SonarCloud: documentados como próximos passos no README.
