<?php
/**
 * WalletService
 * Manages user top-up wallet balance, atomic credits/debits,
 * NOWPayments crypto top-up completion, and transaction ledger history.
 */
class WalletService {
    const PULL_UP_PRICE = 2.00;
    const PIN_PRICE     = 5.00;
    const VIP_PRICES    = [
        1 => 10.00,
        2 => 18.00,
        3 => 25.00,
    ];

    public static function getBalance(PDO $pdo, int $userId): float {
        $stmt = $pdo->prepare("SELECT wallet_balance FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        return round((float)($stmt->fetchColumn() ?: 0), 2);
    }

    public static function credit(
        PDO $pdo,
        int $userId,
        float $amount,
        string $type,
        string $description,
        ?string $referenceId = null
    ): array {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new Exception('Credit amount must be positive');
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare("SELECT wallet_balance FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            $before = round((float)($stmt->fetchColumn() ?: 0), 2);
            $after  = round($before + $amount, 2);

            $pdo->prepare("UPDATE users SET wallet_balance = ? WHERE id = ?")->execute([$after, $userId]);

            $txStmt = $pdo->prepare("
                INSERT INTO wallet_transactions
                    (user_id, type, direction, amount, balance_before, balance_after, reference_id, description, created_at)
                VALUES (?, ?, 'credit', ?, ?, ?, ?, ?, NOW())
            ");
            $txStmt->execute([$userId, $type, $amount, $before, $after, $referenceId, $description]);

            if ($ownTx) $pdo->commit();

            return ['balanceBefore' => $before, 'balanceAfter' => $after, 'amount' => $amount];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function debit(
        PDO $pdo,
        int $userId,
        float $amount,
        string $type,
        string $description,
        ?string $referenceId = null
    ): array {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new Exception('Debit amount must be positive');
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare("SELECT wallet_balance FROM users WHERE id = ? FOR UPDATE");
            $stmt->execute([$userId]);
            $before = round((float)($stmt->fetchColumn() ?: 0), 2);

            if ($before < $amount) {
                throw new Exception("Insufficient wallet balance. Available: $" . number_format($before, 2) . ", Required: $" . number_format($amount, 2));
            }

            $after = round($before - $amount, 2);
            $pdo->prepare("UPDATE users SET wallet_balance = ? WHERE id = ?")->execute([$after, $userId]);

            $txStmt = $pdo->prepare("
                INSERT INTO wallet_transactions
                    (user_id, type, direction, amount, balance_before, balance_after, reference_id, description, created_at)
                VALUES (?, ?, 'debit', ?, ?, ?, ?, ?, NOW())
            ");
            $txStmt->execute([$userId, $type, $amount, $before, $after, $referenceId, $description]);

            if ($ownTx) $pdo->commit();

            return ['balanceBefore' => $before, 'balanceAfter' => $after, 'amount' => $amount];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Idempotently complete a NOWPayments wallet top-up and credit user balance.
     */
    public static function completeCryptoTopup(PDO $pdo, int $topupId, ?string $paymentId = null, array $meta = []): bool {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare("SELECT * FROM wallet_topups WHERE id = ? FOR UPDATE");
            $stmt->execute([$topupId]);
            $topup = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$topup || $topup['status'] === 'completed') {
                if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
                return false;
            }

            $userId = (int)$topup['user_id'];
            $amount = round((float)$topup['amount'], 2);

            $pdo->prepare("
                UPDATE wallet_topups
                SET status = 'completed',
                    payment_id = COALESCE(?, payment_id),
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([$paymentId, $topupId]);

            self::credit(
                $pdo,
                $userId,
                $amount,
                'topup',
                "Wallet Top-Up via Crypto (" . strtoupper((string)($meta['pay_currency'] ?? $topup['pay_currency'] ?? 'crypto')) . ")",
                'topup_' . $topupId
            );

            // In-app bell notification
            try {
                $pdo->prepare("
                    INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                    VALUES (?, 'system', 'Wallet Top-Up Confirmed 💰', ?, '/wallet', 0, NOW())
                ")->execute([
                    $userId,
                    "$" . number_format($amount, 2) . " has been added to your XSM Market wallet balance."
                ]);
            } catch (Throwable $ne) {}

            if ($ownTx) $pdo->commit();

            // Admin Telegram Alert
            if (class_exists('NotificationHelper')) {
                try {
                    $uStmt = $pdo->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
                    $uStmt->execute([$userId]);
                    $uname = $uStmt->fetchColumn() ?: "User #{$userId}";
                    $cur   = strtoupper((string)($meta['pay_currency'] ?? $topup['pay_currency'] ?? 'CRYPTO'));
                    NotificationHelper::notifyAdmin(
                        "Wallet Top-Up Confirmed (\$" . number_format($amount, 2) . ")",
                        "User: @{$uname}\nAmount: \$" . number_format($amount, 2) . "\nMethod: NOWPayments ({$cur})\nTop-Up ID: #{$topupId}",
                        '/admin-dashboard',
                        '💳 View Wallets'
                    );
                } catch (Throwable $te) {}
            }

            return true;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
?>
