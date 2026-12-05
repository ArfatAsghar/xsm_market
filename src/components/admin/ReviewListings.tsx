import React, { useState, useMemo } from 'react';
import { Search, MoreVertical, CheckCircle, XCircle, AlertCircle, Eye, MessageCircle, Flag, Trash, X, Star, Users, DollarSign, Shield, Ban, Unlock, SlidersHorizontal, Clock, Layers, Upload, ExternalLink } from 'lucide-react';
import AdminExtractorControls from './AdminExtractorControls';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { useAuth } from '@/context/useAuth';
import { useToast } from '@/components/ui/use-toast';
import { deleteListing, banListing, unbanListing, getAdminAds, updateAdStatus } from '@/services/admin';
import { uploadScreenshots } from '@/services/uploadService';

const API_URL = import.meta.env.VITE_API_URL || (import.meta.env.DEV ? '/api' : 'https://xsmmarket.com/api');

interface ReviewListingsProps {
  onNavigateToChat?: (chatId: string) => void;
}

interface Listing {
  id: number;
  title: string;
  seller: string;
  sellerId: number;
  sellerUsername: string;
  price: string;
  priceNumber: number;
  category: string;
  platform: string;
  description: string;
  subscribers: number;
  monthlyIncome: number;
  views: number;
  status: 'active' | 'pending' | 'rejected' | 'reported';
  createdAt: string;
  reportCount: number;
  thumbnail: string;
  primary_image?: string;
  additional_images?: any[];
  screenshots?: any[];
  verified: boolean;
  premium: boolean;
  isMonetized: boolean;
  channelUrl?: string;
  verificationCode?: string;
  // Ban fields
  isBanned?: boolean | number;
  banReason?: string;
  bannedAt?: string;
}

const ReviewListings: React.FC<ReviewListingsProps> = ({ onNavigateToChat }) => {
  const [searchTerm, setSearchTerm] = useState('');
  const [listings, setListings] = useState<Listing[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [selectedListing, setSelectedListing] = useState<Listing | null>(null);
  const [showDetailsModal, setShowDetailsModal] = useState(false);
  const [isCreatingChat, setIsCreatingChat] = useState(false);
  const [isBanningListing, setIsBanningListing] = useState(false);
  const [showExtractorModal, setShowExtractorModal] = useState(false);

  const { isLoggedIn, user } = useAuth();
  const { toast } = useToast();

  const currentUserRole = (user as any)?.role || 'user';
  const isCurrentUserAdmin = currentUserRole === 'admin' || Boolean((user as any)?.isAdmin);
  const isCurrentUserViewer = currentUserRole === 'viewer';

  React.useEffect(() => {
    setLoading(true);
    setError(null);
    getAdminAds()
      .then((data) => {
        const mapped = (data.ads || []).map((ad: any) => ({
          id: ad.id,
          title: ad.title,
          seller: ad.seller?.username || 'Unknown',
          sellerId: ad.seller?.id || ad.User?.id || 0,
          sellerUsername: ad.seller?.username || ad.User?.username || 'Unknown',
          price: ad.price ? `$${ad.price}` : '',
          priceNumber: ad.price || 0,
          category: ad.category || 'Other',
          platform: ad.platform || 'Unknown',
          description: ad.description || '',
          subscribers: ad.subscribers || 0,
          monthlyIncome: ad.monthlyIncome || 0,
          views: ad.views || 0,
          status: ad.status || 'active',
          createdAt: ad.createdAt ? ad.createdAt.split('T')[0] : '',
          reportCount: ad.reportCount || 0,
          thumbnail: ad.thumbnail || '/placeholder.svg',
          primary_image: ad.primary_image,
          additional_images: ad.additional_images,
          screenshots: ad.screenshots,
          verified: ad.verified || false,
          premium: ad.premium || false,
          isMonetized: ad.isMonetized || false,
          channelUrl: ad.channelUrl || '',
          verificationCode: ad.verificationCode || '',
          isBanned: ad.isBanned || false,
          banReason: ad.banReason || '',
          bannedAt: ad.bannedAt || '',
        }));
        setListings(mapped);
        setLoading(false);
      })
      .catch((err: any) => {
        setError(err.message || 'Failed to fetch listings');
        setLoading(false);
      });
  }, []);

  const [enrichTitle, setEnrichTitle] = useState<string>('');
  const [enrichSubscribers, setEnrichSubscribers] = useState<string>('');
  const [enrichThumbnail, setEnrichThumbnail] = useState<string>('');
  const [enrichDescription, setEnrichDescription] = useState<string>('');
  const [isApprovingAd, setIsApprovingAd] = useState<boolean>(false);
  const [isUploadingAvatar, setIsUploadingAvatar] = useState<boolean>(false);

  const handleAvatarUploadAdmin = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    try {
      setIsUploadingAvatar(true);
      const uploadResult = await uploadScreenshots([file]);
      const url = uploadResult?.screenshots?.[0]?.url;
      if (url) {
        setEnrichThumbnail(url);
        toast({ title: 'Avatar Uploaded! ✅', description: 'Listing avatar updated.' });
      }
    } catch (err: any) {
      toast({ variant: 'destructive', title: 'Upload Failed', description: err.message || 'Failed to upload image' });
    } finally {
      setIsUploadingAvatar(false);
    }
  };

  const handleViewDetails = (listing: Listing) => {
    setSelectedListing(listing);
    setEnrichTitle(listing.title || '');
    setEnrichSubscribers(listing.subscribers > 0 ? String(listing.subscribers) : '');
    const initialThumb = (listing.thumbnail && listing.thumbnail !== '/placeholder.svg')
      ? listing.thumbnail 
      : (listing.primary_image || (listing.screenshots && listing.screenshots.length > 0 
          ? (typeof listing.screenshots[0] === 'string' ? listing.screenshots[0] : (listing.screenshots[0]?.url || listing.screenshots[0]?.data || '')) 
          : ''));
    setEnrichThumbnail(initialThumb);
    setEnrichDescription(listing.description || '');
    setShowDetailsModal(true);
  };

  const handleApprovePendingAd = async () => {
    if (!selectedListing) return;
    try {
      setIsApprovingAd(true);
      const subNum = parseInt(enrichSubscribers) || 0;
      const approvedTitle = enrichTitle.trim() || selectedListing.title;
      await updateAdStatus(selectedListing.id, 'active', '', {
        title: approvedTitle,
        subscribers: subNum,
        thumbnail: enrichThumbnail.trim() || undefined,
        description: enrichDescription.trim() || undefined,
        verified: 1
      });

      setListings(prev => prev.map(l => l.id === selectedListing.id ? {
        ...l,
        title: approvedTitle,
        status: 'active',
        subscribers: subNum,
        thumbnail: enrichThumbnail.trim() || l.thumbnail,
        description: enrichDescription.trim() || l.description,
        verified: true
      } : l));

      setSelectedListing(prev => prev ? {
        ...prev,
        title: approvedTitle,
        status: 'active',
        subscribers: subNum,
        thumbnail: enrichThumbnail.trim() || prev.thumbnail,
        description: enrichDescription.trim() || prev.description,
        verified: true
      } : null);

      toast({
        title: '✅ Listing Approved & Published!',
        description: `"${approvedTitle}" is now active and live on the marketplace.`,
      });
      setShowDetailsModal(false);
    } catch (err: any) {
      toast({
        variant: 'destructive',
        title: '❌ Approval Failed',
        description: err.message || 'Failed to approve listing'
      });
    } finally {
      setIsApprovingAd(false);
    }
  };

  const handleRejectPendingAd = async () => {
    if (!selectedListing) return;
    const reason = prompt('Please enter rejection reason:');
    if (reason === null) return;
    try {
      await updateAdStatus(selectedListing.id, 'rejected', reason.trim() || 'Did not meet listing criteria');
      setListings(prev => prev.map(l => l.id === selectedListing.id ? { ...l, status: 'rejected' } : l));
      toast({
        title: 'Listing Rejected',
        description: `"${selectedListing.title}" has been rejected.`,
      });
      setShowDetailsModal(false);
    } catch (err: any) {
      toast({
        variant: 'destructive',
        title: '❌ Rejection Failed',
        description: err.message || 'Failed to reject listing'
      });
    }
  };

  /** Contact Seller — creates or finds a chat, then navigates admin directly to it */
  const handleContactSeller = async (listing: Listing) => {
    if (!isLoggedIn || !user) {
      toast({ variant: 'destructive', title: 'Authentication Required', description: 'Please log in to contact the seller' });
      return;
    }
    if (String(user.id) === String(listing.sellerId)) {
      toast({ variant: 'destructive', title: 'Invalid Action', description: "You can't contact yourself" });
      return;
    }

    try {
      setIsCreatingChat(true);
      const token = localStorage.getItem('token');

      // Check if a chat already exists with this seller
      const checkRes = await fetch(`${API_URL}/chat/check-existing`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
        body: JSON.stringify({ sellerId: listing.sellerId, adId: listing.id })
      });

      if (checkRes.ok) {
        const checkResult = await checkRes.json();
        if (checkResult.exists && checkResult.chatId) {
          toast({ title: '💬 Opening Chat', description: 'Opening existing conversation with seller...' });
          if (onNavigateToChat) onNavigateToChat(String(checkResult.chatId));
          setShowDetailsModal(false);
          return;
        }
      }

      // Create new chat
      const createRes = await fetch(`${API_URL}/chat/ad-inquiry`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
        body: JSON.stringify({
          adId: listing.id,
          sellerId: listing.sellerId,
          message: `Hi, this is the platform admin contacting you regarding your listing "${listing.title}".`,
          sellerName: listing.sellerUsername
        })
      });

      if (!createRes.ok) throw new Error(`HTTP error! status: ${createRes.status}`);

      const chat = await createRes.json();
      const chatId = chat.chatId || chat.id || chat.data?.id;

      toast({ title: '💬 Chat Created', description: 'Navigating to conversation...' });
      if (onNavigateToChat && chatId) onNavigateToChat(String(chatId));
      setShowDetailsModal(false);

    } catch (err) {
      console.error('Error creating chat:', err);
      toast({ variant: 'destructive', title: 'Error', description: 'Failed to open chat with seller' });
    } finally {
      setIsCreatingChat(false);
    }
  };

  // Custom Modal States for Ban, Unban, and Delete Listing
  const [banModal, setBanModal] = useState<{
    open: boolean;
    listing: Listing | null;
    reason: string;
    submitting: boolean;
  }>({ open: false, listing: null, reason: '', submitting: false });

  const [confirmModal, setConfirmModal] = useState<{
    open: boolean;
    title: string;
    message: string;
    confirmLabel: string;
    danger: boolean;
    onConfirm: () => void;
  }>({ open: false, title: '', message: '', confirmLabel: 'Confirm', danger: false, onConfirm: () => {} });

  /** Ban a listing — custom modal for reason */
  const handleBanListing = (listing: Listing) => {
    setBanModal({ open: true, listing, reason: '', submitting: false });
  };

  const submitBanListing = async () => {
    if (!banModal.listing || !banModal.reason.trim()) {
      toast({ variant: 'destructive', title: '⚠️ Reason Required', description: 'Please enter a reason for banning this listing.' });
      return;
    }
    const listing = banModal.listing;
    const reason = banModal.reason.trim();

    try {
      setBanModal(prev => ({ ...prev, submitting: true }));
      await banListing(listing.id, reason);

      setListings(prev => prev.map(l => l.id === listing.id
        ? { ...l, isBanned: true, banReason: reason, bannedAt: new Date().toISOString() }
        : l
      ));
      if (selectedListing?.id === listing.id) {
        setSelectedListing(prev => prev ? { ...prev, isBanned: true, banReason: reason } : prev);
      }

      toast({ title: '🚫 Listing Banned', description: `"${listing.title}" has been banned.` });
      setBanModal({ open: false, listing: null, reason: '', submitting: false });

      // Automatically notify the seller via chat
      try {
        const token = localStorage.getItem('token');
        if (!user || String(user.id) === String(listing.sellerId)) return;

        const checkRes = await fetch(`${API_URL}/chat/check-existing`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
          body: JSON.stringify({ sellerId: listing.sellerId, adId: listing.id })
        });

        let chatId: string | null = null;
        if (checkRes.ok) {
          const checkResult = await checkRes.json();
          if (checkResult.exists && checkResult.chatId) chatId = String(checkResult.chatId);
        }

        if (!chatId) {
          await fetch(`${API_URL}/chat/ad-inquiry`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
            body: JSON.stringify({
              adId: listing.id,
              sellerId: listing.sellerId,
              message: `🚫 Your listing "${listing.title}" has been banned.\n\nReason: ${reason}\n\nYou may edit your listing and resubmit it for review.`,
              sellerName: listing.sellerUsername
            })
          });
        } else {
          await fetch(`${API_URL}/chat/admin/chats/${chatId}/messages`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
            body: JSON.stringify({
              content: `🚫 **Listing Banned**\n\nYour listing **"${listing.title}"** has been banned from XSM Market.\n\n**Reason:** ${reason}\n\nYou can edit your listing to address these issues and resubmit it for review.`
            })
          });
        }
      } catch (notifyErr) {
        console.warn('Failed to send ban notification:', notifyErr);
      }
    } catch (err) {
      console.error('Error banning listing:', err);
      toast({ variant: 'destructive', title: '❌ Ban Failed', description: err instanceof Error ? err.message : 'Failed to ban listing' });
      setBanModal(prev => ({ ...prev, submitting: false }));
    }
  };

  /** Unban a listing */
  const handleUnbanListing = (listing: Listing) => {
    setConfirmModal({
      open: true,
      title: 'Unban Listing',
      message: `Are you sure you want to unban listing "${listing.title}"? It will become visible to all users in the marketplace again.`,
      confirmLabel: 'Unban Listing',
      danger: false,
      onConfirm: async () => {
        setConfirmModal(prev => ({ ...prev, open: false }));
        try {
          await unbanListing(listing.id);
          setListings(prev => prev.map(l => l.id === listing.id
            ? { ...l, isBanned: false, banReason: '', bannedAt: '' }
            : l
          ));
          if (selectedListing?.id === listing.id) {
            setSelectedListing(prev => prev ? { ...prev, isBanned: false, banReason: '' } : prev);
          }
          toast({ title: '✅ Listing Unbanned', description: `"${listing.title}" is now visible to all users.` });
        } catch (err) {
          toast({ variant: 'destructive', title: '❌ Unban Failed', description: err instanceof Error ? err.message : 'Failed to unban listing' });
        }
      }
    });
  };

  /** Delete a listing */
  const handleDeleteListing = (listing: Listing) => {
    setConfirmModal({
      open: true,
      title: 'Delete Listing Permanently',
      message: `Are you sure you want to permanently delete listing "${listing.title}" by ${listing.sellerUsername}? This action cannot be undone.`,
      confirmLabel: 'Delete Listing',
      danger: true,
      onConfirm: async () => {
        setConfirmModal(prev => ({ ...prev, open: false }));
        try {
          await deleteListing(listing.id);
          setListings(prev => prev.filter(l => l.id !== listing.id));
          toast({ title: '✅ Listing Deleted', description: `"${listing.title}" has been permanently deleted.` });
          if (selectedListing?.id === listing.id) {
            setShowDetailsModal(false);
            setSelectedListing(null);
          }
        } catch (err) {
          toast({ variant: 'destructive', title: '❌ Delete Failed', description: err instanceof Error ? err.message : 'Failed to delete listing' });
        }
      }
    });
  };

  const formatNumber = (num: number) => {
    if (num >= 1000000) return (num / 1000000).toFixed(1) + 'M';
    if (num >= 1000) return (num / 1000).toFixed(1) + 'K';
    return num.toString();
  };

  const [filterStatus, setFilterStatus] = useState<'all' | 'active' | 'banned' | 'pending' | 'rejected' | 'reported'>('all');

  const statusCounts = useMemo(() => {
    const counts = {
      all: listings.length,
      pending: 0,
      active: 0,
      rejected: 0,
      banned: 0,
      reported: 0,
    };
    listings.forEach(l => {
      if (l.isBanned) {
        counts.banned++;
      } else {
        if (l.status === 'pending') counts.pending++;
        else if (l.status === 'active') counts.active++;
        else if (l.status === 'rejected') counts.rejected++;
        if (l.reportCount > 0) counts.reported++;
      }
    });
    return counts;
  }, [listings]);

  const filteredListings = listings.filter(listing => {
    const matchesSearch = 
      (listing.title ?? '').toLowerCase().includes(searchTerm.toLowerCase()) ||
      (listing.seller ?? '').toLowerCase().includes(searchTerm.toLowerCase());
      
    if (filterStatus === 'all') return matchesSearch;
    if (filterStatus === 'banned') return matchesSearch && Boolean(listing.isBanned);
    return matchesSearch && listing.status === filterStatus && !listing.isBanned;
  });


  const getStatusIcon = (status: string) => {
    switch (status) {
      case 'active': return <CheckCircle className="w-4 h-4 text-green-400 mr-1" />;
      case 'pending': return <Clock className="w-4 h-4 text-yellow-400 mr-1" />;
      case 'rejected': return <XCircle className="w-4 h-4 text-red-400 mr-1" />;
      case 'reported': return <Flag className="w-4 h-4 text-yellow-400 mr-1" />;
      default: return <AlertCircle className="w-4 h-4 text-blue-400 mr-1" />;
    }
  };

  const getStatusBadgeClass = (status: string) => {
    switch (status) {
      case 'active': return 'bg-green-400/10 text-green-400 border-green-400/30';
      case 'pending': return 'bg-yellow-400/15 text-yellow-300 border-yellow-400/40 animate-pulse';
      case 'rejected': return 'bg-red-400/10 text-red-400 border-red-400/30';
      case 'reported': return 'bg-yellow-400/10 text-yellow-400 border-yellow-400/30';
      default: return 'bg-blue-400/10 text-blue-400 border-blue-400/30';
    }
  };

  const getCardImage = (listing: Listing) =>
    listing.primary_image ||
    (listing.screenshots && listing.screenshots.length > 0 ? listing.screenshots[0].url || listing.screenshots[0] : null) ||
    listing.thumbnail ||
    '/placeholder.svg';

  return (
    <div className="p-6 bg-xsm-black min-h-screen">
      <div className="mb-8">
        <div className="flex flex-col md:flex-row gap-4 mb-4">
          <div className="relative flex-1">
            <input
              type="text"
              placeholder="Search listings by title or seller..."
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
              className="w-full bg-xsm-dark-gray border border-xsm-medium-gray rounded-lg px-4 py-2.5 pl-10 focus:outline-none focus:border-xsm-yellow text-white"
            />
            <Search className="absolute left-3 top-3 h-5 w-5 text-xsm-medium-gray" />
          </div>
          <div className="w-full md:w-56">
            <select
              value={filterStatus}
              onChange={(e) => setFilterStatus(e.target.value as any)}
              className="w-full bg-xsm-dark-gray border border-xsm-medium-gray rounded-lg px-4 py-2.5 focus:outline-none focus:border-xsm-yellow text-white cursor-pointer font-medium text-sm"
            >
              <option value="all">All Listings ({statusCounts.all})</option>
              <option value="pending">Pending ({statusCounts.pending})</option>
              <option value="active">Approved / Active ({statusCounts.active})</option>
              <option value="rejected">Rejected ({statusCounts.rejected})</option>
              <option value="banned">Banned ({statusCounts.banned})</option>
              <option value="reported">Reported ({statusCounts.reported})</option>
            </select>
          </div>
          {isCurrentUserAdmin && (
            <button
              onClick={() => setShowExtractorModal(true)}
              className="inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-gradient-to-r from-amber-500/20 to-yellow-500/10 hover:from-amber-500/30 hover:to-yellow-500/20 border border-amber-500/40 text-amber-300 rounded-lg text-sm font-semibold transition-all cursor-pointer shrink-0 shadow-sm"
              title="Manage API platform extractors"
            >
              <SlidersHorizontal className="w-4 h-4 text-amber-400" />
              <span>API Extractors</span>
            </button>
          )}
        </div>

        {/* Quick Filter Buttons: All, Pending, Approved, Rejected, Banned */}
        <div className="flex items-center gap-2 overflow-x-auto pb-2 scrollbar-none mb-6">
          <button
            type="button"
            onClick={() => setFilterStatus('all')}
            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs sm:text-sm font-bold transition-all cursor-pointer whitespace-nowrap border shadow-sm ${
              filterStatus === 'all'
                ? 'bg-xsm-yellow text-black border-xsm-yellow shadow-yellow-500/20 ring-1 ring-yellow-400'
                : 'bg-xsm-dark-gray text-gray-300 border-xsm-medium-gray/50 hover:border-xsm-yellow/40 hover:text-white'
            }`}
          >
            <Layers className="w-4 h-4" />
            <span>All Listings</span>
            <span className={`px-2 py-0.5 rounded-full text-xs font-mono font-black ${
              filterStatus === 'all' ? 'bg-black text-xsm-yellow' : 'bg-black/60 text-gray-400'
            }`}>
              {statusCounts.all}
            </span>
          </button>

          <button
            type="button"
            onClick={() => setFilterStatus('pending')}
            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs sm:text-sm font-bold transition-all cursor-pointer whitespace-nowrap border shadow-sm ${
              filterStatus === 'pending'
                ? 'bg-amber-500 text-black border-amber-400 shadow-amber-500/25 ring-2 ring-amber-400/40'
                : 'bg-xsm-dark-gray text-amber-300 border-amber-500/40 hover:border-amber-400 hover:bg-amber-500/10'
            }`}
          >
            <Clock className={`w-4 h-4 ${filterStatus === 'pending' ? 'text-black' : 'text-amber-400'}`} />
            <span>Pending</span>
            <span className={`px-2 py-0.5 rounded-full text-xs font-mono font-black ${
              filterStatus === 'pending'
                ? 'bg-black text-amber-400'
                : statusCounts.pending > 0
                ? 'bg-amber-500/30 text-amber-300 border border-amber-500/50 animate-pulse'
                : 'bg-black/60 text-gray-400'
            }`}>
              {statusCounts.pending}
            </span>
          </button>

          <button
            type="button"
            onClick={() => setFilterStatus('active')}
            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs sm:text-sm font-bold transition-all cursor-pointer whitespace-nowrap border shadow-sm ${
              filterStatus === 'active'
                ? 'bg-emerald-500 text-black border-emerald-400 shadow-emerald-500/25 ring-2 ring-emerald-400/40'
                : 'bg-xsm-dark-gray text-emerald-300 border-emerald-500/40 hover:border-emerald-400 hover:bg-emerald-500/10'
            }`}
          >
            <CheckCircle className={`w-4 h-4 ${filterStatus === 'active' ? 'text-black' : 'text-emerald-400'}`} />
            <span>Approved</span>
            <span className={`px-2 py-0.5 rounded-full text-xs font-mono font-black ${
              filterStatus === 'active' ? 'bg-black text-emerald-400' : 'bg-black/60 text-gray-400'
            }`}>
              {statusCounts.active}
            </span>
          </button>

          <button
            type="button"
            onClick={() => setFilterStatus('rejected')}
            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs sm:text-sm font-bold transition-all cursor-pointer whitespace-nowrap border shadow-sm ${
              filterStatus === 'rejected'
                ? 'bg-red-600 text-white border-red-500 shadow-red-500/25 ring-2 ring-red-400/40'
                : 'bg-xsm-dark-gray text-red-300 border-red-500/40 hover:border-red-400 hover:bg-red-500/10'
            }`}
          >
            <XCircle className={`w-4 h-4 ${filterStatus === 'rejected' ? 'text-white' : 'text-red-400'}`} />
            <span>Rejected</span>
            <span className={`px-2 py-0.5 rounded-full text-xs font-mono font-black ${
              filterStatus === 'rejected' ? 'bg-black text-red-400' : 'bg-black/60 text-gray-400'
            }`}>
              {statusCounts.rejected}
            </span>
          </button>

          <button
            type="button"
            onClick={() => setFilterStatus('banned')}
            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs sm:text-sm font-bold transition-all cursor-pointer whitespace-nowrap border shadow-sm ${
              filterStatus === 'banned'
                ? 'bg-red-950 text-red-200 border-red-600 ring-2 ring-red-500/40'
                : 'bg-xsm-dark-gray text-gray-400 border-xsm-medium-gray/40 hover:border-red-500/40'
            }`}
          >
            <Ban className="w-4 h-4 text-red-400" />
            <span>Banned</span>
            <span className={`px-2 py-0.5 rounded-full text-xs font-mono font-black ${
              filterStatus === 'banned' ? 'bg-black text-red-400' : 'bg-black/60 text-gray-400'
            }`}>
              {statusCounts.banned}
            </span>
          </button>
        </div>

        {/* Listings Grid - 4+ cards per row */}
        {loading ? (
          <div className="text-center text-xsm-light-gray py-8">Loading listings...</div>
        ) : error ? (
          <div className="text-center text-red-400 py-8">{error}</div>
        ) : (
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-4 2xl:grid-cols-5 gap-4">
            {filteredListings.map((listing) => {
              const isVipListing = Boolean((listing as any).isVip || (listing as any).sellerIsVip || (listing as any).seller_isVip);
              const isPending = listing.status === 'pending' && !listing.isBanned;

              return (
                <div 
                  key={listing.id} 
                  className={`bg-xsm-dark-gray rounded-xl border overflow-hidden relative transition-all duration-300 flex flex-col justify-between ${
                    listing.isBanned 
                      ? 'border-red-800/60' 
                      : isPending
                      ? 'border-2 border-amber-500/80 shadow-[0_0_14px_rgba(245,158,11,0.25)] bg-gradient-to-b from-amber-950/20 via-xsm-dark-gray to-xsm-dark-gray'
                      : isVipListing
                      ? 'border-2 border-amber-500/80 shadow-[0_0_14px_rgba(245,158,11,0.25)]'
                      : 'border-xsm-medium-gray/50 hover:border-xsm-yellow/50'
                  }`}
                >
                  <div>
                    {/* Listing Image — real link for Open in new tab context menu */}
                    <a 
                      href={`/ad/${listing.id}`} 
                      target="_blank" 
                      rel="noopener noreferrer" 
                      className="aspect-video relative bg-xsm-medium-gray overflow-hidden block"
                      onClick={(e) => e.stopPropagation()}
                    >
                      <img
                        src={getCardImage(listing)}
                        alt={listing.title}
                        className="w-full h-full object-cover"
                        onError={(e) => { (e.target as HTMLImageElement).src = '/placeholder.svg'; }}
                      />
                      
                      {/* VIP Badge */}
                      {isVipListing && (
                        <div className="absolute top-1.5 left-1.5">
                          <span className="flex items-center gap-1 bg-gradient-to-r from-amber-400 via-yellow-300 to-amber-500 text-black px-2 py-0.5 rounded text-[9px] font-black uppercase shadow-md shadow-amber-500/40 border border-yellow-200/60 tracking-wider">
                            <Crown className="w-2.5 h-2.5 fill-black text-black" />
                            <span>VIP</span>
                          </span>
                        </div>
                      )}

                      {/* Banned badge overlay */}
                      {listing.isBanned && (
                        <div className="absolute inset-0 bg-black/60 flex items-center justify-center">
                          <span className="bg-red-600 text-white text-xs font-bold px-3 py-1 rounded-full flex items-center gap-1">
                            <Ban className="w-3.5 h-3.5" /> BANNED
                          </span>
                        </div>
                      )}
                      {listing.reportCount > 0 && !listing.isBanned && (
                        <div className="absolute top-1.5 right-1.5 bg-red-500 text-white text-[10px] px-2 py-0.5 rounded-full font-bold">
                          {listing.reportCount} reports
                        </div>
                      )}
                    </a>

                    {/* Listing Details */}
                    <div className="p-3">
                      <div className="flex justify-between items-start mb-2 gap-2">
                        <div className="min-w-0 flex-1">
                          <h3 className="font-semibold text-white text-sm leading-tight flex items-center gap-1 truncate" title={listing.title}>
                            <a 
                              href={`/ad/${listing.id}`} 
                              target="_blank" 
                              rel="noopener noreferrer" 
                              className="truncate hover:text-xsm-yellow hover:underline"
                              onClick={(e) => e.stopPropagation()}
                            >
                              {listing.title}
                            </a>
                            {isVipListing && <Crown className="w-3 h-3 text-yellow-400 fill-yellow-400 flex-shrink-0" />}
                          </h3>
                          <p className="text-xs text-xsm-light-gray truncate">
                            by{' '}
                            <a 
                              href={`/u/${listing.seller}`}
                              target="_blank"
                              rel="noopener noreferrer"
                              className="hover:text-xsm-yellow hover:underline"
                              onClick={(e) => e.stopPropagation()}
                              title={`View ${listing.seller}'s profile`}
                            >
                              {listing.seller}
                            </a>
                          </p>
                          {listing.isBanned && listing.banReason && (
                            <p className="text-[11px] text-red-400 mt-0.5 italic truncate" title={listing.banReason}>
                              Reason: {listing.banReason}
                            </p>
                          )}
                        </div>
                        <span className="text-xsm-yellow font-bold text-sm whitespace-nowrap">{listing.price}</span>
                      </div>

                      <div className="flex items-center justify-between mb-3 text-xs text-xsm-light-gray">
                        <span className="truncate max-w-[100px]">{listing.category}</span>
                        <span className="text-[11px] text-xsm-light-gray/80">{listing.createdAt}</span>
                      </div>
                    </div>
                  </div>

                  {/* Card Bottom Status & Action */}
                  <div className="p-3 pt-0">
                    <div className="flex items-center justify-between">
                      <div className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border ${listing.isBanned ? 'bg-red-950 text-red-400 border-red-800' : getStatusBadgeClass(listing.status)}`}>
                        {listing.isBanned ? <Ban className="w-3.5 h-3.5 mr-1" /> : getStatusIcon(listing.status)}
                        <span className="capitalize text-[11px] font-semibold">{listing.isBanned ? 'Banned' : listing.status}</span>
                      </div>

                      <DropdownMenu>
                        <DropdownMenuTrigger className="p-2 hover:bg-xsm-medium-gray rounded-lg transition-colors">
                          <MoreVertical className="h-5 w-5 text-xsm-light-gray" />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent className="bg-xsm-dark-gray border-xsm-medium-gray min-w-[180px]">
                          <DropdownMenuItem
                            className="text-white hover:text-xsm-yellow cursor-pointer"
                            onClick={() => handleViewDetails(listing)}
                          >
                            <Eye className="w-4 h-4 mr-2" />
                            View Details
                          </DropdownMenuItem>
                          <DropdownMenuItem
                            className="text-xsm-yellow hover:text-yellow-300 cursor-pointer"
                            onClick={() => window.open(`/ad/${listing.id}`, '_blank', 'noopener,noreferrer')}
                          >
                            <ExternalLink className="w-4 h-4 mr-2" />
                            Open Listing (New Tab)
                          </DropdownMenuItem>
                          {isPending && isCurrentUserAdmin && (
                            <DropdownMenuItem
                              className="text-amber-400 hover:text-amber-300 font-bold cursor-pointer"
                              onClick={() => handleViewDetails(listing)}
                            >
                              <CheckCircle className="w-4 h-4 mr-2 text-amber-400" />
                              Review &amp; Approve
                            </DropdownMenuItem>
                          )}
                          {!isCurrentUserViewer && (
                            <>
                              <DropdownMenuItem
                                className="text-blue-400 hover:text-blue-300 cursor-pointer"
                                onClick={() => handleContactSeller(listing)}
                                disabled={isCreatingChat}
                              >
                                <MessageCircle className="w-4 h-4 mr-2" />
                                {isCreatingChat ? 'Opening...' : 'Contact Seller'}
                              </DropdownMenuItem>
                              <DropdownMenuSeparator className="bg-xsm-medium-gray" />
                              {listing.isBanned ? (
                                <DropdownMenuItem
                                  className="text-green-400 hover:text-green-300 cursor-pointer"
                                  onClick={() => handleUnbanListing(listing)}
                                >
                                  <Unlock className="w-4 h-4 mr-2" />
                                  Unban Listing
                                </DropdownMenuItem>
                              ) : (
                                <DropdownMenuItem
                                  className="text-orange-400 hover:text-orange-300 cursor-pointer"
                                  onClick={() => handleBanListing(listing)}
                                  disabled={isBanningListing}
                                >
                                  <Ban className="w-4 h-4 mr-2" />
                                  Ban Listing
                                </DropdownMenuItem>
                              )}
                              {isCurrentUserAdmin && (
                                <>
                                  <DropdownMenuSeparator className="bg-xsm-medium-gray" />
                                  <DropdownMenuItem
                                    className="text-red-500 hover:text-red-400 cursor-pointer"
                                    onClick={() => handleDeleteListing(listing)}
                                  >
                                    <Trash className="w-4 h-4 mr-2" />
                                    Delete Listing
                                  </DropdownMenuItem>
                                </>
                              )}
                            </>
                          )}
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </div>

                    {/* Prominent Quick Review & Approve Button for Pending Listings */}
                    {isPending && isCurrentUserAdmin && (
                      <button
                        type="button"
                        onClick={() => handleViewDetails(listing)}
                        className="w-full mt-2.5 py-2 px-3 bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-black font-extrabold text-xs rounded-lg flex items-center justify-center gap-1.5 shadow-md shadow-amber-500/20 transition-all cursor-pointer"
                      >
                        <CheckCircle className="w-4 h-4 text-black" />
                        <span>Review &amp; Approve</span>
                      </button>
                    )}
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </div>

      {/* Details Modal */}
      {showDetailsModal && selectedListing && (
        <div
          className="fixed inset-0 bg-black/70 backdrop-blur-sm flex items-center justify-center z-50 p-4"
          onClick={(e) => { if (e.target === e.currentTarget) setShowDetailsModal(false); }}
        >
          <div className="bg-xsm-dark-gray rounded-xl border border-xsm-medium-gray max-w-4xl w-full max-h-[90vh] overflow-y-auto">
            {/* Modal Header */}
            <div className="sticky top-0 bg-xsm-dark-gray border-b border-xsm-medium-gray p-4 flex justify-between items-center">
              <div className="flex items-center gap-3">
                <h2 className="text-xl font-bold text-xsm-yellow">Listing Details</h2>
                {selectedListing.isBanned && (
                  <span className="flex items-center gap-1 bg-red-950 text-red-400 border border-red-800 text-xs font-bold px-2 py-1 rounded-full">
                    <Ban className="w-3 h-3" /> BANNED
                  </span>
                )}
              </div>
              <div className="flex items-center gap-2">
                <a
                  href={`/ad/${selectedListing.id}`}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center gap-1.5 bg-xsm-yellow/15 hover:bg-xsm-yellow/25 text-xsm-yellow border border-xsm-yellow/40 px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors"
                  title="Open live listing page in a new tab"
                >
                  <ExternalLink className="w-3.5 h-3.5" />
                  <span>Open on Marketplace</span>
                </a>
                <button onClick={() => setShowDetailsModal(false)} className="text-gray-400 hover:text-white transition-colors p-1 ml-2">
                  <X className="w-6 h-6" />
                </button>
              </div>
            </div>

            <div className="p-6">
              {/* Banned Reason Banner */}
              {selectedListing.isBanned && selectedListing.banReason && (
                <div className="mb-6 p-4 bg-red-950/40 border border-red-800/60 rounded-lg">
                  <div className="flex items-start gap-2">
                    <Ban className="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" />
                    <div>
                      <p className="text-red-400 font-semibold text-sm">This listing is currently banned</p>
                      <p className="text-red-300/80 text-sm mt-1">Reason: {selectedListing.banReason}</p>
                    </div>
                  </div>
                </div>
              )}

              <div className="grid grid-cols-1 lg:grid-cols-2 gap-8">
                {/* Left Column */}
                <div>
                  <div className="aspect-video relative bg-xsm-medium-gray rounded-lg overflow-hidden mb-6">
                    <img
                      src={getCardImage(selectedListing)}
                      alt={selectedListing.title}
                      className="w-full h-full object-cover"
                      onError={(e) => { (e.target as HTMLImageElement).src = '/placeholder.svg'; }}
                    />
                    {selectedListing.isBanned && (
                      <div className="absolute inset-0 bg-black/40 flex items-center justify-center">
                        <span className="bg-red-600 text-white font-bold px-5 py-2 rounded-full flex items-center gap-2">
                          <Ban className="w-5 h-5" /> BANNED
                        </span>
                      </div>
                    )}
                  </div>

                  <div className="space-y-4">
                    <div>
                      <h3 className="text-2xl font-bold text-white mb-2">{selectedListing.title}</h3>
                      <div className="flex items-center justify-between mb-4">
                        <div className={`inline-flex items-center px-3 py-1 rounded-full text-sm border ${selectedListing.isBanned ? 'bg-red-950 text-red-400 border-red-800' : getStatusBadgeClass(selectedListing.status)}`}>
                          {selectedListing.isBanned ? <Ban className="w-4 h-4 mr-1" /> : getStatusIcon(selectedListing.status)}
                          <span className="ml-1 capitalize">{selectedListing.isBanned ? 'Banned' : selectedListing.status}</span>
                        </div>
                        <span className="text-3xl font-bold text-xsm-yellow">{selectedListing.price}</span>
                      </div>
                    </div>
                    {/* Channel Live Link & Verification Code Box */}
                    <div className="bg-xsm-black/80 border border-xsm-medium-gray/50 rounded-xl p-4 my-3 space-y-3">
                      {selectedListing.channelUrl && (
                        <div className="flex items-center justify-between flex-wrap gap-2">
                          <span className="text-xs text-xsm-light-gray uppercase tracking-wider font-semibold">Channel URL:</span>
                          <a 
                            href={selectedListing.channelUrl} 
                            target="_blank" 
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1.5 text-xsm-yellow hover:text-yellow-400 font-mono text-xs bg-xsm-yellow/10 hover:bg-xsm-yellow/20 px-3 py-1.5 rounded-lg border border-xsm-yellow/30 transition-colors"
                          >
                            <span>🔗 Open Live Profile</span>
                          </a>
                        </div>
                      )}
                      {selectedListing.verificationCode && (
                        <div className="flex items-center justify-between flex-wrap gap-2">
                          <span className="text-xs text-xsm-light-gray uppercase tracking-wider font-semibold">Verification Code in Bio:</span>
                          <span className="bg-xsm-yellow text-black font-mono font-bold text-sm px-3 py-1 rounded-md tracking-wider">
                            {selectedListing.verificationCode}
                          </span>
                        </div>
                      )}
                    </div>

                    {selectedListing.description && (
                      <div>
                        <h4 className="text-lg font-semibold text-white mb-2">Description</h4>
                        <p className="text-xsm-light-gray leading-relaxed">{selectedListing.description}</p>
                      </div>
                    )}
                  </div>
                </div>

                {/* Right Column */}
                <div className="space-y-6">
                  {/* Stats */}
                  <div className="bg-xsm-black rounded-lg p-4">
                    <h4 className="text-lg font-semibold text-white mb-4">Channel Statistics</h4>
                    <div className="grid grid-cols-2 gap-4">
                      <div className="text-center">
                        <div className="flex items-center justify-center mb-2">
                          <Users className="w-5 h-5 text-xsm-yellow mr-2" />
                          <span className="text-xsm-light-gray">{selectedListing.platform === 'youtube' ? 'Subscribers' : 'Followers'}</span>
                        </div>
                        <div className="text-2xl font-bold text-white">{formatNumber(selectedListing.subscribers)}</div>
                      </div>
                      <div className="text-center">
                        <div className="flex items-center justify-center mb-2">
                          <Eye className="w-5 h-5 text-xsm-yellow mr-2" />
                          <span className="text-xsm-light-gray">Views</span>
                        </div>
                        <div className="text-2xl font-bold text-white">{formatNumber(selectedListing.views)}</div>
                      </div>
                      <div className="text-center">
                        <div className="flex items-center justify-center mb-2">
                          <DollarSign className="w-5 h-5 text-xsm-yellow mr-2" />
                          <span className="text-xsm-light-gray">Monthly Income</span>
                        </div>
                        <div className="text-2xl font-bold text-white">${formatNumber(selectedListing.monthlyIncome)}</div>
                      </div>
                      <div className="text-center">
                        <div className="flex items-center justify-center mb-2">
                          <Flag className="w-5 h-5 text-xsm-yellow mr-2" />
                          <span className="text-xsm-light-gray">Platform</span>
                        </div>
                        <div className="text-lg font-bold text-white capitalize">{selectedListing.platform}</div>
                      </div>
                    </div>
                  </div>

                  {/* Seller Info */}
                  <div className="bg-xsm-black rounded-lg p-4">
                    <h4 className="text-lg font-semibold text-white mb-4">Seller Information</h4>
                    <div className="space-y-3">
                      <div className="flex items-center justify-between">
                        <span className="text-xsm-light-gray">Username:</span>
                        <span className="text-white font-medium">{selectedListing.sellerUsername}</span>
                      </div>
                      <div className="flex items-center justify-between">
                        <span className="text-xsm-light-gray">Listed Date:</span>
                        <span className="text-white">{selectedListing.createdAt}</span>
                      </div>
                      <div className="flex items-center justify-between">
                        <span className="text-xsm-light-gray">Category:</span>
                        <span className="text-white">{selectedListing.category}</span>
                      </div>
                      {selectedListing.reportCount > 0 && (
                        <div className="flex items-center justify-between">
                          <span className="text-xsm-light-gray">Reports:</span>
                          <span className="text-red-400 font-semibold">{selectedListing.reportCount}</span>
                        </div>
                      )}
                    </div>
                  </div>

                  {/* Features */}
                  <div className="bg-xsm-black rounded-lg p-4">
                    <h4 className="text-lg font-semibold text-white mb-4">Features</h4>
                    <div className="space-y-2">
                      <div className="flex items-center">
                        <div className={`w-3 h-3 rounded-full mr-3 ${selectedListing.verified ? 'bg-green-400' : 'bg-gray-400'}`} />
                        <span className="text-white">Verified Channel</span>
                      </div>
                      <div className="flex items-center">
                        <div className={`w-3 h-3 rounded-full mr-3 ${selectedListing.isMonetized ? 'bg-xsm-yellow' : 'bg-gray-400'}`} />
                        <span className="text-white">Monetized</span>
                      </div>
                      <div className="flex items-center">
                        <div className={`w-3 h-3 rounded-full mr-3 ${selectedListing.premium ? 'bg-purple-400' : 'bg-gray-400'}`} />
                        <span className="text-white">Premium Listing</span>
                      </div>
                    </div>
                  </div>

                  {/* Action Buttons */}
                  {!isCurrentUserViewer && (
                    <div className="space-y-3">
                      {/* Pending Approval & Enrichment Card (Admin only) */}
                      {selectedListing.status === 'pending' && isCurrentUserAdmin && (
                        <div className="bg-yellow-500/10 border border-yellow-500/30 rounded-xl p-4 space-y-3 text-left mb-4">
                          <div className="flex items-center gap-2">
                            <AlertCircle className="w-5 h-5 text-yellow-400" />
                            <h4 className="font-semibold text-yellow-300 text-sm">Review & Enrich Pending Listing</h4>
                          </div>
                          <p className="text-xs text-gray-300 leading-relaxed">
                            Check the code in bio via the channel link, then enter verified followers and avatar below before approving:
                          </p>

                          <div>
                            <label className="text-xs text-xsm-light-gray block mb-1">Channel Name / Title:</label>
                            <input
                              type="text"
                              value={enrichTitle}
                              onChange={(e) => setEnrichTitle(e.target.value)}
                              placeholder="Channel name or title"
                              className="w-full bg-xsm-black border border-xsm-medium-gray rounded-lg px-3 py-1.5 text-white text-sm focus:outline-none focus:border-xsm-yellow font-semibold"
                            />
                          </div>

                          <div>
                            <label className="text-xs text-xsm-light-gray block mb-1">
                              Verified {selectedListing.platform === 'youtube' ? 'Subscribers' : 'Followers'}:
                            </label>
                            <input
                              type="number"
                              value={enrichSubscribers}
                              onChange={(e) => setEnrichSubscribers(e.target.value)}
                              placeholder={selectedListing.platform === 'youtube' ? "e.g. 54000 subscribers" : "e.g. 54000 followers"}
                              className="w-full bg-xsm-black border border-xsm-medium-gray rounded-lg px-3 py-1.5 text-white text-sm focus:outline-none focus:border-xsm-yellow"
                            />
                          </div>

                          <div>
                            <label className="text-xs text-xsm-light-gray block mb-1">Profile Avatar / Picture:</label>
                            <div className="flex items-center gap-2.5">
                              <div className="w-10 h-10 rounded-full overflow-hidden bg-xsm-black border border-xsm-yellow/50 flex-shrink-0">
                                <img
                                  src={enrichThumbnail || '/default-avatar.png'}
                                  alt="Avatar"
                                  className="w-full h-full object-cover"
                                  onError={(e) => { (e.target as HTMLImageElement).src = '/default-avatar.png'; }}
                                />
                              </div>
                              <input
                                type="text"
                                value={enrichThumbnail}
                                onChange={(e) => setEnrichThumbnail(e.target.value)}
                                placeholder="Paste image URL or upload image"
                                className="flex-1 bg-xsm-black border border-xsm-medium-gray rounded-lg px-3 py-1.5 text-white text-xs focus:outline-none focus:border-xsm-yellow font-mono"
                              />
                              <label className="px-3 py-1.5 bg-xsm-yellow hover:bg-yellow-400 text-black font-bold text-xs rounded-lg transition-colors cursor-pointer shrink-0 shadow-sm flex items-center gap-1">
                                <Upload className="w-3.5 h-3.5" />
                                <span>{isUploadingAvatar ? 'Uploading...' : 'Upload'}</span>
                                <input
                                  type="file"
                                  accept="image/*"
                                  className="hidden"
                                  disabled={isUploadingAvatar}
                                  onChange={handleAvatarUploadAdmin}
                                />
                              </label>
                            </div>
                          </div>

                          <div>
                            <label className="text-xs text-xsm-light-gray block mb-1">Description / Bio (optional):</label>
                            <textarea
                              value={enrichDescription}
                              onChange={(e) => setEnrichDescription(e.target.value)}
                              rows={2}
                              placeholder="Channel bio description..."
                              className="w-full bg-xsm-black border border-xsm-medium-gray rounded-lg px-3 py-1.5 text-white text-sm focus:outline-none focus:border-xsm-yellow"
                            />
                          </div>

                          <div className="flex items-center gap-2 pt-2">
                            <button
                              type="button"
                              onClick={handleApprovePendingAd}
                              disabled={isApprovingAd}
                              className="flex-1 bg-green-600 hover:bg-green-500 text-white font-bold py-2.5 px-4 rounded-lg text-sm transition-colors flex items-center justify-center gap-1.5 disabled:opacity-50 cursor-pointer"
                            >
                              <CheckCircle className="w-4 h-4" />
                              <span>{isApprovingAd ? 'Approving...' : 'Approve & Publish'}</span>
                            </button>
                            <button
                              type="button"
                              onClick={handleRejectPendingAd}
                              disabled={isApprovingAd}
                              className="bg-red-900/60 hover:bg-red-800 text-red-200 border border-red-700/50 font-semibold py-2.5 px-4 rounded-lg text-sm transition-colors cursor-pointer"
                            >
                              Reject
                            </button>
                          </div>
                        </div>
                      )}

                      {/* Rejected Listing Re-Approve Option */}
                      {selectedListing.status === 'rejected' && isCurrentUserAdmin && (
                        <div className="bg-red-950/20 border border-red-500/30 rounded-xl p-4 space-y-3 text-left mb-4">
                          <div className="flex items-center gap-2">
                            <AlertCircle className="w-5 h-5 text-red-400" />
                            <h4 className="font-semibold text-red-300 text-sm">Listing is currently Rejected</h4>
                          </div>
                          <p className="text-xs text-gray-300 leading-relaxed">
                            You can re-approve this listing to reactivate and publish it live on the marketplace.
                          </p>
                          <button
                            type="button"
                            onClick={handleApprovePendingAd}
                            disabled={isApprovingAd}
                            className="w-full bg-green-600 hover:bg-green-500 text-white font-bold py-2.5 px-4 rounded-lg text-sm transition-colors flex items-center justify-center gap-1.5 disabled:opacity-50 cursor-pointer shadow-md"
                          >
                            <CheckCircle className="w-4 h-4" />
                            <span>{isApprovingAd ? 'Approving...' : 'Re-Approve & Publish Listing'}</span>
                          </button>
                        </div>
                      )}

                      {/* Active Listing Take-Down / Reject Option */}
                      {selectedListing.status === 'active' && isCurrentUserAdmin && (
                        <button
                          type="button"
                          onClick={handleRejectPendingAd}
                          className="w-full bg-red-950/40 hover:bg-red-900/60 text-red-300 border border-red-600/40 font-semibold py-2.5 px-4 rounded-lg text-sm transition-colors flex items-center justify-center gap-2 cursor-pointer shadow-sm"
                        >
                          <XCircle className="w-4 h-4 text-red-400" />
                          <span>Reject / Unpublish Listing</span>
                        </button>
                      )}
                      {/* Contact Seller */}
                      <button
                        onClick={() => handleContactSeller(selectedListing)}
                        disabled={isCreatingChat}
                        className="w-full bg-xsm-yellow hover:bg-yellow-500 text-black font-semibold py-3 px-6 rounded-lg transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center space-x-2"
                      >
                        <MessageCircle className="w-5 h-5" />
                        <span>{isCreatingChat ? 'Opening Chat...' : 'Contact Seller'}</span>
                      </button>

                      {/* Ban / Unban Listing */}
                      {selectedListing.isBanned ? (
                        <button
                          onClick={() => handleUnbanListing(selectedListing)}
                          className="w-full bg-green-700 hover:bg-green-600 text-white font-semibold py-3 px-6 rounded-lg transition-colors flex items-center justify-center space-x-2"
                        >
                          <Unlock className="w-5 h-5" />
                          <span>Unban Listing</span>
                        </button>
                      ) : (
                        <button
                          onClick={() => handleBanListing(selectedListing)}
                          disabled={isBanningListing}
                          className="w-full bg-orange-700 hover:bg-orange-600 text-white font-semibold py-3 px-6 rounded-lg transition-colors disabled:opacity-50 flex items-center justify-center space-x-2"
                        >
                          <Ban className="w-5 h-5" />
                          <span>{isBanningListing ? 'Banning...' : 'Ban Listing'}</span>
                        </button>
                      )}

                      {/* Delete Listing (Admin only) */}
                      {isCurrentUserAdmin && (
                        <button
                          onClick={() => handleDeleteListing(selectedListing)}
                          className="w-full bg-red-700 hover:bg-red-600 text-white font-semibold py-3 px-6 rounded-lg transition-colors flex items-center justify-center space-x-2"
                        >
                          <Trash className="w-5 h-5" />
                          <span>Delete Listing</span>
                        </button>
                      )}
                    </div>
                  )}
                </div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* ── Custom Ban Listing Modal ── */}
      {banModal.open && banModal.listing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 animate-in fade-in duration-200">
          <div className="bg-xsm-dark-gray border border-orange-500/50 rounded-2xl shadow-2xl w-full max-w-md p-6 text-white">
            <div className="flex items-center gap-3 mb-4 border-b border-xsm-medium-gray/40 pb-3">
              <div className="w-10 h-10 rounded-full bg-orange-500/20 border border-orange-500/40 flex items-center justify-center text-orange-400 flex-shrink-0">
                <Ban className="w-5 h-5" />
              </div>
              <div>
                <h3 className="text-lg font-bold text-white">Ban Channel Listing</h3>
                <p className="text-xs text-orange-300">Target: <span className="font-semibold text-white">{banModal.listing.title}</span></p>
              </div>
            </div>

            <div className="mb-5">
              <label className="block text-xs font-semibold uppercase tracking-wider text-xsm-light-gray mb-2">Ban Reason (Shown to Seller) <span className="text-red-400">*</span></label>
              <textarea
                value={banModal.reason}
                onChange={e => setBanModal(prev => ({ ...prev, reason: e.target.value }))}
                placeholder="Enter detailed reason for restricting this listing..."
                rows={3}
                className="w-full bg-xsm-black border border-xsm-medium-gray/80 rounded-xl p-3 text-white text-sm focus:outline-none focus:border-orange-500 transition-colors"
                autoFocus
              />
            </div>

            <div className="flex items-center justify-end gap-3 pt-3 border-t border-xsm-medium-gray/40">
              <button
                type="button"
                onClick={() => setBanModal({ open: false, listing: null, reason: '', submitting: false })}
                className="px-4 py-2 rounded-lg text-sm font-medium text-xsm-light-gray border border-xsm-medium-gray hover:bg-xsm-medium-gray/40 hover:text-white transition-colors"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={submitBanListing}
                disabled={banModal.submitting}
                className="px-5 py-2 rounded-lg text-sm font-bold bg-orange-600 hover:bg-orange-500 text-white transition-colors shadow-lg disabled:opacity-50 flex items-center gap-1.5"
              >
                <Ban className="w-4 h-4" />
                {banModal.submitting ? 'Banning...' : 'Confirm Ban'}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ── API Extractors Modal ── */}
      {showExtractorModal && (
        <div 
          className="fixed inset-0 bg-black/80 backdrop-blur-sm flex items-center justify-center z-50 p-4 animate-in fade-in duration-200"
          onClick={(e) => { if (e.target === e.currentTarget) setShowExtractorModal(false); }}
        >
          <div className="bg-xsm-dark-gray border border-xsm-medium-gray rounded-2xl max-w-4xl w-full max-h-[90vh] overflow-y-auto p-4 sm:p-6 shadow-2xl">
            <div className="flex justify-between items-center pb-4 mb-4 border-b border-xsm-medium-gray/50">
              <h2 className="text-xl font-bold text-xsm-yellow flex items-center gap-2">
                <SlidersHorizontal className="w-5 h-5 text-amber-400" />
                <span>Platform Extractor Controls</span>
              </h2>
              <button
                onClick={() => setShowExtractorModal(false)}
                className="p-1.5 rounded-lg border border-xsm-border hover:bg-xsm-medium-gray text-xsm-light-gray hover:text-white transition-colors cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>
            <AdminExtractorControls onClose={() => setShowExtractorModal(false)} isCompactModal={true} />
          </div>
        </div>
      )}

      {/* ── Custom General Confirm Modal ── */}
      {confirmModal.open && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 animate-in fade-in duration-200">
          <div className="bg-xsm-dark-gray border border-xsm-medium-gray rounded-2xl shadow-2xl w-full max-w-md p-6 text-white">
            <h3 className="text-lg font-bold text-white mb-2">{confirmModal.title}</h3>
            <p className="text-sm text-xsm-light-gray mb-6 leading-relaxed">{confirmModal.message}</p>
            <div className="flex items-center justify-end gap-3 pt-3 border-t border-xsm-medium-gray/40">
              <button
                type="button"
                onClick={() => setConfirmModal(prev => ({ ...prev, open: false }))}
                className="px-4 py-2 rounded-lg text-sm font-medium text-xsm-light-gray border border-xsm-medium-gray hover:bg-xsm-medium-gray/40 hover:text-white transition-colors"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={confirmModal.onConfirm}
                className={`px-5 py-2 rounded-lg text-sm font-bold text-white transition-colors shadow-lg ${
                  confirmModal.danger ? 'bg-red-600 hover:bg-red-500' : 'bg-emerald-600 hover:bg-emerald-500'
                }`}
              >
                {confirmModal.confirmLabel || 'Confirm'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default ReviewListings;
