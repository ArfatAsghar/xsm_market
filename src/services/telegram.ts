import { API_CONFIG } from '../config/api';

const API_URL = API_CONFIG.BASE_URL === '/' ? '/api' : `${API_CONFIG.BASE_URL}/api`;

export interface TelegramPreferences {
  all: boolean;
  messages: boolean;
  deals: boolean;
  listings: boolean;
  kyc: boolean;
}

export interface TelegramStatusResponse {
  enabled: boolean;
  botUsername: string;
  connected: boolean;
  telegramUsername: string | null;
  linkedAt: string | null;
  preferences: TelegramPreferences;
}

const getAuthHeaders = () => {
  const token = localStorage.getItem('token');
  return {
    'Content-Type': 'application/json',
    'Authorization': `Bearer ${token}`,
  };
};

export const getTelegramStatus = async (): Promise<TelegramStatusResponse> => {
  const res = await fetch(`${API_URL}/telegram/status`, {
    headers: getAuthHeaders(),
  });
  if (!res.ok) throw new Error('Failed to fetch Telegram status');
  return res.json();
};

export const generateTelegramLinkToken = async (): Promise<{
  token: string;
  botUsername: string;
  deepLink: string;
}> => {
  const res = await fetch(`${API_URL}/telegram/link-token`, {
    method: 'POST',
    headers: getAuthHeaders(),
  });
  if (!res.ok) throw new Error('Failed to generate Telegram link');
  return res.json();
};

export const updateTelegramPreferences = async (prefs: TelegramPreferences): Promise<void> => {
  const res = await fetch(`${API_URL}/telegram/preferences`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify(prefs),
  });
  if (!res.ok) throw new Error('Failed to update Telegram preferences');
};

export const disconnectTelegram = async (): Promise<void> => {
  const res = await fetch(`${API_URL}/telegram/disconnect`, {
    method: 'POST',
    headers: getAuthHeaders(),
  });
  if (!res.ok) throw new Error('Failed to disconnect Telegram');
};

export const sendTelegramTest = async (): Promise<{ message: string }> => {
  const res = await fetch(`${API_URL}/telegram/test`, {
    method: 'POST',
    headers: getAuthHeaders(),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to send test message');
  return data;
};

export const getAdminTelegramSettings = async (): Promise<{
  enabled: boolean;
  botUsername: string;
  adminChatId: string;
  webhookUrl: string;
}> => {
  const res = await fetch(`${API_URL}/admin/telegram/settings`, {
    headers: getAuthHeaders(),
  });
  if (!res.ok) throw new Error('Failed to fetch admin Telegram settings');
  return res.json();
};

export const saveAdminTelegramSettings = async (adminChatId: string): Promise<void> => {
  const res = await fetch(`${API_URL}/admin/telegram/settings`, {
    method: 'POST',
    headers: getAuthHeaders(),
    body: JSON.stringify({ adminChatId }),
  });
  if (!res.ok) throw new Error('Failed to save admin Telegram settings');
};

export const setupTelegramWebhook = async (): Promise<{ message: string; webhookUrl: string }> => {
  const res = await fetch(`${API_URL}/admin/telegram/setup-webhook`, {
    method: 'POST',
    headers: getAuthHeaders(),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to register webhook');
  return data;
};

export const sendAdminTelegramTest = async (): Promise<{ message: string }> => {
  const res = await fetch(`${API_URL}/admin/telegram/test`, {
    method: 'POST',
    headers: getAuthHeaders(),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.message || 'Failed to send admin test alert');
  return data;
};
