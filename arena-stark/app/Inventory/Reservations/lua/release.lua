-- Devolve o ingresso ao estoque (compensação da SAGA ou reserva expirada).
-- Idempotente: se a reserva já foi finalizada/liberada, não faz nada — por
-- isso o reaper e a compensação nunca devolvem o mesmo ingresso duas vezes.
--
-- KEYS[1] inventory:reservation:{token}
-- KEYS[2] inventory:stock:{event}
-- KEYS[3] inventory:held:{event}
-- KEYS[4] inventory:expirations
-- ARGV: token, now (opcional: se informado, só libera reservas "held" vencidas)
if redis.call('EXISTS', KEYS[1]) == 0 then
    return 0
end
if ARGV[2] and ARGV[2] ~= '' then
    local data = redis.call('HMGET', KEYS[1], 'status', 'expires_at')
    if data[1] ~= 'held' or tonumber(data[2]) > tonumber(ARGV[2]) then
        return 0
    end
end
redis.call('DEL', KEYS[1])
redis.call('ZREM', KEYS[4], ARGV[1])
redis.call('DECR', KEYS[3])
-- Se a chave de estoque não existe, a reconstrução (MySQL - held) já vai
-- contar este ingresso como livre; incrementar aqui criaria estoque do nada.
if redis.call('EXISTS', KEYS[2]) == 1 then
    redis.call('INCR', KEYS[2])
end
return 1
