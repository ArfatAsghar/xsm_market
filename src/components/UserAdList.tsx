import React, { useState, useEffect } from 'react';
import { useNavigate, Link } from 'react-router-dom';
import { getUserAds, getUserAdsAlternative, deleteAd, togglePinAd, pullUpAd } from '../services/ads';
import { getWalletOverview, pullUpWithWallet, buyPinWithWallet } from '../services/wallet';
import { useAuth } from '../context/useAuth';
import { useNotifications } from '../context/NotificationContext';
import { Star, Eye, Trash2, Edit, AlertCircle, Zap, Pin, DollarSign, CheckCircle, XCircle, Clock, Crown } from 'lucide-react';
import EditListingModal from './EditListingModal';
import { encodeId } from '@/utils/idEncoder';
import { getImageUrl } from '@/config/api';

// Custom scrollbar styles to match the main page
const scrollbarStyles = `
  .custom-scrollbar {
    scrollbar-width: thin;
    scrollbar-color: #ffd000 #1A1A1A;
  }
  
  .custom-scrollbar::-webkit-scrollbar {
    width: 10px;
  }
  
  .custom-scrollbar::-webkit-scrollbar-track {
    background: #1A1A1A;
    border-radius: 6px;
    border: 1px solid #333333;
  }
  
  .custom-scrollbar::-webkit-scrollbar-thumb {
    background: linear-gradient(180deg, #ffd000 0%, #ffaa00 100%);
    border-radius: 6px;
    border: 2px solid #1A1A1A;
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.2);
  }
  
  .custom-scrollbar::-webkit-scrollbar-thumb:hover {
    background: linear-gradient(180deg, #ffdd33 0%, #ffbb33 100%);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.3);
  }
  
  .custom-scrollbar::-webkit-scrollbar-thumb:active {
    background: linear-gradient(180deg, #e6b800 0%, #cc9900 100%);
  }
`;

interface UserAd {
  id: number;
  title: string;
  platform: string;
  category: string;
  price: number;
  subscribers: number;
  monthlyIncome: number;
  isMonetized: boolean;
  status: 'active' | 'pending' | 'sold' | 'suspended' | 'rejected';
  views: number;
  createdAt: string;
  updatedAt: string;
  channelUrl: string;
  description: string;
  contentType?: string;
  contentCategory?: string;
  incomeDetails: string;
  promotionDetails: string;
  thumbnail?: string;
  screenshots?: any[];
  tags?: string[];
  pinned?: boolean;
  pinnedAt?: string;
  lastPulledAt?: string;
  seller?: {
    id: number;
    username: string;
    profilePicture?: string;
    isVip?: boolean;
  };
  isBanned?: boolean | number;
  banReason?: string;
}

interface UserAdListProps {
  onEditAd?: (ad: UserAd) => void;
}

const UserAdList: React.FC<UserAdListProps> = ({ onEditAd }) => {
  const [ads, setAds] = useState<UserAd[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [editingAd, setEditingAd] = useState<UserAd | null>(null);
  const [showEditModal, setShowEditModal] = useState(false);
  const [pullCooldowns, setPullCooldowns] = useState<Record<number, {
    canPull: boolean;
    remainingTime?: {
      days: number;
      hours: number;
      minutes: number;
      seconds: number;
    };
  }>>({});
  const [showPullModal, setShowPullModal] = useState(false);
  const [selectedAdForPull, setSelectedAdForPull] = useState<UserAd | null>(null);
  const [showPinModal, setShowPinModal] = useState(false);
  const [selectedAdForPin, setSelectedAdForPin] = useState<UserAd | null>(null);
  const [walletBalance, setWalletBalance] = useState<number>(0);
  const [walletBusy, setWalletBusy] = useState(false);

  const refreshWalletBalance = () => {
    getWalletOverview()
      .then((res) => setWalletBalance(Number(res.balance) || 0))
      .catch(() => {});
  };
  const [showDeleteModal, setShowDeleteModal] = useState(false);
  const [selectedAdForDelete, setSelectedAdForDelete] = useState<UserAd | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null); // for smooth removal animation
  const [showBumpSuccess, setShowBumpSuccess] = useState(false); // bump success popup
  const [bumpedTitle, setBumpedTitle] = useState('');
  const { user } = useAuth();
  const { showSuccess, showError, showInfo } = useNotifications();
  const navigate = useNavigate();

  const handleViewAd = (ad: UserAd) => {
    const encodedId = encodeId(ad.id);
    navigate(`/ad/${encodedId}`);
  };

  useEffect(() => {
    fetchUserAds();
  }, [user]);

  // Detect if user is VIP
  const isUserVip = Boolean(
    (user as any)?.isVip ||
    ((user as any)?.vipUntil && new Date((user as any).vipUntil) > new Date())
  );
  const bumpCooldownDays = isUserVip ? 3 : 4;

  // Calculate bump cooldowns for all ads
  useEffect(() => {
    const calculateCooldowns = () => {
      const cooldowns: Record<number, {
        canPull: boolean;
        remainingTime?: {
          days: number;
          hours: number;
          minutes: number;
          seconds: number;
        };
      }> = {};

      const cooldownMs = bumpCooldownDays * 24 * 60 * 60 * 1000;

      ads.forEach(ad => {
        // Only check cooldown for ads that have been bumped before
        if (ad.lastPulledAt) {
          const lastBumpedAt = new Date(ad.lastPulledAt);
          const now = new Date();
          const timeDiff = now.getTime() - lastBumpedAt.getTime();

          if (timeDiff >= cooldownMs) {
            cooldowns[ad.id] = { canPull: true };
          } else {
            const remainingMs = cooldownMs - timeDiff;
            const days = Math.floor(remainingMs / (24 * 60 * 60 * 1000));
            const hours = Math.floor((remainingMs % (24 * 60 * 60 * 1000)) / (60 * 60 * 1000));
            const minutes = Math.floor((remainingMs % (60 * 60 * 1000)) / (60 * 1000));
            const seconds = Math.floor((remainingMs % (60 * 1000)) / 1000);

            cooldowns[ad.id] = {
              canPull: false,
              remainingTime: { days, hours, minutes, seconds }
            };
          }
        } else {
          // Ads that have never been bumped can always be bumped
          cooldowns[ad.id] = { canPull: true };
        }
      });

      setPullCooldowns(cooldowns);
    };

    if (ads.length > 0) {
      calculateCooldowns();
      // Update cooldowns every second for live countdown
      const interval = setInterval(calculateCooldowns, 1000);
      return () => clearInterval(interval);
    }
  }, [ads, bumpCooldownDays]);

  const fetchUserAds = async () => {
    try {
      setLoading(true);
      setError(null);
      
      // Check if user is logged in
      if (!user?.id) {
        throw new Error('User not logged in');
      }
      
      console.log('🔍 Fetching ads for user:', user.id, user.username);
      
      // Use the private user listings endpoint so that the owner's banned ads are fetched
      const response = await getUserAds({});
      
      console.log('📊 User ads response:', response);
      console.log('📊 Ads array:', response.ads);
      console.log('📊 Ads count:', response.ads?.length || 0);
      
      // Convert pinned property to boolean to ensure proper display
      const adsWithBooleanPinned = (response.ads || []).map(ad => {
        // Parse screenshots if they are a JSON string
        let parsedScreenshots = ad.screenshots;
        if (typeof ad.screenshots === 'string') {
          try {
            parsedScreenshots = JSON.parse(ad.screenshots);
          } catch (e) {
            console.warn('Failed to parse screenshots for ad:', ad.id, e);
            parsedScreenshots = [];
          }
        }
        
        return {
          ...ad,
          pinned: Boolean(ad.pinned), // Convert 0/1 to false/true
          isMonetized: Boolean(ad.isMonetized), // Also fix monetization display
          screenshots: parsedScreenshots, // Use parsed screenshots
          isBanned: Boolean(ad.isBanned),
          banReason: ad.banReason || '',
        };
      });
      
      // Sort pinned ads to the top of profile
      adsWithBooleanPinned.sort((a, b) => {
        if (b.pinned !== a.pinned) return (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0);
        const bPinnedAt = b.pinnedAt ? new Date(b.pinnedAt).getTime() : 0;
        const aPinnedAt = a.pinnedAt ? new Date(a.pinnedAt).getTime() : 0;
        if (bPinnedAt !== aPinnedAt) return bPinnedAt - aPinnedAt;
        return new Date(b.createdAt).getTime() - new Date(a.createdAt).getTime();
      });

      setAds(adsWithBooleanPinned);
      setError(null);
    } catch (err: any) {
      console.error('Failed to fetch user ads:', err);
      setError(err.message || 'Failed to fetch your ads');
      setAds([]);
    } finally {
      setLoading(false);
    }
  };

  const handleEdit = (ad: UserAd) => {
    setEditingAd(ad);
    setShowEditModal(true);
  };

  const handleEditModalClose = () => {
    setShowEditModal(false);
    setEditingAd(null);
  };

  const handleAdUpdate = (updatedAd: UserAd) => {
    // Update the ad in the local state
    setAds(prevAds => 
      prevAds.map(ad => 
        ad.id === updatedAd.id ? { ...ad, ...updatedAd } : ad
      )
    );
  };

  const handleDelete = async (id: number) => {
    // Find the ad and show delete confirmation modal
    const ad = ads.find(a => a.id === id);
    if (!ad) return;
    
    setSelectedAdForDelete(ad);
    setShowDeleteModal(true);
  };

  const confirmDelete = async () => {
    if (!selectedAdForDelete) return;
    const deletedId = selectedAdForDelete.id;
    setShowDeleteModal(false);
    setSelectedAdForDelete(null);
    // Trigger fade-out animation first
    setDeletingId(deletedId);
    try {
      await deleteAd(deletedId);
      // Remove after animation (300ms)
      setTimeout(() => {
        setAds(prevAds => prevAds.filter(ad => ad.id !== deletedId));
        setDeletingId(null);
        showSuccess('Listing Deleted! 🗑️', 'Your listing card has been removed.');
      }, 350);
    } catch (err: any) {
      setDeletingId(null);
      showError('Error', err.message || 'Failed to delete ad');
    }
  };

  const handlePullUp = async (id: number) => {
    const ad = ads.find(a => a.id === id);
    if (!ad) return;
    
    const cooldown = pullCooldowns[id];
    
    if (cooldown && cooldown.canPull) {
      try {
        const result = await pullUpAd(id);
        if (result.success) {
          const nowStr = new Date().toISOString();
          setAds(prevAds => prevAds.map(item => item.id === id ? { ...item, lastPulledAt: nowStr } : item));
          // Show premium bump success popup
          setBumpedTitle(ad.title);
          setShowBumpSuccess(true);
          setTimeout(() => setShowBumpSuccess(false), 3500);
        }
      } catch (err: any) {
        showError('Bump Failed', err.message || 'Failed to bump listing');
      }
    } else {
      setSelectedAdForPull(ad);
      refreshWalletBalance();
      setShowPullModal(true);
    }
  };

  const confirmPullUp = async () => {
    if (!selectedAdForPull) return;
    
    try {
      const result = await pullUpAd(selectedAdForPull.id);
      if (result.success) {
        const nowStr = new Date().toISOString();
        setAds(prevAds => prevAds.map(item => item.id === selectedAdForPull.id ? { ...item, lastPulledAt: nowStr } : item));
        showSuccess('Listing Bumped! 🚀', 'Your listing has been moved to the top of the marketplace!');
        setShowPullModal(false);
        setSelectedAdForPull(null);
      }
    } catch (err: any) {
      console.error('Pull up error:', err);
    }
  };

  const handlePin = async (id: number) => {
    // Find the ad
    const ad = ads.find(a => a.id === id);
    if (!ad) return;
    
    // Set the selected ad and show modal
    setSelectedAdForPin(ad);
    refreshWalletBalance();
    setShowPinModal(true);
  };

  const confirmPin = async () => {
    if (!selectedAdForPin) return;
    
    try {
      const result = await togglePinAd(selectedAdForPin.id);
      
      // Update the local ads state and re-sort pinned to the top of profile
      setAds(prevAds => {
        const updated = prevAds.map(ad => 
          ad.id === selectedAdForPin.id 
            ? { ...ad, pinned: result.pinned, pinnedAt: result.pinnedAt }
            : ad
        );
        return updated.sort((a, b) => {
          if (b.pinned !== a.pinned) return (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0);
          const bPinnedAt = b.pinnedAt ? new Date(b.pinnedAt).getTime() : 0;
          const aPinnedAt = a.pinnedAt ? new Date(a.pinnedAt).getTime() : 0;
          if (bPinnedAt !== aPinnedAt) return bPinnedAt - aPinnedAt;
          return new Date(b.createdAt).getTime() - new Date(a.createdAt).getTime();
        });
      });
      
      // Close modal and refresh the ads list to get updated order
      setShowPinModal(false);
      setSelectedAdForPin(null);
      await fetchUserAds();
      
    } catch (err: any) {
      console.error('Pin error:', err);
      // Keep modal open to show error
    }
  };

  const formatPrice = (price: number) => {
    return new Intl.NumberFormat('en-US', {
      style: 'currency',
      currency: 'USD',
      minimumFractionDigits: 0,
      maximumFractionDigits: 0,
    }).format(price);
  };

  const formatNumber = (num: number) => {
    if (num >= 1000000) {
      return (num / 1000000).toFixed(1) + 'M';
    }
    if (num >= 1000) {
      return (num / 1000).toFixed(1) + 'K';
    }
    return num.toString();
  };

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'active':
        return 'bg-green-500/20 text-green-400';
      case 'pending':
        return 'bg-yellow-500/20 text-yellow-400';
      case 'sold':
        return 'bg-blue-500/20 text-blue-400';
      case 'suspended':
        return 'bg-red-500/20 text-red-400';
      case 'rejected':
        return 'bg-red-500/20 text-red-400';
      default:
        return 'bg-gray-500/20 text-gray-400';
    }
  };

  const getPlatformIcon = (platform: string) => {
    const platformColors = {
      youtube: 'text-red-500',
      facebook: 'text-blue-500',
      instagram: 'text-pink-500',
      twitter: 'text-blue-400',
      tiktok: 'text-black'
    };
    
    return (
      <span className={`text-sm font-semibold ${platformColors[platform] || 'text-white'}`}>
        {platform.toUpperCase()}
      </span>
    );
  };

  const getPlatformIconSmall = (platform: string) => {
    const iconMap: { [key: string]: JSX.Element } = {
      'youtube': (
        <div className="w-6 h-6 bg-red-500 rounded-full flex items-center justify-center">
          <svg className="w-4 h-4 text-white" viewBox="0 0 24 24" fill="currentColor">
            <path d="M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
          </svg>
        </div>
      ),
      'instagram': (
        <div className="w-6 h-6 bg-gradient-to-br from-purple-500 to-pink-500 rounded-full flex items-center justify-center">
          <svg className="w-4 h-4 text-white" viewBox="0 0 24 24" fill="currentColor">
            <path d="M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zm0-2.163c-3.259 0-3.667.014-4.947.072-4.358.2-6.78 2.618-6.98 6.98-.059 1.281-.073 1.689-.073 4.948 0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98 1.281.058 1.689.072 4.948.072 3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98-1.281-.059-1.69-.073-4.949-.073zm0 5.838c-3.403 0-6.162 2.759-6.162 6.162s2.759 6.163 6.162 6.163 6.162-2.759 6.162-6.163c0-3.403-2.759-6.162-6.162-6.162zm0 10.162c-2.209 0-4-1.79-4-4 0-2.209 1.791-4 4-4s4 1.791 4 4c0 2.21-1.791 4-4 4zm6.406-11.845c-.796 0-1.441.645-1.441 1.44s.645 1.44 1.441 1.44c.795 0 1.439-.645 1.439-1.44s-.644-1.44-1.439-1.44z"/>
          </svg>
        </div>
      ),
      'tiktok': (
        <div className="w-6 h-6 bg-black rounded-full flex items-center justify-center">
          <svg className="w-4 h-4 text-white" viewBox="0 0 24 24" fill="currentColor">
            <path d="M12.53.02C13.84 0 15.14.01 16.44 0c.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.15 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z"/>
          </svg>
        </div>
      ),
      'facebook': (
        <div className="w-6 h-6 bg-blue-600 rounded-full flex items-center justify-center">
          <svg className="w-4 h-4 text-white" viewBox="0 0 24 24" fill="currentColor">
            <path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/>
          </svg>
        </div>
      ),
      'twitter': (
        <div className="w-6 h-6 bg-blue-400 rounded-full flex items-center justify-center">
          <svg className="w-4 h-4 text-white" viewBox="0 0 24 24" fill="currentColor">
            <path d="M23.953 4.57a10 10 0 01-2.825.775 4.958 4.958 0 002.163-2.723c-.951.555-2.005.959-3.127 1.184a4.92 4.92 0 00-8.384 4.482C7.69 8.095 4.067 6.13 1.64 3.162a4.822 4.822 0 00-.666 2.475c0 1.71.87 3.213 2.188 4.096a4.904 4.904 0 01-2.228-.616v.06a4.923 4.923 0 003.946 4.827 4.996 4.996 0 01-2.212.085 4.936 4.936 0 004.604 3.417 9.867 9.867 0 01-6.102 2.105c-.39 0-.779-.023-1.17-.067a13.995 13.995 0 007.557 2.209c9.053 0 13.998-7.496 13.998-13.985 0-.21 0-.42-.015-.63A9.935 9.935 0 0024 4.59z"/>
          </svg>
        </div>
      ),
    };
    return iconMap[platform.toLowerCase()] || (
      <div className="w-6 h-6 bg-gray-500 rounded-full flex items-center justify-center">
        <svg className="w-4 h-4 text-white" viewBox="0 0 24 24" fill="currentColor">
          <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 17h-2v-2h2v2zm2.07-7.75l-.9.92C13.45 12.9 13 13.5 13 15h-2v-.5c0-1.1.45-2.1 1.17-2.83l1.24-1.26c.37-.36.59-.86.59-1.41 0-1.1-.9-2-2-2s-2 .9-2 2H8c0-2.21 1.79-4 4-4s4 1.79 4 4c0 .88-.36 1.68-.93 2.25z"/>
        </svg>
      </div>
    );
  };

  if (loading) {
    return (
      <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-4 gap-2.5">
        {[...Array(4)].map((_, i) => (
          <div key={i} className="bg-xsm-black/70 border border-xsm-medium-gray/30 rounded-none p-2 animate-pulse space-y-2">
            <div className="flex items-center gap-2">
              <div className="w-8 h-8 rounded-none bg-xsm-medium-gray/40 flex-shrink-0" />
              <div className="flex-1 space-y-1">
                <div className="h-3 bg-xsm-medium-gray/40 rounded-none w-4/5" />
                <div className="h-2 bg-xsm-medium-gray/30 rounded-none w-2/5" />
              </div>
            </div>
            <div className="flex items-center justify-between pt-1.5 border-t border-xsm-medium-gray/20">
              <div className="h-3.5 bg-xsm-medium-gray/40 rounded-none w-10" />
              <div className="h-3.5 bg-xsm-medium-gray/30 rounded-none w-14" />
            </div>
          </div>
        ))}
      </div>
    );
  }

  if (error) {
    return (
      <div className="text-center py-8">
        <AlertCircle className="w-12 h-12 text-red-400 mx-auto mb-4" />
        <h3 className="text-white font-semibold mb-2">Error loading your ads</h3>
        <p className="text-xsm-light-gray">{error}</p>
        <button 
          onClick={fetchUserAds}
          className="mt-4 xsm-button-secondary"
        >
          Try Again
        </button>
      </div>
    );
  }

  return (
    <div className="space-y-3">
      {/* Inject custom scrollbar styles */}
      <style dangerouslySetInnerHTML={{ __html: scrollbarStyles }} />
      
      {/* Header with count */}
      <div className="flex items-center justify-between">
        <h3 className="text-base sm:text-lg font-bold text-xsm-yellow">My Listings</h3>
        <span className="text-lg sm:text-xl font-bold text-xsm-yellow">
          {ads.length}
        </span>
      </div>

      {/* Ad List */}
      {ads.length === 0 ? (
        <div className="text-center py-12">
          <div className="text-6xl mb-4">📭</div>
          <h3 className="text-xl font-bold text-white mb-2">No ads found</h3>
          <p className="text-xsm-light-gray mb-4">
            You haven't created any listings yet.
          </p>
        </div>
      ) : (
        <div className="max-h-[620px] overflow-y-auto pr-1 custom-scrollbar">
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-4 gap-2.5">
            {ads.map((ad, adIndex) => {
              const isVipListing = Boolean(
                (user as any)?.isVip ||
                ((user as any)?.vipUntil && new Date((user as any).vipUntil) > new Date()) ||
                (ad as any)?.isVip ||
                (ad as any)?.seller_isVip ||
                (ad as any)?.seller?.isVip ||
                ((ad as any)?.seller_vipUntil && new Date((ad as any).seller_vipUntil) > new Date())
              );
              const isDeleting = deletingId === ad.id;
              const isPending = ad.status === 'pending';
              const isRejected = ad.status === 'rejected';

              return (
                <div
                  key={ad.id}
                  className={`rounded-none p-2.5 shadow-md flex flex-col justify-between transition-all duration-300 w-full cursor-pointer relative overflow-hidden min-h-[115px] ${
                    isPending
                      ? 'bg-gradient-to-r from-yellow-950/30 via-xsm-black/95 to-xsm-black border border-yellow-500/60 shadow-[0_0_12px_rgba(234,179,8,0.15)] hover:border-yellow-400'
                      : isRejected
                      ? 'bg-gradient-to-r from-red-950/30 via-xsm-black/95 to-xsm-black border border-red-500/50 hover:border-red-400'
                      : isVipListing
                      ? 'bg-gradient-to-r from-amber-950/40 via-xsm-black/90 to-xsm-black border border-amber-500/80 shadow-[0_0_10px_rgba(245,158,11,0.18)] hover:border-amber-400'
                      : 'bg-xsm-black/80 border border-xsm-medium-gray/40 hover:border-xsm-yellow/50'
                  }`}
                  style={isDeleting ? { opacity: 0, transform: 'scale(0.8)', pointerEvents: 'none', transition: 'opacity 0.35s ease, transform 0.35s ease' } : { transition: 'opacity 0.35s ease, transform 0.35s ease' }}
                  onClick={() => handleViewAd(ad)}
                >
                  {/* Top Status & Meta Row */}
                  <div className="flex items-center justify-between mb-1.5 gap-1.5">
                    <div>
                      {isPending ? (
                        <span className="inline-flex items-center gap-1 bg-yellow-500/20 text-yellow-300 border border-yellow-500/50 px-1.5 py-0.5 rounded-none text-[9px] font-bold shadow-sm animate-pulse">
                          <Clock className="w-2.5 h-2.5 text-yellow-400" />
                          <span>Pending Approval</span>
                        </span>
                      ) : isRejected ? (
                        <span className="inline-flex items-center gap-1 bg-red-500/20 text-red-300 border border-red-500/50 px-1.5 py-0.5 rounded-none text-[9px] font-bold shadow-sm">
                          <XCircle className="w-2.5 h-2.5 text-red-400" />
                          <span>Rejected</span>
                        </span>
                      ) : (
                        <span className="inline-flex items-center gap-1 bg-emerald-500/20 text-emerald-300 border border-emerald-500/40 px-1.5 py-0.5 rounded-none text-[9px] font-bold shadow-sm">
                          <CheckCircle className="w-2.5 h-2.5 text-emerald-400" />
                          <span>Active</span>
                        </span>
                      )}
                    </div>

                    <div className="flex items-center gap-1">
                      {isVipListing && (
                        <span className="inline-flex items-center gap-0.5 bg-amber-500/20 text-yellow-300 border border-amber-500/40 px-1 py-0.5 rounded-none text-[8px] font-black uppercase">
                          <Crown className="w-2.5 h-2.5 text-yellow-400 fill-yellow-400/20" /> VIP
                        </span>
                      )}
                      {ad.pinned && (
                        <span className="inline-flex items-center gap-0.5 text-yellow-400 text-[9px] font-bold bg-yellow-500/10 px-1 py-0.5 rounded-none border border-yellow-500/30">
                          <Pin className="w-2.5 h-2.5 text-yellow-500" /> Pinned
                        </span>
                      )}
                    </div>
                  </div>

                  {/* Thumbnail & Title + Price/Subs Row */}
                  <div className="flex items-center gap-2 mb-1.5">
                    <div className="relative flex-shrink-0">
                      <Link
                        to={`/ad/${encodeId(ad.id)}`}
                        className={`w-9 h-9 rounded-none overflow-hidden border ${
                          isVipListing ? 'border-amber-400' : 'border-xsm-medium-gray/50'
                        } bg-xsm-dark-gray shadow-inner block`}
                        onClick={(e) => e.stopPropagation()}
                      >
                        <img
                          src={(() => {
                            const thumbnail = typeof ad.thumbnail === 'string' ? ad.thumbnail.trim() : '';
                            if (thumbnail && thumbnail !== '0') return getImageUrl(thumbnail) || thumbnail;
                            return '/default-avatar.png';
                          })()}
                          alt="Thumbnail"
                          className="w-full h-full object-cover"
                          onError={(e) => { (e.target as HTMLImageElement).src = '/default-avatar.png'; }}
                        />
                      </Link>
                      <div className="absolute -bottom-1 -right-1 scale-75">
                        {getPlatformIconSmall(ad.platform)}
                      </div>
                    </div>

                    <div className="min-w-0 flex-1">
                      <Link
                        to={`/ad/${encodeId(ad.id)}`}
                        className="text-white font-bold text-xs truncate hover:text-xsm-yellow transition-colors leading-tight block"
                        onClick={(e) => e.stopPropagation()}
                        title={ad.title}
                      >
                        {ad.title}
                      </Link>
                      <div className="flex items-center gap-1.5 text-[11px] mt-0.5 flex-wrap">
                        <span className="text-xsm-yellow font-black text-xs">
                          {formatPrice(ad.price)}
                        </span>
                        <span className="text-xsm-medium-gray/60">•</span>
                        <span className="text-blue-400 font-semibold text-[11px]">
                          {formatNumber(ad.subscribers)} {ad.platform === 'youtube' ? 'subs' : 'followers'}
                        </span>
                        {ad.category && (
                          <>
                            <span className="text-xsm-medium-gray/60">•</span>
                            <span className="text-xsm-light-gray text-[10px] truncate max-w-[70px]">
                              {ad.category}
                            </span>
                          </>
                        )}
                      </div>
                    </div>
                  </div>

                  {/* Status Notice for Seller */}
                  {isPending && (
                    <div className="my-1 px-2 py-0.5 bg-yellow-500/10 border border-yellow-500/30 rounded-none text-[9px] text-yellow-300 flex items-center justify-between gap-1">
                      <span className="flex items-center gap-1 truncate">
                        <Clock className="w-2.5 h-2.5 text-yellow-400 flex-shrink-0 animate-spin" />
                        <span className="truncate">Under admin review — not live yet</span>
                      </span>
                      <span className="text-[8px] bg-yellow-500/20 px-1 py-0.5 rounded-none text-yellow-200 font-bold shrink-0">
                        Pending
                      </span>
                    </div>
                  )}
                  {isRejected && (
                    <div className="my-1 px-2 py-0.5 bg-red-500/10 border border-red-500/30 rounded-none text-[9px] text-red-300 flex items-center gap-1 truncate">
                      <XCircle className="w-2.5 h-2.5 text-red-400 flex-shrink-0" />
                      <span className="truncate">Listing rejected by admin</span>
                    </div>
                  )}

                  {/* Monetization & Action Buttons Row */}
                  <div className="flex items-center justify-between pt-1.5 border-t border-xsm-medium-gray/30 mt-auto">
                    {ad.isMonetized ? (
                      <span
                        className="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded-none bg-green-500/15 text-green-400 border border-green-500/30 text-[10px] font-semibold"
                        title="Monetized"
                      >
                        <DollarSign className="w-3 h-3 text-green-400" />
                        <span>Monetized</span>
                      </span>
                    ) : (
                      <span
                        className="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded-none bg-zinc-800 text-gray-400 border border-xsm-medium-gray/30 text-[10px]"
                        title="Non-Monetized"
                      >
                        <span className="w-1.5 h-1.5 rounded-full bg-gray-500"></span>
                        <span>Standard</span>
                      </span>
                    )}

                    <div className="flex items-center gap-1" onClick={(e) => e.stopPropagation()}>
                      <button
                        onClick={() => handleEdit(ad)}
                        className="p-1 bg-xsm-yellow text-black hover:bg-yellow-400 rounded-none transition-colors shadow-sm"
                        title="Edit Listing"
                      >
                        <Edit className="w-3 h-3" />
                      </button>
                      <button
                        onClick={() => handleDelete(ad.id)}
                        className="p-1 bg-rose-500/80 text-white hover:bg-rose-600 rounded-none transition-colors shadow-sm"
                        title="Delete Listing"
                      >
                        <Trash2 className="w-3 h-3" />
                      </button>
                      <button
                        onClick={() => {
                          if (isPending) {
                            alert("This listing is pending admin verification and cannot be bumped until approved.");
                            return;
                          }
                          handlePullUp(ad.id);
                        }}
                        disabled={isPending}
                        className={`p-1 rounded-none transition-colors shadow-sm ${
                          isPending ? 'bg-gray-700/50 text-gray-500 cursor-not-allowed' : 'bg-blue-500 text-white hover:bg-blue-600'
                        }`}
                        title={isPending ? 'Pending admin approval' : 'Bump Listing'}
                      >
                        <Zap className="w-3 h-3" />
                      </button>
                      <button
                        onClick={() => handlePin(ad.id)}
                        className={`p-1 ${
                          ad.pinned 
                            ? 'bg-amber-500 text-black hover:bg-amber-400' 
                            : 'bg-zinc-800 text-amber-400 hover:bg-zinc-700 hover:text-amber-300'
                        } rounded-none transition-colors shadow-sm`}
                        title={ad.pinned ? "Unpin from Profile" : "Pin to Profile"}
                      >
                        <Pin className={`w-3 h-3 ${ad.pinned ? 'fill-current' : ''}`} />
                      </button>
                    </div>
                  </div>
                </div>
              );
            })}
          </div>
        </div>
      )}

      {/* Edit Listing Modal */}
      {editingAd && (
        <EditListingModal
          ad={editingAd}
          isOpen={showEditModal}
          onClose={handleEditModalClose}
          onUpdate={handleAdUpdate}
        />
      )}

      {/* ── Bump Success Popup ── */}
      {showBumpSuccess && (
        <div className="fixed inset-0 flex items-center justify-center z-[999] pointer-events-none">
          <div
            className="bg-gradient-to-br from-amber-950/95 to-xsm-dark-gray border-2 border-xsm-yellow/80 rounded-2xl px-8 py-6 shadow-[0_0_60px_rgba(255,208,0,0.5)] text-center"
            style={{ animation: 'fadeInPop 0.3s ease' }}
          >
            <div className="text-5xl mb-3">🚀</div>
            <h3 className="text-xl font-black text-xsm-yellow mb-1">Listing Bumped!</h3>
            <p className="text-sm text-gray-300 max-w-[220px]">Your listing is now at the top of the marketplace.</p>
            <p className="text-xs text-gray-500 mt-2 truncate max-w-[220px]">{bumpedTitle}</p>
          </div>
        </div>
      )}

      {/* Bump Modal */}
      {showPullModal && selectedAdForPull && (
        <div className="fixed inset-0 bg-black/80 backdrop-blur-sm flex items-center justify-center z-50 p-4">
          <div className="bg-xsm-dark-gray border border-xsm-medium-gray/50 rounded-2xl max-w-md w-full shadow-2xl overflow-hidden">
            {/* Modal Header */}
            <div className="bg-gradient-to-r from-blue-950/50 to-xsm-dark-gray p-5 border-b border-xsm-medium-gray/40 flex items-center gap-3">
              <div className={`w-10 h-10 rounded-xl flex items-center justify-center ${
                isUserVip
                  ? 'bg-gradient-to-br from-amber-500/30 to-yellow-400/20 border border-amber-500/40'
                  : 'bg-blue-500/20 border border-blue-500/30'
              }`}>
                <Zap className={`w-5 h-5 ${isUserVip ? 'text-amber-400' : 'text-blue-400'}`} />
              </div>
              <div>
                <h3 className="text-lg font-bold text-white">Bump Listing 🚀</h3>
                <p className="text-xs text-xsm-light-gray truncate max-w-[260px]">{selectedAdForPull.title}</p>
              </div>
            </div>

            <div className="p-5">
              {/* VIP benefit callout */}
              {isUserVip && (
                <div className="mb-4 p-3 rounded-xl bg-gradient-to-r from-amber-950/60 to-xsm-dark-gray border border-amber-500/40 flex items-center gap-2">
                  <Crown className="w-4 h-4 text-amber-400 flex-shrink-0" />
                  <p className="text-amber-300 text-xs font-medium">
                    <span className="font-bold">VIP Benefit:</span> Your bump cooldown is <span className="text-amber-400 font-black">3 days</span> instead of 4
                  </p>
                </div>
              )}

              {/* Check if ad can be bumped or is on cooldown */}
              {pullCooldowns[selectedAdForPull.id] && !pullCooldowns[selectedAdForPull.id].canPull ? (
                /* Show countdown if on cooldown */
                <div>
                  <div className="flex items-center gap-2 text-sm text-gray-300 mb-3">
                    <Clock className="w-4 h-4 text-red-400" />
                    <span className="font-medium">Bump available in:</span>
                  </div>
                  <div className="flex items-center justify-center gap-3 font-mono bg-xsm-black/60 rounded-xl p-4 border border-xsm-medium-gray/30 mb-3">
                    <div className="text-center">
                      <div className="text-2xl font-bold text-red-400">
                        {pullCooldowns[selectedAdForPull.id].remainingTime?.days || 0}
                      </div>
                      <div className="text-gray-500 text-xs">days</div>
                    </div>
                    <div className="text-gray-600 text-xl">:</div>
                    <div className="text-center">
                      <div className="text-2xl font-bold text-orange-400">
                        {String(pullCooldowns[selectedAdForPull.id].remainingTime?.hours || 0).padStart(2, '0')}
                      </div>
                      <div className="text-gray-500 text-xs">hrs</div>
                    </div>
                    <div className="text-gray-600 text-xl">:</div>
                    <div className="text-center">
                      <div className="text-2xl font-bold text-yellow-400">
                        {String(pullCooldowns[selectedAdForPull.id].remainingTime?.minutes || 0).padStart(2, '0')}
                      </div>
                      <div className="text-gray-500 text-xs">min</div>
                    </div>
                    <div className="text-gray-600 text-xl">:</div>
                    <div className="text-center">
                      <div className="text-2xl font-bold text-green-400">
                        {String(pullCooldowns[selectedAdForPull.id].remainingTime?.seconds || 0).padStart(2, '0')}
                      </div>
                      <div className="text-gray-500 text-xs">sec</div>
                    </div>
                  </div>
                  <p className="text-xs text-gray-500 text-center">
                    You can bump this listing again after {bumpCooldownDays} days.
                  </p>
                </div>
              ) : (
                /* Show confirmation if can be bumped */
                <div>
                  <p className="text-gray-300 text-sm mb-2">
                    Bumping will move your listing to the top of the marketplace so more buyers see it first.
                  </p>
                  {selectedAdForPull.lastPulledAt && (
                    <p className="text-xs text-gray-500 mt-1">
                      Last bumped: {new Date(selectedAdForPull.lastPulledAt).toLocaleDateString()}
                    </p>
                  )}
                </div>
              )}

              {/* Action Buttons */}
              <div className="flex space-x-3">
                <button
                  onClick={() => {
                    setShowPullModal(false);
                    setSelectedAdForPull(null);
                  }}
                  className="flex-1 px-4 py-2 bg-gray-700 text-gray-300 rounded-lg hover:bg-gray-600 transition-colors border border-gray-600"
                >
                  Close
                </button>
                {pullCooldowns[selectedAdForPull.id]?.canPull ? (
                  <button
                    onClick={confirmPullUp}
                    className="flex-1 px-4 py-2 bg-xsm-yellow text-xsm-black font-semibold rounded-lg hover:bg-yellow-400 transition-colors cursor-pointer"
                  >
                    Pull Up
                  </button>
                ) : (
                  <button
                    onClick={async () => {
                      if (walletBalance < 2) {
                        window.location.href = '/wallet';
                        return;
                      }
                      try {
                        setWalletBusy(true);
                        const res = await pullUpWithWallet(selectedAdForPull.id);
                        setWalletBalance(res.balance);
                        setAds(prevAds => prevAds.map(item => item.id === selectedAdForPull.id ? { ...item, lastPulledAt: res.lastPulledAt } : item));
                        showSuccess('Instant Pull Up! 🚀', res.message || 'Listing bumped to top using $2.00 wallet balance.');
                        setShowPullModal(false);
                        setSelectedAdForPull(null);
                      } catch (err: any) {
                        showError('Pull Up Failed', err.message || 'Insufficient wallet balance');
                      } finally {
                        setWalletBusy(false);
                      }
                    }}
                    disabled={walletBusy}
                    className="flex-1 px-4 py-2 bg-emerald-600 text-white font-semibold rounded-lg hover:bg-emerald-500 transition-colors cursor-pointer disabled:opacity-50 text-xs"
                  >
                    {walletBusy
                      ? 'Bumping...'
                      : walletBalance >= 2
                      ? `Instant Pull Up — $2.00 (Bal: $${walletBalance.toFixed(2)})`
                      : `Top Up Wallet ($${walletBalance.toFixed(2)} / $2.00)`}
                  </button>
                )}
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Pin/Unpin Modal */}
      {showPinModal && selectedAdForPin && (
        <div className="fixed inset-0 bg-black bg-opacity-75 flex items-center justify-center z-50">
          <div className="bg-gray-900 rounded-lg p-6 max-w-md w-full mx-4 border border-gray-700">
            <div className="text-center">
              <div className="mb-4">
                <Pin className="w-16 h-16 text-xsm-yellow mx-auto mb-4" />
                <h3 className="text-lg font-semibold text-white mb-2">
                  {selectedAdForPin.pinned ? 'Unpin from Profile' : 'Pin to Profile'}
                </h3>
                <p className="text-sm text-gray-300 mb-4">
                  "{selectedAdForPin.title}"
                </p>
              </div>

              {/* Confirmation message */}
              <div className="mb-6">
                <p className="text-gray-300">
                  {selectedAdForPin.pinned 
                    ? 'Are you sure you want to unpin this listing? It will no longer appear at the top of your profile.'
                    : 'Are you sure you want to pin this listing? It will appear at the top of your profile listings.'
                  }
                </p>
                {selectedAdForPin.pinnedAt && (
                  <p className="text-xs text-gray-400 mt-2">
                    Pinned on: {new Date(selectedAdForPin.pinnedAt).toLocaleDateString()}
                  </p>
                )}
              </div>

              {/* Action Buttons */}
              <div className="flex space-x-3">
                <button
                  onClick={() => {
                    setShowPinModal(false);
                    setSelectedAdForPin(null);
                  }}
                  className="flex-1 px-4 py-2 bg-gray-700 text-gray-300 rounded-lg hover:bg-gray-600 transition-colors border border-gray-600"
                >
                  Cancel
                </button>
                <button
                  onClick={confirmPin}
                  className="flex-1 px-4 py-2 bg-xsm-yellow text-xsm-black font-semibold rounded-lg hover:bg-yellow-400 transition-colors cursor-pointer"
                >
                  {selectedAdForPin.pinned ? 'Unpin' : 'Pin (VIP / Free)'}
                </button>
                {!selectedAdForPin.pinned && (
                  <button
                    onClick={async () => {
                      if (walletBalance < 5) {
                        window.location.href = '/wallet';
                        return;
                      }
                      try {
                        setWalletBusy(true);
                        const res = await buyPinWithWallet(selectedAdForPin.id);
                        setWalletBalance(res.balance);
                        setAds(prevAds => {
                          const updated = prevAds.map(ad =>
                            ad.id === selectedAdForPin.id ? { ...ad, pinned: true, pinnedAt: res.pinnedAt } : ad
                          );
                          return updated.sort((a, b) => (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0));
                        });
                        showSuccess('Listing Pinned! 📌', res.message || 'Listing pinned for 72h using $5.00 wallet balance.');
                        setShowPinModal(false);
                        setSelectedAdForPin(null);
                      } catch (err: any) {
                        showError('Pin Failed', err.message || 'Insufficient wallet balance');
                      } finally {
                        setWalletBusy(false);
                      }
                    }}
                    disabled={walletBusy}
                    className="flex-1 px-4 py-2 bg-emerald-600 text-white font-semibold rounded-lg hover:bg-emerald-500 transition-colors cursor-pointer disabled:opacity-50 text-xs"
                  >
                    {walletBusy
                      ? 'Pinning...'
                      : walletBalance >= 5
                      ? `Buy 72h Pin — $5.00`
                      : `Top Up ($${walletBalance.toFixed(2)} / $5)`}
                  </button>
                )}
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Delete Confirmation Modal */}
      {showDeleteModal && selectedAdForDelete && (
        <div className="fixed inset-0 bg-black bg-opacity-75 flex items-center justify-center z-50">
          <div className="bg-gray-900 rounded-lg p-6 max-w-md w-full mx-4 border border-gray-700">
            <div className="text-center">
              <div className="mb-4">
                <Trash2 className="w-16 h-16 text-red-400 mx-auto mb-4" />
                <h3 className="text-lg font-semibold text-white mb-2">
                  Delete Listing
                </h3>
                <p className="text-sm text-gray-300 mb-4">
                  "{selectedAdForDelete.title}"
                </p>
              </div>

              <div className="mb-6">
                <p className="text-gray-300">
                  Are you sure you want to delete this listing? This action cannot be undone.
                </p>
              </div>

              {/* Action Buttons */}
              <div className="flex space-x-3">
                <button
                  onClick={() => {
                    setShowDeleteModal(false);
                    setSelectedAdForDelete(null);
                  }}
                  className="flex-1 px-4 py-2 bg-gray-700 text-gray-300 rounded-lg hover:bg-gray-600 transition-colors border border-gray-600"
                >
                  Cancel
                </button>
                <button
                  onClick={confirmDelete}
                  className="flex-1 px-4 py-2 bg-red-600 text-white font-semibold rounded-lg hover:bg-red-700 transition-colors"
                >
                  Delete
                </button>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default UserAdList;
