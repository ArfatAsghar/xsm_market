import React, { useState, useEffect } from 'react';
import { Clock, CheckCircle, AlertTriangle, User, DollarSign, Calendar, FileText, CreditCard } from 'lucide-react';
import TransactionFeePayment from './TransactionFeePayment';
import PaySellerModal from './PaySellerModal';
import DealAlertModal, { DealAlertModalProps } from './DealAlertModal';
import { useAuth } from '@/context/useAuth';

// Get API URL from environment variables
const getApiUrl = () => {
  return import.meta.env.VITE_API_URL || (import.meta.env.DEV ? '/api' : 'https://xsmmarket.com/api');
};

const getBaseUrl = () => {
  const apiUrl = getApiUrl();
  return apiUrl.replace('/api', '');
};

const API_URL = getBaseUrl();

interface PaymentMethod {
  id: string;
  name: string;
  category: string;
}

interface Deal {
  id: number;
  transaction_id: string;
  buyer_id: number;
  seller_id: number;
  channel_id: string;
  channel_title: string;
  channel_price: number;
  escrow_fee: number;
  transaction_type: string;
  buyer_payment_methods: string;
  seller_agreed: boolean;
  seller_agreed_at: string | null;
  buyer_agreed: boolean;
  buyer_agreed_at: string;
  deal_status: string;
  created_at: string;
  updated_at: string;
  seller_username: string;
  payment_methods?: PaymentMethod[];
  transaction_fee_paid?: boolean;
  transaction_fee_paid_at?: string | null;
  transaction_fee_paid_by?: string;
  transaction_fee_payment_method?: string;
  agent_email_sent?: boolean;
  agent_email_sent_at?: string | null;
  seller_gave_rights?: boolean;
  seller_gave_rights_at?: string | null;
  seller_made_primary_owner?: boolean;
  seller_made_primary_owner_at?: string | null;
  platform_type?: string;
  timer_completed?: boolean;
  buyer_paid_seller?: boolean;
  buyer_paid_seller_at?: string | null;
  assigned_email?: string | null;
}

const BuyerDeals: React.FC = () => {
  const { user } = useAuth();
  const isCurrentUserAdmin = Boolean((user as any)?.isAdmin || (user as any)?.role === 'admin' || (user as any)?.role === 'manager');
  const [deals, setDeals] = useState<Deal[]>([]);
  const [loading, setLoading] = useState(true);
  const [selectedDeal, setSelectedDeal] = useState<Deal | null>(null);
  const [showFeePayment, setShowFeePayment] = useState(false);
  const [showPaySellerModal, setShowPaySellerModal] = useState(false);
  const [selectedPayDeal, setSelectedPayDeal] = useState<Deal | null>(null);
  const [confirmingPayment, setConfirmingPayment] = useState<number | null>(null);
  const [alertConfig, setAlertConfig] = useState<Omit<DealAlertModalProps, 'onClose'> | null>(null);

  const formatCurrency = (amount: number) => {
    return new Intl.NumberFormat('en-US', {
      style: 'currency',
      currency: 'USD'
    }).format(amount);
  };

  const formatDate = (dateString: string) => {
    return new Date(dateString).toLocaleDateString('en-US', {
      year: 'numeric',
      month: 'short',
      day: 'numeric',
      hour: '2-digit',
      minute: '2-digit'
    });
  };

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'pending':
        return 'text-yellow-400';
      case 'seller_reviewing':
        return 'text-blue-400';
      case 'terms_agreed':
        return 'text-green-400';
      case 'fee_paid':
        return 'text-purple-400';
      case 'escrow_paid':
        return 'text-cyan-400';
      case 'completed':
        return 'text-green-500';
      case 'cancelled':
      case 'disputed':
        return 'text-red-400';
      default:
        return 'text-gray-400';
    }
  };

  const getStatusText = (status: string) => {
    switch (status) {
      case 'pending':
        return 'Waiting for Seller';
      case 'seller_reviewing':
        return 'Under Review';
      case 'terms_agreed':
        return 'Terms Agreed';
      case 'fee_paid':
        return 'Fee Paid';
      case 'escrow_paid':
        return 'In Escrow';
      case 'completed':
        return 'Completed';
      case 'cancelled':
        return 'Cancelled';
      case 'disputed':
        return 'Disputed';
      default:
        return status.replace('_', ' ').replace(/\b\w/g, l => l.toUpperCase());
    }
  };

  const fetchDeals = async () => {
    try {
      const token = localStorage.getItem('token');
      
      console.log('Fetching buyer deals...');
      
      const response = await fetch(`${API_URL}/api/deals/buyer`, {
        headers: {
          'Authorization': `Bearer ${token}`
        }
      });

      const data = await response.json();
      console.log('Buyer deals response:', data);
      
      if (data.success) {
        console.log('Buyer deals fetched successfully:', data.deals);
        setDeals(data.deals);
      } else {
        console.error('API error:', data.message);
      }
    } catch (error) {
      console.error('Error fetching deals:', error);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchDeals();
  }, []);

  const canPayTransactionFee = (deal: Deal) => {
    return Boolean(deal.seller_agreed) && !deal.transaction_fee_paid;
  };

  const handlePayTransactionFee = (deal: Deal) => {
    setSelectedDeal(deal);
    setShowFeePayment(true);
  };

  const onPaymentComplete = () => {
    setShowFeePayment(false);
    setSelectedDeal(null);
    fetchDeals(); // Refresh deals
  };

  const handlePaySeller = (deal: Deal) => {
    setSelectedPayDeal(deal);
    setShowPaySellerModal(true);
  };

  const handleConfirmPaymentToSeller = async (dealId: number) => {
    try {
      setConfirmingPayment(dealId);
      
      const confirmed = window.confirm(
        '💰 FINAL PAYMENT CONFIRMATION\n\n' +
        'Please confirm that you have successfully paid the seller.\n\n' +
        '✅ Only confirm if:\n' +
        '• You have completed payment via your selected method\n' +
        '• You received payment confirmation from your provider\n' +
        '• You have seen agent ownership screenshots\n' +
        '• You are ready to receive the account\n\n' +
        'This will notify the seller and complete the transaction.\n\n' +
        'Continue?'
      );

      if (!confirmed) {
        setConfirmingPayment(null);
        return;
      }

      const token = localStorage.getItem('token');
      const response = await fetch(`${API_URL}/deals/${dealId}/buyer-paid-seller`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Authorization': `Bearer ${token}`
        }
      });

      const result = await response.json();
      
      if (response.ok) {
        // Close the modal if it's open
        setShowPaySellerModal(false);
        setSelectedPayDeal(null);
        fetchDeals(); // Refresh deals

        setAlertConfig({
          title: 'Payment Confirmed Successfully',
          message: 'Your payment to the seller has been confirmed! A chat notification has been sent and the agent will finalize the account transfer.',
          type: 'success',
          confirmText: 'Done',
          details: [
            { label: 'Transaction ID', value: result.transaction_id || String(dealId) },
            { label: 'Status', value: 'Payment Confirmed' },
            { label: 'Next Step', value: 'Agent finalizes ownership transfer' }
          ]
        });
      } else {
        throw new Error(result.message || 'Failed to confirm payment to seller');
      }
      
    } catch (error: any) {
      console.error('Error confirming payment to seller:', error);
      setAlertConfig({
        title: 'Confirmation Failed',
        message: error?.message || 'Failed to confirm payment to seller. Please try again or contact support.',
        type: 'error'
      });
    } finally {
      setConfirmingPayment(null);
    }
  };

  if (loading) {
    return (
      <div className="min-h-screen bg-background flex items-center justify-center">
        <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-xsm-yellow"></div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-background text-foreground">
      <div className="max-w-4xl mx-auto px-4 sm:px-6 py-6">
        {/* Header */}
        <div className="mb-5">
          <h1 className="text-2xl font-bold text-slate-900 dark:text-white mb-1">My Deals</h1>
          <p className="text-sm text-slate-600 dark:text-xsm-light-gray">Track and manage your channel purchase deals</p>
        </div>

        {/* Deals List */}
        {deals.length === 0 ? (
          <div className="bg-white dark:bg-gray-800 border border-slate-200 dark:border-gray-700 rounded-xl p-6 text-center shadow-sm">
            <FileText className="mx-auto text-slate-400 dark:text-gray-600 mb-3" size={34} />
            <h3 className="text-base font-semibold text-slate-900 dark:text-white mb-1">No Deals Found</h3>
            <p className="text-xs text-slate-600 dark:text-gray-400">You haven't created any deals yet. Browse channels to start your first deal!</p>
          </div>
        ) : (
          <div className="space-y-3">
            {deals.map((deal) => (
              <div key={deal.id} className="bg-white dark:bg-gray-800 rounded-xl border border-slate-200 dark:border-gray-700 p-4 shadow-sm">
                <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                  <div className="flex items-center space-x-2.5">
                    <h3 className="text-base font-bold text-slate-900 dark:text-white">{deal.channel_title}</h3>
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium ${getStatusColor(deal.deal_status)} bg-slate-100 dark:bg-gray-700`}>
                      {getStatusText(deal.deal_status)}
                    </span>
                  </div>
                  <div className="text-right">
                    <span className="text-[11px] text-slate-500 dark:text-gray-400 mr-1.5">ID:</span>
                    <span className="font-mono text-xs text-slate-900 dark:text-white">{deal.transaction_id}</span>
                  </div>
                </div>

                <div className="grid grid-cols-2 md:grid-cols-4 gap-2.5 mb-3">
                  <div className="bg-slate-50 dark:bg-gray-700 rounded-lg p-2.5">
                    <p className="text-[11px] text-slate-500 dark:text-gray-400 mb-0.5">Seller</p>
                    <p className="text-xs font-medium text-slate-900 dark:text-white flex items-center">
                      <User size={13} className="mr-1" />
                      {deal.seller_username}
                    </p>
                  </div>

                  <div className="bg-slate-50 dark:bg-gray-700 rounded-lg p-2.5">
                    <p className="text-[11px] text-slate-500 dark:text-gray-400 mb-0.5">Channel Price</p>
                    <p className="text-xs font-semibold text-emerald-600 dark:text-green-400">{formatCurrency(deal.channel_price)}</p>
                  </div>

                  <div className="bg-slate-50 dark:bg-gray-700 rounded-lg p-2.5">
                    <p className="text-[11px] text-slate-500 dark:text-gray-400 mb-0.5">Transaction Fee</p>
                    <p className="text-xs font-medium text-amber-600 dark:text-xsm-yellow">{formatCurrency(deal.escrow_fee)}</p>
                  </div>

                  <div className="bg-slate-50 dark:bg-gray-700 rounded-lg p-2.5">
                    <p className="text-[11px] text-slate-500 dark:text-gray-400 mb-0.5">Created</p>
                    <p className="text-xs font-medium text-slate-900 dark:text-white flex items-center">
                      <Calendar size={13} className="mr-1" />
                      {formatDate(deal.created_at)}
                    </p>
                  </div>
                </div>

                {/* Deal Progress */}
                <div className="bg-slate-50 dark:bg-gray-700 rounded-lg p-3 mb-3">
                  <h4 className="text-xs font-semibold text-slate-900 dark:text-white mb-2">Deal Progress</h4>
                  <div className="flex flex-wrap items-center gap-3 text-xs">
                    <div className="flex items-center space-x-1.5">
                      <CheckCircle className="text-emerald-500 dark:text-green-400" size={14} />
                      <span className="text-slate-900 dark:text-white">Deal Created</span>
                    </div>
                    <div className="flex items-center space-x-1.5">
                      {deal.seller_agreed ? (
                        <CheckCircle className="text-emerald-500 dark:text-green-400" size={14} />
                      ) : (
                        <Clock className="text-amber-500 dark:text-yellow-400" size={14} />
                      )}
                      <span className="text-slate-900 dark:text-white">Seller Agreement</span>
                    </div>
                    <div className="flex items-center space-x-1.5">
                      {deal.transaction_fee_paid ? (
                        <CheckCircle className="text-emerald-500 dark:text-green-400" size={14} />
                      ) : (
                        <Clock className="text-slate-400 dark:text-gray-400" size={14} />
                      )}
                      <span className="text-slate-900 dark:text-white">Transaction Fee</span>
                    </div>
                    <div className="flex items-center space-x-1.5">
                      {deal.seller_gave_rights ? (
                        <CheckCircle className="text-emerald-500 dark:text-green-400" size={14} />
                      ) : deal.agent_email_sent ? (
                        <Clock className="text-blue-500 dark:text-blue-400" size={14} />
                      ) : (
                        <Clock className="text-slate-400 dark:text-gray-400" size={14} />
                      )}
                      <span className="text-slate-900 dark:text-white">Agent Access</span>
                    </div>
                    <div className="flex items-center space-x-1.5">
                      <Clock className="text-slate-400 dark:text-gray-400" size={14} />
                      <span className="text-slate-900 dark:text-white">Channel Transfer</span>
                    </div>
                  </div>
                </div>

                {/* Assigned Agent Escrow Email */}
                {deal.assigned_email && (
                  <div className="bg-amber-500/10 border border-amber-500/30 rounded-lg p-2.5 mb-3 flex items-center justify-between">
                    <div>
                      <p className="text-[11px] font-semibold uppercase tracking-wider text-amber-600 dark:text-amber-400">Assigned Escrow Agent Email</p>
                      <p className="text-xs font-mono font-medium text-slate-900 dark:text-white mt-0.5">{deal.assigned_email}</p>
                    </div>
                    <span className="text-[11px] px-2 py-0.5 rounded bg-amber-500/20 text-amber-700 dark:text-amber-300 font-medium">Verified Pool Agent</span>
                  </div>
                )}

                {/* Payment Methods Preview */}
                {deal.payment_methods && deal.payment_methods.length > 0 && (
                  <div className="bg-slate-50 dark:bg-gray-700 rounded-lg p-3 mb-3">
                    <h4 className="text-xs font-medium text-slate-900 dark:text-white mb-1.5">Selected Payment Methods</h4>
                    <div className="flex flex-wrap gap-2">
                      {deal.payment_methods.map((method) => (
                        <span
                          key={method.id}
                          className="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-medium bg-blue-600 text-blue-100"
                        >
                          <CreditCard size={12} className="mr-1" />
                          {method.name}
                        </span>
                      ))}
                    </div>
                  </div>
                )}

                {/* Transaction Fee Payment Status */}
                {Boolean(deal.transaction_fee_paid) ? (
                  <div className="bg-green-900 border border-green-700 rounded-lg p-4 mb-4">
                    <div className="flex items-center space-x-2 text-green-300">
                      <CheckCircle size={16} />
                      <span className="font-medium">Transaction Fee Paid</span>
                    </div>
                    <p className="text-green-200 text-sm mt-1">
                      Paid by {deal.transaction_fee_paid_by === 'buyer' ? 'you' : 'the seller'} 
                      via {deal.transaction_fee_payment_method}
                    </p>
                  </div>
                ) : null}

                {/* Agent Access Status */}
                {Boolean(deal.agent_email_sent && !deal.seller_gave_rights) ? (
                  <div className="bg-blue-900 border border-blue-700 rounded-lg p-4 mb-4">
                    <div className="flex items-center space-x-2 text-blue-300">
                      <Clock size={16} />
                      <span className="font-medium">Waiting for Seller to Give Agent Access</span>
                    </div>
                    <p className="text-blue-200 text-sm mt-1">
                      Our agent's email has been provided to the seller. They need to give account access so we can verify and facilitate the secure transfer.
                    </p>
                  </div>
                ) : null}

                {Boolean(deal.seller_gave_rights && !deal.seller_made_primary_owner) ? (
                  <div className="bg-green-900 border border-green-700 rounded-lg p-4 mb-4">
                    <div className="flex items-center space-x-2 text-green-300">
                      <CheckCircle size={16} />
                      <span className="font-medium">Agent Access Confirmed</span>
                    </div>
                    <p className="text-green-200 text-sm mt-1">
                      The seller has given our agent access to the account. Our team is now verifying the account details and preparing for secure transfer.
                    </p>
                  </div>
                ) : null}

                {/* Agent Primary Ownership Confirmed */}
                {Boolean(deal.seller_made_primary_owner && !deal.buyer_paid_seller) ? (
                  <div className="bg-purple-900 border border-purple-700 rounded-lg p-4 mb-4">
                    <div className="flex items-center space-x-2 text-purple-300">
                      <CheckCircle size={16} />
                      <span className="font-medium">🎉 Agent Has Primary Ownership</span>
                    </div>
                    <p className="text-purple-200 text-sm mt-1">
                      Excellent! Our agent now has full control of the channel and has secured it. You can now safely pay the seller using your selected payment method.
                    </p>
                  </div>
                ) : null}

                {/* Payment Completed */}
                {Boolean(deal.buyer_paid_seller) ? (
                  <div className="bg-emerald-900 border border-emerald-700 rounded-lg p-4 mb-4">
                    <div className="flex items-center space-x-2 text-emerald-300">
                      <CheckCircle size={16} />
                      <span className="font-medium">💰 Payment to Seller Confirmed</span>
                    </div>
                    <p className="text-emerald-200 text-sm mt-1">
                      Payment confirmed! Our agent is now preparing the final account transfer. You will receive the account credentials shortly.
                    </p>
                    {deal.buyer_paid_seller_at && (
                      <p className="text-emerald-300 text-xs mt-2">
                        Confirmed on {formatDate(deal.buyer_paid_seller_at)}
                      </p>
                    )}
                  </div>
                ) : null}

                {/* Next Steps */}
                {Boolean(deal.seller_agreed && !deal.transaction_fee_paid) ? (
                  <div className="bg-xsm-yellow bg-opacity-10 border border-xsm-yellow rounded-lg p-4 mb-4">
                    <h4 className="text-xsm-yellow font-medium mb-2">Next Step Required</h4>
                    <p className="text-yellow-200 text-sm">
                      The seller has agreed to your payment methods. Now you or the seller need to pay the transaction fee to proceed.
                    </p>
                  </div>
                ) : null}

                {!deal.seller_agreed ? (
                  <div className="bg-blue-900 border border-blue-700 rounded-lg p-4 mb-4">
                    <h4 className="text-blue-300 font-medium mb-2">Waiting for Seller</h4>
                    <p className="text-blue-200 text-sm">
                      The seller is reviewing your payment methods. They will either accept them or contact you to discuss alternatives.
                    </p>
                  </div>
                ) : null}

                {/* Action Buttons */}
                <div className="flex space-x-3">
                  {canPayTransactionFee(deal) ? (
                    <button
                      onClick={() => handlePayTransactionFee(deal)}
                      className="bg-xsm-yellow text-black px-4 py-2 rounded-lg hover:bg-yellow-500 transition-colors font-medium flex items-center space-x-2"
                    >
                      <DollarSign size={16} />
                      <span>Pay Transaction Fee</span>
                    </button>
                  ) : null}
                  
                  {/* Show "Pay Seller" button when agent has ownership */}
                  {Boolean(deal.seller_made_primary_owner && !deal.buyer_paid_seller) ? (
                    <button
                      onClick={() => handlePaySeller(deal)}
                      className="bg-green-600 text-white px-4 py-2 rounded-lg hover:bg-green-700 transition-colors font-medium flex items-center space-x-2"
                    >
                      <DollarSign size={16} />
                      <span>Pay Seller</span>
                    </button>
                  ) : null}
                  
                  <button
                    className="bg-gray-600 text-white px-4 py-2 rounded-lg hover:bg-gray-500 transition-colors"
                    onClick={() => {
                      window.location.href = '/chat';
                    }}
                  >
                    Contact Seller
                  </button>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>

      {/* Transaction Fee Payment Modal */}
      <TransactionFeePayment
        isOpen={showFeePayment}
        onClose={() => setShowFeePayment(false)}
        deal={selectedDeal}
        userType="buyer"
        onPaymentComplete={onPaymentComplete}
      />

      {/* Pay Seller Modal */}
      {selectedPayDeal && (
        <PaySellerModal
          isOpen={showPaySellerModal}
          onClose={() => {
            setShowPaySellerModal(false);
            setSelectedPayDeal(null);
          }}
          deal={{
            id: selectedPayDeal.id,
            channel_title: selectedPayDeal.channel_title,
            channel_price: selectedPayDeal.channel_price,
            seller_name: selectedPayDeal.seller_username,
            seller_email: selectedPayDeal.seller_username, // We'll show username as email placeholder
            transaction_id: selectedPayDeal.transaction_id
          }}
          onPaymentConfirmed={handleConfirmPaymentToSeller}
        />
      )}

      {/* Custom Theme-Adaptive Alert Modal */}
      {alertConfig ? (
        <DealAlertModal
          {...alertConfig}
          isOpen={true}
          onClose={() => {
            if (alertConfig.onClose) {
              alertConfig.onClose();
            }
            setAlertConfig(null);
          }}
        />
      ) : null}
    </div>
  );
};

export default BuyerDeals;
