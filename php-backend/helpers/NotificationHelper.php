<?php
/**
 * Centralized Notification Helper
 * Persists in-app bell notifications AND forwards real-time alerts to Telegram
 * (both user DMs and Admin alerts when requested).
 */
require_once __DIR__ . '/../services/TelegramService.php';

class NotificationHelper {
    /**
     * Insert into `notifications` table AND send Telegram DM to the user.
     */
    public static function send(int $userId, string $type, string $title, string $message, ?string $link = null): void {
        if ($userId <= 0) return;

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                VALUES (?, ?, ?, ?, ?, 0, NOW())
            ");
            $stmt->execute([$userId, $type, $title, $message, $link]);
        } catch (Throwable $e) {
            error_log("NotificationHelper DB insert error for user $userId: " . $e->getMessage());
        }

        // Dispatch to Telegram (non-blocking / short timeout)
        TelegramService::notifyUser($userId, $type, $title, $message, $link);
    }

    /**
     * Send ONLY via Telegram (use where an in-app notification row was already inserted)
     */
    public static function sendTelegramOnly(int $userId, string $type, string $title, string $message, ?string $link = null): void {
        if ($userId <= 0) return;
        TelegramService::notifyUser($userId, $type, $title, $message, $link);
    }

    /**
     * Send an Admin Alert to the Admin Telegram Group/Channel and linked Admin users
     */
    public static function notifyAdmin(string $title, string $message, ?string $link = '/admin-dashboard', string $buttonLabel = '⚡ Open Admin Panel'): void {
        TelegramService::notifyAdmin($title, $message, $link, $buttonLabel);
    }
}
?>
