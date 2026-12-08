-- Início do checkout: valida a reserva e a "tranca" para o pagamento.
-- Sai do índice de expiração para o reaper não devolver o estoque enquanto o
-- pagamento estiver em andamento.
--
-- KEYS[1] inventory:reservation:{token}
-- KEYS[2] inventory:expirations
-- ARGV: token, user_id, now (epoch s)
--
-- Retorno: 1 ok | -1 não existe | -2 não é do usuário | -3 já em checkout | -4 expirada
-- Checar o dono ANTES de qualquer escrita: um usuário com o token de outro
-- não consegue destruir a reserva alheia (bug da Sprint 1).
if redis.call('EXISTS', KEYS[1]) == 0 then
    return -1
end
local data = redis.call('HMGET', KEYS[1], 'user_id', 'status', 'expires_at')
if data[1] ~= ARGV[2] then
    return -2
end
if data[2] ~= 'held' then
    return -3
end
if tonumber(data[3]) <= tonumber(ARGV[3]) then
    return -4
end
redis.call('HSET', KEYS[1], 'status', 'claimed')
redis.call('ZREM', KEYS[2], ARGV[1])
return 1
