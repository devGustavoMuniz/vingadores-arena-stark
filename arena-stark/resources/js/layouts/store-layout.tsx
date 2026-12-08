import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';

type StoreProps = {
    auth: { user: { name: string } | null; can?: { painel?: boolean } };
    flash?: { success?: string | null; error?: string | null };
    degraded?: boolean;
    infraDegraded?: boolean;
};

/**
 * Layout da loja: cabeçalho, mensagens (flash) e aviso de modo degradado.
 * O aviso aparece quando o backend serviu a página sem uma dependência
 * (MySQL ou Redis fora) — a loja continua no ar, só avisa.
 */
export default function StoreLayout({ children }: { children: ReactNode }) {
    const { auth, flash, degraded, infraDegraded } =
        usePage<StoreProps>().props;
    const url = usePage().url;

    const nav = [
        { href: '/events', label: 'Eventos' },
        ...(auth.user ? [{ href: '/orders', label: 'Minhas compras' }] : []),
        // Só o perfil admin vê o painel (a rota também barra o cliente com 403).
        ...(auth.can?.painel ? [{ href: '/painel', label: 'Painel' }] : []),
    ];

    return (
        <div className="min-h-screen bg-gray-950 text-white">
            <header className="sticky top-0 z-10 border-b border-gray-800 bg-gray-900/80 backdrop-blur-md">
                <div className="mx-auto flex max-w-6xl items-center justify-between px-4 py-4">
                    <Link
                        href="/events"
                        className="text-xl font-bold tracking-tight text-amber-400"
                    >
                        ⚡ Arena Stark
                    </Link>
                    <nav className="flex items-center gap-5 text-sm text-gray-400">
                        {nav.map((item) => (
                            <Link
                                key={item.href}
                                href={item.href}
                                className={`transition-colors hover:text-white ${url.startsWith(item.href) ? 'text-white' : ''}`}
                            >
                                {item.label}
                            </Link>
                        ))}
                        {auth.user ? (
                            <Link
                                href="/logout"
                                method="post"
                                as="button"
                                className="rounded-lg border border-gray-700 px-3 py-1.5 transition-colors hover:border-gray-500 hover:text-white"
                            >
                                Sair ({auth.user.name.split(' ')[0]})
                            </Link>
                        ) : (
                            <Link
                                href="/login"
                                className="rounded-lg bg-amber-500 px-3 py-1.5 font-semibold text-gray-900 hover:bg-amber-400"
                            >
                                Entrar
                            </Link>
                        )}
                    </nav>
                </div>
            </header>

            <div className="mx-auto max-w-6xl space-y-3 px-4 pt-4 empty:hidden">
                {(degraded || infraDegraded) && (
                    <div
                        role="status"
                        className="rounded-xl border border-yellow-500/40 bg-yellow-500/10 px-4 py-3 text-sm text-yellow-200"
                    >
                        ⚠️ Operando em modo degradado: parte da infraestrutura
                        está fora do ar. Os dados exibidos podem estar alguns
                        instantes desatualizados, mas a loja continua
                        funcionando.
                    </div>
                )}
                {flash?.success && (
                    <div
                        role="status"
                        className="rounded-xl border border-emerald-500/40 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200"
                    >
                        {flash.success}
                    </div>
                )}
                {flash?.error && (
                    <div
                        role="alert"
                        className="rounded-xl border border-red-500/40 bg-red-500/10 px-4 py-3 text-sm text-red-200"
                    >
                        {flash.error}
                    </div>
                )}
            </div>

            {children}
        </div>
    );
}
