import { API_CONFIG } from '../config/api';

const API_URL = API_CONFIG.BASE_URL === '/' ? '/api' : `${API_CONFIG.BASE_URL}/api`;

const getAuthHeaders = () => {
  const token = localStorage.getItem('token');
  return {
    'Content-Type': 'application/json',
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
  };
};

export interface WalletTransaction {
  id: number;
  type: 'topup' | 'referral_bonus' | 'vip' | 'deal_fee' | 'pull_up' | 'pin' | 'admin_adjustment' | string;
  direction: 'credit' | 'debit';
  amount: string | number;
  balance_before: string | number;
  balance_after: string | number;
  reference_id?: string | null;
  description: string;
  created_at: string;
}

export interface WalletTopup {
  id: number;
  amount: string | number;
  method: string;
  payment_id?: string | null;
  pay_currency?: string | null;
  pay_amount?: string | null;
  pay_address?: string | null;
  network?: string | null;
  tx_reference?: string | null;
  status: 'pending' | 'completed' | 'rejected' | 'expired';
  admin_note?: string | null;
  created_at: string;
}

export interface WalletOverviewResponse {
  balance: number;
  transactions: WalletTransaction[];
  topups: WalletTopup[];
  pricing: {
    pullUp: number;
    pin: number;
    vip: Record<number, number>;
  };
}

export const getWalletOverview = async (): Promise<WalletOverviewResponse> => {
  const res = await fetch(`${API_URL}/wallet`, { headers: getAuthHeaders() });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to load wallet');
  return data;
};

export const createCryptoTopup = async (amount: number, payCurrency = 'usdtbsc') => {
  const res = await fetch(`${API_URL}/wallet/topup/crypto`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ amount, pay_currency: payCurrency }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to create crypto top-up');
  return data.topup as {
    id: number;
    amount: number;
    payment_id: string;
    pay_currency: string;
    pay_amount: string;
    pay_address: string;
    network?: string;
    status: string;
    order_id: string;
  };
};

export const pollCryptoTopupStatus = async (topupId: number) => {
  const res = await fetch(`${API_URL}/wallet/topup/${topupId}/status`, { headers: getAuthHeaders() });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to check top-up status');
  if (data.status === 'completed') window.dispatchEvent(new Event('xsm_wallet_updated'));
  return data as { status: string; balance: number; topup: WalletTopup };
};

export const submitManualTopup = async (amount: number, txReference: string) => {
  const res = await fetch(`${API_URL}/wallet/topup/manual`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ amount, tx_reference: txReference }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to submit manual top-up');
  return data;
};

export const buyVipWithWallet = async (months: 1 | 2 | 3) => {
  const res = await fetch(`${API_URL}/wallet/spend/vip`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ months }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to purchase VIP with wallet');
  window.dispatchEvent(new Event('xsm_wallet_updated'));
  return data as { message: string; vipUntil: string; isVip: boolean; balance: number };
};

export const payDealFeeWithWallet = async (dealId: number) => {
  const res = await fetch(`${API_URL}/wallet/spend/deal-fee`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ deal_id: dealId }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to pay deal fee with wallet');
  window.dispatchEvent(new Event('xsm_wallet_updated'));
  return data as { message: string; balance: number; dealId: number };
};

export const pullUpWithWallet = async (adId: number) => {
  const res = await fetch(`${API_URL}/wallet/spend/pull-up`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ ad_id: adId }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to pull up listing');
  window.dispatchEvent(new Event('xsm_wallet_updated'));
  return data as { message: string; balance: number; lastPulledAt: string };
};

export const buyPinWithWallet = async (adId: number) => {
  const res = await fetch(`${API_URL}/wallet/spend/pin`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ ad_id: adId }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to pin listing');
  window.dispatchEvent(new Event('xsm_wallet_updated'));
  return data as { message: string; balance: number; pinned: boolean; pinnedAt: string };
};

// Admin Wallet API
export const getAdminWalletOverview = async () => {
  const res = await fetch(`${API_URL}/admin/wallet/overview`, { headers: getAuthHeaders() });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to load admin wallet overview');
  return data;
};

export const approveAdminTopup = async (topupId: number) => {
  const res = await fetch(`${API_URL}/admin/wallet/topup/${topupId}/approve`, {
    method: 'POST',
    headers: getAuthHeaders(),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to approve top-up');
  return data;
};

export const rejectAdminTopup = async (topupId: number, note?: string) => {
  const res = await fetch(`${API_URL}/admin/wallet/topup/${topupId}/reject`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ note }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to reject top-up');
  return data;
};

export const adjustAdminWallet = async (
  usernameOrEmail: string,
  amount: number,
  direction: 'credit' | 'debit',
  note: string
) => {
  const res = await fetch(`${API_URL}/admin/wallet/adjust`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ usernameOrEmail, amount, direction, note }),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to adjust wallet');
  return data;
};
