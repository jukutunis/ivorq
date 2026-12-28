import { Link, usePage } from '@inertiajs/react';
import { PropsWithChildren, useRef, useState } from 'react';
import { PageProps } from '@/Types';

function SectionLabel({ label }: { label: string }) {
    return (
        <p className="px-3 pt-5 pb-1 text-xs font-semibold text-gray-400 uppercase tracking-wider">
            {label}
        </p>
    );
}

function NavItem({ href, label, active }: { href: string; label: string; active: boolean }) {
    return (
        <Link
            href={href}
            aria-current={active ? 'page' : undefined}
            className={`flex min-h-11 items-center md:block md:min-h-0 px-3 py-1.5 rounded text-sm transition-colors focus-visible:outline-2 focus-visible:outline-blue-600 ${
                active
                    ? 'bg-blue-50 text-blue-700 font-medium'
                    : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'
            }`}
        >
            {label}
        </Link>
    );
}

function SubNavItem({ href, label, active }: { href: string; label: string; active: boolean }) {
    return (
        <Link
            href={href}
            aria-current={active ? 'page' : undefined}
            className={`flex min-h-11 items-center md:block md:min-h-0 pl-5 pr-3 py-1.5 rounded text-sm transition-colors focus-visible:outline-2 focus-visible:outline-blue-600 ${
                active
                    ? 'text-blue-700 font-medium'
                    : 'text-gray-500 hover:text-gray-800 hover:bg-gray-50'
            }`}
        >
            {label}
        </Link>
    );
}

export default function AppLayout({ children }: PropsWithChildren) {
    const { props: { auth, flash, activeProperty }, url } = usePage<PageProps>();
    const [mobileOpen, setMobileOpen] = useState(false);
    const toggleRef = useRef<HTMLButtonElement>(null);
    const currentPath = url.split(/[?#]/, 1)[0];
    const rawUser = auth.user as { name?: string | null } | { data?: { name?: string | null } | null } | null;
    const displayUser = rawUser && 'data' in rawUser ? rawUser.data : rawUser as { name?: string | null } | null;
    const name = typeof displayUser?.name === 'string' && displayUser.name.trim()
        ? displayUser.name.trim() : 'Account identity unavailable';
    const property = typeof activeProperty?.name === 'string' && activeProperty.name.trim()
        ? activeProperty.name : 'No verified property';

    const is     = (path: string) => currentPath === path;
    const starts = (path: string) => currentPath === path || currentPath.startsWith(path + '/');

    const permissions: string[] = auth.permissions ?? [];
    const can = (permission: string): boolean =>
        auth.user?.is_super_admin === true || permissions.includes(permission);

    // Housekeeping section visible if user has any housekeeping view permission
    const showHousekeeping =
        can('housekeeping.room.view') ||
        can('housekeeping.task.view') ||
        can('housekeeping.inspection.view') ||
        can('housekeeping.checklist.view');

    // PMS section visible if user has any PMS view permission
    const showPms =
        can('pms.guest.view') ||
        can('pms.reservation.view') ||
        can('pms.room-block.view') ||
        can('pms.folio.view') ||
        can('pms.rate-plan.view');

    // Inventory section visible if user has any inventory view permission
    const showInventory =
        can('inventory.category.view') ||
        can('inventory.unit.view') ||
        can('inventory.location.view') ||
        can('inventory.item.view') ||
        can('inventory.receipt.view') ||
        can('inventory.issue.view') ||
        can('inventory.transfer.view') ||
        can('inventory.adjustment.view');

    const showProcurement =
        can('purchasing.vendor.view') ||
        can('purchasing.purchase-request.view') ||
        can('purchasing.purchase-order.view');

    return (
        <div className="min-h-screen bg-gray-50 grid grid-cols-1 md:grid-cols-[14rem_minmax(0,1fr)] md:grid-rows-[auto_1fr]">

            {/* The same workspace navigation is a disclosure on small screens. */}
            <header className="row-start-1 md:col-start-2 min-w-0 bg-white border-b border-gray-200 px-3 sm:px-6 py-3 flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0 max-w-full text-sm">
                    <span className="block text-xs text-gray-500">Active property</span>
                    <span className="block break-words font-medium text-gray-900" title={property} aria-label={`Active property: ${property}`}>{property}</span>
                </div>
                <div className="flex min-w-0 max-w-full flex-wrap items-center gap-3 text-sm">
                    <Link href="/profile" className="min-w-0 break-words text-gray-600 hover:text-gray-900" title={name}>
                        {name}
                    </Link>
                    <Link href="/logout" method="post" as="button" className="min-h-11 text-gray-500 hover:text-gray-900">
                        Logout
                    </Link>
                    <button
                        ref={toggleRef}
                        type="button"
                        aria-expanded={mobileOpen}
                        aria-controls="legacy-workspace-navigation"
                        className="md:hidden min-h-11 rounded border border-gray-300 px-3 font-medium text-gray-800 hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-blue-600"
                        onClick={() => setMobileOpen(open => !open)}
                    >
                        {mobileOpen ? 'Close workspace menu' : 'Open workspace menu'}
                    </button>
                </div>
            </header>

            {/* ── Sidebar ─────────────────────────────────────────────── */}
            <aside id="legacy-workspace-navigation" className={`${mobileOpen ? 'flex' : 'hidden'} md:flex row-start-2 md:col-start-1 md:row-start-1 md:row-span-2 min-w-0 w-full md:w-56 bg-white border-b md:border-b-0 md:border-r border-gray-200 flex-col`}
                onKeyDown={event => {
                    if (event.key === 'Escape' && mobileOpen) {
                        setMobileOpen(false);
                        toggleRef.current?.focus();
                    }
                }}
            >
                {/* Brand */}
                <div className="px-4 py-4 border-b border-gray-200">
                    <Link href="/dashboard" className="font-bold text-gray-900 text-base tracking-tight">
                        IVORQ
                    </Link>
                </div>

                {/* Navigation */}
                <nav aria-label="Workspace navigation" className="flex-1 px-2 py-2 overflow-y-auto max-h-[65vh] md:max-h-none"
                    onClick={event => {
                        if (event.target instanceof Element && event.target.closest('a[href]')) {
                            setMobileOpen(false);
                        }
                    }}
                >

                    {/* Foundation */}
                    <SectionLabel label="Foundation" />
                    <NavItem href="/dashboard"   label="Dashboard"    active={is('/dashboard')} />
                    {can('property.view')    && <NavItem href="/properties"  label="Properties"   active={starts('/properties')} />}
                    {can('property.view')    && <NavItem href="/companies"   label="Companies"    active={starts('/companies')} />}
                    {can('department.view')  && <NavItem href="/departments" label="Departments"  active={starts('/departments')} />}
                    {can('user.view')        && <NavItem href="/users"       label="Users"        active={starts('/users')} />}
                    {can('role.view')        && <NavItem href="/roles"       label="Roles"        active={starts('/roles')} />}
                    {can('audit.view')       && <NavItem href="/audit"       label="Audit Log"    active={starts('/audit')} />}
                    {can('audit.view')       && <NavItem href="/security/operations" label="Security Events" active={starts('/security/operations')} />}
                    {can('activity.view')    && <NavItem href="/activity"    label="Activity Log" active={starts('/activity')} />}

                    {/* Housekeeping */}
                    {showHousekeeping && (
                        <>
                            <SectionLabel label="Housekeeping" />
                            <NavItem
                                href="/operations/housekeeping"
                                label="Dashboard"
                                active={is('/operations/housekeeping')}
                            />
                            {can('housekeeping.room.view')       && <NavItem href="/operations/rooms"          label="Rooms"       active={starts('/operations/rooms')} />}
                            {can('housekeeping.task.view')       && <NavItem href="/operations/cleaning-tasks" label="Tasks"       active={starts('/operations/cleaning-tasks')} />}
                            {can('housekeeping.inspection.view') && <NavItem href="/operations/inspections"    label="Inspections" active={starts('/operations/inspections')} />}
                            {can('housekeeping.checklist.view')  && <NavItem href="/operations/checklists"     label="Checklists"  active={starts('/operations/checklists')} />}
                        </>
                    )}

                    {/* PMS */}
                    {showPms && (
                        <>
                            <SectionLabel label="PMS" />
                            <NavItem
                                href="/operations/pms"
                                label="Dashboard"
                                active={is('/operations/pms')}
                            />
                            {can('pms.guest.view')      && <SubNavItem href="/operations/pms/guests"       label="Guests"       active={starts('/operations/pms/guests')} />}
                            {can('pms.reservation.view') && <SubNavItem href="/operations/pms/reservations" label="Reservations" active={starts('/operations/pms/reservations')} />}
                            {can('pms.room-block.view')  && <SubNavItem href="/operations/pms/room-blocks"  label="Room Blocks"  active={starts('/operations/pms/room-blocks')} />}
                            {can('pms.folio.view')       && <SubNavItem href="/operations/pms/folios"       label="Folios"       active={starts('/operations/pms/folios')} />}
                            {can('pms.rate-plan.view')   && <SubNavItem href="/operations/pms/rate-plans"   label="Rate Plans"   active={starts('/operations/pms/rate-plans')} />}
                        </>
                    )}

                    {/* Inventory */}
                    {showInventory && (
                        <>
                            <SectionLabel label="Inventory" />
                            <NavItem
                                href="/operations/inventory"
                                label="Dashboard"
                                active={is('/operations/inventory')}
                            />
                            {can('inventory.category.view')   && <SubNavItem href="/operations/inventory/categories"  label="Categories"   active={starts('/operations/inventory/categories')} />}
                            {can('inventory.unit.view')        && <SubNavItem href="/operations/inventory/units"        label="Units"        active={starts('/operations/inventory/units')} />}
                            {can('inventory.location.view')    && <SubNavItem href="/operations/inventory/locations"    label="Locations"    active={starts('/operations/inventory/locations')} />}
                            {can('inventory.item.view')        && <SubNavItem href="/operations/inventory/items"        label="Items"        active={starts('/operations/inventory/items')} />}
                            {can('inventory.item.view')        && <SubNavItem href="/operations/inventory/stock-cards"  label="Stock Cards"  active={starts('/operations/inventory/stock-cards')} />}
                            {can('inventory.receipt.view')     && <SubNavItem href="/operations/inventory/receipts"     label="Receipts"     active={starts('/operations/inventory/receipts')} />}
                            {can('inventory.issue.view')       && <SubNavItem href="/operations/inventory/issues"       label="Issues"       active={starts('/operations/inventory/issues')} />}
                            {can('inventory.transfer.view')    && <SubNavItem href="/operations/inventory/transfers"    label="Transfers"    active={starts('/operations/inventory/transfers')} />}
                            {can('inventory.adjustment.view')  && <SubNavItem href="/operations/inventory/adjustments"  label="Adjustments"  active={starts('/operations/inventory/adjustments')} />}
                        </>
                    )}

                    {showProcurement && (
                        <>
                            <SectionLabel label="Procurement" />
                            <NavItem
                                href="/operations/procurement"
                                label="Control plane"
                                active={starts('/operations/procurement')}
                            />
                        </>
                    )}

                </nav>
            </aside>

            {/* ── Main area ────────────────────────────────────────────── */}
            <div className="row-start-3 md:row-start-2 md:col-start-2 min-w-0 flex flex-col overflow-hidden">

                {/* Flash messages */}
                {flash?.success && (
                    <div className="bg-green-50 border-b border-green-200 px-6 py-2 text-sm text-green-700 flex-shrink-0">
                        {flash.success}
                    </div>
                )}
                {flash?.error && (
                    <div className="bg-red-50 border-b border-red-200 px-6 py-2 text-sm text-red-700 flex-shrink-0">
                        {flash.error}
                    </div>
                )}

                {/* Content */}
                <main className="flex-1 min-w-0 px-3 sm:px-6 py-6 sm:py-8 max-w-7xl w-full">
                    {children}
                </main>

            </div>
        </div>
    );
}
