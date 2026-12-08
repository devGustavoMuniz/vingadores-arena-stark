# Arena Stark

Tiqueteria (venda de ingressos) com foco em **desempenho via cache e Redis**:
estoque atômico sem overselling, catálogo em cache com stale-while-revalidate,
compra distribuída como SAGA, eventos por Redis Streams com outbox transacional e
degradação controlada quando uma dependência cai.

Trabalho de **GCC267 — Projeto Integrador I** (UFLA, 2026/2). Tema de aprofundamento:
**T09 — Cache e desempenho com Redis**.

[![CI](https://github.com/devGustavoMuniz/vingadores-arena-stark/actions/workflows/ci.yml/badge.svg)](https://github.com/devGustavoMuniz/vingadores-arena-stark/actions/workflows/ci.yml)

## Problema

Quando um evento popular abre vendas, milhares de pessoas disputam os mesmos
ingressos. Isso gera dois problemas:

- **Overselling:** vender o mesmo ingresso duas vezes.
- **Banco sobrecarregado:** consultas repetidas ao catálogo disputam o MySQL com as compras.

E num sistema distribuído qualquer peça pode cair no meio da compra.

## Arquitetura

```mermaid
flowchart LR
    U[Navegador] --> G["nginx<br/>API Gateway<br/>correlation-id"]
    G -->|"/*"| A["Monólito Laravel<br/>Inventory · Orders · Notifications"]
    G -->|"/api/payments/*"| P["payment-service<br/>(PHP puro)"]
    A -->|"HTTP<br/>timeout · retry · circuit breaker"| P
    A --> M[(MySQL<br/>pedidos · ingressos · outbox)]
    P --> PD[(Postgres<br/>pagamentos)]
    A <-->|"Lua atômico · cache SWR"| R[(Redis<br/>cache · estoque · reservas<br/>Streams · read model)]
    M -. outbox .-> RL[outbox-relay] -->|XADD| R
    R -->|consumer groups| N[notification-consumer]
    R --> H[order-history-projector<br/>read model CQRS]
    R --> RF[refund-consumer]
    S[scheduler<br/>reaper · recover · expire] --> R
```

| Padrão | Onde | ADR |
|---|---|---|
| Monólito modular com 3 contextos | `arena-stark/app/{Inventory,Orders,Notifications}` | [0001](docs/adr/0001-monolito-modular-contextos-dominio.md) |
| Cache-aside + stale-while-revalidate + lock anti-stampede | `app/Shared/Cache/SwrCache.php` | [0004](docs/adr/0004-cache-do-catalogo-swr.md) |
| Estoque e reservas atômicos (Lua) | `app/Inventory/Reservations/lua/*.lua` | [0005](docs/adr/0005-estoque-e-reservas-atomicas.md) |
| SAGA orquestrada com compensação | `app/Orders/Saga/PurchaseSaga.php` | [0006](docs/adr/0006-saga-orquestrada.md) |
| Outbox + Redis Streams + consumidor idempotente + DLQ | `app/Shared/Outbox`, `app/Shared/Messaging` | [0007](docs/adr/0007-outbox-redis-streams-consumidores-idempotentes.md) |
| Serviço extraído + Database per Service + API Gateway | `payment-service/`, `.docker/nginx` | [0008](docs/adr/0008-payment-service-database-per-service-gateway.md) |
| Timeout, retry, circuit breaker, modo degradado | `app/Shared/Resilience`, `app/Orders/Payments` | [0009](docs/adr/0009-resiliencia-e-degradacao.md) |
| CQRS (read model no Redis, replay) | `app/Orders/ReadModel` | [0010](docs/adr/0010-cqrs-read-model-no-redis.md) |
| Correlation-id ponta a ponta | `AssignCorrelationId`, nginx, payment-service | [0011](docs/adr/0011-correlation-id-e-logs.md) |

## Como rodar (do zero)

Pré-requisito: Docker com Compose v2. Cerca de 3 GB de RAM livres.

```bash
git clone https://github.com/devGustavoMuniz/vingadores-arena-stark.git
cd vingadores-arena-stark

# (opcional) portas do host — padrão 8000 (app), 3306, 6379, 5433
cp .env.example .env

docker compose up -d --build
```

A primeira subida leva alguns minutos. O container `app` instala as dependências,
gera a chave, roda migrations e seeders e compila o frontend sozinho. Os workers
esperam o `app` ficar saudável. Acompanhe com `docker compose logs -f app`.

Depois disso, acesse **http://localhost:8000**. O seeder cria dois perfis (senha `password`):

| Conta | Perfil | Acesso |
|---|---|---|
| `test@example.com` | admin (operação) | loja + `/painel` (cache, filas, circuito, botões de caos) |
| `cliente@example.com` | cliente | só a loja: o link do painel não aparece e `/painel` responde 403 |

Quem se cadastra pela tela de cadastro é sempre cliente.

| URL | O quê |
|---|---|
| `/events` | Catálogo (cache SWR + estoque ao vivo) |
| `/orders` | Minhas compras (read model CQRS) |
| `/painel` | Painel operacional (só admin): cache, estoque, filas, circuit breaker, botões de caos |
| `/api/catalog/events` | API JSON do catálogo (sem sessão) |
| `/api/payments/health` | payment-service via gateway |

Para comprar, use os cartões de teste: `4242 4242 4242 4242` aprova,
`4000 0000 0000 0002` é recusado e `4000 0000 0000 9995` é recusado por saldo insuficiente.

### Containers

| Serviço | Papel |
|---|---|
| `nginx` | API Gateway (única porta exposta para a aplicação) |
| `app` | Monólito Laravel (PHP-FPM) |
| `payment` + `payment-db` | payment-service e o banco Postgres dele |
| `mysql` | Banco do monólito |
| `redis` | Cache, estoque, reservas, broker (Streams), read model |
| `outbox-relay` | Publica o outbox no Redis Streams |
| `notification-consumer` | Consumidor idempotente de notificações |
| `order-history-projector` | Projeção do read model (CQRS) |
| `refund-consumer` | Estornos assíncronos (compensação) |
| `scheduler` | Reaper de reservas, reconciliação do Redis, expiração de pedidos |

## Testes

```bash
docker compose exec app php artisan test        # monólito: unit, integração, feature
docker compose exec app vendor/bin/pint --test  # lint PHP
docker compose exec app npm run lint            # lint front
cd payment-service && composer install && vendor/bin/phpunit
```

Destaques:

- `tests/Integration/Inventory/InventoryServiceTest.php`: **200 processos reais**
  disputam 50 ingressos e exatamente 50 conseguem.
- `tests/Feature/Inventory/CatalogCacheTest.php`: 20 processos com o cache frio
  geram 1 carga no banco (lock anti-stampede); SWR; MySQL fora.
- `tests/Feature/Orders/PurchaseSagaTest.php`: cada falha da SAGA é forçada e a
  compensação é verificada.
- `tests/Feature/Orders/HttpPaymentGatewayTest.php`: retry, timeout, circuit
  breaker e **teste de contrato** contra o `openapi.yaml`.
- `tests/Integration/Shared/MessagingTest.php`: outbox, idempotência, DLQ e replay
  do read model.
- `tests/Feature/Inventory/RedisOutageTest.php`: compra com o Redis fora e
  reconciliação na volta.

## Comandos úteis (demo)

```bash
# 300 compradores simultâneos contra o estoque de um evento (prova de não-overselling)
docker compose exec app php artisan inventory:stress 1 --buyers=300

# Benchmark de cache (k6): ver docs/benchmark.md
docker compose --profile bench run --rm k6 run /bench/catalog.js

# Reconstruir o read model reprocessando o stream (replay)
docker compose exec app php artisan readmodel:rebuild

# Reconstruir o estoque do Redis a partir do MySQL
docker compose exec app php artisan inventory:reconcile

# Esvaziar o cache do catálogo (a próxima visita a /events é MISS; a seguinte, HIT)
docker compose exec app php artisan catalog:forget

# Seguir uma compra por todos os serviços
docker compose logs | grep <X-Correlation-Id>
```

## Documentação

- [Visão de produto](docs/visao-produto.md) · [Equipe](docs/equipe.md)
- [Benchmark de cache](docs/benchmark.md)
- [ADRs](docs/adr/) (0000 a 0011)
- [Contrato do payment-service (OpenAPI)](payment-service/openapi.yaml)

## Próximos passos (fora do escopo desta entrega)

- **Deploy** em camada gratuita. O Compose já é a unidade de implantação; segredos
  passariam para variáveis do provedor.
- **SonarCloud** no CI (precisa da organização e do token da turma).
- Extrair Inventory como segundo serviço, com o Redis como dono do estoque.
- Métricas no padrão OpenTelemetry. Hoje: logs com correlation-id, `Server-Timing` e o painel.

## Licença

[MIT](LICENSE)
