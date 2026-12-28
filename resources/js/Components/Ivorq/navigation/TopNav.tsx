import React from 'react';
import { Link, usePage } from '@inertiajs/react';
import Icon, { type IconName } from '../primitives/Icon';

type NavItem = { href: string | null; name: IconName; label: string; color: string; match?: string[] };

const navItems: NavItem[] = [
  { href: '/', name: 'home', label: 'Home', color: '#94A3B8' },
  { href: '/frontdesk', name: 'frontdesk', label: 'Front Desk', color: '#3B82F6' },
  { href: '/housekeeping', name: 'housekeeping', label: 'Housekeeping', color: '#10B981' },
  { href: '/engineering', name: 'engineering', label: 'Engineering', color: '#F97316' },
  { href: '/operations/inventory', name: 'inventory', label: 'Inventory', color: '#6366F1' },
  { href: '/operations/procurement', name: 'procurement', label: 'Procurement', color: '#F59E0B', match: ['/operations/procurement', '/purchasing'] },
  { href: '/hris', name: 'hris', label: 'HRIS', color: '#8B5CF6' },
  { href: '/finance', name: 'finance', label: 'Finance', color: '#22C55E' },
  // No general Reports or AI Assistant workspace is registered yet. In particular,
  // the restricted Finance GL report is not an equivalent general reports module.
  { href: null, name: 'reports', label: 'Reports', color: '#06B6D4' },
  { href: null, name: 'ai', label: 'AI Assistant', color: '#A855F7' },
];

export default function TopNav() {
  const { url } = usePage();
  const pathname = url.split(/[?#]/, 1)[0];
  const matches = (prefix: string) => pathname === prefix || (prefix !== '/' && pathname.startsWith(prefix + '/'));

  return (
    <nav className="topbar-nav" aria-label="Workspace navigation">
      {navItems.map(item => {
        const children = <><Icon name={item.name} style={{ color: item.color, marginRight: '6px' }} />{item.label}</>;
        if (item.href === null) {
          return <span key={item.name} className="nav-item" role="link" aria-disabled="true" aria-label={item.label + ' (not available)'} title={item.label + ' workspace is not available yet'} style={{ opacity: 0.55, cursor: 'not-allowed' }}>{children}</span>;
        }
        const active = (item.match ?? [item.href]).some(matches);
        return <Link key={item.name} href={item.href} className={`nav-item ${active ? 'active' : ''}`} aria-current={active ? 'page' : undefined}>{children}</Link>;
      })}
    </nav>
  );
}
