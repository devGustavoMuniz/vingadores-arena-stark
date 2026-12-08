-- Reserva 1 ingresso de forma ATÔMICA (o Redis executa o script inteiro sem
-- intercalar comandos de outros clientes: não existe "check-then-act" racing).
--
-- KEYS[1] inventory:stock:{event}   ingressos livres para reservar
-- KEYS[2] inventory:held:{event}    reservas abertas (ainda não vendidas no MySQL)
-- KEYS[3] inventory:reservation:{token}  hash com os dados da reserva
-- KEYS[4] inventory:expirations     ZSET token -> expires_at (índice do reaper)
-- ARGV: token, event_id, user_id, expires_at (epoch s)
--
-- Retorno: 1 reservado | 0 esgotado | -1 chave de estoque ausente (o PHP
-- reconstrói a partir do MySQL e tenta de novo)
local stock = redis.call('GET', KEYS[1])
if not stock then
    return -1
end
if tonumber(stock) <= 0 then
    return 0
end

redis.call('DECR', KEYS[1])
redis.call('INCR', KEYS[2])
redis.call('HSET', KEYS[3],
    'event_id', ARGV[2],
    'user_id', ARGV[3],
    'expires_at', ARGV[4],
    'status', 'held')
redis.call('ZADD', KEYS[4], ARGV[4], ARGV[1])
return 1
