# 0008. payment-service extraído, Database per Service e API Gateway

- Status: aceito
- Data: 2026-12-07

## Contexto

A rubrica exige ≥2 serviços implantáveis sozinhos, cada um dono do próprio banco, e um
Gateway/BFF. Precisávamos escolher qual contexto extrair primeiro.

## Decisão

- **Extrair o pagamento** como `payment-service`:
  - é a fronteira mais natural (em produção seria um gateway de terceiros);
  - é o passo da SAGA que mais falha e que precisa de compensação;
  - tem contrato pequeno e estável: cobrar, consultar, estornar.
- **PHP puro, sem framework**: o serviço é pequeno, sobe em milissegundos e deixa
  explícito o que um framework esconderia (roteamento, idempotência). Contrato em
  `payment-service/openapi.yaml`.
- **Banco próprio:** Postgres em container separado (`payment-db`). Nenhum outro
  serviço acessa esse banco; a integração é só por HTTP.
- **Idempotência por `Idempotency-Key`** com UNIQUE no banco: retries e duplo clique
  devolvem o mesmo pagamento (`200 + Idempotent-Replayed`).
- **API Gateway (nginx):** o navegador só conhece `:8000`. `/api/payments/*` vai ao
  payment-service e o resto ao monólito. O gateway:
  - gera e repassa o `X-Correlation-Id`;
  - responde JSON 503 quando o serviço está fora;
  - bloqueia `/api/payments/admin/*` (403): o modo de caos só é trocado pela rede
    interna, a partir do painel, que exige perfil admin;
  - re-resolve o DNS do Docker a cada 5s (sem isso, um serviço recriado no teste do
    caos ficaria inacessível para sempre).
- O monólito chama o payment pela **rede interna** (`http://payment:8080`), com
  timeout, retry e circuit breaker (ADR-0009).

## Consequências

- Teste de contrato no cliente (`HttpPaymentGatewayTest`): lê o `openapi.yaml` e
  confere os campos e headers obrigatórios que o cliente envia e interpreta.
- Inventory, Orders e Notifications continuam no monólito, com fronteiras de módulo
  (ADR-0001) e o MySQL. São os próximos candidatos a extração.
