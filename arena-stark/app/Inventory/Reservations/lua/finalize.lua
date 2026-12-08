-- Venda confirmada: chamado DEPOIS do commit no MySQL (que já decrementou
-- available_tickets). O estoque do Redis não muda (já foi descontado na
-- reserva); só deixamos de contar a reserva como "aberta".
--
-- KEYS[1] inventory:reservation:{token}
-- KEYS[2] inventory:held:{event}
-- KEYS[3] inventory:expirations
-- ARGV: token
if redis.call('DEL', KEYS[1]) == 0 then
    return 0
end
redis.call('DECR', KEYS[2])
redis.call('ZREM', KEYS[3], ARGV[1])
return 1
