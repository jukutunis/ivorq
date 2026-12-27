import React, { useEffect, useState, useRef } from 'react';
import axios from 'axios';
import { Link } from '@inertiajs/react';
import Icon from '../primitives/Icon';
import NotificationCard, { type NotificationItem } from '../notifications/NotificationCard';

export default function NotificationBell() {
  const [unreadCount, setUnreadCount] = useState(0);
  const [loadError, setLoadError] = useState(false);
  const [loadingNotifications, setLoadingNotifications] = useState(false);
  const [actionError, setActionError] = useState(false);
  const [notifications, setNotifications] = useState<NotificationItem[]>([]);
  const [isOpen, setIsOpen] = useState(false);
  const dropdownRef = useRef<HTMLDivElement>(null);

  const fetchUnreadCount = async () => {
    try {
      const res = await axios.get('/notifications/unread-count');
      setUnreadCount(res.data.count);
    } catch (e) {
      console.error(e);
    }
  };

  const fetchNotifications = async () => {
    setLoadingNotifications(true);
    try {
      setLoadError(false);
      const res = await axios.get('/notifications/data?per_page=5');
      setNotifications(res.data.data || []);
      setLoadError(false);
    } catch {
      setLoadError(true);
    } finally {
      setLoadingNotifications(false);
    }
  };

  const markAllRead = async (e: React.MouseEvent) => {
    e.preventDefault();
    try {
      setActionError(false);
      await axios.post('/notifications/mark-all-read');
      setUnreadCount(0);
      setNotifications(prev => prev.map(n => ({ ...n, is_read: true })));
    } catch {
      setActionError(true);
    }
  };

  const markRead = async (id: string) => {
    try {
      setActionError(false);
      await axios.put(`/notifications/${id}/read`);
      await fetchUnreadCount();
      setNotifications(prev => prev.map(n => n.id === id ? { ...n, is_read: true } : n));
    } catch {
      setActionError(true);
    }
  };

  useEffect(() => {
    fetchUnreadCount();
    
    // Polling every 30 seconds
    const interval = setInterval(fetchUnreadCount, 30000);
    const onChange = () => { void fetchUnreadCount(); };
    window.addEventListener('ivorq:notifications-changed', onChange);
    return () => { clearInterval(interval); window.removeEventListener('ivorq:notifications-changed', onChange); };
  }, []);

  useEffect(() => {
    if (isOpen) {
      fetchNotifications();
    }
  }, [isOpen]);

  useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
      if (dropdownRef.current && !dropdownRef.current.contains(event.target as Node)) {
        setIsOpen(false);
      }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, []);

  return (
    <div className="notification-bell" ref={dropdownRef} style={{ position: 'relative' }}>
      <button 
        aria-label="Notifications"
        aria-expanded={isOpen}
        onClick={() => {
          if (!isOpen) setLoadingNotifications(true);
          setIsOpen(!isOpen);
        }}
        style={{ background: 'none', border: 'none', cursor: 'pointer', position: 'relative', display: 'flex' }}
      >
        <Icon name="bell" style={{ width: '18px', height: '18px' }} />
        {unreadCount > 0 && (
          <div className="notification-dot" style={{
            position: 'absolute',
            top: '-4px',
            right: '-4px',
            background: 'var(--critical-red, #ef4444)',
            color: 'white',
            borderRadius: '10px',
            fontSize: '10px',
            padding: '2px 4px',
            width: 'auto',
            height: 'auto',
            minWidth: '18px',
            fontWeight: 'bold',
            lineHeight: 1
          }}>
            {unreadCount > 99 ? '99+' : unreadCount}
          </div>
        )}
      </button>

      {isOpen && (
        <div className="notification-dropdown" style={{
            position: 'fixed',
            top: '56px',
            right: '12px',
            width: 'min(350px, calc(100vw - 24px))',
            display: 'flex',
            flexDirection: 'column',
            background: 'white',
            border: '1px solid #e2e8f0',
            borderRadius: '8px',
            boxShadow: '0 10px 15px -3px rgba(0,0,0,0.1)',
            zIndex: 50,
            overflow: 'hidden'
        }}>
          <div className="notif-header" style={{
              display: 'flex', justifyContent: 'space-between', alignItems: 'center',
              padding: '12px 16px', borderBottom: '1px solid #e2e8f0', background: '#f8fafc'
          }}>
            <div style={{ fontWeight: 600, color: '#1e293b' }}>Notifications</div>
            <button
              onClick={markAllRead}
              style={{
                fontSize: '12px',
                color: 'var(--primary-500, #3b82f6)',
                background: 'none',
                border: 'none',
                cursor: 'pointer',
                fontWeight: 500,
              }}
            >
              Mark all read
            </button>
          </div>
          
          {actionError && <p role="alert" className="text-xs text-red-700 p-3">Could not update read status. Please try again.</p>}
          <div className="notif-body" style={{ maxHeight: '350px', overflowY: 'auto' }}>
            {loadingNotifications ? (
                <div role="status" style={{ padding: 16, color: "#64748b" }}>Loading notifications…</div>
            ) : loadError ? (
                <div role="alert" style={{ padding: 16, color: "#b91c1c" }}>Unable to load notifications. Try reopening the menu.</div>
            ) : notifications.length === 0 ? (
                <div style={{ padding: '24px', textAlign: 'center', color: '#64748b' }}>
                    No recent notifications
                </div>
            ) : (
                notifications.map((notif) => (
                    <NotificationCard key={notif.id} notification={notif} onMarkRead={markRead} />
                ))
            )}
          </div>
          
          <div style={{ padding: '8px', textAlign: 'center', borderTop: '1px solid #e2e8f0', background: '#f8fafc' }}>
            <Link href="/notifications" onClick={() => setIsOpen(false)} style={{
                fontSize: '13px', color: 'var(--primary-600, #2563eb)', textDecoration: 'none', fontWeight: 500
            }}>
                View All Notifications
            </Link>
          </div>
        </div>
      )}
    </div>
  );
}
