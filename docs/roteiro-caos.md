# Roteiro do teste do caos

> "Na apresentação final, eu derrubo um dos serviços de vocês ao vivo." — slide 17

Deixe três janelas abertas:

1. **`/painel`**: atualiza a cada 2s e mostra a saúde de cada peça.
2. **`/events`**: para comprar.
3. **Terminal:** `docker compose logs -f app payment outbox-relay notification-consumer | grep -E "saga|circuit|outbox|notification|redis"`

Em todos os cenários a pergunta é a mesma: **o que o usuário vê, e o que acontece
com o dinheiro e com o estoque?**

---

## 1. Derrubar o payment-service

```bash
docker compose stop payment
```

| O que mostrar | Onde |
|---|---|
| Catálogo, reserva e "Minhas compras" continuam funcionando | navegador |
| Ao pagar: *"pagamento temporariamente indisponível. Sua reserva continua garantida até HH:MM"* | tela de checkout |
| Depois de 3 falhas: circuito **ABERTO**, e a resposta cai de ~0,6s para ~0,03s (falha rápida) | painel e log `circuit_breaker.opened` |
| Estoque segue reservado (coluna "Reservado"), nada foi cobrado | painel |
| Gateway responde `{"error":"payment_service_unavailable"}` em `/api/payments/health` | navegador |

Volta:

```bash
docker compose start payment
```

- Após ~15s o circuito vai para meio-aberto. Uma chamada de teste com sucesso o **fecha**.
- O usuário clica em "Pagar" de novo: a compra conclui **com o mesmo pedido e a mesma
  Idempotency-Key**, sem cobrança dupla.
- Se ele não voltar, o reaper devolve o ingresso quando a reserva vence e o pedido vira `failed`.

> Variação sem derrubar o container: no painel, botão **slow** (timeouts) ou **error** (503).

---

## 2. Derrubar o Redis (cache, estoque e broker ao mesmo tempo)

```bash
docker compose stop redis
```

| O que mostrar | Onde |
|---|---|
| Catálogo abre (lido do MySQL) com o aviso de **modo degradado** | `/events` |
| É preciso logar de novo (a sessão estava no Redis) e o login funciona (failover para o MySQL) | `/login` |
| A compra **conclui**: a reserva usa `SELECT ... FOR UPDATE` no MySQL (log `inventory.reserve_fallback_mysql`) | checkout |
| O evento `order.confirmed` espera no outbox (`published_at NULL`) | painel ("Outbox pendente") |
| "Minhas compras" abre e avisa que o histórico está indisponível | `/orders` |

Volta:

```bash
docker compose start redis
```

- O relay esvazia o outbox. Os consumidores processam e a notificação sai.
- Em até 10s o `inventory:recover` **reconcilia o estoque** do Redis com o que foi
  vendido pelo MySQL. Confira no painel: Livre (Redis) = Disponível (MySQL) − Reservado.

---

## 3. Derrubar um consumidor (ou o relay)

```bash
docker compose stop notification-consumer
# faça 2 compras
```

- As compras funcionam normalmente. No painel, o **lag** do grupo `notifications` sobe.

```bash
docker compose start notification-consumer
```

- O lag volta a 0, as notificações chegam e **nenhuma duplica** (idempotência).

---

## 4. Derrubar o MySQL

```bash
docker compose stop mysql
```

- `/events` segue respondendo com o **último catálogo bom** do cache, marcado como degradado.
- A compra fica indisponível (o MySQL é a fonte da verdade dos pedidos). O erro é
  controlado, não é uma tela travada.

```bash
docker compose start mysql
```

---

## 5. Overselling ao vivo

```bash
docker compose exec app php artisan inventory:stress 2 --buyers=300
```

300 processos disputam o estoque no mesmo instante e as reservas = min(estoque, 300).
No final, o comando devolve as reservas de teste.

## Se algo der errado no meio da demo

```bash
docker compose up -d                                # religa o que estiver parado
docker compose exec app php artisan inventory:reconcile
docker compose exec app php artisan readmodel:rebuild
```
