import React, { useEffect, useState } from 'react';
import { Send, CheckCircle, Bell, Unlink, RefreshCw, Shield, ExternalLink, Copy } from 'lucide-react';
import {
  getTelegramStatus,
  generateTelegramLinkToken,
  updateTelegramPreferences,
  disconnectTelegram,
  sendTelegramTest,
  getAdminTelegramSettings,
  saveAdminTelegramSettings,
  setupTelegramWebhook,
  sendAdminTelegramTest,
  TelegramPreferences,
  TelegramStatusResponse,
} from '@/services/telegram';
import { useToast } from '@/hooks/use-toast';

interface TelegramConnectCardProps {
  isAdminMode?: boolean;
}

const TelegramConnectCard: React.FC<TelegramConnectCardProps> = ({ isAdminMode = false }) => {
  const { toast } = useToast();
  const [status, setStatus] = useState<TelegramStatusResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [connecting, setConnecting] = useState(false);
  const [testing, setTesting] = useState(false);
  const [deepLink, setDeepLink] = useState<string | null>(null);
  const [linkToken, setLinkToken] = useState<string | null>(null);

  // Admin settings state
  const [adminChatId, setAdminChatId] = useState('');
  const [webhookUrl, setWebhookUrl] = useState('');
  const [savingAdmin, setSavingAdmin] = useState(false);

  const loadStatus = async () => {
    try {
      const data = await getTelegramStatus();
      setStatus(data);
      if (data.connected) setDeepLink(null);
      if (isAdminMode) {
        try {
          const adm = await getAdminTelegramSettings();
          setAdminChatId(adm.adminChatId || '');
          setWebhookUrl(adm.webhookUrl || '');
        } catch {
          // ignore if not admin
        }
      }
    } catch (err) {
      console.error('Failed to load Telegram status:', err);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadStatus();
  }, [isAdminMode]);

  const handleConnect = async () => {
    try {
      setConnecting(true);
      const data = await generateTelegramLinkToken();
      setDeepLink(data.deepLink);
      setLinkToken(data.token);
      window.open(data.deepLink, '_blank', 'noopener,noreferrer');
      toast({
        title: 'Telegram Bot Opened ✈️',
        description: 'Tap START in @' + data.botUsername + ', then click Refresh Status here.',
      });
    } catch (err: any) {
      toast({
        variant: 'destructive',
        title: 'Connection Error',
        description: err.message || 'Could not generate Telegram link',
      });
    } finally {
      setConnecting(false);
    }
  };

  const handleTogglePref = async (key: keyof TelegramPreferences) => {
    if (!status) return;
    const updated: TelegramPreferences = {
      ...status.preferences,
      [key]: !status.preferences[key],
    };
    setStatus({ ...status, preferences: updated });
    try {
      await updateTelegramPreferences(updated);
      toast({ title: 'Preferences Saved ✅' });
    } catch (err: any) {
      toast({
        variant: 'destructive',
        title: 'Save Failed',
        description: err.message || 'Could not update preferences',
      });
    }
  };

  const handleDisconnect = async () => {
    try {
      await disconnectTelegram();
      toast({ title: 'Telegram Disconnected' });
      loadStatus();
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message });
    }
  };

  const handleTest = async () => {
    try {
      setTesting(true);
      const res = await sendTelegramTest();
      toast({ title: 'Test Sent! ✈️', description: res.message });
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Test Failed', description: err.message });
    } finally {
      setTesting(false);
    }
  };

  const handleSaveAdminChatId = async () => {
    try {
      setSavingAdmin(true);
      await saveAdminTelegramSettings(adminChatId);
      toast({ title: 'Admin Group ID Saved ✅' });
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Save Failed', description: err.message });
    } finally {
      setSavingAdmin(false);
    }
  };

  const handleSetupWebhook = async () => {
    try {
      setSavingAdmin(true);
      const res = await setupTelegramWebhook();
      setWebhookUrl(res.webhookUrl);
      toast({ title: 'Webhook Registered ✅', description: res.webhookUrl });
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Webhook Error', description: err.message });
    } finally {
      setSavingAdmin(false);
    }
  };

  const handleAdminTest = async () => {
    try {
      setTesting(true);
      await sendAdminTelegramTest();
      toast({ title: 'Admin Alert Sent! ✈️', description: 'Check your Telegram.' });
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message });
    } finally {
      setTesting(false);
    }
  };

  if (loading) {
    return (
      <div className="xsm-card p-5 animate-pulse">
        <div className="h-5 w-48 bg-xsm-medium-gray/40 rounded mb-2" />
        <div className="h-4 w-72 bg-xsm-medium-gray/30 rounded" />
      </div>
    );
  }

  return (
    <div className="xsm-card p-5 border border-sky-500/30 bg-gradient-to-br from-sky-950/15 via-xsm-dark-gray to-xsm-dark-gray">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="flex items-start gap-3">
          <div className="w-10 h-10 rounded-xl bg-sky-500/20 border border-sky-400/40 flex items-center justify-center flex-shrink-0">
            <Send className="w-5 h-5 text-sky-400" />
          </div>
          <div>
            <div className="flex items-center gap-2 flex-wrap">
              <h3 className="text-base font-bold text-white">Admin Telegram Alerts</h3>
              {status?.connected ? (
                <span className="inline-flex items-center gap-1 text-[11px] font-bold px-2 py-0.5 rounded-full bg-emerald-500/20 text-emerald-400 border border-emerald-500/40">
                  <CheckCircle className="w-3 h-3" />
                  Connected {status.telegramUsername ? `(@${status.telegramUsername})` : ''}
                </span>
              ) : (
                <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full bg-gray-500/20 text-gray-400 border border-gray-500/30">
                  Not Connected
                </span>
              )}
            </div>
            <p className="text-xs text-xsm-light-gray mt-1">
              Admins only: receive real-time Telegram alerts for pending &amp; edited listings, chat agent requests, deals, KYC submissions, and support messages.
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2 flex-wrap">
          {status?.connected ? (
            <>
              <button
                onClick={handleTest}
                disabled={testing}
                className="px-3 py-1.5 rounded-lg bg-sky-500/20 hover:bg-sky-500/30 text-sky-300 border border-sky-400/40 text-xs font-semibold transition-colors cursor-pointer"
              >
                {testing ? 'Sending...' : 'Send Test'}
              </button>
              <button
                onClick={handleDisconnect}
                className="px-3 py-1.5 rounded-lg bg-red-500/15 hover:bg-red-500/25 text-red-400 border border-red-500/30 text-xs font-semibold flex items-center gap-1 transition-colors cursor-pointer"
              >
                <Unlink className="w-3.5 h-3.5" />
                Disconnect
              </button>
            </>
          ) : (
            <>
              <button
                onClick={handleConnect}
                disabled={connecting}
                className="px-4 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-white text-xs font-bold flex items-center gap-1.5 shadow-md transition-colors cursor-pointer"
              >
                <Send className="w-3.5 h-3.5" />
                {connecting ? 'Generating...' : 'Connect Telegram'}
              </button>
              <button
                onClick={loadStatus}
                className="p-2 rounded-lg bg-xsm-medium-gray/40 hover:bg-xsm-medium-gray/60 text-xsm-light-gray text-xs transition-colors cursor-pointer"
                title="Refresh connection status"
              >
                <RefreshCw className="w-4 h-4" />
              </button>
            </>
          )}
        </div>
      </div>

      {deepLink && !status?.connected && (
        <div className="mt-3 p-3 rounded-lg bg-sky-500/10 border border-sky-500/30 text-xs text-sky-200 space-y-2">
          <div className="flex items-center justify-between gap-2 flex-wrap">
            <span>
              1. Open the bot and tap <strong>START</strong>. 2. Click <strong>Refresh</strong> once started.
            </span>
            <div className="flex items-center gap-3 flex-wrap">
              {linkToken && (
                <a
                  href={`tg://resolve?domain=${status?.botUsername || 'xsm_market_bot'}&start=${linkToken}`}
                  className="inline-flex items-center gap-1 text-emerald-400 hover:underline font-semibold"
                >
                  Open in Telegram App <ExternalLink className="w-3 h-3" />
                </a>
              )}
              <a
                href={deepLink}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1 text-sky-400 hover:underline font-semibold"
              >
                Open @{status?.botUsername || 'xsm_market_bot'} <ExternalLink className="w-3 h-3" />
              </a>
            </div>
          </div>
          {linkToken && (
            <div className="flex items-center justify-between gap-2 flex-wrap pt-2 border-t border-sky-500/20">
              <span className="text-[11px] text-sky-300/90">
                If <code>t.me</code> is blocked in your browser, paste this command to <strong>@{status?.botUsername || 'xsm_market_bot'}</strong> in Telegram:
              </span>
              <button
                type="button"
                onClick={() => {
                  navigator.clipboard.writeText(`/start ${linkToken}`);
                  toast({ title: 'Command Copied', description: `Paste /start ${linkToken} into @${status?.botUsername || 'xsm_market_bot'}` });
                }}
                className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-sky-500/20 hover:bg-sky-500/30 text-sky-300 border border-sky-400/30 font-mono text-[11px] cursor-pointer"
              >
                <Copy className="w-3 h-3" /> Copy /start command
              </button>
            </div>
          )}
        </div>
      )}

      {status?.connected && (
        <div className="mt-4 pt-3 border-t border-xsm-medium-gray/30 grid grid-cols-2 sm:grid-cols-5 gap-2">
          {(
            [
              { key: 'all', label: 'All Alerts' },
              { key: 'messages', label: 'New Messages' },
              { key: 'deals', label: 'Deal Updates' },
              { key: 'listings', label: 'Listing Status' },
              { key: 'kyc', label: 'KYC Updates' },
            ] as { key: keyof TelegramPreferences; label: string }[]
          ).map((item) => (
            <label
              key={item.key}
              className="flex items-center gap-2 text-xs text-xsm-light-gray cursor-pointer select-none bg-xsm-black/40 px-2.5 py-2 rounded-lg border border-xsm-medium-gray/30 hover:border-sky-500/40"
            >
              <input
                type="checkbox"
                checked={status.preferences[item.key]}
                onChange={() => handleTogglePref(item.key)}
                className="accent-sky-500 w-3.5 h-3.5"
              />
              <span>{item.label}</span>
            </label>
          ))}
        </div>
      )}

      {isAdminMode && (
        <div className="mt-4 pt-4 border-t border-amber-500/30 space-y-3">
          <div className="flex items-center gap-2 text-xs font-bold text-amber-400">
            <Shield className="w-4 h-4" />
            <span>Admin Broadcast Channel / Group Settings</span>
          </div>
          <p className="text-[11px] text-xsm-light-gray">
            Note: Any admin who connects their own Telegram above automatically receives admin alerts. Optionally enter a Telegram Group/Channel Chat ID below (send <code>/chatid</code> to @{status?.botUsername || 'xsm_market_bot'} in your group to get it).
          </p>
          <div className="flex flex-col sm:flex-row gap-2">
            <input
              type="text"
              value={adminChatId}
              onChange={(e) => setAdminChatId(e.target.value)}
              placeholder="Optional Admin Group/Channel Chat ID (e.g. -1001234567890)"
              className="xsm-input flex-1 text-xs py-2 px-3 rounded-lg"
            />
            <button
              onClick={handleSaveAdminChatId}
              disabled={savingAdmin}
              className="px-3 py-2 rounded-lg bg-xsm-yellow text-black text-xs font-bold hover:bg-yellow-400 cursor-pointer"
            >
              Save ID
            </button>
            <button
              onClick={handleSetupWebhook}
              disabled={savingAdmin}
              className="px-3 py-2 rounded-lg bg-xsm-medium-gray/50 hover:bg-xsm-medium-gray text-white text-xs font-semibold cursor-pointer"
              title="Register production webhook with Telegram"
            >
              Sync Webhook
            </button>
            <button
              onClick={handleAdminTest}
              disabled={testing}
              className="px-3 py-2 rounded-lg bg-amber-500/20 hover:bg-amber-500/30 text-amber-300 border border-amber-500/40 text-xs font-semibold cursor-pointer"
            >
              Test Admin Alert
            </button>
          </div>
          {webhookUrl && (
            <p className="text-[10px] text-emerald-400 flex items-center gap-1">
              <Bell className="w-3 h-3" /> Active Webhook: {webhookUrl}
            </p>
          )}
        </div>
      )}
    </div>
  );
};

export default TelegramConnectCard;
