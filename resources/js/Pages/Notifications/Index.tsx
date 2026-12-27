import React, { useState, useEffect } from 'react';
import '../../../css/ivorq-prototype.css';
import IvorqLayout from '@/Layouts/IvorqLayout';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import NotificationList from '@/Components/Ivorq/notifications/NotificationList';
import type { NotificationItem } from '@/Components/Ivorq/notifications/NotificationCard';
import Icon from '@/Components/Ivorq/primitives/Icon';

export default function NotificationIndex() {
  const [notifications, setNotifications] = useState<NotificationItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [actionError, setActionError] = useState(false);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);

  const fetchNotifications = async (pageNum = 1) => {
    try {
      setLoading(true);
      setLoadError(false);
      const res = await axios.get(`/notifications/data?page=${pageNum}&per_page=20`);
      if (pageNum === 1) {
        setNotifications(res.data.data);
      } else {
        setNotifications(prev => [...prev, ...res.data.data]);
      }
      setHasMore(res.data.next_page_url !== null);
      setPage(pageNum);
    } catch {
      setLoadError(true);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchNotifications();
  }, []);

  const markAllRead = async () => {
    try {
      setActionError(false);
      await axios.post('/notifications/mark-all-read');
      setNotifications(prev => prev.map(n => ({ ...n, is_read: true })));
      window.dispatchEvent(new Event('ivorq:notifications-changed'));
    } catch {
      setActionError(true);
    }
  };

  const markRead = async (id: string) => {
    try {
      setActionError(false);
      await axios.put(`/notifications/${id}/read`);
      setNotifications(prev => prev.map(n => n.id === id ? { ...n, is_read: true } : n));
      window.dispatchEvent(new Event('ivorq:notifications-changed'));
    } catch {
      setActionError(true);
    }
  };

  return (
    <IvorqLayout>
      <Head title="Notification Center" />
      
      <div className="workspace" style={{ padding: '24px', maxWidth: '800px', marginLeft: 'auto', marginRight: 'auto' }}>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '24px' }}>
          <h1 style={{ fontSize: '24px', fontWeight: 600, color: '#0f172a', display: 'flex', alignItems: 'center', gap: '8px' }}>
            <Icon name="bell" />
            Notification Center
          </h1>
          <button
            onClick={markAllRead}
            style={{
              padding: '8px 16px',
              background: 'white',
              border: '1px solid #cbd5e1',
              borderRadius: '6px',
              cursor: 'pointer',
              fontWeight: 500,
              color: '#334155'
            }}
          >
            Mark All as Read
          </button>
        </div>

        {actionError && <p role="alert" className="text-sm text-red-700 mb-3">Could not update read status. Please try again.</p>}
        <div style={{ background: 'white', borderRadius: '8px', border: '1px solid #e2e8f0', overflow: 'hidden' }}>
          {loadError ? (
            <div role="alert" style={{ padding: 24, color: "#b91c1c" }}>Unable to load notifications. <button onClick={() => fetchNotifications(1)} className="underline">Retry</button></div>
          ) : loading && page === 1 ? (
            <div style={{ padding: '32px', textAlign: 'center', color: '#64748b' }}>Loading...</div>
          ) : (
            <NotificationList notifications={notifications} onMarkRead={markRead} />
          )}

          {hasMore && (
            <div style={{ padding: '16px', textAlign: 'center', borderTop: '1px solid #e2e8f0' }}>
              <button
                onClick={() => fetchNotifications(page + 1)}
                disabled={loading}
                style={{
                  padding: '8px 16px',
                  background: 'none',
                  border: '1px solid #cbd5e1',
                  borderRadius: '6px',
                  cursor: loading ? 'not-allowed' : 'pointer',
                  color: '#334155'
                }}
              >
                {loading ? 'Loading...' : 'Load More'}
              </button>
            </div>
          )}
        </div>
      </div>
    </IvorqLayout>
  );
}
