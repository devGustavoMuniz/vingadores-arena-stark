-- Pagamento indisponível (timeout / circuit breaker aberto): devolve a reserva
-- ao estado "held" com o prazo ORIGINAL, para o usuário tentar de novo. Se ele
-- não voltar, o reaper libera o estoque quando o prazo vencer.
--
-- KEYS[1] inventory:reservation:{token}
-- KEYS[2] inventory:expirations
-- ARGV: token
if redis.call('HGET', KEYS[1], 'status') ~= 'claimed' then
    return 0
end
redis.call('HSET', KEYS[1], 'status', 'held')
redis.call('ZADD', KEYS[2], redis.call('HGET', KEYS[1], 'expires_at'), ARGV[1])
return 1
