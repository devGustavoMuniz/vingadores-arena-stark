import { Link } from '@inertiajs/react';
import { Ticket, ShieldCheck, Zap } from 'lucide-react';
import type { AuthLayoutProps } from '@/types';

const highlights = [
    {
        icon: Ticket,
        text: 'Seu ingresso fica reservado por 10 minutos enquanto você paga.',
    },
    {
        icon: ShieldCheck,
        text: 'Nunca vendemos mais ingressos do que existem.',
    },
    {
        icon: Zap,
        text: 'Catálogo rápido mesmo em abertura de vendas.',
    },
];

/**
 * Layout das telas de autenticação, com a identidade visual da loja: painel da
 * marca à esquerda (só em telas largas) e o formulário num cartão à direita.
 * A classe "auth-theme" (app.css) troca os tokens de cor dos componentes shadcn.
 */
export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    return (
        <div className="auth-theme relative flex min-h-svh overflow-hidden bg-gray-950 text-gray-50">
            {/* brilho âmbar de fundo, o mesmo tom do topo da vitrine de eventos */}
            <div
                aria-hidden
                className="pointer-events-none absolute -top-40 left-1/2 h-[28rem] w-[48rem] -translate-x-1/2 rounded-full bg-amber-500/10 blur-3xl"
            />

            <aside className="relative hidden w-1/2 flex-col justify-between border-r border-gray-800 bg-gradient-to-b from-amber-950/40 to-gray-950 p-12 lg:flex">
                <Link
                    href="/events"
                    className="text-2xl font-bold tracking-tight text-amber-400"
                >
                    ⚡ Arena Stark
                </Link>

                <div className="max-w-md space-y-8">
                    <h2 className="text-4xl leading-tight font-extrabold tracking-tight">
                        Os melhores eventos,{' '}
                        <span className="text-amber-400">
                            sem perder o seu lugar.
                        </span>
                    </h2>
                    <ul className="space-y-4">
                        {highlights.map(({ icon: Icon, text }) => (
                            <li
                                key={text}
                                className="flex items-start gap-3 text-gray-300"
                            >
                                <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg border border-amber-500/30 bg-amber-500/10 text-amber-400">
                                    <Icon className="size-4" />
                                </span>
                                {text}
                            </li>
                        ))}
                    </ul>
                </div>

                <p className="text-sm text-gray-500">
                    GCC267 · Projeto Integrador I · UFLA
                </p>
            </aside>

            <main className="relative flex flex-1 items-center justify-center p-6 md:p-10">
                <div className="w-full max-w-md">
                    <Link
                        href="/events"
                        className="mb-8 block text-center text-2xl font-bold tracking-tight text-amber-400 lg:hidden"
                    >
                        ⚡ Arena Stark
                    </Link>

                    <div className="rounded-2xl border border-gray-800 bg-gray-900/80 p-8 shadow-2xl shadow-black/40 backdrop-blur-sm">
                        <div className="mb-8 space-y-2">
                            <h1 className="text-2xl font-bold tracking-tight">
                                {title}
                            </h1>
                            {description && (
                                <p className="text-sm text-gray-400">
                                    {description}
                                </p>
                            )}
                        </div>
                        {children}
                    </div>

                    <p className="mt-6 text-center text-sm text-gray-500">
                        <Link
                            href="/events"
                            className="transition-colors hover:text-amber-400"
                        >
                            ← Voltar para os eventos
                        </Link>
                    </p>
                </div>
            </main>
        </div>
    );
}
