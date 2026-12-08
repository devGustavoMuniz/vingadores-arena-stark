# Roteiro da vitrine (6 minutos)

> Quem apresenta é sorteado na hora: **todos** precisam conseguir fazer este roteiro.

| Tempo | O quê | Mostrar |
|---|---|---|
| 0:00–0:30 | **Problema** | Evento abre vendas e milhares disputam os mesmos ingressos: overselling + banco sobrecarregado |
| 0:30–1:30 | **Sem overselling** | `php artisan inventory:stress 2 --buyers=300`, depois `lua/reserve.lua` (10 linhas: o Redis executa atômico) |
| 1:30–2:30 | **Cache** | DevTools > Network em `/events`: `X-Cache: MISS → HIT`, `X-DB-Queries: 1 → 0`. Código: `SwrCache.php` (HIT / STALE / MISS com lock). Tabela de `docs/benchmark.md` |
| 2:30–4:00 | **Compra distribuída** | Comprar com cartão `...0002` (recusado): o ingresso volta ao estoque no painel. Comprar com `4242...`: notificação + "Minhas compras". Código: tabela de passos no topo de `PurchaseSaga.php` |
| 4:00–5:15 | **Caos ao vivo** | `docker compose stop payment`, pagar e ler a mensagem; 3 falhas abrem o circuito no painel; `start` e pagar de novo (mesma Idempotency-Key) |
| 5:15–6:00 | **Decisão e o que quebrou** | Ver abaixo |

## Uma decisão que tomamos e por quê

**Sessão no Redis com failover para o MySQL (ADR-0009).** Primeiro pusemos a sessão
direto no MySQL, para sobreviver à queda do Redis. O benchmark mostrou que isso
gerava 2 idas ao banco por request, mais do que a própria consulta do catálogo.
Com o banco a 5ms de distância, o ganho do cache sumia. Ficamos com o Redis no caminho
normal e o MySQL só na queda.

## O que quebrou no meio do caminho (escolha 1)

- **Inertia DevTools** gravava os props de cada request em disco (360 MB em poucas
  horas) e limitava o sistema a ~22 req/s. Achamos com um profiler (excimer). Sem ele:
  ~280 req/s.
- **Teste de stampede deu 6 cargas em vez de 1:** os processos filhos compartilhavam o
  socket Redis do pai. Bug real de concorrência, encontrado pelo teste.
- **Gateway "esquecia" o payment** depois de recriado: o nginx resolve o DNS uma vez só.
  Corrigido com `resolver` dinâmico.
- **O primeiro teste apagou o banco de desenvolvimento** (o env do container venceu o
  do phpunit). Hoje o `TestCase` se recusa a rodar fora do SQLite em memória.

## Rastreio de uma compra (se sobrar tempo)

Copiar o `X-Correlation-Id` da resposta (DevTools) e rodar:

```bash
docker compose logs | grep <id>
```

A saída mostra nginx → saga → payment-service → outbox → notificação.
