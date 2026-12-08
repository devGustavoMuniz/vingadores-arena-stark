// Benchmark T09 — catálogo com e sem cache, no MESMO ambiente.
// "Sem cache" = header X-Cache-Bypass: 1 (o backend vai direto ao MySQL, como na Sprint 1).
//
//   docker compose --profile bench run --rm k6 run /bench/catalog.js
//
// Cada cenário roda sozinho (startTime escalonado) para um não disputar CPU com o outro.
import http from 'k6/http';
import { check } from 'k6';
import { Trend, Rate } from 'k6/metrics';

const BASE = __ENV.BASE_URL || 'http://nginx';
// Latência extra (ms) entre app e MySQL via toxiproxy (docker-compose.bench.yml). 0 = MySQL direto.
const DB_LATENCY_MS = Number(__ENV.DB_LATENCY_MS || 0);
const TOXIPROXY = __ENV.TOXIPROXY_URL;
const VUS = Number(__ENV.VUS || 20);
const DURATION = __ENV.DURATION || '20s';
const GAP = Number(__ENV.GAP_SECONDS || 25);

const dbQueries = new Trend('db_queries', false);
const cacheHit = new Rate('cache_hit');

const scenarios = {};
[
    // página HTML completa (Inertia + sessão): o que o navegador recebe
    ['pagina_sem_cache', '/events', true],
    ['pagina_com_cache', '/events', false],
    // API JSON sem sessão: isola o custo do catálogo (BFF / app mobile)
    ['api_lista_sem_cache', '/api/catalog/events', true],
    ['api_lista_com_cache', '/api/catalog/events', false],
    ['api_detalhe_sem_cache', '/api/catalog/events/1', true],
    ['api_detalhe_com_cache', '/api/catalog/events/1', false],
].forEach(([name, path, bypass], i) => {
    scenarios[name] = {
        executor: 'constant-vus',
        vus: VUS,
        duration: DURATION,
        startTime: `${i * GAP}s`,
        exec: 'hit',
        env: { PATH_: path, BYPASS: bypass ? '1' : '0' },
        tags: { cenario: name },
    };
});

export const options = {
    scenarios,
    summaryTrendStats: ['avg', 'p(50)', 'p(95)', 'p(99)', 'max'],
    thresholds: Object.fromEntries([
        // falha alta = benchmark inválido: o k6 sai com erro em vez de gerar números falsos
        ['http_req_failed', [{ threshold: 'rate<0.01', abortOnFail: true }]],
        ...Object.keys(scenarios).flatMap((name) => [
            [`http_req_duration{cenario:${name}}`, ['max>=0']],
            [`http_reqs{cenario:${name}}`, ['count>=0']],
            [`db_queries{cenario:${name}}`, ['max>=0']],
            [`cache_hit{cenario:${name}}`, ['rate>=0']],
        ]),
    ]),
};

export function setup() {
    if (!TOXIPROXY) {
        return;
    }
    http.del(`${TOXIPROXY}/proxies/mysql/toxics/latencia`);
    if (DB_LATENCY_MS > 0) {
        http.post(
            `${TOXIPROXY}/proxies/mysql/toxics`,
            JSON.stringify({
                name: 'latencia',
                type: 'latency',
                stream: 'downstream',
                attributes: { latency: DB_LATENCY_MS, jitter: 0 },
            }),
            { headers: { 'Content-Type': 'application/json' } },
        );
    }
}

export function teardown() {
    if (TOXIPROXY) {
        http.del(`${TOXIPROXY}/proxies/mysql/toxics/latencia`);
    }
}

export function hit() {
    // Atenção: NÃO enviar X-Inertia (qualquer valor faz o Inertia responder 409).
    const headers = {};
    if (__ENV.BYPASS === '1') {
        headers['X-Cache-Bypass'] = '1';
    }

    const res = http.get(`${BASE}${__ENV.PATH_}`, { headers });

    check(res, { 'status 200': (r) => r.status === 200 });
    dbQueries.add(Number(res.headers['X-Db-Queries'] || 0));
    cacheHit.add((res.headers['X-Cache'] || '').includes('HIT'));
}

export function handleSummary(data) {
    return {
        [`/bench/results/catalog-db${DB_LATENCY_MS}ms.json`]: JSON.stringify(data, null, 2),
        stdout: `\nResumo salvo em bench/results/catalog-db${DB_LATENCY_MS}ms.json\n`,
    };
}
