import React from 'react';
import { usePage } from '@inertiajs/react';
import TopNav from '../navigation/TopNav';
import GlobalSearch from '../navigation/GlobalSearch';
import NotificationBell from '../navigation/NotificationBell';

type Identity = { name?: string | null };
type ShellProps = {
  auth?: { user?: Identity | { data?: Identity | null } | null };
  activeProperty?: { id: string; name: string } | null;
};

export default function AppTopbar() {
  const { props } = usePage<ShellProps>();
  const rawUser = props.auth?.user;
  const user = rawUser && 'data' in rawUser ? rawUser.data : rawUser as Identity | null | undefined;
  const name = typeof user?.name === 'string' ? user.name.trim() : '';
  const property = typeof props.activeProperty?.name === 'string' && props.activeProperty.name.trim()
    ? props.activeProperty.name : 'No verified property';
  const initials = name ? name.split(/\s+/u).slice(0, 2).map(word => Array.from(word)[0]).join('').toLocaleUpperCase() : '?';
  return (
    <header className="topbar">
      <div className="topbar-brand">IVORQ</div>
      <TopNav />
      <GlobalSearch />
      <div className="topbar-right">
        <NotificationBell />
        <span className="topbar-property" title={property} aria-label={`Active property: ${property}`}>{property}</span>
        <div className="topbar-avatar" role="img" aria-label={name ? `Signed in as ${name}` : 'Account identity unavailable'} title={name || 'Account identity unavailable'}>{initials}</div>
      </div>
    </header>
  );
}
