import React, { useEffect, useState } from 'react';
import { Wallet, CheckCircle, XCircle, RefreshCw, DollarSign, Clock } from 'lucide-react';
import {
  getAdminWalletOverview,
  approveAdminTopup,
  rejectAdminTopup,
  adjustAdminWallet,
} from '@/services/wallet';
import { useToast } from '@/components/ui/use-toast';

const AdminWalletManagement: React.FC = () => {
  const { toast } = useToast();
  const [loading, setLoading] = useState(true);
  const [topups, setTopups] = useState<any[]>([]);
  const [transactions, setTransactions] = useState<any[]>([]);
  const [stats, setStats] = useState({ totalUserBalances: 0, totalCompletedTopups: 0, pendingCount: 0 });
  const [tab, setTab] = useState<'topups' | 'transactions'>('topups');

  // Adjust form
  const [targetUser, setTargetUser] = useState('');
  const [adjAmount, setAdjAmount] = useState('');
  const [adjDir, setAdjDir] = useState<'credit' | 'debit'>('credit');
  const [adjNote, setAdjNote] = useState('');
  const [adjusting, setAdjusting] = useState(false);

  const loadData = async () => {
    try {
      setLoading(true);
      const data = await getAdminWalletOverview();
      setTopups(data.topups || []);
      setTransactions(data.transactions || []);
      setStats(data.stats || { totalUserBalances: 0, totalCompletedTopups: 0, pendingCount: 0 });
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message });
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadData();
  }, []);

  const handleApprove = async (id: number) => {
    try {
      await approveAdminTopup(id);
      toast({ title: 'Top-Up Approved ✓' });
      loadData();
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message });
    }
  };

  const handleReject = async (id: number) => {
    try {
      await rejectAdminTopup(id, 'Rejected by admin');
      toast({ title: 'Top-Up Rejected' });
      loadData();
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message });
    }
  };

  const handleAdjust = async (e: React.FormEvent) => {
    e.preventDefault();
    const amt = parseFloat(adjAmount);
    if (!targetUser.trim() || isNaN(amt) || amt <= 0) {
      toast({ variant: 'destructive', title: 'Invalid Input', description: 'Enter username/email and positive amount.' });
      return;
    }
    try {
      setAdjusting(true);
      const res = await adjustAdminWallet(targetUser.trim(), amt, adjDir, adjNote.trim() || 'Admin adjustment');
      toast({ title: 'Wallet Updated ✓', description: res.message });
      setTargetUser('');
      setAdjAmount('');
      setAdjNote('');
      loadData();
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Error', description: err.message });
    } finally {
      setAdjusting(false);
    }
  };

  return (
    <div className="space-y-6">
      {/* Stats Row */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div className="xsm-card p-4">
          <p className="text-xs text-xsm-light-gray">Total User Wallet Balances</p>
          <p className="text-2xl font-black text-emerald-400 mt-1">${stats.totalUserBalances.toFixed(2)}</p>
        </div>
        <div className="xsm-card p-4">
          <p className="text-xs text-xsm-light-gray">Completed Top-Ups</p>
          <p className="text-2xl font-black text-xsm-yellow mt-1">${stats.totalCompletedTopups.toFixed(2)}</p>
        </div>
        <div className="xsm-card p-4">
          <p className="text-xs text-xsm-light-gray">Pending Manual Top-Ups</p>
          <p className="text-2xl font-black text-amber-400 mt-1">{stats.pendingCount}</p>
        </div>
      </div>

      {/* Manual Credit/Debit Box */}
      <form onSubmit={handleAdjust} className="xsm-card p-5 space-y-3">
        <h3 className="text-sm font-bold text-white flex items-center gap-2">
          <DollarSign className="w-4 h-4 text-xsm-yellow" />
          Manual Wallet Credit / Debit
        </h3>
        <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
          <input
            type="text"
            value={targetUser}
            onChange={(e) => setTargetUser(e.target.value)}
            placeholder="Username or Email"
            className="xsm-input text-xs"
            required
          />
          <input
            type="number"
            step="0.01"
            min="0.01"
            value={adjAmount}
            onChange={(e) => setAdjAmount(e.target.value)}
            placeholder="Amount (USD)"
            className="xsm-input text-xs"
            required
          />
          <select
            value={adjDir}
            onChange={(e) => setAdjDir(e.target.value as 'credit' | 'debit')}
            className="xsm-input text-xs"
          >
            <option value="credit">Credit (+ Add)</option>
            <option value="debit">Debit (- Deduct)</option>
          </select>
          <input
            type="text"
            value={adjNote}
            onChange={(e) => setAdjNote(e.target.value)}
            placeholder="Reason / Note"
            className="xsm-input text-xs"
          />
        </div>
        <button
          type="submit"
          disabled={adjusting}
          className="px-4 py-2 rounded-lg bg-xsm-yellow text-black font-bold text-xs cursor-pointer disabled:opacity-50"
        >
          {adjusting ? 'Updating...' : 'Apply Wallet Adjustment'}
        </button>
      </form>

      {/* Top-Ups & Transactions Table */}
      <div className="xsm-card overflow-hidden">
        <div className="flex items-center justify-between p-4 border-b border-xsm-medium-gray/30">
          <div className="flex items-center gap-2">
            <Wallet className="w-4 h-4 text-xsm-yellow" />
            <span className="text-sm font-bold text-white">Wallet Activity</span>
          </div>
          <div className="flex items-center gap-2">
            <button
              onClick={() => setTab('topups')}
              className={`px-3 py-1 rounded text-xs font-bold cursor-pointer ${tab === 'topups' ? 'bg-xsm-yellow text-black' : 'text-gray-400'}`}
            >
              Top-Ups ({topups.length})
            </button>
            <button
              onClick={() => setTab('transactions')}
              className={`px-3 py-1 rounded text-xs font-bold cursor-pointer ${tab === 'transactions' ? 'bg-xsm-yellow text-black' : 'text-gray-400'}`}
            >
              Transactions ({transactions.length})
            </button>
            <button onClick={loadData} className="p-1.5 text-gray-400 hover:text-white cursor-pointer" title="Refresh">
              <RefreshCw className={`w-4 h-4 ${loading ? 'animate-spin' : ''}`} />
            </button>
          </div>
        </div>

        <div className="overflow-x-auto">
          {tab === 'topups' ? (
            <table className="w-full text-xs">
              <thead className="bg-black/40 text-xsm-yellow">
                <tr>
                  <th className="p-3 text-left">ID</th>
                  <th className="p-3 text-left">User</th>
                  <th className="p-3 text-left">Amount</th>
                  <th className="p-3 text-left">Method / Ref</th>
                  <th className="p-3 text-left">Status</th>
                  <th className="p-3 text-left">Date</th>
                  <th className="p-3 text-left">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-white/5">
                {topups.map((t) => (
                  <tr key={t.id}>
                    <td className="p-3 font-mono">#{t.id}</td>
                    <td className="p-3 font-semibold text-white">@{t.username || t.user_id}</td>
                    <td className="p-3 font-bold text-emerald-400">${Number(t.amount).toFixed(2)}</td>
                    <td className="p-3 text-gray-300">
                      {t.method} {t.tx_reference ? `(${t.tx_reference})` : t.payment_id ? `(PID: ${t.payment_id})` : ''}
                    </td>
                    <td className="p-3">
                      <span className={`px-2 py-0.5 rounded-full font-bold ${
                        t.status === 'completed' ? 'bg-emerald-500/20 text-emerald-400' :
                        t.status === 'pending' ? 'bg-amber-500/20 text-amber-400' : 'bg-rose-500/20 text-rose-400'
                      }`}>
                        {t.status}
                      </span>
                    </td>
                    <td className="p-3 text-gray-400">{new Date(t.created_at).toLocaleString()}</td>
                    <td className="p-3">
                      {t.status === 'pending' && (
                        <div className="flex gap-1.5">
                          <button
                            onClick={() => handleApprove(t.id)}
                            className="px-2 py-1 rounded bg-emerald-600 hover:bg-emerald-500 text-white font-bold inline-flex items-center gap-1 cursor-pointer"
                          >
                            <CheckCircle className="w-3 h-3" /> Approve
                          </button>
                          <button
                            onClick={() => handleReject(t.id)}
                            className="px-2 py-1 rounded bg-rose-600 hover:bg-rose-500 text-white font-bold inline-flex items-center gap-1 cursor-pointer"
                          >
                            <XCircle className="w-3 h-3" /> Reject
                          </button>
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
                {topups.length === 0 && (
                  <tr>
                    <td colSpan={7} className="p-6 text-center text-gray-400">
                      <Clock className="w-5 h-5 mx-auto mb-1 opacity-50" /> No top-ups yet.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          ) : (
            <table className="w-full text-xs">
              <thead className="bg-black/40 text-xsm-yellow">
                <tr>
                  <th className="p-3 text-left">ID</th>
                  <th className="p-3 text-left">User</th>
                  <th className="p-3 text-left">Type</th>
                  <th className="p-3 text-left">Amount</th>
                  <th className="p-3 text-left">After</th>
                  <th className="p-3 text-left">Description</th>
                  <th className="p-3 text-left">Date</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-white/5">
                {transactions.map((tx) => (
                  <tr key={tx.id}>
                    <td className="p-3 font-mono">#{tx.id}</td>
                    <td className="p-3 font-semibold text-white">@{tx.username || tx.user_id}</td>
                    <td className="p-3 uppercase text-gray-300">{tx.type}</td>
                    <td className={`p-3 font-bold ${tx.direction === 'credit' ? 'text-emerald-400' : 'text-rose-400'}`}>
                      {tx.direction === 'credit' ? '+' : '-'}${Number(tx.amount).toFixed(2)}
                    </td>
                    <td className="p-3 text-gray-300">${Number(tx.balance_after).toFixed(2)}</td>
                    <td className="p-3 text-gray-300">{tx.description}</td>
                    <td className="p-3 text-gray-400">{new Date(tx.created_at).toLocaleString()}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>
    </div>
  );
};

export default AdminWalletManagement;
