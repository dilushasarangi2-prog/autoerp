/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { DASHBOARD_PATH, MY_TAX_CERTIFICATES_PATH, PLATFORM_HOME_PATH } from '@/app/routePaths';
import { useAuth } from '@/modules/auth/AuthProvider';
import { useTenantRouteAccess } from '@/modules/auth/useTenantRouteAccess';
import { Button } from '@/shared/components/Button';
import type { NavigationMatch, NavigationSection } from '@/app/navigation/navigationTypes';
import { Breadcrumbs } from './Breadcrumbs';
import { OrganizationUnitSwitcher } from './OrganizationUnitSwitcher';
import { QuickAccessMenu } from './QuickAccessMenu';

export function AppHeader({
    collapsed,
    match,
    mode,
    homePath = mode === 'platform' ? PLATFORM_HOME_PATH : DASHBOARD_PATH,
    homeLabel = mode === 'platform' ? 'Platform' : 'Dashboard',
    sections,
    onToggleCollapsed,
    onOpenMobile,
}: {
    collapsed: boolean;
    match: NavigationMatch | null;
    mode: 'tenant' | 'platform';
    homePath?: string;
    homeLabel?: string;
    sections: NavigationSection[];
    onToggleCollapsed: () => void;
    onOpenMobile: () => void;
}) {
    const auth = useAuth();
    const canOpenTaxCertificates = useTenantRouteAccess(MY_TAX_CERTIFICATES_PATH);
    const navigate = useNavigate();
    const [loggingOut, setLoggingOut] = useState(false);
    const profileRef = useRef<HTMLDetailsElement>(null);
    const accountName = auth.user?.name || auth.user?.email || 'User';
    const accountInitials = userInitials(auth.user?.name || auth.user?.email);

    useEffect(() => {
        const handlePointerDown = (event: PointerEvent) => {
            const menu = profileRef.current;
            if (!menu?.open) return;
            if (event.target instanceof Node && !menu.contains(event.target)) {
                menu.removeAttribute('open');
            }
        };

        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && profileRef.current?.open) {
                profileRef.current.removeAttribute('open');
                profileRef.current.querySelector('summary')?.focus();
            }
        };

        document.addEventListener('pointerdown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);
        return () => {
            document.removeEventListener('pointerdown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, []);

    return (
        <header className="app-header sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-slate-200/80 bg-white/95 px-4 backdrop-blur-md shadow-2xs sm:px-6">
            <button
                type="button"
                className="inline-flex h-10 w-10 items-center justify-center rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 lg:hidden"
                onClick={onOpenMobile}
                aria-label="Open navigation"
                aria-controls="app-sidebar"
            >
                <MenuIcon />
            </button>
            <button
                type="button"
                className="hidden h-10 w-10 items-center justify-center rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 lg:inline-flex"
                onClick={onToggleCollapsed}
                aria-label={collapsed ? 'Expand navigation' : 'Collapse navigation'}
                aria-controls="app-sidebar"
                aria-expanded={!collapsed}
            >
                <MenuIcon />
            </button>

            <div className="min-w-0 flex-1">
                <Breadcrumbs
                    match={match}
                    homePath={homePath}
                    homeLabel={homeLabel}
                />
            </div>

            {mode === 'tenant' && <OrganizationUnitSwitcher />}

            {mode === 'tenant' && <QuickAccessMenu sections={sections} activeItemId={match?.item.id ?? null} />}

            <div className="hidden min-w-0 items-center gap-3 md:flex">
                <div className="min-w-0 text-right">
                    <p className="truncate text-sm font-semibold text-slate-800">
                        {mode === 'platform' ? 'Platform Administration' : auth.organizationUnit?.name ?? auth.tenant?.name ?? 'Tenant workspace'}
                    </p>
                    <p className="truncate text-xs text-slate-500">
                        {mode === 'platform' ? 'SaaS control plane' : auth.tenant?.name ?? 'Tenant context'}
                    </p>
                </div>
                <span className="h-8 w-px bg-slate-200" aria-hidden="true" />
            </div>

            <details
                ref={profileRef}
                className="group relative"
                onClick={(event) => {
                    const target = event.target;
                    if (target instanceof Element && target.closest('button, a')) {
                        profileRef.current?.removeAttribute('open');
                    }
                }}
            >
                <summary className="flex min-h-10 cursor-pointer list-none [&::-webkit-details-marker]:hidden items-center gap-2 rounded-lg px-2 text-sm font-semibold text-slate-700 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500" aria-haspopup="true">
                    <span className="flex h-8 w-8 items-center justify-center rounded-full bg-blue-600 text-xs font-bold text-white shadow-2xs">
                        {accountInitials}
                    </span>
                    <span className="sr-only sm:not-sr-only sm:block sm:max-w-36 sm:truncate">{accountName}</span>
                    <span className="sr-only">account menu</span>
                    <svg viewBox="0 0 20 20" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
                        <path d="m6 8 4 4 4-4" />
                    </svg>
                </summary>
                <div className="absolute right-0 mt-2 w-64 rounded-xl border border-slate-200 bg-white p-3 shadow-xl">
                    <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Profile</p>
                    <p className="mt-2 truncate text-sm font-semibold text-slate-900">{auth.user?.name ?? 'AutoERP user'}</p>
                    <p className="truncate text-xs text-slate-500">{auth.user?.email ?? 'No email address'}</p>
                    <div className="mt-3 border-t border-slate-100 pt-2">
                        {mode === 'tenant' && canOpenTaxCertificates && <Link to={MY_TAX_CERTIFICATES_PATH}
                            className="flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-slate-700 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-blue-500">
                            My tax certificates
                        </Link>}
                        <Button
                            variant="ghost"
                            loading={loggingOut}
                            className="w-full justify-start px-3"
                            onClick={async () => {
                                setLoggingOut(true);
                                try {
                                    await auth.logout();
                                } finally {
                                    setLoggingOut(false);
                                    navigate('/login', { replace: true });
                                }
                            }}
                        >
                            Logout
                        </Button>
                    </div>
                </div>
            </details>
        </header>
    );
}

function userInitials(value?: string | null): string {
    return (value ?? 'AU')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase())
        .join('');
}

function MenuIcon() {
    return (
        <svg viewBox="0 0 24 24" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
            <path d="M4 7h16M4 12h16M4 17h16" />
        </svg>
    );
}
