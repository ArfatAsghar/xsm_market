import React, { useState, useEffect, cloneElement } from 'react';
import { useNavigate } from 'react-router-dom';
import ChannelCard from '../components/ChannelCard';
import AdList from '../components/AdList';
import AuthWidget from '../components/AuthWidget';
import { TrendingUp, Zap, Shield, Search, Check, Sliders, Bell, X, Gift } from 'lucide-react';
import { useAuth } from '@/context/useAuth';
import { useToast } from "@/components/ui/use-toast";
import { getAllAds } from '../services/ads';
import { generateAdSlug } from '@/utils/idEncoder';

const API_URL = import.meta.env.VITE_API_URL || 'https://xsmmarket.com/api';

interface ChannelData {
  id: string;
  name: string;
  category: string;
  platform: 'youtube' | 'tiktok' | 'facebook' | 'instagram' | 'twitter';
  channelUrl: string;
  subscribers: number;
  price: number;
  monthlyIncome?: number;
  description: string;
  verified: boolean;
  premium: boolean;
  rating: number;
  views: number;
  thumbnail: string;
  primary_image?: string;
  additional_images?: any[];
  screenshots?: any[];
  monetized: boolean;
  earningMethods?: string[];
  promotionStrategies?: string[];
  seller: {
    id: number;
    name: string;
    rating: number;
    sales: number;
  };
}

interface HomeProps {
  // No longer need setCurrentPage
}

const Home: React.FC<HomeProps> = () => {
  const navigate = useNavigate();
  const [showAuthWidget, setShowAuthWidget] = useState(false);
  const { isLoggedIn, user } = useAuth();
  const { toast } = useToast();
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedPlatform, setSelectedPlatform] = useState<string>('All Platforms');
  const [monetizationEnabled, setMonetizationEnabled] = useState(false);
  const [subscriberRange, setSubscriberRange] = useState({ min: '', max: '' });
  const [priceRange, setPriceRange] = useState({ min: '', max: '' });
  const [incomeRange, setIncomeRange] = useState({ min: '', max: '' });
  const [showAdvancedFilters, setShowAdvancedFilters] = useState(false);

  // Add debug logging
  console.log('🏠 Home component rendering, isLoggedIn:', isLoggedIn);
  const [showSearchBar, setShowSearchBar] = useState(false);
  const [selectedCategories, setSelectedCategories] = useState<string[]>([]);
  const [selectedTypes, setSelectedTypes] = useState<string[]>([]);
  const [showBackToTop, setShowBackToTop] = useState(false);
  
  // Add scroll event listener to show/hide back to top button
  useEffect(() => {
    const handleScroll = () => {
      if (window.scrollY > 300) {
        setShowBackToTop(true);
      } else {
        setShowBackToTop(false);
      }
    };

    window.addEventListener('scroll', handleScroll);
    return () => window.removeEventListener('scroll', handleScroll);
  }, []);

  const [updates, setUpdates] = useState<any[]>([]);
  const [showUpdatesModal, setShowUpdatesModal] = useState(false);
  const [hasNewUpdates, setHasNewUpdates] = useState(false);

  useEffect(() => {
    const fetchUpdates = () => {
      fetch(`${API_URL}/updates`)
        .then(res => res.json())
        .then(data => {
          let list: any[] = [];
          if (Array.isArray(data.updates)) list = data.updates;
          else if (Array.isArray(data)) list = data;
          setUpdates(list);
          // Mark NEW if there are announcements newer than last seen
          if (list.length > 0) {
            const latestId = Math.max(...list.map((u: any) => u.id));
            const lastSeen = parseInt(localStorage.getItem('xsm_home_lastSeenUpdateId') || '0', 10);
            setHasNewUpdates(latestId > lastSeen);
          }
        })
        .catch(err => console.warn('Failed to fetch website updates:', err));
    };

    fetchUpdates();
    const interval = setInterval(fetchUpdates, 6000);

    let bc: BroadcastChannel | null = null;
    try {
      bc = new BroadcastChannel('xsm_updates');
      bc.onmessage = () => fetchUpdates();
    } catch {}

    const handleCustomEvent = () => fetchUpdates();
    window.addEventListener('xsm_updates_changed', handleCustomEvent);

    return () => {
      clearInterval(interval);
      if (bc) bc.close();
      window.removeEventListener('xsm_updates_changed', handleCustomEvent);
    };
  }, []);
  
  // Category and type options
  const categories = [
    "Cars & Bikes", 
    "Luxury & Motivation", 
    "Pets & Animals", 
    "Games",
    "Movies & Music", 
    "Fashion & Style", 
    "Education & Q&A",
    "Food",
    "Nature & Travel", 
    "Fitness & Sports", 
    "Models & Celebs",
    "Reviews & How-To", 
    "YT Shorts & FB Reels",
    "Crypto & NFT",
    "Cartoon & Funny",
    "Religious & Spiritual"
  ];
  
  const channelTypes = ['Non Monitied', 'Premium', 'Monetized', 'New'];

  interface FilterOptions {
    categories: string[];
    subscriberRange: { min: string; max: string };
    priceRange: { min: string; max: string };
    incomeRange: { min: string; max: string };
    types: string[];
  }

  // Toggle a category selection
  const toggleCategory = (category: string) => {
    setSelectedCategories(prev => 
      prev.includes(category) 
        ? prev.filter(c => c !== category) 
        : [...prev, category]
    );
  };

  // Toggle a type filter selection
  const toggleType = (type: string) => {
    setSelectedTypes(prev => 
      prev.includes(type) 
        ? prev.filter(t => t !== type) 
        : [...prev, type]
    );
  };

  // Clear all filters
  const clearAllFilters = () => {
    setSearchQuery('');
    setSelectedPlatform('All Platforms');
    setMonetizationEnabled(false);
    setSubscriberRange({ min: '', max: '' });
    setPriceRange({ min: '', max: '' });
    setIncomeRange({ min: '', max: '' });
    setSelectedCategories([]);
    setSelectedTypes([]);
    
    // Hide search bar and advanced filters after clearing
    setShowSearchBar(false);
    setShowAdvancedFilters(false);
  };

  const handleShowMore = (item: any) => {
    if (!isLoggedIn) {
      toast({
        title: "Login Required",
        description: "Please log in to view channel details",
        className: "bg-amber-500 text-white",
      });
      
      setShowAuthWidget(true);
      return;
    }
    
    // Open individual ad page with encoded ID in a new tab
    const adId = parseInt(item.id?.toString() || item.id);
    const adTitle = item.title || item.name || 'channel';
    
    console.log('Opening ad in new tab:', { adId, adTitle, item });
    
    const slug = generateAdSlug(adId, adTitle);
    console.log('Generated slug:', slug);
    
    window.open(`/ad/${slug}`, '_blank', 'noopener,noreferrer');
  };

  // Apply filters when any filter criteria changes
  // Filter logic has been delegated directly to AdList component
  
  // Platform data with SVG logos
  const platforms = [
    {
      id: 'all',
      name: 'All Platforms',
      logo: null
    },
    {
      id: 'youtube',
      name: 'YouTube',
      logo: (
        <svg className="w-5 h-5 mr-2" viewBox="0 0 24 24" fill="currentColor">
          <path d="M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
        </svg>
      )
    },
    {
      id: 'tiktok',
      name: 'TikTok',
      logo: (
        <svg className="w-5 h-5 mr-2" viewBox="0 0 24 24" fill="currentColor">
          <path d="M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.15 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z"/>
        </svg>
      )
    },
    {
      id: 'twitter',
      name: 'Twitter',
      logo: (
        <svg className="w-5 h-5 mr-2" viewBox="0 0 24 24" fill="currentColor">
          <path d="M23.953 4.57a10 10 0 01-2.825.775 4.958 4.958 0 002.163-2.723c-.951.555-2.005.959-3.127 1.184a4.92 4.92 0 00-8.384 4.482C7.69 8.095 4.067 6.13 1.64 3.162a4.822 4.822 0 00-.666 2.475c0 1.71.87 3.213 2.188 4.096a4.904 4.904 0 01-2.228-.616v.06a4.923 4.923 0 003.946 4.827 4.996 4.996 0 01-2.212.085 4.936 4.936 0 004.604 3.417 9.867 9.867 0 01-6.102 2.105c-.39 0-.779-.023-1.17-.067a13.995 13.995 0 007.557 2.209c9.053 0 13.998-7.496 13.998-13.985 0-.21 0-.42-.015-.63A9.935 9.935 0 0024 4.59z"/>
        </svg>
      )
    },
    {
      id: 'instagram',
      name: 'Instagram',
      logo: (
        <svg className="w-5 h-5 mr-2" viewBox="0 0 24 24" fill="currentColor">
          <path d="M12 0C8.74 0 8.333.015 7.053.072 5.775.132 4.905.333 4.14.63c-.789.306-1.459.717-2.126 1.384S.935 3.35.63 4.14C.333 4.905.131 5.775.072 7.053.012 8.333 0 8.74 0 12s.015 3.667.072 4.947c.06 1.277.261 2.148.558 2.913.306.788.717 1.459 1.384 2.126.667.666 1.336 1.079 2.126 1.384.766.296 1.636.499 2.913.558C8.333 23.988 8.74 24 12 24s3.667-.015 4.947-.072c1.277-.06 2.148-.262 2.913-.558.788-.306 1.459-.718 2.126-1.384.666-.667 1.079-1.335 1.384-2.126.296-.765.499-1.636.558-2.913.06-1.28.072-1.687.072-4.947s-.015-3.667-.072-4.947c-.06-1.277-.262-2.149-.558-2.913-.306-.789-.718-1.459-1.384-2.126C21.319 1.347 20.651.935 19.86.63c-.765-.297-1.636-.499-2.913-.558C15.667.012 15.26 0 12 0zm0 2.16c3.203 0 3.585.016 4.85.071 1.17.055 1.805.249 2.227.415.562.217.96.477 1.382.896.419.42.679.819.896 1.381.164.422.36 1.057.413 2.227.057 1.266.07 1.646.07 4.85s-.015 3.585-.074 4.85c-.061 1.17-.256 1.805-.421 2.227-.224.562-.479.96-.899 1.382-.419.419-.824.679-1.38.896-.42.164-1.065.36-2.235.413-1.274.057-1.649.07-4.859.07-3.211 0-3.586-.015-4.859-.074-1.171-.061-1.816-.256-2.236-.421-.569-.224-.96-.479-1.379-.899-.421-.419-.69-.824-.9-1.38-.165-.42-.359-1.065-.42-2.235-.045-1.26-.061-1.649-.061-4.844 0-3.196.016-3.586.061-4.861.061-1.17.255-1.814.42-2.234.21-.57.479-.96.9-1.381.419-.419.81-.689 1.379-.898.42-.166 1.051-.361 2.221-.421 1.275-.045 1.65-.06 4.859-.06l.045.03zm0 3.678c-3.405 0-6.162 2.76-6.162 6.162 0 3.405 2.76 6.162 6.162 6.162 3.405 0 6.162-2.76 6.162-6.162 0-3.405-2.76-6.162-6.162-6.162zM12 16c-2.21 0-4-1.79-4-4s1.79-4 4-4 4 1.79 4 4-1.79 4-4 4zm7.846-10.405c0 .795-.646 1.44-1.44 1.44-.795 0-1.44-.646-1.44-1.44 0-.794.646-1.439 1.44-1.439.793-.001 1.44.645 1.44 1.439z"/>
        </svg>
      )
    },
    {
      id: 'facebook',
      name: 'Facebook',
      logo: (
        <svg className="w-5 h-5 mr-2" viewBox="0 0 24 24" fill="currentColor">
          <path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/>
        </svg>
      )
    },
    {
      id: 'telegram',
      name: 'Telegram',
      logo: (
        <svg className="w-5 h-5 mr-2" viewBox="0 0 24 24" fill="currentColor">
          <path d="M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0a12 12 0 0 0-.056 0zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z"/>
        </svg>
      )
    }
  ];



  return (
    <>
      {showAuthWidget && (
        <AuthWidget 
          onClose={() => setShowAuthWidget(false)} 
          onNavigate={(page) => {
            navigate(page);
            window.scrollTo({ top: 0, behavior: 'smooth' });
          }}
        />
      )}
      <div className="min-h-screen bg-gradient-to-b from-xsm-black to-xsm-dark-gray">
        {/* Main content area */}
        <div className="flex-grow">
          {/* Search & Filter Section */}
          <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-3 pb-4 mt-1">
            {/* Website Update Scrolling Ticker — Revision 28+ */}
            {updates.length > 0 && (
              <div 
                onClick={() => {
                  setShowUpdatesModal(true);
                  // Mark all as seen when user clicks the ticker
                  if (updates.length > 0) {
                    const latestId = Math.max(...updates.map((u: any) => u.id));
                    localStorage.setItem('xsm_home_lastSeenUpdateId', String(latestId));
                    setHasNewUpdates(false);
                  }
                }}
                className="bg-gradient-to-r from-amber-950/80 via-xsm-black to-amber-950/80 border border-xsm-yellow/40 px-4 py-2 flex items-center gap-3 cursor-pointer hover:border-xsm-yellow transition-all shadow-md group mb-3.5 overflow-hidden"
              >
                <div className="flex items-center gap-1.5 bg-xsm-yellow text-black text-xs font-bold px-2.5 py-1 shrink-0 uppercase tracking-wider shadow">
                  <Bell className="w-3.5 h-3.5" />
                  <span>Updates</span>
                </div>
                {/* NEW badge — only when there are unseen announcements */}
                {hasNewUpdates && (
                  <span className="text-[10px] bg-amber-500 text-black font-black px-2 py-0.5 shadow animate-pulse shrink-0 uppercase tracking-wide">
                    NEW
                  </span>
                )}
                {/* Scrolling ticker content */}
                <div className="overflow-hidden flex-1 relative">
                  <div 
                    className="flex gap-12 whitespace-nowrap"
                    style={{
                      animation: `ticker-scroll ${Math.max(updates.length * 8, 20)}s linear infinite`,
                    }}
                  >
                    {/* Duplicate content for seamless loop */}
                    {[...updates, ...updates].map((u, i) => (
                      <span key={i} className="text-white text-xs sm:text-sm font-medium group-hover:text-xsm-yellow transition-colors">
                        <strong className="text-xsm-yellow">{u.title}:</strong> {u.description}
                        <span className="text-gray-600 mx-6">•</span>
                      </span>
                    ))}
                  </div>
                </div>
                <span className="text-xs text-xsm-yellow font-semibold underline shrink-0 hidden sm:inline">
                  View All →
                </span>
              </div>
            )}

            <div className="bg-xsm-dark-gray p-3.5 sm:p-4 mb-5 shadow-lg border border-xsm-medium-gray/30 relative overflow-hidden">
            {/* Fade gradient effect for search section */}
            <div className="absolute inset-0 bg-gradient-radial from-xsm-yellow/10 via-xsm-dark-gray/80 to-xsm-dark-gray pointer-events-none"></div>
            
            <div className="relative z-10">
              <div className={`flex items-center justify-between ${showSearchBar ? 'mb-4' : 'mb-0'}`}>
                <div className="flex items-center space-x-3">
                  {!showSearchBar ? (
                    <button 
                      className="w-11 h-11 rounded-xl bg-gradient-to-r from-yellow-400 via-xsm-yellow to-amber-500 text-black shadow-md hover:brightness-110 border border-yellow-300/40 flex items-center justify-center transition-all shrink-0 cursor-pointer"
                      onClick={() => setShowSearchBar(true)}
                      title="Show Search"
                    >
                      <Search className="w-5 h-5 stroke-[2.5]" />
                    </button>
                  ) : (
                    <>
                      <button 
                        className="w-11 h-11 p-2.5 rounded-xl bg-gradient-to-r from-yellow-400 via-xsm-yellow to-amber-500 text-black shadow-md hover:brightness-110 border border-yellow-300/40 flex items-center justify-center transition-all shrink-0 cursor-pointer"
                        onClick={() => setShowSearchBar(false)}
                        title="Hide Search"
                      >
                        <Search className="w-5 h-5 stroke-[2.5]" />
                      </button>
                      
                      <button 
                        className="w-11 h-11 p-2.5 rounded-xl bg-gradient-to-r from-yellow-400 via-xsm-yellow to-amber-500 text-black shadow-md hover:brightness-110 border border-yellow-300/40 flex items-center justify-center transition-all shrink-0 cursor-pointer"
                        onClick={() => setShowAdvancedFilters(!showAdvancedFilters)}
                        title="Advanced Filters"
                      >
                        <Sliders className="w-5 h-5 stroke-[2.5]" />
                      </button>
                    </>
                  )}
                </div>
                {showSearchBar && (
                  <button 
                    onClick={clearAllFilters}
                    className="text-sm text-xsm-light-gray hover:text-xsm-yellow transition-colors font-medium"
                  >
                    Clear All Filters
                  </button>
                )}
              </div>
              
              {showSearchBar && (
                <>
                  {/* Platform quick filter buttons */}
                  <div className="flex flex-wrap items-center gap-3 mb-5 py-2">
                    <span className="text-sm text-white mr-2 font-medium">Quick Filter:</span>
                    {platforms.filter(p => p.id !== 'all').map(platform => {
                      return (
                        <div key={platform.id} className="relative group/platform">
                          <button
                            onClick={() => {
                              setSelectedPlatform(platform.name);
                            }}
                            className={`w-12 h-12 rounded-xl flex items-center justify-center transition-all border-2 shadow-lg relative ${
                              selectedPlatform === platform.name 
                                ? 'bg-xsm-yellow text-black border-xsm-yellow ring-2 ring-xsm-yellow ring-offset-2 ring-offset-xsm-dark-gray' 
                                : 'bg-xsm-black text-xsm-yellow border-xsm-yellow/50 hover:bg-xsm-yellow/10 hover:border-xsm-yellow'
                            }`}
                            title={platform.name}
                          >
                            {platform.logo && cloneElement(platform.logo as React.ReactElement, { className: "w-6 h-6" })}
                          </button>
                        </div>
                      );
                    })}
                    <button
                      onClick={() => setSelectedPlatform('All Platforms')}
                      className={`text-xs py-2 px-4 border-2 shadow-md transition-all ${
                        selectedPlatform === 'All Platforms' 
                          ? 'bg-xsm-yellow text-black border-xsm-yellow font-bold' 
                          : 'bg-xsm-black text-white border-xsm-yellow/50 hover:bg-xsm-yellow/10 hover:border-xsm-yellow hover:text-xsm-yellow'
                      }`}
                    >
                      All Platforms
                    </button>
                  </div>
                
                  <div className="grid grid-cols-1 items-end">
                    {/* Main search */}
                    <div className="w-full">
                      <label className="block text-white font-medium mb-2">Search by name or category</label>
                      <div className="relative flex items-center">
                        <Search className="absolute left-3.5 w-5 h-5 text-xsm-yellow pointer-events-none" />
                        <input
                          type="text"
                          placeholder="Search channels..."
                          value={searchQuery}
                          onChange={(e) => setSearchQuery(e.target.value)}
                          className="xsm-input w-full pl-11 pr-4 py-3 border border-xsm-medium-gray/40 bg-xsm-black/70 text-white placeholder-xsm-light-gray focus:border-xsm-yellow transition-all"
                        />
                      </div>
                    </div>
                  </div>
                </>
              )}
              
              {/* Basic Range Filters - shown when either search bar or advanced filters are visible */}
              {(showSearchBar || showAdvancedFilters) && (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
                  <div>
                    <label className="block text-xsm-light-gray text-sm mb-1">Subscribers</label>
                    <div className="grid grid-cols-2 gap-4">
                      <input 
                        type="number" 
                        placeholder="Min" 
                        className="xsm-input" 
                        value={subscriberRange.min}
                        onChange={(e) => setSubscriberRange(prev => ({ ...prev, min: e.target.value }))}
                      />
                      <input 
                        type="number" 
                        placeholder="Max" 
                        className="xsm-input" 
                        value={subscriberRange.max}
                        onChange={(e) => setSubscriberRange(prev => ({ ...prev, max: e.target.value }))}
                      />
                    </div>
                  </div>
                  <div>
                    <label className="block text-xsm-light-gray text-sm mb-1">Price ($)</label>
                    <div className="grid grid-cols-2 gap-4">
                      <input 
                        type="number" 
                        placeholder="Min" 
                        className="xsm-input" 
                        value={priceRange.min}
                        onChange={(e) => setPriceRange(prev => ({ ...prev, min: e.target.value }))}
                      />
                      <input 
                        type="number" 
                        placeholder="Max" 
                        className="xsm-input" 
                        value={priceRange.max}
                        onChange={(e) => setPriceRange(prev => ({ ...prev, max: e.target.value }))}
                      />
                    </div>
                  </div>
                </div>
              )}
              
              {/* Advanced filters */}
              {showAdvancedFilters && (
                <div className="mt-6 pt-6 border-t border-xsm-medium-gray/30">
                  <div className="grid grid-cols-1 md:grid-cols-2 gap-8">
                    {/* Categories */}
                    <div>
                      <div className="flex items-center justify-between mb-3">
                        <h3 className="text-white font-medium">Categories</h3>
                        {selectedCategories.length > 0 && (
                          <button 
                            onClick={() => setSelectedCategories([])}
                            className="text-xs text-xsm-light-gray hover:text-xsm-yellow transition-colors"
                          >
                            Clear
                          </button>
                        )}
                      </div>
                      <div className="grid grid-cols-2 sm:grid-cols-3 gap-2">
                        {categories.map((category) => (
                          <label key={category} className="flex items-center space-x-2 cursor-pointer">
                            <input
                              type="checkbox"
                              checked={selectedCategories.includes(category)}
                              onChange={() => toggleCategory(category)}
                              className="hidden"
                            />
                            <div className={`w-4 h-4 border rounded flex items-center justify-center ${
                              selectedCategories.includes(category)
                                ? 'bg-xsm-yellow border-xsm-yellow'
                                : 'border-xsm-light-gray'
                            }`}>
                              {selectedCategories.includes(category) && (
                                <Check className="w-3 h-3 text-xsm-black" />
                              )}
                            </div>
                            <span className="text-white text-sm">{category}</span>
                          </label>
                        ))}
                      </div>
                    </div>
                    
                    {/* Channel Types */}
                    <div>
                      <div className="flex items-center justify-between mb-3">
                        <h3 className="text-white font-medium">Channel Type</h3>
                        {selectedTypes.length > 0 && (
                          <button 
                            onClick={() => setSelectedTypes([])}
                            className="text-xs text-xsm-light-gray hover:text-xsm-yellow transition-colors"
                          >
                            Clear
                          </button>
                        )}
                      </div>
                      <div className="grid grid-cols-2 gap-2">
                        {channelTypes.map((type) => (
                          <label key={type} className="flex items-center space-x-2 cursor-pointer">
                            <input
                              type="checkbox"
                              checked={selectedTypes.includes(type)}
                              onChange={() => toggleType(type)}
                              className="hidden"
                            />
                            <div className={`w-4 h-4 border rounded flex items-center justify-center ${
                              selectedTypes.includes(type)
                                ? 'bg-xsm-yellow border-xsm-yellow'
                                : 'border-xsm-light-gray'
                            }`}>
                              {selectedTypes.includes(type) && (
                                <Check className="w-3 h-3 text-xsm-black" />
                              )}
                            </div>
                            <span className="text-white text-sm">{type}</span>
                          </label>
                        ))}
                      </div>
                    </div>
                  </div>
                </div>
              )}
            </div>
          </div>
          
          {/* Main Content */}
          <div className="w-full">
            {/* Ad List - Using real database data with filters */}
            <AdList 
              onShowMore={handleShowMore} 
              onNavigateToChat={(targetId) => targetId ? navigate(`/chat?chatId=${targetId}`) : navigate('/chat')}
              // Pass all the filter states to AdList
              searchQuery={searchQuery}
              selectedPlatform={selectedPlatform}
              selectedCategories={selectedCategories}
              selectedTypes={selectedTypes}
              subscriberRange={subscriberRange}
              priceRange={priceRange}
              incomeRange={incomeRange}
              monetizationEnabled={monetizationEnabled}
            />
          </div>
        </div>
        
        {/* Modal removed - now using individual ad pages */}
        
        {/* Fixed back to top button */}
        {showBackToTop && (
          <button
            onClick={() => window.scrollTo({ top: 0, behavior: 'smooth' })}
            className="fixed bottom-8 left-8 bg-xsm-yellow text-black rounded-full p-3 shadow-lg hover:bg-yellow-500 transition-colors z-50 animate-fade-in"
            aria-label="Back to top"
          >
            <svg xmlns="http://www.w3.org/2000/svg" className="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 10l7-7m0 0l7 7m-7-7v18" />
            </svg>
          </button>
        )}
        </div>

        {/* Home Marketing Section removed per Revision 33 */}
      </div>

      {/* Website Updates History Modal per Revision 28 */}
      {showUpdatesModal && (
        <div className="fixed inset-0 bg-black/80 backdrop-blur-sm flex items-center justify-center z-50 p-4">
          <div className="bg-xsm-dark-gray border border-xsm-medium-gray/40 max-w-2xl w-full p-6 max-h-[85vh] overflow-y-auto">
            <div className="flex items-center justify-between pb-4 border-b border-xsm-medium-gray/30 mb-6">
              <div className="flex items-center gap-2">
                <Bell className="w-5 h-5 text-xsm-yellow" />
                <h2 className="text-xl font-bold text-white">Website Announcement History</h2>
              </div>
              <button onClick={() => setShowUpdatesModal(false)} className="text-xsm-light-gray hover:text-white p-1">
                <X className="w-5 h-5" />
              </button>
            </div>
            <div className="space-y-4">
              {updates.map((update) => (
                <div key={update.id} className="p-4 border border-xsm-medium-gray/20" style={{ background: 'var(--xsm-bg)' }}>
                  <div className="flex items-center justify-between mb-1.5">
                    <h3 className="text-white font-bold text-base">{update.title}</h3>
                    <span className="text-xs text-xsm-light-gray">
                      {new Date(update.created_at).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' })}
                    </span>
                  </div>
                  <p className="text-xsm-light-gray text-xs sm:text-sm leading-relaxed">{update.description}</p>
                </div>
              ))}
            </div>
          </div>
        </div>
      )}

      {/* Tagline Banner — themed dynamically to match active theme */}
      <div
        className="w-full relative overflow-hidden py-12 px-4 mt-2 transition-colors duration-300"
        style={{
          background: 'var(--xsm-dark-gray)',
          borderTop: '1px solid var(--xsm-border)',
          borderBottom: '1px solid var(--xsm-border)',
        }}
      >
        {/* Subtle gold ambient glow */}
        <div
          className="absolute inset-0 pointer-events-none"
          style={{ background: 'radial-gradient(ellipse 70% 60% at 50% 50%, rgba(255,208,0,0.06) 0%, transparent 70%)' }}
        />

        {/* Headline */}
        <h2 className="relative text-center text-foreground text-2xl sm:text-3xl md:text-4xl font-black tracking-tight leading-tight max-w-4xl mx-auto mb-3">
          The #1 Platform for{' '}
          <span
            className="relative inline-block"
            style={{
              background: 'linear-gradient(90deg, #FFD700, #FFA500)',
              WebkitBackgroundClip: 'text',
              WebkitTextFillColor: 'transparent',
            }}
          >
            Secure Social Media
          </span>{' '}
          Account Transactions
        </h2>

        {/* Sub-tagline */}
        <p className="relative text-center text-muted-foreground text-sm sm:text-base max-w-2xl mx-auto mb-8 leading-relaxed">
          XSM Market connects buyers and sellers of social media accounts through a fully managed escrow system — no scams, no middlemen, just safe verified deals.
        </p>

        {/* Feature pills */}
        <div className="relative flex flex-wrap items-center justify-center gap-3 max-w-3xl mx-auto">
          {[
            { icon: '🔒', label: 'Escrow Protected' },
            { icon: '✅', label: 'Verified Sellers' },
            { icon: '💬', label: 'Real-Time Chat' },
            { icon: '⚡', label: 'Instant Deals' },
            { icon: '🏆', label: 'VIP Listings' },
            { icon: '🌐', label: 'All Platforms' },
          ].map(({ icon, label }) => (
            <span
              key={label}
              className="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider border shadow-sm transition-all"
              style={{
                background: 'rgba(255,208,0,0.08)',
                borderColor: 'rgba(255,208,0,0.25)',
                color: 'var(--xsm-primary)',
              }}
            >
              <span>{icon}</span>
              <span>{label}</span>
            </span>
          ))}
        </div>
      </div>

      {/* ── Floating Referral Button (Marketplace Only) ── */}
      <div className="fixed bottom-6 right-6 z-40">
        <button
          onClick={() => {
            if (!isLoggedIn) {
              setShowAuthWidget(true);
            } else {
              navigate('/referral');
            }
          }}
          className="group relative flex items-center gap-2.5 px-4 py-3 sm:px-5 sm:py-3.5 rounded-full text-black font-extrabold text-xs sm:text-sm transition-all duration-300 transform hover:scale-105 active:scale-95 shadow-[0_4px_25px_rgba(255,208,0,0.5)] hover:shadow-[0_6px_35px_rgba(255,208,0,0.8)] border border-yellow-300/50 cursor-pointer overflow-hidden"
          style={{
            background: 'linear-gradient(135deg, #FFD700 0%, #FFA500 50%, #FF8C00 100%)',
          }}
          title="Refer a Friend & Earn Free Pins, VIP Credits, and Bumps!"
        >
          {/* Subtle shine animation on hover */}
          <div className="absolute inset-0 bg-white/20 translate-x-[-100%] group-hover:translate-x-[100%] transition-transform duration-700 pointer-events-none" />

          <div className="relative flex items-center justify-center">
            <Gift className="w-5 h-5 transition-transform duration-300 group-hover:rotate-12 group-hover:scale-110" />
            <span className="absolute -top-1 -right-1 w-2.5 h-2.5 bg-red-600 rounded-full border border-white animate-pulse" />
          </div>

          <div className="flex flex-col text-left leading-tight">
            <span className="tracking-wide font-black">Refer a Friend</span>
            <span className="text-[10px] text-black/80 font-bold hidden sm:inline">Earn Free Pins & $1 Credits</span>
          </div>
        </button>
      </div>
    </>
  );
};

export default Home;
