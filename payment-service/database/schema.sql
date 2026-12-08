-- Banco PRÓPRIO do payment-service (Database per Service): nenhum outro
-- serviço lê ou escreve aqui. Portável entre Postgres (produção) e SQLite (testes).
CREATE TABLE IF NOT EXISTS payments (
    id              VARCHAR(36) PRIMARY KEY,
    idempotency_key VARCHAR(100) NOT NULL UNIQUE,
    order_id        VARCHAR(64)  NOT NULL,
    amount_cents    INTEGER      NOT NULL,
    status          VARCHAR(20)  NOT NULL, -- approved | declined | refunded
    reason          VARCHAR(100),
    card_last4      VARCHAR(4),
    correlation_id  VARCHAR(64),
    created_at      VARCHAR(32)  NOT NULL,
    refunded_at     VARCHAR(32)
);

CREATE TABLE IF NOT EXISTS settings (
    name  VARCHAR(50) PRIMARY KEY,
    value VARCHAR(100) NOT NULL
);
