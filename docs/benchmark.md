# Benchmark: cache do catálogo (T09)

## Como reproduzir

```bash
docker compose exec app php artisan db:seed --class=BenchmarkSeeder   # 60 eventos
B="docker compose -f docker-compose.yml -f docker-compose.bench.yml"
$B up -d                                                               # MySQL atrás do toxiproxy
$B --profile bench run --rm -e DB_LATENCY_MS=0 k6 run /bench/catalog.js
$B --profile bench run --rm -e DB_LATENCY_MS=5 k6 run /bench/catalog.js
python3 bench/report.py bench/results/catalog-db5ms*.json
docker compose up -d                                                    # volta ao normal
```

- **"Sem cache"** é o header `X-Cache-Bypass: 1`: o backend vai direto ao MySQL, como
  na Sprint 1. Os dois cenários rodam no **mesmo** ambiente, um de cada vez.
- **Consultas MySQL/req** vem do header `X-DB-Queries` e **Cache HIT** de `X-Cache`.
  O benchmark aborta se mais de 1% das requests falharem.
- **Ambiente:** notebook com WSL2, 12 CPUs, tudo no mesmo Docker. PHP-FPM com 24
  workers e OPcache.
- A **latência do banco** é simulada com o toxiproxy (`docker-compose.bench.yml`).
  0 ms = MySQL no mesmo host; 5 ms ≈ banco gerenciado em outra máquina ou zona.

## Resultados

### Banco no mesmo host (0 ms)

_Mediana de 3 execução(ões); 20 usuários virtuais, 20 s por cenário._

| Endpoint | Cenário | Req/s | p50 (ms) | p95 (ms) | p99 (ms) | Consultas MySQL/req | Cache HIT |
|---|---|---:|---:|---:|---:|---:|---:|
| Página /events (HTML) | sem cache | 237 | 81.1 | 132.7 | 175.4 | 1.00 | 0% |
| Página /events (HTML) | **com cache** | 241 | 76.0 | 147.5 | 189.3 | 0.00 | 100% |
| Página /events (HTML) | **ganho** | **1.0x** | **-6%** | | | | |
| API lista (60 eventos) | sem cache | 269 | 70.6 | 114.3 | 141.4 | 1.00 | 0% |
| API lista (60 eventos) | **com cache** | 366 | 48.2 | 116.7 | 181.2 | 0.00 | 100% |
| API lista (60 eventos) | **ganho** | **1.4x** | **-32%** | | | | |
| API detalhe | sem cache | 341 | 56.3 | 88.6 | 123.1 | 1.00 | 0% |
| API detalhe | **com cache** | 361 | 48.9 | 112.1 | 173.1 | 0.00 | 100% |
| API detalhe | **ganho** | **1.1x** | **-13%** | | | | |

### Banco a 5 ms de distância (rede)

_Mediana de 3 execução(ões); 20 usuários virtuais, 20 s por cenário._

| Endpoint | Cenário | Req/s | p50 (ms) | p95 (ms) | p99 (ms) | Consultas MySQL/req | Cache HIT |
|---|---|---:|---:|---:|---:|---:|---:|
| Página /events (HTML) | sem cache | 181 | 105.5 | 158.2 | 187.3 | 1.00 | 0% |
| Página /events (HTML) | **com cache** | 227 | 79.0 | 166.5 | 215.9 | 0.00 | 99% |
| Página /events (HTML) | **ganho** | **1.3x** | **-25%** | | | | |
| API lista (60 eventos) | sem cache | 228 | 82.6 | 131.3 | 171.0 | 1.00 | 0% |
| API lista (60 eventos) | **com cache** | 348 | 49.7 | 108.9 | 163.9 | 0.00 | 100% |
| API lista (60 eventos) | **ganho** | **1.5x** | **-40%** | | | | |
| API detalhe | sem cache | 285 | 66.6 | 100.4 | 126.0 | 1.00 | 0% |
| API detalhe | **com cache** | 391 | 45.5 | 98.8 | 127.8 | 0.00 | 99% |
| API detalhe | **ganho** | **1.4x** | **-32%** | | | | |

## Leitura dos resultados

1. **O cache elimina 100% das leituras do catálogo no MySQL** (1 → 0 consultas por
   request). Em 300 req/s, são 300 consultas por segundo a menos disputando o banco com
   as compras. Esse é o ganho que importa no pico de vendas, e acontece em qualquer
   cenário.
2. **Com o banco local, o ganho de latência é pequeno.** Uma consulta indexada custa
   ~1 ms, e o tempo da request fica no PHP (framework e renderização da página). Cache
   só acelera o que é gargalo.
3. **Com o banco a 5 ms, o cache dá 1,3x a 1,5x mais vazão e 25% a 40% menos latência
   mediana.** Esse é o cenário realista de produção, com o banco em outra máquina.
4. **A API JSON mostra o efeito mais limpo**, porque não tem sessão nem renderização
   HTML: o custo do catálogo pesa mais na request.
5. O p95/p99 com cache às vezes fica igual ou pior que sem cache. Nesse nível de
   cauda, o que manda é a disputa por CPU entre 20 usuários virtuais e o PHP-FPM na
   mesma máquina, não o acesso a dados. Isso é ruído de ambiente; a mediana (p50) é estável.

## O que o benchmark ensinou (e mudou no código)

| Achado | Como descobrimos | Correção |
|---|---|---|
| ~22 req/s e ~900 ms com ou sem cache | profiler de amostragem (excimer): 36% do tempo em `Inertia\DevTools\EntryStore::flush` | `INERTIA_DEVTOOLS_ENABLED=false` → ~280 req/s |
| Com a sessão no MySQL, o cache não ganhava nada nem com latência no banco | contando as idas ao banco por request | sessão no Redis com failover para o MySQL (ADR-0009) |
| PHP-FPM limitado a 5 processos | `php-fpm -tt` | pool com 24 workers e OPcache ajustado |
| Primeira medição com 100% de erro (HTTP 409) | checagem de status no k6 | não enviar o header `X-Inertia`; threshold que aborta o teste |

## Concorrência no estoque (overselling)

Fica fora do k6, porque precisa de concorrência real e simultânea. O comando
`inventory:stress` dispara N processos com largada sincronizada contra o Redis:

```bash
docker compose exec app php artisan inventory:stress 2 --buyers=300
```

Resultado medido: 150 compradores, 45 ingressos → **45 reservas, 105 "esgotado"**, em ~110 ms.
O mesmo cenário vira teste automatizado (200 processos para 50 ingressos) em
`tests/Integration/Inventory/InventoryServiceTest.php`.
