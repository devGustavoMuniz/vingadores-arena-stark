import { Head, router, usePoll } from '@inertiajs/react';
import type { ReactNode } from 'react';

interface EventRow {
    id: number;
    name: string;
    total: number;
    mysql_available: number;
    stock: number | null;
    held: number | null;
    sold: number | null;
    revenue_cents: number | null;
}

interface Group {
    name: string;
    pending: number;
    lag: number | null;
}

interface Props {
    events: EventRow[];
    cache: Partial<
        Record<'hit' | 'miss' | 'stale' | 'bypass' | 'fallback', number>
    >;
    stats: { confirmed: number; failed: number; revenue_cents: number } | null;
    redis: {
        up: boolean;
        degraded_since: string | null;
        memory: string | null;
        keys: number | null;
    };
    payment: {
        circuit: 'closed' | 'open' | 'half_open' | 'unknown';
        health: { up: boolean; mode: string | null };
    };
    messaging: {
        outbox_pending: number | null;
        stream_length: number | null;
        dlq_length: number | null;
        groups: Group[];
    };
}

const money = (cents: number) =>
    new Intl.NumberFormat('pt-BR', {
        style: 'currency',
        currency: 'BRL',
    }).format(cents / 100);

const dash = (value: number | string | null | undefined) =>
    value === null || value === undefined ? '—' : String(value);

function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="space-y-3 rounded-2xl border border-gray-800 bg-gray-900 p-5">
            <h2 className="text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {title}
            </h2>
            {children}
        </section>
    );
}

function Status({ ok, label }: { ok: boolean | null; label: string }) {
    const color =
        ok === null ? 'bg-yellow-400' : ok ? 'bg-emerald-400' : 'bg-red-500';

    return (
        <span className="inline-flex items-center gap-2 text-sm">
            <span className={`h-2.5 w-2.5 rounded-full ${color}`} />
            {label}
        </span>
    );
}

function Metric({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div>
            <p className="text-xs text-gray-500">{label}</p>
            <p className="text-2xl font-bold tabular-nums">{value}</p>
        </div>
    );
}

/**
 * Painel operacional: tudo que a vitrine e o teste do caos precisam mostrar,
 * atualizado a cada 2s. Cada bloco aguenta a queda da sua dependência.
 */
export default function Painel({
    events,
    cache,
    stats,
    redis,
    payment,
    messaging,
}: Props) {
    usePoll(2000);

    const hits = (cache.hit ?? 0) + (cache.stale ?? 0);
    const total = hits + (cache.miss ?? 0);
    const ratio = total > 0 ? Math.round((hits / total) * 100) : null;

    const circuitLabel = {
        closed: 'fechado (normal)',
        open: 'ABERTO — falhando rápido',
        half_open: 'meio-aberto (testando)',
        unknown: 'desconhecido (Redis fora)',
    }[payment.circuit];

    function setChaos(mode: string) {
        router.post('/painel/chaos', { mode }, { preserveScroll: true });
    }

    return (
        <>
            <Head title="Painel | Arena Stark" />

            <main className="mx-auto max-w-6xl space-y-6 px-4 py-8 text-white">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-extrabold">
                            Painel operacional
                        </h1>
                        <p className="text-sm text-gray-500">
                            Atualiza a cada 2s · cache, estoque, filas e
                            resiliência
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={() =>
                            router.post(
                                '/painel/reset',
                                {},
                                { preserveScroll: true },
                            )
                        }
                        className="rounded-lg border border-gray-700 px-3 py-1.5 text-sm text-gray-400 hover:text-white"
                    >
                        Zerar métricas
                    </button>
                </div>

                <div className="grid gap-4 md:grid-cols-3">
                    <Card title="Redis (cache · estoque · broker)">
                        <Status
                            ok={redis.up}
                            label={redis.up ? 'no ar' : 'FORA DO AR'}
                        />
                        {redis.degraded_since && (
                            <p className="text-sm text-yellow-300">
                                Modo degradado desde{' '}
                                {new Date(
                                    redis.degraded_since,
                                ).toLocaleTimeString('pt-BR')}{' '}
                                — reservas indo para o MySQL
                            </p>
                        )}
                        <div className="grid grid-cols-2 gap-3">
                            <Metric
                                label="Memória"
                                value={dash(redis.memory)}
                            />
                            <Metric label="Chaves" value={dash(redis.keys)} />
                        </div>
                    </Card>

                    <Card title="Cache do catálogo">
                        <Metric
                            label="Hit ratio"
                            value={ratio === null ? '—' : `${ratio}%`}
                        />
                        <div className="grid grid-cols-3 gap-2 text-sm text-gray-400">
                            <span>HIT {cache.hit ?? 0}</span>
                            <span>STALE {cache.stale ?? 0}</span>
                            <span>MISS {cache.miss ?? 0}</span>
                            <span>BYPASS {cache.bypass ?? 0}</span>
                            <span>FALLBACK {cache.fallback ?? 0}</span>
                        </div>
                    </Card>

                    <Card title="payment-service">
                        <Status
                            ok={payment.health.up}
                            label={
                                payment.health.up
                                    ? `no ar · modo ${payment.health.mode ?? '?'}`
                                    : 'FORA DO AR'
                            }
                        />
                        <Status
                            ok={
                                payment.circuit === 'closed'
                                    ? true
                                    : payment.circuit === 'open'
                                      ? false
                                      : null
                            }
                            label={`Circuito: ${circuitLabel}`}
                        />
                        <div className="flex gap-2 pt-1">
                            {['normal', 'slow', 'error'].map((mode) => (
                                <button
                                    key={mode}
                                    type="button"
                                    onClick={() => setChaos(mode)}
                                    className={`rounded-lg border px-2.5 py-1 text-xs ${payment.health.mode === mode ? 'border-amber-500 text-amber-300' : 'border-gray-700 text-gray-400 hover:text-white'}`}
                                >
                                    {mode}
                                </button>
                            ))}
                        </div>
                    </Card>
                </div>

                <Card title="Estoque por evento">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="text-left text-xs text-gray-500">
                                <tr>
                                    <th className="py-2 pr-4">Evento</th>
                                    <th className="pr-4 text-right">Total</th>
                                    <th className="pr-4 text-right">
                                        Livre (Redis)
                                    </th>
                                    <th className="pr-4 text-right">
                                        Reservado
                                    </th>
                                    <th className="pr-4 text-right">
                                        Disponível (MySQL)
                                    </th>
                                    <th className="pr-4 text-right">
                                        Vendidos (read model)
                                    </th>
                                    <th className="text-right">Receita</th>
                                </tr>
                            </thead>
                            <tbody className="tabular-nums">
                                {events.map((e) => (
                                    <tr
                                        key={e.id}
                                        className="border-t border-gray-800"
                                    >
                                        <td className="py-2 pr-4">{e.name}</td>
                                        <td className="pr-4 text-right">
                                            {e.total}
                                        </td>
                                        <td className="pr-4 text-right text-amber-300">
                                            {dash(e.stock)}
                                        </td>
                                        <td className="pr-4 text-right">
                                            {dash(e.held)}
                                        </td>
                                        <td className="pr-4 text-right">
                                            {e.mysql_available}
                                        </td>
                                        <td className="pr-4 text-right">
                                            {dash(e.sold)}
                                        </td>
                                        <td className="text-right">
                                            {e.revenue_cents === null
                                                ? '—'
                                                : money(e.revenue_cents)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="text-xs text-gray-500">
                        Invariante: Livre (Redis) = Disponível (MySQL) −
                        Reservado.
                    </p>
                </Card>

                <div className="grid gap-4 md:grid-cols-2">
                    <Card title="Mensageria (outbox → Redis Streams)">
                        <div className="grid grid-cols-3 gap-3">
                            <Metric
                                label="Outbox pendente"
                                value={dash(messaging.outbox_pending)}
                            />
                            <Metric
                                label="Eventos no stream"
                                value={dash(messaging.stream_length)}
                            />
                            <Metric
                                label="DLQ"
                                value={dash(messaging.dlq_length)}
                            />
                        </div>
                        <table className="w-full text-sm">
                            <thead className="text-left text-xs text-gray-500">
                                <tr>
                                    <th className="py-1">Consumidor</th>
                                    <th className="text-right">Pendentes</th>
                                    <th className="text-right">Atraso (lag)</th>
                                </tr>
                            </thead>
                            <tbody className="tabular-nums">
                                {messaging.groups.map((g) => (
                                    <tr
                                        key={g.name}
                                        className="border-t border-gray-800"
                                    >
                                        <td className="py-1">{g.name}</td>
                                        <td className="text-right">
                                            {g.pending}
                                        </td>
                                        <td
                                            className={`text-right ${(g.lag ?? 0) > 0 ? 'text-yellow-300' : ''}`}
                                        >
                                            {dash(g.lag)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </Card>

                    <Card title="Vendas (read model CQRS)">
                        {stats ? (
                            <div className="grid grid-cols-3 gap-3">
                                <Metric
                                    label="Confirmadas"
                                    value={stats.confirmed}
                                />
                                <Metric label="Falharam" value={stats.failed} />
                                <Metric
                                    label="Receita"
                                    value={money(stats.revenue_cents)}
                                />
                            </div>
                        ) : (
                            <p className="text-sm text-yellow-300">
                                Read model indisponível (Redis fora).
                            </p>
                        )}
                    </Card>
                </div>
            </main>
        </>
    );
}
