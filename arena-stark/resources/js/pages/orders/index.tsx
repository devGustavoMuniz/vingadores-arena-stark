import { Head, Link } from '@inertiajs/react';

interface OrderView {
    order_id: string;
    status: 'confirmed' | 'failed';
    failure_reason: string | null;
    amount_cents: number;
    ticket_code: string | null;
    event: { id: number; name: string; venue: string; starts_at: string };
    updated_at: string;
}

interface Props {
    orders: OrderView[];
    read_model_available: boolean;
}

const REASONS: Record<string, string> = {
    payment_declined: 'pagamento recusado',
    sale_not_recorded: 'falha ao registrar — valor estornado',
    reservation_expired: 'reserva expirou',
};

const money = (cents: number) =>
    new Intl.NumberFormat('pt-BR', {
        style: 'currency',
        currency: 'BRL',
    }).format(cents / 100);

/**
 * "Minhas compras" — lado de leitura do CQRS: os dados vêm de uma projeção no
 * Redis alimentada pelos eventos do stream, não das tabelas do MySQL.
 */
export default function MyOrders({ orders, read_model_available }: Props) {
    return (
        <>
            <Head title="Minhas compras | Arena Stark" />

            <main className="mx-auto max-w-4xl space-y-6 px-4 py-10 text-white">
                <div>
                    <h1 className="text-3xl font-extrabold">Minhas compras</h1>
                    <p className="mt-1 text-sm text-gray-500">
                        Atualizado por eventos (read model CQRS) — uma compra
                        recém-feita pode levar um instante para aparecer.
                    </p>
                </div>

                {!read_model_available && (
                    <div className="rounded-xl border border-yellow-500/40 bg-yellow-500/10 px-4 py-3 text-sm text-yellow-200">
                        O histórico está temporariamente indisponível. Suas
                        compras estão seguras — tente novamente em instantes.
                    </div>
                )}

                {read_model_available && orders.length === 0 && (
                    <div className="py-16 text-center text-gray-500">
                        <p className="mb-3 text-5xl">🎟️</p>
                        <p>Nenhuma compra ainda.</p>
                        <Link
                            href="/events"
                            className="mt-4 inline-block text-amber-400 hover:underline"
                        >
                            Ver eventos
                        </Link>
                    </div>
                )}

                <ul className="space-y-3">
                    {orders.map((order) => (
                        <li
                            key={order.order_id}
                            className="flex items-center justify-between gap-4 rounded-2xl border border-gray-800 bg-gray-900 p-5"
                        >
                            <div className="min-w-0">
                                <p className="truncate font-bold">
                                    {order.event.name}
                                </p>
                                <p className="text-sm text-gray-400">
                                    {new Date(
                                        order.event.starts_at,
                                    ).toLocaleString('pt-BR')}{' '}
                                    · {order.event.venue}
                                </p>
                                {order.status === 'confirmed' ? (
                                    <p className="mt-1 font-mono text-sm text-amber-300">
                                        Ingresso {order.ticket_code}
                                    </p>
                                ) : (
                                    <p className="mt-1 text-sm text-red-300">
                                        Não concluída:{' '}
                                        {REASONS[order.failure_reason ?? ''] ??
                                            'falha no pagamento'}
                                    </p>
                                )}
                            </div>
                            <div className="shrink-0 text-right">
                                <span
                                    className={`rounded-full px-3 py-1 text-xs font-semibold ${order.status === 'confirmed' ? 'bg-emerald-500/15 text-emerald-400' : 'bg-red-500/15 text-red-400'}`}
                                >
                                    {order.status === 'confirmed'
                                        ? 'Confirmada'
                                        : 'Falhou'}
                                </span>
                                <p className="mt-2 font-bold">
                                    {money(order.amount_cents)}
                                </p>
                            </div>
                        </li>
                    ))}
                </ul>
            </main>
        </>
    );
}
