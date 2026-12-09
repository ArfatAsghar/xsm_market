<?php
/**
 * Wallet & Top-Up Routes
 * Handles user wallet balance, NOWPayments & manual top-ups, transaction history,
 * spending on VIP / Deal Fee / Instant Pull Up ($2) / 72h Pin ($5), and Admin wallet management.
 */
require_once __DIR__ . '/../services/WalletService.php';

function handleWalletRoutes($path, $method) {
    $user   = AuthMiddleware::protect();
    $userId = (int)$user['id'];
    $pdo    = Database::getConnection();

    // GET /wallet — balance, transaction history, topup history, pricing
    if ($path === '/wallet' && $method === 'GET') {
        $balance = WalletService::getBalance($pdo, $userId);

        $txStmt = $pdo->prepare("
            SELECT id, type, direction, amount, balance_before, balance_after, reference_id, description, created_at
            FROM wallet_transactions
            WHERE user_id = ?
            ORDER BY id DESC
            LIMIT 100
        ");
        $txStmt->execute([$userId]);
        $transactions = $txStmt->fetchAll(PDO::FETCH_ASSOC);

        $topStmt = $pdo->prepare("
            SELECT id, amount, method, payment_id, pay_currency, pay_amount, pay_address, network, tx_reference, status, admin_note, created_at
            FROM wallet_topups
            WHERE user_id = ?
            ORDER BY id DESC
            LIMIT 50
        ");
        $topStmt->execute([$userId]);
        $topups = $topStmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success([
            'balance'      => $balance,
            'transactions' => $transactions,
            'topups'       => $topups,
            'pricing'      => [
                'pullUp' => WalletService::PULL_UP_PRICE,
                'pin'    => WalletService::PIN_PRICE,
                'vip'    => WalletService::VIP_PRICES,
            ],
        ]);
        return;
    }

    // POST /wallet/topup/crypto — create NOWPayments crypto top-up invoice
    if ($path === '/wallet/topup/crypto' && $method === 'POST') {
        $input       = json_decode(file_get_contents('php://input'), true) ?: [];
        $amount      = round(floatval($input['amount'] ?? 0), 2);
        $payCurrency = strtolower(trim((string)($input['pay_currency'] ?? 'usdtbsc')));

        if ($amount < 5 || $amount > 10000) {
            Response::error('Top-up amount must be between $5.00 and $10,000.00', 400);
            return;
        }

        try {
            $ins = $pdo->prepare("
                INSERT INTO wallet_topups (user_id, amount, method, pay_currency, status, created_at, updated_at)
                VALUES (?, ?, 'nowpayments', ?, 'pending', NOW(), NOW())
            ");
            $ins->execute([$userId, $amount, $payCurrency]);
            $topupId = (int)$pdo->lastInsertId();

            require_once __DIR__ . '/../utils/NOWPaymentsAPI.php';
            $nowPayments = new NOWPaymentsAPI();
            $orderId = "topup_{$userId}_{$topupId}_" . time();

            $paymentResponse = $nowPayments->createPayment([
                'price_amount'      => $amount,
                'price_currency'    => 'usd',
                'pay_currency'      => $payCurrency,
                'order_id'          => $orderId,
                'order_description' => "XSM Market Wallet Top-Up (\${$amount}) - @{$user['username']}",
                'customer_email'    => $user['email'] ?? null,
            ]);

            $paymentId  = (string)($paymentResponse['payment_id'] ?? '');
            $payAmount  = (string)($paymentResponse['pay_amount'] ?? '');
            $payAddress = (string)($paymentResponse['pay_address'] ?? '');
            $network    = (string)($paymentResponse['network'] ?? '');
            $actualCur  = (string)($paymentResponse['pay_currency'] ?? $payCurrency);

            $pdo->prepare("
                UPDATE wallet_topups
                SET payment_id = ?, pay_currency = ?, pay_amount = ?, pay_address = ?, network = ?, updated_at = NOW()
                WHERE id = ?
            ")->execute([$paymentId, $actualCur, $payAmount, $payAddress, $network, $topupId]);

            Response::success([
                'topup' => [
                    'id'           => $topupId,
                    'amount'       => $amount,
                    'payment_id'   => $paymentId,
                    'pay_currency' => $actualCur,
                    'pay_amount'   => $payAmount,
                    'pay_address'  => $payAddress,
                    'network'      => $network,
                    'status'       => $paymentResponse['payment_status'] ?? 'waiting',
                    'order_id'     => $orderId,
                ],
            ]);
        } catch (Throwable $e) {
            error_log('Wallet crypto top-up error: ' . $e->getMessage());
            Response::error('Failed to create crypto top-up: ' . $e->getMessage(), 500);
        }
        return;
    }

    // GET /wallet/topup/{id}/status — poll NOWPayments top-up status
    if (preg_match('/^\/wallet\/topup\/(\d+)\/status$/', $path, $m) && $method === 'GET') {
        $topupId = (int)$m[1];
        $stmt = $pdo->prepare("SELECT * FROM wallet_topups WHERE id = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$topupId, $userId]);
        $topup = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$topup) {
            Response::error('Top-up record not found', 404);
            return;
        }

        if ($topup['status'] !== 'completed' && !empty($topup['payment_id']) && $topup['method'] === 'nowpayments') {
            try {
                require_once __DIR__ . '/../utils/NOWPaymentsAPI.php';
                $nowPayments = new NOWPaymentsAPI();
                $res = $nowPayments->getPaymentStatus($topup['payment_id']);
                $npStatus = $res['payment_status'] ?? 'waiting';

                if (in_array($npStatus, ['finished', 'confirmed'], true)) {
                    WalletService::completeCryptoTopup($pdo, $topupId, (string)$topup['payment_id'], $res);
                    $topup['status'] = 'completed';
                } elseif (in_array($npStatus, ['failed', 'expired'], true)) {
                    $pdo->prepare("UPDATE wallet_topups SET status = 'expired', updated_at = NOW() WHERE id = ?")->execute([$topupId]);
                    $topup['status'] = 'expired';
                }
            } catch (Throwable $e) {
                error_log('Wallet topup status poll error: ' . $e->getMessage());
            }
        }

        Response::success([
            'status'  => $topup['status'],
            'balance' => WalletService::getBalance($pdo, $userId),
            'topup'   => $topup,
        ]);
        return;
    }

    // POST /wallet/topup/manual — submit manual Binance Pay / USDT TxID top-up request
    if ($path === '/wallet/topup/manual' && $method === 'POST') {
        $input       = json_decode(file_get_contents('php://input'), true) ?: [];
        $amount      = round(floatval($input['amount'] ?? 0), 2);
        $txReference = trim((string)($input['tx_reference'] ?? ''));

        if ($amount < 1 || $amount > 10000) {
            Response::error('Top-up amount must be between $1.00 and $10,000.00', 400);
            return;
        }
        if (strlen($txReference) < 4) {
            Response::error('Please enter a valid Binance Order ID or Transaction Hash (TxID)', 400);
            return;
        }

        $ins = $pdo->prepare("
            INSERT INTO wallet_topups (user_id, amount, method, pay_currency, tx_reference, status, created_at, updated_at)
            VALUES (?, ?, 'manual_binance', 'USDT', ?, 'pending', NOW(), NOW())
        ");
        $ins->execute([$userId, $amount, $txReference]);
        $topupId = (int)$pdo->lastInsertId();

        if (class_exists('NotificationHelper')) {
            try {
                NotificationHelper::notifyAdmin(
                    "Manual Wallet Top-Up Request (#{$topupId})",
                    "User: @{$user['username']}\nAmount: \$" . number_format($amount, 2) . "\nTxID / Ref: {$txReference}",
                    '/admin-dashboard',
                    '💳 Review Top-Up'
                );
            } catch (Throwable $e) {}
        }

        Response::success([
            'message' => 'Top-up request submitted! Admin has been notified and will approve it shortly.',
            'topupId' => $topupId,
        ]);
        return;
    }

    // POST /wallet/spend/vip — buy VIP membership using wallet balance
    if ($path === '/wallet/spend/vip' && $method === 'POST') {
        $input  = json_decode(file_get_contents('php://input'), true) ?: [];
        $months = (int)($input['months'] ?? 1);
        if (!isset(WalletService::VIP_PRICES[$months])) {
            Response::error('Invalid VIP duration. Choose 1, 2, or 3 months.', 400);
            return;
        }
        $price = WalletService::VIP_PRICES[$months];

        try {
            $pdo->beginTransaction();

            $debited = WalletService::debit(
                $pdo,
                $userId,
                $price,
                'vip',
                "VIP Membership ({$months} month(s))",
                "vip_{$months}m_" . time()
            );

            $stmt = $pdo->prepare("SELECT vipUntil FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            $currentVipUntil = $stmt->fetchColumn();
            $base = (!empty($currentVipUntil) && strtotime($currentVipUntil) > time())
                ? new DateTime($currentVipUntil)
                : new DateTime();
            $base->modify("+{$months} months");
            $newVipUntil = $base->format('Y-m-d H:i:s');

            $pdo->prepare("UPDATE users SET vipUntil = ? WHERE id = ?")->execute([$newVipUntil, $userId]);

            try {
                $pdo->prepare("INSERT INTO vip_purchases (user_id, months, amount, payment_status) VALUES (?, ?, ?, 'completed')")
                    ->execute([$userId, $months, $price]);
            } catch (Throwable $e) {}

            try {
                $pdo->prepare("
                    INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                    VALUES (?, 'vip', 'VIP Status Activated 👑', ?, '/profile', 0, NOW())
                ")->execute([
                    $userId,
                    "Your VIP membership has been activated for {$months} month(s) until {$newVipUntil} using your wallet balance!"
                ]);
            } catch (Throwable $e) {}

            $pdo->commit();

            try {
                require_once __DIR__ . '/../services/ReferralService.php';
                ReferralService::rewardVipPurchase($userId, $months, $price);
            } catch (Throwable $e) {}

            if (class_exists('NotificationHelper')) {
                try {
                    NotificationHelper::notifyAdmin(
                        "VIP Purchased via Wallet",
                        "User: @{$user['username']}\nDuration: {$months} month(s)\nAmount: \$" . number_format($price, 2) . "\nActive Until: {$newVipUntil}",
                        '/admin-dashboard',
                        '👑 View Admin Panel'
                    );
                } catch (Throwable $e) {}
            }

            Response::success([
                'message'  => "VIP activated for {$months} month(s)!",
                'vipUntil' => $newVipUntil,
                'isVip'    => true,
                'balance'  => $debited['balanceAfter'],
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error($e->getMessage(), 400);
        }
        return;
    }

    // POST /wallet/spend/deal-fee — pay escrow transaction fee from wallet balance
    if ($path === '/wallet/spend/deal-fee' && $method === 'POST') {
        $input  = json_decode(file_get_contents('php://input'), true) ?: [];
        $dealId = (int)($input['deal_id'] ?? $input['dealId'] ?? 0);
        if ($dealId <= 0) {
            Response::error('Deal ID is required', 400);
            return;
        }

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT * FROM deals WHERE id = ? FOR UPDATE");
            $stmt->execute([$dealId]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$deal) {
                $pdo->rollBack();
                Response::error('Deal not found', 404);
                return;
            }
            if ((int)$deal['buyer_id'] !== $userId && (int)$deal['seller_id'] !== $userId) {
                $pdo->rollBack();
                Response::error('Unauthorized for this deal', 403);
                return;
            }
            if (empty($deal['seller_agreed'])) {
                $pdo->rollBack();
                Response::error('Seller must agree to deal terms first', 400);
                return;
            }
            if (!empty($deal['transaction_fee_paid'])) {
                $pdo->rollBack();
                Response::error('Transaction fee is already paid for this deal', 400);
                return;
            }

            $fee = round((float)$deal['escrow_fee'], 2);
            $debited = WalletService::debit(
                $pdo,
                $userId,
                $fee,
                'deal_fee',
                "Escrow fee for Deal #{$dealId} ({$deal['transaction_id']})",
                "deal_{$dealId}"
            );

            require_once __DIR__ . '/../utils/PaymentHelpers.php';
            $paidBy = ((int)$deal['buyer_id'] === $userId) ? 'buyer' : 'seller';
            markTransactionFeePaid($pdo, $dealId, 'wallet_' . $userId . '_' . time(), [
                'actually_paid' => $fee,
                'pay_currency'  => 'WALLET',
            ]);
            $pdo->prepare("UPDATE deals SET transaction_fee_paid_by = ?, transaction_fee_payment_method = 'wallet' WHERE id = ?")
                ->execute([$paidBy, $dealId]);

            $pdo->commit();

            if (class_exists('NotificationHelper')) {
                try {
                    NotificationHelper::notifyAdmin(
                        "Deal Fee Paid via Wallet (#{$dealId})",
                        "User: @{$user['username']} ({$paidBy})\nDeal: {$deal['transaction_id']}\nAmount: \$" . number_format($fee, 2),
                        '/admin-dashboard',
                        '🤝 View Deal'
                    );
                } catch (Throwable $e) {}
            }

            Response::success([
                'message' => 'Transaction fee paid successfully from wallet!',
                'balance' => $debited['balanceAfter'],
                'dealId'  => $dealId,
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error($e->getMessage(), 400);
        }
        return;
    }

    // POST /wallet/spend/pull-up — Instant Pull Up ($2.00) bypassing cooldown
    if ($path === '/wallet/spend/pull-up' && $method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $adId  = (int)($input['ad_id'] ?? $input['adId'] ?? 0);
        if ($adId <= 0) {
            Response::error('Listing ID is required', 400);
            return;
        }

        try {
            $ad = Ad::findById($adId);
            if (!$ad) {
                Response::error('Listing not found', 404);
                return;
            }
            if ((int)$ad['userId'] !== $userId) {
                Response::error('Access denied', 403);
                return;
            }
            if ($ad['status'] !== 'active') {
                Response::error('Only active listings can be pulled up', 400);
                return;
            }

            $price = WalletService::PULL_UP_PRICE;
            $debited = WalletService::debit(
                $pdo,
                $userId,
                $price,
                'pull_up',
                "Instant Pull Up for '{$ad['title']}' (#{$adId})",
                "pullup_{$adId}_" . time()
            );

            $now = date('Y-m-d H:i:s');
            Ad::pullUpAd($adId, $now);

            Response::success([
                'message'      => 'Listing pulled up to the top of the marketplace!',
                'balance'      => $debited['balanceAfter'],
                'lastPulledAt' => $now,
            ]);
        } catch (Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
        return;
    }

    // POST /wallet/spend/pin — Buy 72h Marketplace Pin ($5.00)
    if ($path === '/wallet/spend/pin' && $method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $adId  = (int)($input['ad_id'] ?? $input['adId'] ?? 0);
        if ($adId <= 0) {
            Response::error('Listing ID is required', 400);
            return;
        }

        try {
            $ad = Ad::findById($adId);
            if (!$ad) {
                Response::error('Listing not found', 404);
                return;
            }
            if ((int)$ad['userId'] !== $userId) {
                Response::error('Access denied', 403);
                return;
            }
            if ($ad['status'] !== 'active') {
                Response::error('Only active listings can be pinned', 400);
                return;
            }
            if (!empty($ad['pinned'])) {
                Response::error('This listing is already pinned', 400);
                return;
            }

            $price = WalletService::PIN_PRICE;
            $debited = WalletService::debit(
                $pdo,
                $userId,
                $price,
                'pin',
                "72h Marketplace Pin for '{$ad['title']}' (#{$adId})",
                "pin_{$adId}_" . time()
            );

            $now = date('Y-m-d H:i:s');
            Ad::updatePin($adId, true, $now);

            Response::success([
                'message'  => 'Listing pinned for 72 hours!',
                'balance'  => $debited['balanceAfter'],
                'pinned'   => true,
                'pinnedAt' => $now,
            ]);
        } catch (Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
        return;
    }

    Response::error('Wallet route not found', 404);
}

function handleAdminWalletRoutes($path, $method) {
    $admin = AuthMiddleware::requireViewer();
    $pdo   = Database::getConnection();

    // GET /admin/wallet/overview
    if ($path === '/admin/wallet/overview' && $method === 'GET') {
        $topups = $pdo->query("
            SELECT t.*, u.username, u.email
            FROM wallet_topups t
            LEFT JOIN users u ON t.user_id = u.id
            ORDER BY t.id DESC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);

        $transactions = $pdo->query("
            SELECT wt.*, u.username, u.email
            FROM wallet_transactions wt
            LEFT JOIN users u ON wt.user_id = u.id
            ORDER BY wt.id DESC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stats = $pdo->query("
            SELECT
                COALESCE(SUM(wallet_balance), 0) AS total_user_balances
            FROM users
        ")->fetch(PDO::FETCH_ASSOC);

        $topStats = $pdo->query("
            SELECT
                COALESCE(SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END), 0) AS total_completed_topups,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count
            FROM wallet_topups
        ")->fetch(PDO::FETCH_ASSOC);

        Response::success([
            'topups'       => $topups,
            'transactions' => $transactions,
            'stats'        => [
                'totalUserBalances'    => round((float)($stats['total_user_balances'] ?? 0), 2),
                'totalCompletedTopups' => round((float)($topStats['total_completed_topups'] ?? 0), 2),
                'pendingCount'         => (int)($topStats['pending_count'] ?? 0),
            ],
        ]);
        return;
    }

    // Mutations require Admin (not Viewer)
    $adminUser = AuthMiddleware::requireAdmin();

    // POST /admin/wallet/topup/{id}/approve
    if (preg_match('/^\/admin\/wallet\/topup\/(\d+)\/approve$/', $path, $m) && $method === 'POST') {
        $topupId = (int)$m[1];
        $stmt = $pdo->prepare("SELECT * FROM wallet_topups WHERE id = ? LIMIT 1");
        $stmt->execute([$topupId]);
        $topup = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$topup) {
            Response::error('Top-up not found', 404);
            return;
        }
        if ($topup['status'] === 'completed') {
            Response::error('Top-up already approved', 400);
            return;
        }

        try {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE wallet_topups SET status = 'completed', admin_note = ?, updated_at = NOW() WHERE id = ?")
                ->execute(["Approved by @" . ($adminUser['username'] ?? 'admin'), $topupId]);

            WalletService::credit(
                $pdo,
                (int)$topup['user_id'],
                (float)$topup['amount'],
                'topup',
                "Manual Top-Up Approved (Ref: " . ($topup['tx_reference'] ?: "#{$topupId}") . ")",
                "topup_{$topupId}"
            );

            try {
                $pdo->prepare("
                    INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                    VALUES (?, 'system', 'Wallet Top-Up Approved 💰', ?, '/wallet', 0, NOW())
                ")->execute([
                    (int)$topup['user_id'],
                    "$" . number_format((float)$topup['amount'], 2) . " has been credited to your wallet!"
                ]);
            } catch (Throwable $e) {}

            $pdo->commit();
            Response::success(['message' => 'Top-up approved and balance credited!']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error($e->getMessage(), 500);
        }
        return;
    }

    // POST /admin/wallet/topup/{id}/reject
    if (preg_match('/^\/admin\/wallet\/topup\/(\d+)\/reject$/', $path, $m) && $method === 'POST') {
        $topupId = (int)$m[1];
        $input   = json_decode(file_get_contents('php://input'), true) ?: [];
        $note    = trim((string)($input['note'] ?? 'Rejected by admin'));

        $pdo->prepare("UPDATE wallet_topups SET status = 'rejected', admin_note = ?, updated_at = NOW() WHERE id = ? AND status = 'pending'")
            ->execute([$note, $topupId]);
        Response::success(['message' => 'Top-up request rejected']);
        return;
    }

    // POST /admin/wallet/adjust
    if ($path === '/admin/wallet/adjust' && $method === 'POST') {
        $input     = json_decode(file_get_contents('php://input'), true) ?: [];
        $target    = trim((string)($input['usernameOrEmail'] ?? ''));
        $amount    = round(floatval($input['amount'] ?? 0), 2);
        $direction = ($input['direction'] ?? 'credit') === 'debit' ? 'debit' : 'credit';
        $note      = trim((string)($input['note'] ?? 'Admin wallet adjustment'));

        if ($target === '' || $amount <= 0) {
            Response::error('Username/email and positive amount are required', 400);
            return;
        }

        $uStmt = $pdo->prepare("SELECT id, username FROM users WHERE username = ? OR email = ? LIMIT 1");
        $uStmt->execute([$target, $target]);
        $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            Response::error('User not found', 404);
            return;
        }

        try {
            if ($direction === 'credit') {
                $res = WalletService::credit($pdo, (int)$targetUser['id'], $amount, 'admin_adjustment', $note, 'admin_' . $adminUser['id']);
            } else {
                $res = WalletService::debit($pdo, (int)$targetUser['id'], $amount, 'admin_adjustment', $note, 'admin_' . $adminUser['id']);
            }
            Response::success([
                'message'    => ucfirst($direction) . "ed $" . number_format($amount, 2) . " for @{$targetUser['username']}",
                'newBalance' => $res['balanceAfter'],
            ]);
        } catch (Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
        return;
    }

    Response::error('Admin wallet route not found', 404);
}
?>
