# 0005. Modelo de estoque e ciclo de vida das reservas no Redis

- Status: aceito (detalha e corrige a implementação do ADR-0003)
- Data: 2026-12-07

## Contexto

O ADR-0003 escolheu Redis + Lua para reservar sem overselling. A implementação da
Sprint 1 tinha quatro falhas: (1) a chave de estoque exibida era outra; (2) se a
chave sumisse, o Lua devolvia "esgotado" mesmo com ingressos no MySQL; (3) a reserva
expirava pelo TTL mas o ingresso nunca voltava ao estoque; (4) `confirm` apagava a
reserva antes de verificar o dono.

## Decisão

**Invariante:** `stock(Redis) = available_tickets(MySQL) − held(Redis)`.

Chaves: `inventory:stock:{evento}`, `inventory:held:{evento}`,
`inventory:reservation:{token}` (hash) e `inventory:expirations` (ZSET por prazo).

Cada transição é **um script Lua** (`app/Inventory/Reservations/lua/`), atômico no Redis:

| Script | Efeito |
|---|---|
| `reserve` | `stock−1`, `held+1`, cria a reserva e indexa o prazo |
| `claim` | valida dono, prazo e duplo checkout **antes** de escrever; tira do índice de expiração |
| `unclaim` | pagamento indisponível: volta a "held" com o prazo original |
| `finalize` | após o commit no MySQL: `held−1`, apaga a reserva |
| `release` | compensação/expiração: `stock+1`, `held−1` — idempotente |
| `init_stock` | reconstrói a chave com `SET NX` |

- **Reconstrução segura:** o PHP lê `held` **antes** de ler o MySQL. Se uma venda
  concorrente acontecer no meio, o resultado sai menor que o real (vende a menos por
  instantes), nunca maior.
- **Reaper** agendado a cada 10s devolve as reservas vencidas. Reservas em pagamento
  (`claimed`) não são tocadas.
- **Última defesa:** a emissão do ingresso no MySQL usa
  `UPDATE ... WHERE available_tickets > 0`. Se Redis e MySQL divergirem, o banco recusa
  e a SAGA compensa.

## Consequências

- Teste com 200 processos para 50 ingressos: exatamente 50 reservas (`inventory:stress`
  reproduz ao vivo).
- Uma reserva "claimed" cujo processo morrer no meio fica presa até reconciliação
  (`inventory:reconcile`) — erro para o lado seguro (vende a menos).
- Lógica crítica em Lua exige que a equipe leia os scripts: eles são curtos e comentados.
