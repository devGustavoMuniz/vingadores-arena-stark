# 0009. Resiliência: timeout, retry, circuit breaker e degradação por dependência

- Status: aceito
- Data: 2026-12-07

## Contexto

No teste do caos o professor derruba um serviço ao vivo. A pergunta não é "funciona?",
e sim "o que o usuário vê quando cada dependência some?".

## Decisão

### Chamadas ao payment-service

1. **Timeout:** connect 1s, total 2s.
2. **Retry:** até 2 novas tentativas, com backoff exponencial e jitter, **só** para falha
   técnica (conexão, 5xx). Um 4xx não é repetido. É seguro porque a chamada leva
   `Idempotency-Key`.
3. **Circuit breaker** (`App\Shared\Resilience\CircuitBreaker`):
   - estado no **Redis**, compartilhado por todos os workers do PHP-FPM;
   - 3 falhas em 30s abrem o circuito por 15s;
   - meio-aberto deixa passar 1 chamada de teste (`SET NX`);
   - medido: com o payment fora, a confirmação cai de ~0,6s (retries) para ~0,03s
     com o circuito aberto.

### Degradação por dependência

| Cai... | O que acontece |
|---|---|
| **payment-service** | Reserva mantida, mensagem "tente em instantes"; circuito abre; painel mostra |
| **Redis** | Reservas vão para o MySQL (`SELECT ... FOR UPDATE`); catálogo lido do MySQL; sessão e cache seguem no MySQL (store `failover`); eventos esperam no outbox; ao voltar, `inventory:recover` reconcilia o estoque |
| **MySQL** | Catálogo servido do último valor bom do cache; quem estava logado vira visitante anônimo (o usuário vem do MySQL) com o aviso de modo degradado; compra, login e "Minhas compras" respondem com mensagem controlada (`DatabaseHealth`), nunca tela 500 |
| **Consumidor/relay** | Nada perde: mensagens esperam no outbox ou no stream (pendentes) e são processadas quando ele volta. Depois de qualquer falha, o worker descarta a conexão com o MySQL (`DB::purge`) |

- **Redis falha rápido:** timeout de 0,5s e sem retries. Do contrário, cada request
  gastaria segundos tentando reconectar.
- **Sessão no store `failover`** (Redis → MySQL): rápida no normal e funcional na
  queda. Custo: quem logou antes da queda precisa logar de novo enquanto o Redis
  está fora.

### Trade-off medido: onde guardar a sessão

Com a sessão no MySQL, cada request fazia 2 idas ao banco só por causa dela, mais do
que a consulta do catálogo. No benchmark com 5ms de latência no banco, isso apagava
todo o ganho do cache. Por isso a sessão fica no Redis com failover, e não direto no MySQL.

## Consequências

- O modo degradado tem testes (`RedisOutageTest`, `DatabaseOutageTest`) e foi
  exercitado ao vivo (`docker compose stop redis` / `stop mysql`).
- **Lições do ensaio ao vivo (08/12):** três falhas só apareceram derrubando os
  containers de verdade, e cada uma ganhou um teste de regressão:
  - o mutex do agendador ficava no Redis com validade de 24h. Uma queda no meio da
    execução deixou o reaper e o `inventory:recover` parados em silêncio. Agora o
    mutex fica no MySQL e vale 1 minuto (`SchedulerTest`);
  - o MySQL caiu no meio da transação do relay e o rollback falhou. A conexão ficou
    com uma transação "aberta" para sempre, e o relay parou mesmo com o MySQL de
    volta. Agora a conexão é descartada após a falha (`MessagingTest`);
  - com o MySQL fora, a busca do usuário logado derrubava até a vitrine (500).
    Agora a visita vira anônima e a vitrine segue no cache (`DatabaseOutageTest`).
- Vendas feitas em modo degradado não passam pelo Redis. A reconciliação ao voltar
  é obrigatória (automática a cada 10s) e a guarda do MySQL cobre a janela.
