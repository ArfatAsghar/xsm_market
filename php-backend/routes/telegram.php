<?php
/**
 * Telegram Notification Routes
 * Handles Telegram Bot webhook updates, user account linking, notification preferences,
 * and Admin Telegram settings/testing.
 */
require_once __DIR__ . '/../services/TelegramService.php';

function handleTelegramRoutes($path, $method) {
    // 1. Public Telegram Bot Webhook (receives updates from Telegram servers)
    if ($path === '/telegram/webhook' && $method === 'POST') {
        $raw = file_get_contents('php://input');
        $update = json_decode($raw, true);
        if (is_array($update)) {
            TelegramService::handleWebhookUpdate($update);
        }
        Response::json(['ok' => true]);
        return;
    }

    // All other /telegram/* routes require authenticated admin/manager user
    $user = AuthMiddleware::protect();
    $isAdminOrManager = !empty($user['isAdmin']) || in_array($user['role'] ?? '', ['admin', 'manager'], true);
    if (!$isAdminOrManager) {
        Response::error('Telegram notifications are restricted to admins only', 403);
        return;
    }
    $userId = (int)$user['id'];
    $pdo = Database::getConnection();

    if ($path === '/telegram/status' && $method === 'GET') {
        $stmt = $pdo->prepare("
            SELECT telegram_chat_id, telegram_username, telegram_linked_at,
                   telegram_notifications_enabled, telegram_pref_messages,
                   telegram_pref_deals, telegram_pref_listings, telegram_pref_kyc
            FROM users WHERE id = ? LIMIT 1
        ");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        Response::success([
            'enabled'         => TelegramService::isEnabled(),
            'botUsername'     => TelegramService::getBotUsername(),
            'connected'       => !empty($row['telegram_chat_id']),
            'telegramUsername'=> $row['telegram_username'] ?? null,
            'linkedAt'        => $row['telegram_linked_at'] ?? null,
            'preferences'     => [
                'all'      => (bool)($row['telegram_notifications_enabled'] ?? true),
                'messages' => (bool)($row['telegram_pref_messages'] ?? true),
                'deals'    => (bool)($row['telegram_pref_deals'] ?? true),
                'listings' => (bool)($row['telegram_pref_listings'] ?? true),
                'kyc'      => (bool)($row['telegram_pref_kyc'] ?? true),
            ],
        ]);
        return;
    }

    if ($path === '/telegram/link-token' && $method === 'POST') {
        // Automatically ensure webhook is registered in production HTTPS environment
        $baseUrl = TelegramService::getBaseUrl();
        if (strpos($baseUrl, 'https://') === 0) {
            $info = TelegramService::getWebhookInfo();
            $expectedWebhook = $baseUrl . '/api/telegram/webhook';
            if (empty($info['result']['url']) || $info['result']['url'] !== $expectedWebhook) {
                TelegramService::setWebhook($expectedWebhook);
            }
        }

        $linkData = TelegramService::generateLinkData($userId);
        Response::success($linkData);
        return;
    }

    if ($path === '/telegram/preferences' && ($method === 'PUT' || $method === 'POST')) {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $upd = $pdo->prepare("
            UPDATE users SET
                telegram_notifications_enabled = ?,
                telegram_pref_messages = ?,
                telegram_pref_deals = ?,
                telegram_pref_listings = ?,
                telegram_pref_kyc = ?
            WHERE id = ?
        ");
        $upd->execute([
            !empty($input['all']) ? 1 : 0,
            !empty($input['messages']) ? 1 : 0,
            !empty($input['deals']) ? 1 : 0,
            !empty($input['listings']) ? 1 : 0,
            !empty($input['kyc']) ? 1 : 0,
            $userId,
        ]);
        Response::success(['message' => 'Telegram notification preferences updated']);
        return;
    }

    if ($path === '/telegram/disconnect' && $method === 'POST') {
        $upd = $pdo->prepare("
            UPDATE users
            SET telegram_chat_id = NULL,
                telegram_username = NULL,
                telegram_linked_at = NULL,
                telegram_link_token = NULL
            WHERE id = ?
        ");
        $upd->execute([$userId]);
        Response::success(['message' => 'Telegram disconnected successfully']);
        return;
    }

    if ($path === '/telegram/test' && $method === 'POST') {
        $sent = TelegramService::notifyUser(
            $userId,
            'system',
            '🔔 Test Admin Notification from XSM Market',
            'Your Admin Telegram alerts are working! You will receive instant updates for pending listings, edited listings, chat agent requests, deals, KYC, and support requests here.',
            '/admin-dashboard'
        );
        if ($sent) {
            Response::success(['message' => 'Test notification sent to your Telegram!']);
        } else {
            Response::error('Could not send test message. Make sure Telegram is connected and notifications are enabled.', 400);
        }
        return;
    }

    Response::error('Telegram route not found', 404);
}

function handleAdminTelegramRoutes($path, $method) {
    $admin = AuthMiddleware::requireAdmin();

    if ($path === '/admin/telegram/settings' && $method === 'GET') {
        $webhookInfo = TelegramService::getWebhookInfo();
        Response::success([
            'enabled'     => TelegramService::isEnabled(),
            'botUsername' => TelegramService::getBotUsername(),
            'adminChatId' => TelegramService::getAdminChatId(),
            'webhookUrl'  => $webhookInfo['result']['url'] ?? '',
        ]);
        return;
    }

    if ($path === '/admin/telegram/settings' && ($method === 'PUT' || $method === 'POST')) {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $chatId = trim((string)($input['adminChatId'] ?? ''));
        TelegramService::setAdminChatId($chatId);
        Response::success(['message' => 'Admin Telegram settings saved', 'adminChatId' => $chatId]);
        return;
    }

    if ($path === '/admin/telegram/setup-webhook' && $method === 'POST') {
        $baseUrl = TelegramService::getBaseUrl();
        $webhookUrl = $baseUrl . '/api/telegram/webhook';
        $res = TelegramService::setWebhook($webhookUrl);
        if (!empty($res['ok'])) {
            Response::success(['message' => 'Telegram webhook registered successfully', 'webhookUrl' => $webhookUrl]);
        } else {
            Response::error($res['description'] ?? 'Failed to register Telegram webhook', 400);
        }
        return;
    }

    if ($path === '/admin/telegram/test' && $method === 'POST') {
        TelegramService::notifyAdmin(
            'Test Admin Alert',
            'Telegram admin notifications are active on XSM Market! You will receive alerts for new listings, deals, KYC submissions, and disputes.',
            '/admin-dashboard'
        );
        Response::success(['message' => 'Admin test alert dispatched']);
        return;
    }

    Response::error('Admin Telegram route not found', 404);
}
?>
