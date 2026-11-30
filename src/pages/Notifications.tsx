import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { FaBell, FaBan, FaTag, FaCheckCircle, FaEnvelope, FaCheck } from 'react-icons/fa';
import { Send, X } from 'lucide-react';
import { useNotifications } from '@/context/NotificationContext';
import { useAuth } from '@/context/useAuth';
import { getTelegramStatus } from '@/services/telegram';
import TelegramConnectCard from '@/components/TelegramConnectCard';

const Notifications: React.FC = () => {
  const { inAppNotifications, markRead, markAllRead, unreadBellCount } = useNotifications();
  const { isLoggedIn } = useAuth();
  const navigate = useNavigate();

  const [showTelegramPopup, setShowTelegramPopup] = useState(false);
  const [telegramConnected, setTelegramConnected] = useState<boolean | null>(null);

  useEffect(() => {
    if (!isLoggedIn) return;
    let mounted = true;
    getTelegramStatus()
      .then((res) => {
        if (!mounted) return;
        setTelegramConnected(res.connected);
        if (!res.connected) {
          setShowTelegramPopup(true);
        }
      })
      .catch(() => {
        // Silent fail so notifications list is never blocked
      });
    return () => {
      mounted = false;
    };
  }, [isLoggedIn]);

  // Only show ban/unban/deal notifications
  const bellNotifs = inAppNotifications.filter(n => ['ban', 'unban', 'deal'].includes(n.type));

  if (!isLoggedIn) {
    return (
      <div className="min-h-screen bg-background flex items-center justify-center">
        <div className="text-center">
          <FaBell className="text-5xl text-slate-400 dark:text-gray-700 mx-auto mb-4" />
          <h2 className="text-slate-900 dark:text-white text-xl font-bold mb-2">Login Required</h2>
          <p className="text-slate-600 dark:text-gray-400 mb-6">Please log in to view your notifications.</p>
          <button
            onClick={() => navigate('/login')}
            className="px-6 py-2.5 bg-xsm-yellow text-black font-bold rounded-xl hover:brightness-110 transition cursor-pointer"
          >
            Log In
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-background text-foreground">
      <div className="max-w-2xl mx-auto px-4 sm:px-6 pt-8 pb-16">
        <div className="flex items-center justify-between mb-6 flex-wrap gap-3">
          <div className="flex items-center gap-3">
            <div
              className="w-10 h-10 rounded-xl flex items-center justify-center shadow-sm"
              style={{ background: 'linear-gradient(135deg,#ffd000,#ff9000)' }}
            >
              <FaBell className="text-black text-base" />
            </div>
            <div>
              <h1 className="text-slate-900 dark:text-white text-xl font-extrabold tracking-tight">Notifications</h1>
              <p className="text-slate-500 dark:text-gray-400 text-xs">Bans, deals, and platform events</p>
            </div>
            {unreadBellCount > 0 && (
              <span className="bg-xsm-yellow text-black text-[11px] font-extrabold px-2 py-0.5 rounded-full">
                {unreadBellCount} new
              </span>
            )}
          </div>

          <div className="flex items-center gap-2">
            <button
              onClick={() => setShowTelegramPopup(true)}
              className={`flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-lg border transition-colors cursor-pointer ${
                telegramConnected
                  ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border-emerald-500/30 hover:bg-emerald-500/20'
                  : 'bg-sky-500/10 text-sky-600 dark:text-sky-400 border-sky-500/30 hover:bg-sky-500/20'
              }`}
            >
              <Send className="w-3.5 h-3.5" />
              <span>{telegramConnected ? 'Telegram Connected ✓' : 'Connect Telegram'}</span>
            </button>

            {unreadBellCount > 0 && (
              <button
                onClick={markAllRead}
                className="flex items-center gap-1.5 text-xs text-slate-600 dark:text-gray-300 hover:text-amber-600 dark:hover:text-xsm-yellow transition-colors border border-slate-200 dark:border-white/15 hover:border-xsm-yellow/40 px-3 py-1.5 rounded-lg cursor-pointer"
              >
                <FaCheck className="text-[10px]" /> Mark all read
              </button>
            )}
          </div>
        </div>

        <div className="rounded-2xl overflow-hidden bg-white dark:bg-[#111111] border border-slate-200 dark:border-white/10 shadow-sm dark:shadow-[0_20px_60px_rgba(0,0,0,0.7)]">
          {bellNotifs.length === 0 ? (
            <div className="flex flex-col items-center justify-center py-20 gap-3">
              <FaBell className="text-5xl text-slate-300 dark:text-gray-700" />
              <p className="text-slate-700 dark:text-gray-300 text-base font-semibold">No notifications yet</p>
              <p className="text-slate-500 dark:text-gray-500 text-sm">Ban events and deal updates will appear here.</p>
            </div>
          ) : (
            bellNotifs.map((n, idx) => (
              <button
                key={n.id}
                onClick={() => {
                  markRead(n.id);
                  if (n.link) navigate(n.link);
                }}
                className={`flex items-start gap-4 w-full px-5 py-4 text-left transition-colors hover:bg-slate-50 dark:hover:bg-white/[0.04] cursor-pointer ${
                  !n.isRead ? 'bg-amber-50/70 dark:bg-xsm-yellow/[0.04]' : ''
                } ${idx < bellNotifs.length - 1 ? 'border-b border-slate-100 dark:border-white/5' : ''}`}
              >
                <div className={`mt-0.5 w-10 h-10 rounded-full flex items-center justify-center flex-shrink-0 ${
                  n.type === 'ban' ? 'bg-red-500/15 dark:bg-red-500/20' :
                  n.type === 'unban' ? 'bg-emerald-500/15 dark:bg-emerald-500/20' :
                  !n.isRead ? 'bg-amber-500/15 dark:bg-xsm-yellow/15' : 'bg-slate-100 dark:bg-white/5'
                }`}>
                  {n.type === 'ban' ? (
                    <FaBan className="text-sm text-red-500 dark:text-red-400" />
                  ) : n.type === 'unban' ? (
                    <FaCheckCircle className="text-sm text-emerald-600 dark:text-emerald-400" />
                  ) : n.type === 'deal' ? (
                    <FaTag className={`text-sm ${!n.isRead ? 'text-amber-600 dark:text-xsm-yellow' : 'text-slate-400 dark:text-gray-500'}`} />
                  ) : (
                    <FaEnvelope className={`text-sm ${!n.isRead ? 'text-amber-600 dark:text-xsm-yellow' : 'text-slate-400 dark:text-gray-500'}`} />
                  )}
                </div>
                <div className="flex-1 min-w-0">
                  <div className="flex items-center justify-between gap-2">
                    <p className={`text-sm font-bold truncate ${
                      n.type === 'ban' ? 'text-red-600 dark:text-red-400' :
                      n.type === 'unban' ? 'text-emerald-600 dark:text-emerald-400' :
                      !n.isRead ? 'text-amber-700 dark:text-xsm-yellow' : 'text-slate-900 dark:text-gray-200'
                    }`}>
                      {n.title}
                    </p>
                    {!n.isRead && (
                      <span className="w-2.5 h-2.5 bg-amber-500 dark:bg-xsm-yellow rounded-full flex-shrink-0 shadow-[0_0_8px_#ffd000]" />
                    )}
                  </div>
                  <p className={`text-sm leading-snug mt-1 ${!n.isRead ? 'text-slate-900 dark:text-white font-medium' : 'text-slate-600 dark:text-gray-400'}`}>
                    {n.message}
                  </p>
                  <p className="text-[11px] text-slate-400 dark:text-gray-500 mt-1.5">
                    {new Date(n.createdAt).toLocaleString([], {
                      year: 'numeric', month: 'short', day: 'numeric',
                      hour: '2-digit', minute: '2-digit'
                    })}
                  </p>
                </div>
              </button>
            ))
          )}
        </div>
      </div>

      {/* Telegram Connect Popup (auto-opens only when Telegram is NOT connected) */}
      {showTelegramPopup && (
        <div
          className="fixed inset-0 z-50 bg-black/60 backdrop-blur-sm flex items-center justify-center p-4"
          onClick={(e) => { if (e.target === e.currentTarget) setShowTelegramPopup(false); }}
        >
          <div className="relative w-full max-w-lg rounded-2xl bg-white dark:bg-[#141414] border border-slate-200 dark:border-sky-500/30 shadow-2xl p-5">
            <div className="flex items-center justify-between mb-3">
              <div className="flex items-center gap-2">
                <Send className="w-4 h-4 text-sky-500" />
                <h2 className="text-sm font-bold text-slate-900 dark:text-white">
                  {telegramConnected ? 'Telegram Notification Settings' : 'Never Miss an Update on XSM Market'}
                </h2>
              </div>
              <button
                onClick={() => setShowTelegramPopup(false)}
                className="p-1 rounded-lg text-slate-500 hover:text-slate-900 dark:text-gray-400 dark:hover:text-white cursor-pointer"
                aria-label="Close popup"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <TelegramConnectCard />

            <div className="mt-3 flex justify-end">
              <button
                onClick={() => setShowTelegramPopup(false)}
                className="text-xs text-slate-500 hover:text-slate-800 dark:text-gray-400 dark:hover:text-white px-3 py-1.5 cursor-pointer"
              >
                {telegramConnected ? 'Close' : 'Maybe Later'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default Notifications;
