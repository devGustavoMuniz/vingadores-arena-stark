-- Projeção do read model (CQRS) — idempotente e atômica.
--
-- KEYS[1] readmodel:processed               SET de message_ids já aplicados
-- KEYS[2] readmodel:user:{uid}:orders       HASH order_id -> json do pedido
-- KEYS[3] readmodel:user:{uid}:orders:idx   ZSET order_id -> timestamp (ordem)
-- KEYS[4] readmodel:event:{eid}:sales       HASH sold / revenue_cents / failed
-- KEYS[5] readmodel:stats                   HASH totais globais
-- ARGV: message_id, order_id, json, timestamp, status, amount_cents
--
-- SADD devolve 0 se a mensagem já foi aplicada: sai sem fazer nada. Como tudo
-- roda num script, "marcar como processada" e "aplicar" acontecem juntos.
if redis.call('SADD', KEYS[1], ARGV[1]) == 0 then
    return 0
end

redis.call('HSET', KEYS[2], ARGV[2], ARGV[3])
redis.call('ZADD', KEYS[3], ARGV[4], ARGV[2])

if ARGV[5] == 'confirmed' then
    redis.call('HINCRBY', KEYS[4], 'sold', 1)
    redis.call('HINCRBY', KEYS[4], 'revenue_cents', tonumber(ARGV[6]))
    redis.call('HINCRBY', KEYS[5], 'confirmed', 1)
    redis.call('HINCRBY', KEYS[5], 'revenue_cents', tonumber(ARGV[6]))
else
    redis.call('HINCRBY', KEYS[4], 'failed', 1)
    redis.call('HINCRBY', KEYS[5], 'failed', 1)
end
return 1
