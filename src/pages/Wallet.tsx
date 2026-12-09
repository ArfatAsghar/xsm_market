import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  Wallet as WalletIcon, Plus, ArrowUpRight, ArrowDownLeft, Copy, RefreshCw,
  CheckCircle, Clock, XCircle, Crown, Zap, Pin, ShieldCheck, Gift, History
} from 'lucide-react';
import {
  getWalletOverview,
  createCryptoTopup,
  pollCryptoTopupStatus,
  submitManualTopup,
  WalletOverviewResponse,
} from '@/services/wallet';
import { useAuth } from '@/context/useAuth';
import { useToast } from '@/components/ui/use-toast';

const PRESET_AMOUNTS = [5, 10, 25, 50, 100];
const CRYPTO_COINS = [
  { code: 'usdtbsc', label: 'USDT (BEP20 / BSC)' },
  { code: 'usdttrc20', label: 'USDT (TRC20)' },
  { code: 'btc', label: 'Bitcoin (BTC)' },
  { code: 'ltc', label: 'Litecoin (LTC)' },
  { code: 'eth', label: 'Ethereum (ETH)' },
  { code: 'sol', label: 'Solana (SOL)' },
];

const Wallet: React.FC = () => {
  const { isLoggedIn } = useAuth();
  const navigate = useNavigate();
  const { toast } = useToast();

  const [overview, setOverview] = useState<WalletOverviewResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [activeTab, setActiveTab] = useState<'transactions' | 'topups'>('transactions');

  // Top-up modal state
  const [showTopupModal, setShowTopupModal] = useState(false);
  const [topupMethod, setTopupMethod] = useState<'crypto' | 'manual'>('crypto');
  const [amount, setAmount] = useState<string>('10');
  const [selectedCoin, setSelectedCoin] = useState<string>('usdtbsc');
  const [txReference, setTxReference] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [cryptoInvoice, setCryptoInvoice] = useState<{
    id: number;
    amount: number;
    payment_id: string;
    pay_currency: string;
    pay_amount: string;
    pay_address: string;
    network?: string;
    status: string;
  } | null>(null);
  const [polling, setPolling] = useState(false);

  const loadWallet = async () => {
    try {
      setLoading(true);
      const data = await getWalletOverview();
      setOverview(data);
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message || 'Could not load wallet' });
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (isLoggedIn) loadWallet();
    else setLoading(false);
  }, [isLoggedIn]);

  // Auto-poll active crypto top-up every 10s
  useEffect(() => {
    if (!cryptoInvoice || cryptoInvoice.status === 'completed' || cryptoInvoice.status === 'expired') return;
    const timer = setInterval(async () => {
      try {
        const res = await pollCryptoTopupStatus(cryptoInvoice.id);
        if (res.status === 'completed') {
          setCryptoInvoice(prev => (prev ? { ...prev, status: 'completed' } : null));
          toast({ title: 'Top-Up Confirmed! 💰', description: `$${cryptoInvoice.amount.toFixed(2)} added to your wallet.` });
          loadWallet();
        } else if (res.status === 'expired') {
          setCryptoInvoice(prev => (prev ? { ...prev, status: 'expired' } : null));
        }
      } catch { /* ignore polling errors */ }
    }, 10000);
    return () => clearInterval(timer);
  }, [cryptoInvoice]);

  const handleStartCryptoTopup = async () => {
    const val = parseFloat(amount);
    if (isNaN(val) || val < 5) {
      toast({ variant: 'destructive', title: 'Invalid Amount', description: 'Minimum crypto top-up is $5.00.' });
      return;
    }
    try {
      setSubmitting(true);
      const inv = await createCryptoTopup(val, selectedCoin);
      setCryptoInvoice(inv);
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Top-Up Error', description: err.message });
    } finally {
      setSubmitting(false);
    }
  };

  const handleCheckStatusNow = async () => {
    if (!cryptoInvoice) return;
    try {
      setPolling(true);
      const res = await pollCryptoTopupStatus(cryptoInvoice.id);
      if (res.status === 'completed') {
        setCryptoInvoice(prev => (prev ? { ...prev, status: 'completed' } : null));
        toast({ title: 'Top-Up Confirmed! 💰', description: `New Balance: $${res.balance.toFixed(2)}` });
        loadWallet();
      } else {
        toast({ title: `Status: ${res.status}`, description: 'Waiting for blockchain confirmation...' });
      }
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message });
    } finally {
      setPolling(false);
    }
  };

  const handleManualSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const val = parseFloat(amount);
    if (isNaN(val) || val < 1) {
      toast({ variant: 'destructive', title: 'Invalid Amount', description: 'Minimum manual top-up is $1.00.' });
      return;
    }
    if (txReference.trim().length < 4) {
      toast({ variant: 'destructive', title: 'Missing Reference', description: 'Enter your Binance Order ID or TxID.' });
      return;
    }
    try {
      setSubmitting(true);
      const res = await submitManualTopup(val, txReference.trim());
      toast({ title: 'Request Submitted ✓', description: res.message });
      setTxReference('');
      setShowTopupModal(false);
      loadWallet();
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Submission Error', description: err.message });
    } finally {
      setSubmitting(false);
    }
  };

  const getTxBadge = (type: string) => {
    switch (type) {
      case 'topup': return { label: 'Top-Up', cls: 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' };
      case 'referral_bonus': return { label: 'Referral Bonus', cls: 'bg-amber-500/15 text-amber-600 dark:text-xsm-yellow' };
      case 'vip': return { label: 'VIP Plan', cls: 'bg-purple-500/15 text-purple-600 dark:text-purple-400' };
      case 'deal_fee': return { label: 'Deal Fee', cls: 'bg-blue-500/15 text-blue-600 dark:text-blue-400' };
      case 'pull_up': return { label: 'Pull Up ($2)', cls: 'bg-orange-500/15 text-orange-600 dark:text-orange-400' };
      case 'pin': return { label: '72h Pin ($5)', cls: 'bg-yellow-500/15 text-amber-600 dark:text-yellow-400' };
      default: return { label: 'Adjustment', cls: 'bg-slate-500/15 text-slate-600 dark:text-gray-300' };
    }
  };

  if (!isLoggedIn) {
    return (
      <div className="min-h-screen bg-background flex items-center justify-center p-4">
        <div className="text-center">
          <WalletIcon className="w-12 h-12 text-xsm-yellow mx-auto mb-3" />
          <h2 className="text-xl font-bold text-slate-900 dark:text-white mb-2">Login Required</h2>
          <p className="text-sm text-slate-600 dark:text-gray-400 mb-4">Sign in to view your wallet and top up balance.</p>
          <button onClick={() => navigate('/login')} className="px-5 py-2 bg-xsm-yellow text-black font-bold rounded-xl cursor-pointer">
            Log In
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-background text-foreground py-8 px-4">
      <div className="max-w-4xl mx-auto space-y-6">
        {/* Top Wallet Balance Banner */}
        <div className="rounded-2xl p-6 bg-white dark:bg-[#121212] border border-slate-200 dark:border-white/10 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div className="flex items-center gap-4">
            <div className="w-12 h-12 rounded-2xl bg-gradient-to-br from-amber-400 to-amber-500 flex items-center justify-center shadow-md">
              <WalletIcon className="w-6 h-6 text-black" />
            </div>
            <div>
              <p className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                Available Wallet Balance
              </p>
              <h1 className="text-3xl font-black text-slate-900 dark:text-white">
                {loading ? '...' : `$${(overview?.balance ?? 0).toFixed(2)}`}
              </h1>
              <p className="text-xs text-slate-500 dark:text-gray-400 mt-0.5">
                Includes top-ups &amp; referral bonuses
              </p>
            </div>
          </div>

          <div className="flex items-center gap-2">
            <button
              onClick={loadWallet}
              className="p-2.5 rounded-xl border border-slate-200 dark:border-white/15 text-slate-600 dark:text-gray-300 hover:bg-slate-100 dark:hover:bg-white/5 cursor-pointer"
              title="Refresh wallet"
            >
              <RefreshCw className="w-4 h-4" />
            </button>
            <button
              onClick={() => {
                setCryptoInvoice(null);
                setShowTopupModal(true);
              }}
              className="px-5 py-2.5 rounded-xl bg-xsm-yellow hover:brightness-105 text-black font-bold text-sm flex items-center gap-2 shadow-md cursor-pointer"
            >
              <Plus className="w-4 h-4" />
              <span>Top Up Balance</span>
            </button>
          </div>
        </div>

        {/* What You Can Pay With Wallet */}
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
          {[
            { icon: Crown, title: 'VIP Membership', price: 'From $10', desc: '1, 2, or 3 months' },
            { icon: ShieldCheck, title: 'Transaction Fee', price: 'Escrow Fee', desc: 'Instant deal unlock' },
            { icon: Zap, title: 'Instant Pull Up', price: '$2.00', desc: 'Bump listing to #1' },
            { icon: Pin, title: 'Marketplace Pin', price: '$5.00', desc: '72-hour top pin' },
          ].map((item) => {
            const Icon = item.icon;
            return (
              <div key={item.title} className="rounded-xl p-3.5 bg-white dark:bg-[#121212] border border-slate-200 dark:border-white/10">
                <div className="flex items-center justify-between mb-1.5">
                  <Icon className="w-4 h-4 text-amber-500" />
                  <span className="text-xs font-bold text-amber-600 dark:text-xsm-yellow">{item.price}</span>
                </div>
                <p className="text-xs font-bold text-slate-900 dark:text-white">{item.title}</p>
                <p className="text-[11px] text-slate-500 dark:text-gray-400">{item.desc}</p>
              </div>
            );
          })}
        </div>

        {/* History Section */}
        <div className="rounded-2xl bg-white dark:bg-[#121212] border border-slate-200 dark:border-white/10 overflow-hidden shadow-sm">
          <div className="flex items-center justify-between px-5 py-3.5 border-b border-slate-200 dark:border-white/10">
            <div className="flex items-center gap-2">
              <History className="w-4 h-4 text-amber-500" />
              <h2 className="text-sm font-bold text-slate-900 dark:text-white">Wallet Activity</h2>
            </div>
            <div className="flex items-center gap-1.5 bg-slate-100 dark:bg-black/40 p-1 rounded-lg">
              <button
                onClick={() => setActiveTab('transactions')}
                className={`px-3 py-1 rounded-md text-xs font-semibold cursor-pointer ${
                  activeTab === 'transactions'
                    ? 'bg-xsm-yellow text-black'
                    : 'text-slate-600 dark:text-gray-400 hover:text-slate-900 dark:hover:text-white'
                }`}
              >
                Transactions ({overview?.transactions.length || 0})
              </button>
              <button
                onClick={() => setActiveTab('topups')}
                className={`px-3 py-1 rounded-md text-xs font-semibold cursor-pointer ${
                  activeTab === 'topups'
                    ? 'bg-xsm-yellow text-black'
                    : 'text-slate-600 dark:text-gray-400 hover:text-slate-900 dark:hover:text-white'
                }`}
              >
                Top-Ups ({overview?.topups.length || 0})
              </button>
            </div>
          </div>

          {activeTab === 'transactions' ? (
            <div className="divide-y divide-slate-100 dark:divide-white/5">
              {(!overview?.transactions || overview.transactions.length === 0) ? (
                <div className="py-12 text-center text-sm text-slate-500 dark:text-gray-400">
                  No wallet transactions yet. Top up or refer a friend to get started!
                </div>
              ) : (
                overview.transactions.map((tx) => {
                  const badge = getTxBadge(tx.type);
                  const isCredit = tx.direction === 'credit';
                  return (
                    <div key={tx.id} className="px-5 py-3.5 flex items-center justify-between gap-3">
                      <div className="flex items-center gap-3 min-w-0">
                        <div className={`w-9 h-9 rounded-full flex items-center justify-center flex-shrink-0 ${
                          isCredit ? 'bg-emerald-500/15 text-emerald-500' : 'bg-rose-500/15 text-rose-500'
                        }`}>
                          {isCredit ? <ArrowDownLeft className="w-4 h-4" /> : <ArrowUpRight className="w-4 h-4" />}
                        </div>
                        <div className="min-w-0">
                          <div className="flex items-center gap-2 flex-wrap">
                            <span className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${badge.cls}`}>
                              {badge.label}
                            </span>
                            <span className="text-xs font-semibold text-slate-900 dark:text-white truncate">
                              {tx.description}
                            </span>
                          </div>
                          <p className="text-[11px] text-slate-400 dark:text-gray-500 mt-0.5">
                            {new Date(tx.created_at).toLocaleString()} · Balance after: ${Number(tx.balance_after).toFixed(2)}
                          </p>
                        </div>
                      </div>
                      <span className={`text-sm font-bold flex-shrink-0 ${
                        isCredit ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'
                      }`}>
                        {isCredit ? '+' : '-'}${Number(tx.amount).toFixed(2)}
                      </span>
                    </div>
                  );
                })
              )}
            </div>
          ) : (
            <div className="divide-y divide-slate-100 dark:divide-white/5">
              {(!overview?.topups || overview.topups.length === 0) ? (
                <div className="py-12 text-center text-sm text-slate-500 dark:text-gray-400">
                  No top-up requests yet.
                </div>
              ) : (
                overview.topups.map((t) => (
                  <div key={t.id} className="px-5 py-3.5 flex items-center justify-between gap-3">
                    <div>
                      <div className="flex items-center gap-2">
                        <span className="text-sm font-bold text-slate-900 dark:text-white">
                          ${Number(t.amount).toFixed(2)}
                        </span>
                        <span className="text-[11px] uppercase px-2 py-0.5 rounded bg-slate-100 dark:bg-white/10 text-slate-600 dark:text-gray-300 font-semibold">
                          {t.method === 'nowpayments' ? `Crypto (${t.pay_currency || 'USD'})` : 'Manual / Binance'}
                        </span>
                        <span className={`text-[11px] font-bold px-2 py-0.5 rounded-full inline-flex items-center gap-1 ${
                          t.status === 'completed'
                            ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                            : t.status === 'pending'
                            ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400'
                            : 'bg-rose-500/15 text-rose-500'
                        }`}>
                          {t.status === 'completed' ? <CheckCircle className="w-3 h-3" /> : t.status === 'pending' ? <Clock className="w-3 h-3" /> : <XCircle className="w-3 h-3" />}
                          {t.status}
                        </span>
                      </div>
                      <p className="text-[11px] text-slate-400 dark:text-gray-500 mt-0.5">
                        #{t.id} · {new Date(t.created_at).toLocaleString()}
                        {t.tx_reference ? ` · Ref: ${t.tx_reference}` : ''}
                      </p>
                    </div>
                  </div>
                ))
              )}
            </div>
          )}
        </div>
      </div>

      {/* Top Up Modal */}
      {showTopupModal && (
        <div
          className="fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4"
          onClick={(e) => { if (e.target === e.currentTarget) setShowTopupModal(false); }}
        >
          <div className="w-full max-w-md rounded-2xl bg-white dark:bg-[#141414] border border-slate-200 dark:border-white/15 shadow-2xl p-5 space-y-4">
            <div className="flex items-center justify-between">
              <h2 className="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                <WalletIcon className="w-4 h-4 text-xsm-yellow" />
                Top Up Wallet Balance
              </h2>
              <button
                onClick={() => setShowTopupModal(false)}
                className="text-slate-500 hover:text-slate-900 dark:text-gray-400 dark:hover:text-white text-sm font-bold cursor-pointer"
              >
                ✕
              </button>
            </div>

            {!cryptoInvoice ? (
              <>
                <div className="flex gap-2 bg-slate-100 dark:bg-black/40 p-1 rounded-xl">
                  <button
                    type="button"
                    onClick={() => setTopupMethod('crypto')}
                    className={`flex-1 py-1.5 rounded-lg text-xs font-bold cursor-pointer ${
                      topupMethod === 'crypto' ? 'bg-xsm-yellow text-black' : 'text-slate-600 dark:text-gray-400'
                    }`}
                  >
                    Instant Crypto (Auto)
                  </button>
                  <button
                    type="button"
                    onClick={() => setTopupMethod('manual')}
                    className={`flex-1 py-1.5 rounded-lg text-xs font-bold cursor-pointer ${
                      topupMethod === 'manual' ? 'bg-xsm-yellow text-black' : 'text-slate-600 dark:text-gray-400'
                    }`}
                  >
                    Direct Binance / Manual
                  </button>
                </div>

                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-gray-300 mb-1.5">
                    Amount (USD)
                  </label>
                  <div className="flex flex-wrap gap-1.5 mb-2">
                    {PRESET_AMOUNTS.map((p) => (
                      <button
                        key={p}
                        type="button"
                        onClick={() => setAmount(String(p))}
                        className={`px-3 py-1 rounded-lg text-xs font-bold border cursor-pointer ${
                          Number(amount) === p
                            ? 'bg-xsm-yellow text-black border-xsm-yellow'
                            : 'bg-slate-50 dark:bg-black/40 text-slate-700 dark:text-gray-300 border-slate-200 dark:border-white/10'
                        }`}
                      >
                        ${p}
                      </button>
                    ))}
                  </div>
                  <input
                    type="number"
                    min={topupMethod === 'crypto' ? 5 : 1}
                    step="0.01"
                    value={amount}
                    onChange={(e) => setAmount(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl border border-slate-300 dark:border-white/15 bg-white dark:bg-black/50 text-sm text-slate-900 dark:text-white"
                    placeholder="Enter amount in USD"
                  />
                </div>

                {topupMethod === 'crypto' ? (
                  <>
                    <div>
                      <label className="block text-xs font-semibold text-slate-700 dark:text-gray-300 mb-1.5">
                        Select Cryptocurrency
                      </label>
                      <select
                        value={selectedCoin}
                        onChange={(e) => setSelectedCoin(e.target.value)}
                        className="w-full px-3 py-2 rounded-xl border border-slate-300 dark:border-white/15 bg-white dark:bg-black/50 text-sm text-slate-900 dark:text-white"
                      >
                        {CRYPTO_COINS.map((c) => (
                          <option key={c.code} value={c.code}>{c.label}</option>
                        ))}
                      </select>
                    </div>
                    <button
                      type="button"
                      onClick={handleStartCryptoTopup}
                      disabled={submitting}
                      className="w-full py-2.5 rounded-xl bg-xsm-yellow hover:brightness-105 text-black font-bold text-sm cursor-pointer disabled:opacity-50"
                    >
                      {submitting ? 'Generating Invoice...' : `Continue ($${Number(amount || 0).toFixed(2)})`}
                    </button>
                  </>
                ) : (
                  <form onSubmit={handleManualSubmit} className="space-y-3">
                    <div className="p-3 rounded-xl bg-amber-500/10 border border-amber-500/30 text-xs text-slate-700 dark:text-amber-200">
                      Send USDT (BEP20/TRC20) or Binance Pay, then enter your <strong>Order ID / TxID</strong> below. Admin will verify &amp; credit your wallet.
                    </div>
                    <input
                      type="text"
                      value={txReference}
                      onChange={(e) => setTxReference(e.target.value)}
                      placeholder="Paste Binance Order ID or TxID..."
                      className="w-full px-3 py-2 rounded-xl border border-slate-300 dark:border-white/15 bg-white dark:bg-black/50 text-sm text-slate-900 dark:text-white"
                      required
                    />
                    <button
                      type="submit"
                      disabled={submitting}
                      className="w-full py-2.5 rounded-xl bg-xsm-yellow hover:brightness-105 text-black font-bold text-sm cursor-pointer disabled:opacity-50"
                    >
                      {submitting ? 'Submitting...' : 'Submit Top-Up Request'}
                    </button>
                  </form>
                )}
              </>
            ) : (
              <div className="space-y-3">
                {cryptoInvoice.status === 'completed' ? (
                  <div className="p-4 rounded-xl bg-emerald-500/15 border border-emerald-500/30 text-center space-y-2">
                    <CheckCircle className="w-8 h-8 text-emerald-500 mx-auto" />
                    <p className="text-sm font-bold text-emerald-600 dark:text-emerald-400">
                      Top-Up Confirmed! ${cryptoInvoice.amount.toFixed(2)} added.
                    </p>
                    <button
                      onClick={() => setShowTopupModal(false)}
                      className="px-4 py-1.5 rounded-lg bg-emerald-600 text-white text-xs font-bold cursor-pointer"
                    >
                      Done
                    </button>
                  </div>
                ) : (
                  <>
                    <div className="p-3 rounded-xl bg-slate-50 dark:bg-black/40 border border-slate-200 dark:border-white/10 space-y-2 text-xs">
                      <div className="flex justify-between">
                        <span className="text-slate-500 dark:text-gray-400">Exact Amount:</span>
                        <span className="font-mono font-bold text-slate-900 dark:text-white">
                          {cryptoInvoice.pay_amount} {cryptoInvoice.pay_currency.toUpperCase()}
                        </span>
                      </div>
                      <div>
                        <div className="flex items-center justify-between mb-1">
                          <span className="text-slate-500 dark:text-gray-400">Deposit Address:</span>
                          <button
                            type="button"
                            onClick={() => {
                              navigator.clipboard.writeText(cryptoInvoice.pay_address);
                              toast({ title: 'Address Copied' });
                            }}
                            className="text-amber-600 dark:text-xsm-yellow font-bold inline-flex items-center gap-1 cursor-pointer"
                          >
                            <Copy className="w-3 h-3" /> Copy
                          </button>
                        </div>
                        <p className="font-mono text-[11px] break-all text-slate-900 dark:text-white bg-white dark:bg-black/60 p-2 rounded border border-slate-200 dark:border-white/10">
                          {cryptoInvoice.pay_address}
                        </p>
                      </div>
                      <img
                        src={`https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=${encodeURIComponent(cryptoInvoice.pay_address)}`}
                        alt="Top-up QR"
                        className="mx-auto rounded-lg bg-white p-1.5 w-36 h-36"
                      />
                    </div>
                    <button
                      type="button"
                      onClick={handleCheckStatusNow}
                      disabled={polling}
                      className="w-full py-2 rounded-xl border border-slate-300 dark:border-white/15 text-xs font-bold text-slate-700 dark:text-white hover:bg-slate-50 dark:hover:bg-white/5 cursor-pointer"
                    >
                      {polling ? 'Checking...' : 'I Have Sent Payment — Check Status'}
                    </button>
                  </>
                )}
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
};

export default Wallet;
