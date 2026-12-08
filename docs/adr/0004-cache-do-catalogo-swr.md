# 0004. Cache do catálogo com stale-while-revalidate e lock anti-stampede

- Status: aceito
- Data: 2026-12-07

## Contexto

O catálogo (listagem e detalhe de eventos) é a parte mais lida do sistema e muda
raramente. Na Sprint 1 ele era lido do MySQL a cada request e o estoque exibido
vinha de `Cache::remember`, numa chave **diferente** da usada na reserva — a tela
mostrava estoque desatualizado por até 5 minutos.

Três riscos clássicos de cache precisavam de resposta:

1. **Dado desatualizado** — quanto tempo aceitamos mostrar um valor velho?
2. **Cache stampede** — quando a chave expira sob carga, N requests vão ao banco ao mesmo tempo.
3. **Dependência do cache** — se o Redis cair, a página não pode cair junto.

## Decisão

- **Separar o que é estático do que é volátil.** Nome, local, data e preço vão para
  o cache. O **estoque nunca entra no cache**: é lido ao vivo do Redis (`MGET` das
  chaves de estoque, 1 round-trip) e mesclado na resposta. Com isso o catálogo pode
  ter TTL longo sem nunca mostrar estoque errado.
- **Stale-while-revalidate próprio** (`App\Shared\Cache\SwrCache`), com 3 estados:
  - idade < `fresh_ttl` (60s) → `HIT`;
  - idade ≥ `fresh_ttl` → `STALE`: devolve o valor antigo **na hora** e recarrega
    depois da resposta (`defer`), com lock não-bloqueante (só 1 processo recarrega);
  - ausente → `MISS`: **lock bloqueante** (`Cache::lock`) — só 1 request vai ao banco,
    as concorrentes esperam e reaproveitam o valor (anti-stampede).
- **Invalidação por evento de domínio:** `Event::saved/deleted` apaga as chaves.
- **Último valor bom:** TTL rígido de 24h. Se a recarga falhar (MySQL fora), seguimos
  servindo o valor antigo marcado `degraded` e a UI avisa.
- **Observabilidade do cache:** headers `X-Cache`, `X-DB-Queries`, `Server-Timing` e
  contadores de hit/miss no Redis (painel).

## Alternativas consideradas

- `Cache::remember` com TTL curto: simples, mas sem proteção contra stampede e sem SWR.
- `Cache::flexible` do Laravel: faz SWR, mas a carga inicial não tem lock e o
  comportamento fica escondido no framework — difícil de demonstrar e testar.
- Estoque dentro do cache com invalidação a cada venda: invalidaria o catálogo a
  cada compra justamente no pico de vendas.

## Consequências

- Teste com 20 **processos** reais e cache frio: 1 carga no MySQL com o lock, 20 sem ele.
- Listagem com cache quente = 0 consultas ao MySQL.
- O ganho em latência depende de onde está o gargalo — ver `docs/benchmark.md`.
- Mudanças em evento só aparecem para outros processos após a invalidação (imediata)
  ou após `fresh_ttl` se a escrita não passar pelo Eloquent.
