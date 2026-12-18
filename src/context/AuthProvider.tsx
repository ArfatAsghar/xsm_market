import React, { useState, useEffect } from 'react';
import { isAuthenticated, getCurrentUser, getProfile } from '../services/auth';
import { AuthContext, User } from './AuthContext';

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [isLoggedIn, setIsLoggedIn] = useState(isAuthenticated());
  const [user, setUser] = useState<User | null>(getCurrentUser());

  // Check for authentication on mount and when localStorage changes
  useEffect(() => {
    let lastSyncAt = 0;

    const syncProfileFromServer = async () => {
      if (!isAuthenticated()) return;
      const now = Date.now();
      if (now - lastSyncAt < 30000) return;
      lastSyncAt = now;
      try {
        const freshUser = await getProfile();
        if (freshUser && freshUser.id) {
          const existing = getCurrentUser();
          const merged = { ...(existing || {}), ...freshUser } as User;
          localStorage.setItem('userData', JSON.stringify(merged));
          setUser(merged);
        }
      } catch {
        // ignore transient network errors
      }
    };

    const checkAuth = () => {
      const authenticated = isAuthenticated();
      setIsLoggedIn(authenticated);
      
      if (authenticated) {
        const userData = getCurrentUser();
        setUser(userData);
      } else {
        setUser(null);
      }
    };

    // Listen for storage changes (when user logs out in another tab)
    window.addEventListener('storage', checkAuth);
    window.addEventListener('focus', syncProfileFromServer);
    
    // Listen for custom auth events (token expiry, logout)
    const handleAuthLogout = () => {
      console.log('Auth logout event received');
      setIsLoggedIn(false);
      setUser(null);
    };
    
    window.addEventListener('auth:logout', handleAuthLogout);
    
    // Initial check & server sync
    checkAuth();
    syncProfileFromServer();
    
    // Set up periodic token validation & profile sync (every 60s)
    const tokenCheckInterval = setInterval(() => {
      const stillAuthenticated = isAuthenticated();
      if (isLoggedIn && !stillAuthenticated) {
        console.log('Token expired, logging out user');
        setIsLoggedIn(false);
        setUser(null);
      } else if (stillAuthenticated) {
        syncProfileFromServer();
      }
    }, 60 * 1000);
    
    return () => {
      window.removeEventListener('storage', checkAuth);
      window.removeEventListener('focus', syncProfileFromServer);
      window.removeEventListener('auth:logout', handleAuthLogout);
      clearInterval(tokenCheckInterval);
    };
  }, [isLoggedIn]);

  return (
    <AuthContext.Provider 
      value={{ 
        isLoggedIn, 
        setIsLoggedIn, 
        user, 
        setUser 
      }}
    >
      {children}
    </AuthContext.Provider>
  );
};
