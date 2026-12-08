import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

interface ReservedEvent {
    id: number;
    name: string;
    venue: string;
    starts_at: string;
    price: number | string;
}

interface Props {
    token: string;
    expires_at: string;
    event: ReservedEvent | null;
}

/** Cartões de teste aceitos pelo payment-service (ver payment-service/openapi.yaml). */
const TEST_CARDS = [
    { number: '4242 4242 4242 4242', label: 'Aprovado' },
    { number: '4000 0000 0000 0002', label: 'Recusado' },
    { number: '4000 0000 0000 9995', label: 'Saldo insuficiente' },
];

function useCountdown(target: string): number {
    const [left, setLeft] = useState(() =>
        Math.max(0, new Date(target).getTime() - Date.now()),
    );

    useEffect(() => {
        const timer = setInterval(
            () => setLeft(Math.max(0, new Date(target).getTime() - Date.now())),
            1000,
        );

        return () => clearInterval(timer);
    }, [target]);

    return left;
}

export default function OrderConfirm({ token, expires_at, event }: Props) {
    const { data, setData, post, processing, errors } = useForm({
        card_number: TEST_CARDS[0].number,
    });
    const left = useCountdown(expires_at);
    const minutes = Math.floor(left / 60000);
    const seconds = Math.floor((left % 60000) / 1000);
    const expired = left === 0;

    function handleConfirm(e: React.FormEvent) {
        e.preventDefault();
        post(`/orders/confirm/${token}`);
    }

    const price = event
        ? new Intl.NumberFormat('pt-BR', {
              style: 'currency',
              currency: 'BRL',
          }).format(Number(event.price))
        : null;

    return (
        <>
            <Head title="Confirmar Compra | Arena Stark" />

            <div className="flex justify-center px-4 py-12 text-white">
                <div className="w-full max-w-md space-y-6 rounded-2xl border border-amber-500/30 bg-gray-900 p-8 shadow-xl shadow-amber-500/5">
                    <div className="text-center">
                        <p className="text-sm text-gray-400">
                            Sua reserva expira em
                        </p>
                        <p
                            className={`font-mono text-5xl font-extrabold ${expired ? 'text-red-400' : minutes < 2 ? 'text-orange-400' : 'text-amber-400'}`}
                        >
                            {String(minutes).padStart(2, '0')}:
                            {String(seconds).padStart(2, '0')}
                        </p>
                        {expired && (
                            <p className="mt-2 text-sm text-red-300">
                                Reserva expirada — o ingresso voltou para a
                                venda.
                            </p>
                        )}
                    </div>

                    {event && (
                        <div className="space-y-1 rounded-xl border border-gray-700 bg-gray-800/60 p-4">
                            <p className="font-bold">{event.name}</p>
                            <p className="text-sm text-gray-400">
                                📍 {event.venue}
                            </p>
                            <p className="text-sm text-gray-400">
                                📅{' '}
                                {new Date(event.starts_at).toLocaleString(
                                    'pt-BR',
                                )}
                            </p>
                            <p className="pt-2 text-2xl font-extrabold text-amber-400">
                                {price}
                            </p>
                        </div>
                    )}

                    <form onSubmit={handleConfirm} className="space-y-4">
                        <div className="space-y-2">
                            <label
                                htmlFor="card_number"
                                className="text-sm text-gray-300"
                            >
                                Número do cartão
                            </label>
                            <input
                                id="card_number"
                                value={data.card_number}
                                onChange={(e) =>
                                    setData('card_number', e.target.value)
                                }
                                inputMode="numeric"
                                className="w-full rounded-xl border border-gray-700 bg-gray-800 px-4 py-3 font-mono text-white focus:border-amber-500 focus:outline-none"
                            />
                            {errors.card_number && (
                                <p className="text-sm text-red-400">
                                    {errors.card_number}
                                </p>
                            )}
                            <div className="flex flex-wrap gap-2">
                                {TEST_CARDS.map((card) => (
                                    <button
                                        key={card.number}
                                        type="button"
                                        onClick={() =>
                                            setData('card_number', card.number)
                                        }
                                        className={`rounded-lg border px-2.5 py-1 text-xs transition-colors ${data.card_number === card.number ? 'border-amber-500 text-amber-300' : 'border-gray-700 text-gray-400 hover:text-white'}`}
                                    >
                                        {card.label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        <button
                            id="btn-confirm-purchase"
                            type="submit"
                            disabled={processing || expired}
                            className="w-full rounded-xl bg-amber-500 px-6 py-3.5 text-base font-bold text-gray-900 transition-all duration-200 hover:bg-amber-400 active:scale-95 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {processing ? 'Processando pagamento...' : 'Pagar'}
                        </button>

                        <Link
                            href="/events"
                            className="block w-full rounded-xl border border-gray-700 px-6 py-3 text-center text-sm font-medium text-gray-400 transition-all hover:border-gray-600 hover:text-white"
                        >
                            Voltar aos eventos
                        </Link>
                    </form>
                </div>
            </div>
        </>
    );
}
