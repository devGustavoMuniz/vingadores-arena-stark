-- Reconstrói a chave de estoque quando ela não existe (restart do Redis,
-- evento novo, reconciliação). SET NX: se outro processo já reconstruiu,
-- não sobrescreve.
--
-- KEYS[1] inventory:stock:{event}
-- ARGV[1] valor calculado no PHP = disponível no MySQL - reservas abertas
--
-- Por que é seguro: o PHP lê "held" ANTES de ler o MySQL. Se uma venda for
-- confirmada no meio, o MySQL já caiu mas o held lido ainda é o antigo, então
-- o resultado sai MENOR que o real (vende a menos por instantes), nunca maior.
if redis.call('SET', KEYS[1], math.max(tonumber(ARGV[1]), 0), 'NX') then
    return 1
end
return 0
