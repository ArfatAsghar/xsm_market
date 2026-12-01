<?php
/**
 * Telegram Bot Notification Service
 * Handles sending formatted Telegram alerts, inline action buttons,
 * user account linking (/start <token>), and admin channel notifications.
 */
class TelegramService {
    private static function getToken(): string {
        $token = getenv('TELEGRAM_BOT_TOKEN') ?: ($_ENV['TELEGRAM_BOT_TOKEN'] ?? '');
        return trim((string)$token);
    }

    public static function getBotUsername(): string {
        $username = getenv('TELEGRAM_BOT_USERNAME') ?: ($_ENV['TELEGRAM_BOT_USERNAME'] ?? 'xsm_market_bot');
        return ltrim(trim((string)$username), '@');
    }

    public static function isEnabled(): bool {
        $enabled = getenv('TELEGRAM_NOTIFICATIONS_ENABLED');
        if ($enabled !== false && strtolower(trim((string)$enabled)) === 'false') {
            return false;
        }
        return self::getToken() !== '';
    }

    public static function getBaseUrl(): string {
        $url = getenv('FRONTEND_URL') ?: ($_ENV['FRONTEND_URL'] ?? 'https://xsmmarket.com');
        $url = rtrim(trim((string)$url), '/');
        if (!$url || strpos($url, 'localhost') !== false && (getenv('PHP_ENV') === 'production')) {
            return 'https://xsmmarket.com';
        }
        return $url ?: 'https://xsmmarket.com';
    }

    public static function buildFullUrl(?string $link): ?string {
        if (!$link || trim($link) === '') return null;
        $link = trim($link);
        if (preg_match('/^https?:\/\//i', $link)) {
            return $link;
        }
        $base = self::getBaseUrl();
        return $base . '/' . ltrim($link, '/');
    }

    /**
     * Low-level Telegram Bot API request using cURL (short timeout so web requests stay fast)
     */
    public static function apiRequest(string $method, array $payload = []): array {
        $token = self::getToken();
        if ($token === '') {
            return ['ok' => false, 'description' => 'TELEGRAM_BOT_TOKEN not configured'];
        }

        $url = "https://api.telegram.org/bot{$token}/{$method}";

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                CURLOPT_TIMEOUT        => 4,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $resp = curl_exec($ch);
            $err  = curl_error($ch);
            curl_close($ch);

            if ($resp === false) {
                error_log("Telegram API error ($method): $err");
                return ['ok' => false, 'description' => $err];
            }
            $decoded = json_decode($resp, true);
            if (!is_array($decoded)) {
                return ['ok' => false, 'description' => 'Invalid JSON from Telegram'];
            }
            if (empty($decoded['ok'])) {
                error_log("Telegram API returned error ($method): " . ($decoded['description'] ?? 'unknown'));
            }
            return $decoded;
        }

        return ['ok' => false, 'description' => 'cURL extension not available'];
    }

    /**
     * Send a formatted HTML message to any Telegram chat ID
     */
    public static function sendMessage(string $chatId, string $htmlText, ?string $buttonText = null, ?string $buttonUrl = null): array {
        if (!self::isEnabled() || trim($chatId) === '') {
            return ['ok' => false, 'description' => 'Telegram disabled or empty chat ID'];
        }

        $payload = [
            'chat_id'                  => $chatId,
            'text'                     => $htmlText,
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => true,
        ];

        $fullUrl = self::buildFullUrl($buttonUrl);
        if ($buttonText && $fullUrl && strpos($fullUrl, 'https://') === 0) {
            $payload['reply_markup'] = [
                'inline_keyboard' => [
                    [
                        [
                            'text' => $buttonText,
                            'url'  => $fullUrl,
                        ]
                    ]
                ]
            ];
        }

        return self::apiRequest('sendMessage', $payload);
    }

    /**
     * Format notification HTML nicely
     */
    private static function formatNotificationHtml(string $title, string $message, ?string $link = null): string {
        $safeTitle   = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        $html = "<b>{$safeTitle}</b>\n\n{$safeMessage}";

        $fullUrl = self::buildFullUrl($link);
        // If localhost (button URLs require https:// in Telegram), include clickable/copyable URL in text
        if ($fullUrl && strpos($fullUrl, 'https://') !== 0) {
            $safeUrl = htmlspecialchars($fullUrl, ENT_QUOTES, 'UTF-8');
            $html .= "\n\n🔗 {$safeUrl}";
        }

        return $html;
    }

    /**
     * Map notification type to user preference column
     */
    private static function getPreferenceColumn(string $type): ?string {
        $t = strtolower(trim($type));
        if (in_array($t, ['message', 'chat', 'new_message'])) return 'telegram_pref_messages';
        if (in_array($t, ['deal', 'deals', 'payment', 'escrow'])) return 'telegram_pref_deals';
        if (in_array($t, ['listing', 'listings', 'ad', 'ads'])) return 'telegram_pref_listings';
        if (in_array($t, ['kyc', 'verification'])) return 'telegram_pref_kyc';
        return null;
    }

    private static function getButtonLabelForType(string $type): string {
        $t = strtolower(trim($type));
        if (in_array($t, ['message', 'chat', 'new_message'])) return '💬 Open Chat';
        if (in_array($t, ['deal', 'deals', 'payment', 'escrow'])) return '🤝 View Deal';
        if (in_array($t, ['listing', 'listings', 'ad', 'ads'])) return '🔗 View Listing';
        if (in_array($t, ['kyc', 'verification'])) return '🛡️ View Verification';
        return '🔔 Open XSM Market';
    }

    /**
     * Send a direct Telegram notification to a specific user (respects their preferences)
     */
    public static function notifyUser(int $userId, string $type, string $title, string $message, ?string $link = null): bool {
        if (!self::isEnabled() || $userId <= 0) return false;

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT isAdmin, role, telegram_chat_id, telegram_notifications_enabled,
                       telegram_pref_messages, telegram_pref_deals,
                       telegram_pref_listings, telegram_pref_kyc
                FROM users WHERE id = ? LIMIT 1
            ");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || (empty($user['isAdmin']) && !in_array($user['role'] ?? '', ['admin', 'manager'], true))) {
                return false;
            }

            if (empty($user['telegram_chat_id']) || empty($user['telegram_notifications_enabled'])) {
                return false;
            }

            $prefCol = self::getPreferenceColumn($type);
            if ($prefCol !== null && isset($user[$prefCol]) && (int)$user[$prefCol] === 0) {
                return false;
            }

            $html = self::formatNotificationHtml($title, $message, $link);
            $btnLabel = self::getButtonLabelForType($type);
            $res = self::sendMessage((string)$user['telegram_chat_id'], $html, $btnLabel, $link);
            return !empty($res['ok']);
        } catch (Throwable $e) {
            error_log("Telegram notifyUser($userId) error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get configured Admin Telegram Chat ID (from app_settings table or .env)
     */
    public static function getAdminChatId(): string {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'telegram_admin_chat_id' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && trim((string)$row['setting_value']) !== '') {
                return trim((string)$row['setting_value']);
            }
        } catch (Throwable $e) {
            // Fallback to env
        }
        return trim((string)(getenv('TELEGRAM_ADMIN_CHAT_ID') ?: ($_ENV['TELEGRAM_ADMIN_CHAT_ID'] ?? '')));
    }

    /**
     * Save Admin Telegram Chat ID into app_settings
     */
    public static function setAdminChatId(string $chatId): bool {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                INSERT INTO app_settings (setting_key, setting_value)
                VALUES ('telegram_admin_chat_id', ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            return $stmt->execute([trim($chatId)]);
        } catch (Throwable $e) {
            error_log('setAdminChatId error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send an admin alert to the configured Admin Channel/Group AND to any linked Admin users
     */
    public static function notifyAdmin(string $title, string $message, ?string $link = '/admin-dashboard', string $buttonLabel = '⚡ Open Admin Panel'): void {
        if (!self::isEnabled()) return;

        try {
            $html = self::formatNotificationHtml("🛡️ [ADMIN] " . $title, $message, $link);
            $sentChatIds = [];

            $adminGroupChatId = self::getAdminChatId();
            if ($adminGroupChatId !== '') {
                self::sendMessage($adminGroupChatId, $html, $buttonLabel, $link);
                $sentChatIds[] = $adminGroupChatId;
            }

            // Also notify any admin/manager accounts that have personally connected their Telegram
            $pdo = Database::getConnection();
            $stmt = $pdo->query("
                SELECT telegram_chat_id FROM users
                WHERE (isAdmin = 1 OR role IN ('admin', 'manager'))
                  AND telegram_chat_id IS NOT NULL
                  AND telegram_chat_id != ''
                  AND telegram_notifications_enabled = 1
            ");
            $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($admins as $adm) {
                $cid = trim((string)$adm['telegram_chat_id']);
                if ($cid !== '' && !in_array($cid, $sentChatIds, true)) {
                    self::sendMessage($cid, $html, $buttonLabel, $link);
                    $sentChatIds[] = $cid;
                }
            }
        } catch (Throwable $e) {
            error_log('Telegram notifyAdmin error: ' . $e->getMessage());
        }
    }

    /**
     * Generate a secure one-time link token & deep-link URL for a user to connect Telegram
     */
    public static function generateLinkData(int $userId): array {
        $token = bin2hex(random_bytes(16));
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("UPDATE users SET telegram_link_token = ? WHERE id = ?");
        $stmt->execute([$token, $userId]);

        $botUsername = self::getBotUsername();
        return [
            'token'       => $token,
            'botUsername' => $botUsername,
            'deepLink'    => "https://t.me/{$botUsername}?start={$token}",
        ];
    }

    /**
     * Process an incoming Telegram Bot Webhook Update JSON
     */
    public static function handleWebhookUpdate(array $update): void {
        $msg = $update['message'] ?? $update['edited_message'] ?? null;
        if (!$msg || empty($msg['chat']['id'])) {
            return;
        }

        $chatId   = (string)$msg['chat']['id'];
        $text     = trim((string)($msg['text'] ?? ''));
        $username = $msg['from']['username'] ?? ($msg['from']['first_name'] ?? 'Telegram User');

        // /chatid command — helpful for admins setting up a group/channel alert ID
        if (preg_match('/^\/chatid\b/i', $text)) {
            self::sendMessage(
                $chatId,
                "🆔 <b>Your Telegram Chat ID:</b> <code>{$chatId}</code>\n\nCopy this ID if you want to set it as the Admin Notification Group/Channel ID in XSM Market."
            );
            return;
        }

        // /start <LINK_TOKEN>
        if (preg_match('/^\/start(?:\s+([A-Za-z0-9_-]+))?/i', $text, $m)) {
            $token = $m[1] ?? '';

            if ($token === '') {
                self::sendMessage(
                    $chatId,
                    "👋 <b>Welcome to XSM Market Admin Bot!</b>\n\nThis bot sends real-time <b>Admin Notifications</b> (pending listings, edited listings, chat agent requests, deals, KYC, and support).\n\nTo connect your admin account, open the <b>Admin Dashboard</b> on XSM Market and click <b>Connect Telegram</b>.\n\nYour Chat ID: <code>{$chatId}</code>",
                    '⚡ Open Admin Dashboard',
                    '/admin-dashboard'
                );
                return;
            }

            try {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare("SELECT id, username, isAdmin, role FROM users WHERE telegram_link_token = ? LIMIT 1");
                $stmt->execute([$token]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$user) {
                    self::sendMessage(
                        $chatId,
                        "⚠️ <b>Link expired or invalid.</b>\n\nPlease go back to the XSM Market Admin Dashboard and click <b>Connect Telegram</b> again to generate a fresh link.",
                        '🔄 Try Again',
                        '/admin-dashboard'
                    );
                    return;
                }

                if (empty($user['isAdmin']) && !in_array($user['role'] ?? '', ['admin', 'manager'], true)) {
                    self::sendMessage(
                        $chatId,
                        "⛔ <b>Admin Access Only</b>\n\nTelegram notifications are currently restricted to XSM Market Administrators."
                    );
                    return;
                }

                // Link this Telegram chat ID to the admin user and clear the one-time token
                $upd = $pdo->prepare("
                    UPDATE users
                    SET telegram_chat_id = ?,
                        telegram_username = ?,
                        telegram_linked_at = NOW(),
                        telegram_link_token = NULL,
                        telegram_notifications_enabled = 1
                    WHERE id = ?
                ");
                $upd->execute([$chatId, $username, $user['id']]);

                $safeUser = htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8');
                self::sendMessage(
                    $chatId,
                    "✅ <b>Admin Telegram Connected!</b>\n\nYour XSM Market admin account (<b>@{$safeUser}</b>) is now linked.\n\nYou will receive instant admin alerts here for:\n• 📝 New &amp; edited listings pending approval\n• 🆘 Agent requested in chats\n• 🤝 New deals, payments &amp; disputes\n• 🛡️ KYC verification submissions\n• 📩 Contact &amp; support requests",
                    '⚡ Open Admin Dashboard',
                    '/admin-dashboard'
                );
            } catch (Throwable $e) {
                error_log('Telegram webhook /start error: ' . $e->getMessage());
            }
        }
    }

    public static function setWebhook(string $webhookUrl): array {
        return self::apiRequest('setWebhook', [
            'url'             => $webhookUrl,
            'allowed_updates' => ['message'],
        ]);
    }

    public static function getWebhookInfo(): array {
        return self::apiRequest('getWebhookInfo');
    }
}
?>
