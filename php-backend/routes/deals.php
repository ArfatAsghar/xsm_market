<?php
// Deals API Routes
// Handle all deal-related API endpoints

error_log("=== DEALS.PHP LOADED ===");
error_log("Request path: " . ($path ?? 'undefined'));
error_log("Request method: " . ($method ?? 'undefined'));

// Include required dependencies
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/jwt.php';
require_once __DIR__ . '/../utils/SystemUser.php';
require_once __DIR__ . '/../utils/EmailService.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../middleware/auth.php';

// Helper function to trigger both in-app notification & email for deal stage updates
function triggerDealNotificationAndEmail($deal_id, $stage) {
    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT d.*, 
                   b.username as buyer_username, b.email as buyer_email_actual,
                   s.username as seller_username, s.email as seller_email_actual
            FROM deals d
            LEFT JOIN users b ON d.buyer_id = b.id
            LEFT JOIN users s ON d.seller_id = s.id
            WHERE d.id = ?
        ");
        $stmt->execute([$deal_id]);
        $deal = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$deal) return;

        $txnId = !empty($deal['transaction_id']) ? $deal['transaction_id'] : ('TXN' . str_pad($deal['id'], max(4, strlen((string)$deal['id'])), '0', STR_PAD_LEFT));
        $title = $deal['channel_title'] ?? 'Listing';
        $buyerId = (int)$deal['buyer_id'];
        $sellerId = (int)$deal['seller_id'];

        $buyerEmail  = $deal['buyer_email_actual']  ?: ($deal['buyer_email']  ?? '');
        $sellerEmail = $deal['seller_email_actual'] ?: ($deal['seller_email'] ?? '');

        $chatId = !empty($deal['chat_id']) ? (int)$deal['chat_id'] : null;
        $chatParam = $chatId ? "/chat?chatId={$chatId}" : null;

        // 1. In-App Bell Notifications (direct DB insert)
        $isCompleted = in_array($stage, ['completed', 'payment_confirmed', 'deal_completed']);
        if ($isCompleted) {
            $notifTitle   = "Deal Completed! \xF0\x9F\x8E\x89";
            $notifMsgBuyer  = "Your deal for '$title' ($txnId) has been completed successfully! The payment has been confirmed.";
            $notifMsgSeller = "Your deal for '$title' ($txnId) has been completed successfully! Payment confirmation received.";
            $buyerLink  = $chatParam ?: '/my-deals';
            $sellerLink = $chatParam ?: '/seller-deals';
        } else {
            // Human-readable stage labels
            $stageLabels = [
                'pending'                  => 'Deal Started',
                'terms_agreed'             => 'Terms Agreed',
                'payment_pending'          => 'Payment Pending',
                'agent_access_pending'     => 'Agent Access Pending',
                'buyer_paid_seller'        => 'Buyer Payment Confirmed',
                'seller_confirmed_payment' => 'Seller Confirmed Payment',
            ];
            $stageLabel   = $stageLabels[$stage] ?? ucwords(str_replace('_', ' ', $stage));
            $notifTitle   = "Deal Update \xF0\x9F\x94\x94";
            $notifMsgBuyer  = "[$stageLabel] Your deal for '$title' ($txnId) has been updated.";
            $notifMsgSeller = "[$stageLabel] Your deal for '$title' ($txnId) has been updated.";
            $buyerLink  = $chatParam ?: '/my-deals';
            $sellerLink = $chatParam ?: '/seller-deals';
        }

        try {
            $insStmt = $pdo->prepare("
                INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                VALUES (?, 'deal', ?, ?, ?, 0, NOW())
            ");
            if ($buyerId > 0) {
                $insStmt->execute([$buyerId, $notifTitle, $notifMsgBuyer, $buyerLink]);
                if (class_exists('NotificationHelper')) {
                    NotificationHelper::sendTelegramOnly($buyerId, 'deal', $notifTitle, $notifMsgBuyer, $buyerLink);
                }
            }
            if ($sellerId > 0 && $sellerId !== $buyerId) {
                $insStmt->execute([$sellerId, $notifTitle, $notifMsgSeller, $sellerLink]);
                if (class_exists('NotificationHelper')) {
                    NotificationHelper::sendTelegramOnly($sellerId, 'deal', $notifTitle, $notifMsgSeller, $sellerLink);
                }
            }

            // Admin Telegram Alert for key deal lifecycle stages
            if (class_exists('NotificationHelper') && in_array($stage, ['pending', 'buyer_paid_seller', 'agent_access_pending', 'completed', 'payment_confirmed', 'deal_completed', 'disputed', 'cancelled'])) {
                $buyerUser  = $deal['buyer_username']  ?? 'Buyer';
                $sellerUser = $deal['seller_username'] ?? 'Seller';
                $amountStr  = isset($deal['price']) ? '$' . number_format((float)$deal['price'], 2) : '';
                NotificationHelper::notifyAdmin(
                    "Deal Update ($txnId)",
                    "Stage: " . ucwords(str_replace('_', ' ', $stage)) . "\nListing: $title $amountStr\nBuyer: @$buyerUser | Seller: @$sellerUser",
                    '/admin-dashboard',
                    '🤝 Inspect Deals'
                );
            }
        } catch (Throwable $ne) {
            error_log("Deal notification insert error for deal $deal_id: " . $ne->getMessage());
        }

        // 2. Email Notifications
        if (class_exists('EmailService')) {
            $emailService = new EmailService();
            if ($buyerEmail) {
                $emailService->sendDealStageEmail($buyerEmail, $deal['buyer_username'] ?? 'Buyer', $stage, $txnId, $title, 'buyer');
            }
            if ($sellerEmail) {
                $emailService->sendDealStageEmail($sellerEmail, $deal['seller_username'] ?? 'Seller', $stage, $txnId, $title, 'seller');
            }
        }
    } catch (Exception $e) {
        error_log("Failed to trigger deal notification/email for deal $deal_id: " . $e->getMessage());
    }
}

// Function to get current user from JWT token
function getCurrentUser() {
    // 1. Try AuthMiddleware::optionalAuth() if available
    if (class_exists('AuthMiddleware')) {
        try {
            $user = AuthMiddleware::optionalAuth();
            if ($user && is_array($user)) {
                if (!isset($user['userId']) && isset($user['id'])) {
                    $user['userId'] = (int)$user['id'];
                }
                if (!isset($user['id']) && isset($user['userId'])) {
                    $user['id'] = (int)$user['userId'];
                }
                if (!isset($user['isAdmin'])) {
                    $user['isAdmin'] = (!empty($user['is_admin']) || strtolower($user['role'] ?? '') === 'admin') ? 1 : 0;
                }
                return $user;
            }
        } catch (Exception $e) {
            error_log("deals.php AuthMiddleware::optionalAuth error: " . $e->getMessage());
        }
    }

    // 2. Extract Bearer token from headers
    $token = null;
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    if (is_array($headers)) {
        foreach ($headers as $key => $value) {
            if (strtolower($key) === 'authorization') {
                if (preg_match('/Bearer\s+(.*)$/i', $value, $m)) {
                    $token = $m[1];
                    break;
                }
            }
        }
    }
    if (!$token && isset($_SERVER['HTTP_AUTHORIZATION'])) {
        if (preg_match('/Bearer\s+(.*)$/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
            $token = $m[1];
        }
    }
    if (!$token && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        if (preg_match('/Bearer\s+(.*)$/i', $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $m)) {
            $token = $m[1];
        }
    }
    if (!$token && function_exists('apache_request_headers')) {
        $ah = apache_request_headers();
        if (is_array($ah)) {
            foreach ($ah as $k => $v) {
                if (strtolower($k) === 'authorization' && preg_match('/Bearer\s+(.*)$/i', $v, $m)) {
                    $token = $m[1];
                    break;
                }
            }
        }
    }
    
    if (!$token) {
        return null;
    }
    
    try {
        $payload = null;
        try {
            $payload = JWT::decode($token, 'access');
        } catch (Exception $e1) {
            try {
                $payload = JWT::verify($token, 'access');
            } catch (Exception $e2) {
                $payload = JWT::verify($token, null);
            }
        }
        
        if ($payload) {
            $uid = $payload['userId'] ?? $payload['id'] ?? null;
            if ($uid) {
                $payload['userId'] = (int)$uid;
                $payload['id'] = (int)$uid;
                try {
                    $dbUser = null;
                    if (class_exists('User')) {
                        $dbUser = User::findById((int)$uid);
                    }
                    if (!$dbUser) {
                        $pdo = Database::getConnection();
                        $uStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
                        $uStmt->execute([(int)$uid]);
                        $dbUser = $uStmt->fetch(PDO::FETCH_ASSOC);
                    }
                    if ($dbUser) {
                        $payload = array_merge($payload, $dbUser);
                        $payload['userId'] = (int)$dbUser['id'];
                        $payload['id'] = (int)$dbUser['id'];
                        if (!empty($dbUser['isAdmin']) || !empty($dbUser['is_admin']) || strtolower($dbUser['role'] ?? '') === 'admin') {
                            $payload['isAdmin'] = 1;
                        }
                    }
                } catch (Exception $e3) {
                    error_log("deals.php: DB user fetch failed: " . $e3->getMessage());
                }
            }
            return $payload;
        }
        return null;
    } catch (Exception $e) {
        error_log('JWT verification failed: ' . $e->getMessage());
        return null;
    }
}

// Function to check if user has admin or manager access
// Multi-layer check: role, isAdmin/is_admin DB flags, AuthMiddleware, env vars, and direct DB fallback
function checkAdminAccess($user) {
    if (!$user || !is_array($user)) {
        return false;
    }

    // 1. Explicit role column (if present)
    $role = strtolower($user['role'] ?? '');
    if ($role === 'admin' || $role === 'manager') {
        return true;
    }

    // 2. isAdmin / is_admin DB flags
    if (!empty($user['isAdmin']) || !empty($user['is_admin']) || ($user['isAdmin'] ?? 0) == 1 || ($user['is_admin'] ?? 0) == 1) {
        return true;
    }

    // 3. Delegate to AuthMiddleware::checkRole if available
    if (class_exists('AuthMiddleware')) {
        try {
            if (AuthMiddleware::checkRole($user, ['admin', 'manager'])) {
                return true;
            }
        } catch (Exception $e) {}
    }

    // 4. ADMIN_EMAIL env check via getenv
    $userEmail = strtolower($user['email'] ?? '');
    $username = strtolower($user['username'] ?? '');

    $adminEnvEmail = getenv('ADMIN_EMAIL');
    if ($adminEnvEmail && $userEmail && $userEmail === strtolower($adminEnvEmail)) {
        return true;
    }

    // 5. Fallback: check raw .env files
    $envFiles = [
        __DIR__ . '/../.env',
        __DIR__ . '/../../.env',
        __DIR__ . '/../.env.production'
    ];
    foreach ($envFiles as $envFile) {
        if (file_exists($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') continue;
                $parts = explode('=', $line, 2);
                if (count($parts) !== 2) continue;
                $key = strtolower(trim($parts[0]));
                $value = strtolower(trim(trim($parts[1]), ' "\''));
                if ($key === 'admin_email' && $userEmail && $userEmail === $value) {
                    return true;
                }
                if ($key === 'admin_username' && $username && $username === $value) {
                    return true;
                }
            }
        }
    }

    // 6. Direct Database fallback lookup by user ID (ensures no in-memory payload issue denies admin)
    $uid = $user['id'] ?? $user['userId'] ?? null;
    if ($uid) {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$uid]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if (!empty($row['isAdmin']) || !empty($row['is_admin'])) {
                    return true;
                }
                $dbRole = strtolower($row['role'] ?? '');
                if ($dbRole === 'admin' || $dbRole === 'manager') {
                    return true;
                }
                $dbEmail = strtolower($row['email'] ?? '');
                if ($adminEnvEmail && $dbEmail === strtolower($adminEnvEmail)) {
                    return true;
                }
            }
        } catch (Exception $e) {
            error_log("checkAdminAccess DB check failed: " . $e->getMessage());
        }
    }

    return false;
}

// Function to create a new deal
function createDeal($data) {
    $pdo = null;
    try {
        // Get database connection
        $pdo = Database::getConnection();
        
        // Validate required fields
        $required_fields = ['seller_id', 'channel_id', 'channel_title', 'channel_price', 'escrow_fee', 'transaction_type', 'buyer_email', 'payment_methods'];
        foreach ($required_fields as $field) {
            if (!isset($data[$field]) || $data[$field] === '' || $data[$field] === null) {
                throw new Exception("Missing required field: $field");
            }
        }
        
        // Get current user (buyer)
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            throw new Exception("Authentication required");
        }
        
        $buyer_id = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        if ($buyer_id <= 0) {
            throw new Exception("Invalid authenticated user ID ($buyer_id)");
        }

        $seller_id = (int)($data['seller_id'] ?? 0);
        if ($seller_id <= 0) {
            // If seller_id was passed as username/email, resolve it to integer user ID
            if (!empty($data['seller_id']) && is_string($data['seller_id'])) {
                $sStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1");
                $sStmt->execute([$data['seller_id'], $data['seller_id']]);
                $sRow = $sStmt->fetch(PDO::FETCH_ASSOC);
                if ($sRow) {
                    $seller_id = (int)$sRow['id'];
                }
            }
        }
        if ($seller_id <= 0) {
            throw new Exception("Invalid seller ID: {$data['seller_id']}");
        }

        // Verify buyer exists in users table to prevent FK constraint failure
        $bCheck = $pdo->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
        $bCheck->execute([$buyer_id]);
        if (!$bCheck->fetch()) {
            throw new Exception("Buyer account not found in database (ID: $buyer_id)");
        }

        // Verify seller exists in users table to prevent FK constraint failure
        $sCheck = $pdo->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
        $sCheck->execute([$seller_id]);
        if (!$sCheck->fetch()) {
            throw new Exception("Seller account not found in database (ID: $seller_id)");
        }
        
        // Start database transaction
        $pdo->beginTransaction();
        
        // Generate a sequential, unique transaction ID immediately when deal starts
        $max_stmt = $pdo->query("
            SELECT COALESCE(MAX(
                CAST(
                    REPLACE(REPLACE(REPLACE(transaction_id, 'TXN-', ''), 'TXN', ''), 'XSM', '') AS UNSIGNED
                )
            ), COALESCE(MAX(id), 0)) as max_seq 
            FROM deals FOR UPDATE
        ");
        $max_row  = $max_stmt->fetch(PDO::FETCH_ASSOC);
        $next_seq = ((int)($max_row['max_seq'] ?? 0)) + 1;
        // Dynamic zero-padding: minimum 4 digits, grows automatically with sequence
        $pad_length = max(4, strlen((string)$next_seq));
        $transaction_id = 'TXN' . str_pad($next_seq, $pad_length, '0', STR_PAD_LEFT);
        
        // Insert deal
        $stmt = $pdo->prepare("
            INSERT INTO deals (
                transaction_id, buyer_id, seller_id, channel_id, channel_title, 
                channel_price, escrow_fee, transaction_type, buyer_email, 
                buyer_payment_methods, deal_status, buyer_agreed, buyer_agreed_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', TRUE, NOW())
        ");
        
        $payment_methods_json = json_encode($data['payment_methods']);
        
        $stmt->execute([
            $transaction_id,
            $buyer_id,
            $seller_id,
            $data['channel_id'],
            $data['channel_title'],
            floatval($data['channel_price']),
            floatval($data['escrow_fee']),
            $data['transaction_type'],
            $data['buyer_email'],
            $payment_methods_json
        ]);
        
        $deal_id = $pdo->lastInsertId();
        
        // Insert payment methods
        if (!empty($data['payment_methods']) && is_array($data['payment_methods'])) {
            foreach ($data['payment_methods'] as $method) {
                if (empty($method['id'])) continue;
                $stmt = $pdo->prepare("
                    INSERT INTO deal_payment_methods (deal_id, payment_method_id, payment_method_name, payment_method_category)
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->execute([
                    $deal_id,
                    $method['id'],
                    $method['name'] ?? '',
                    $method['category'] ?? ''
                ]);
            }
        }
        
        // Insert history record
        $stmt = $pdo->prepare("
            INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
            VALUES (?, 'created', ?, 'Deal created by buyer')
        ");
        $stmt->execute([$deal_id, $buyer_id]);
        
        // Find or create chat between buyer and seller
        $chat_id = null;
        $stmt = $pdo->prepare("
            SELECT c.id
            FROM chats c
            INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
            INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
            WHERE cp1.userId = ? AND cp1.isActive = 1
            AND cp2.userId = ? AND cp2.isActive = 1
            AND cp1.chatId = cp2.chatId
            ORDER BY c.updatedAt DESC, c.createdAt DESC
            LIMIT 1
        ");
        $stmt->execute([$buyer_id, $seller_id]);
        $existingChat = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existingChat) {
            $chat_id = (int)$existingChat['id'];
        } else {
            // Create a new direct chat
            $stmt = $pdo->prepare("
                INSERT INTO chats (type, name, createdAt, updatedAt)
                VALUES ('direct', NULL, NOW(), NOW())
            ");
            $stmt->execute();
            $chat_id = (int)$pdo->lastInsertId();
        }
        
        // Ensure both participants are actively linked to this chat
        $partStmt = $pdo->prepare("
            INSERT INTO chat_participants (chatId, userId, role, joinedAt, isActive)
            VALUES (?, ?, ?, NOW(), 1)
            ON DUPLICATE KEY UPDATE isActive = 1
        ");
        $partStmt->execute([$chat_id, $buyer_id, 'admin']);
        if ($seller_id !== $buyer_id) {
            $partStmt->execute([$chat_id, $seller_id, 'member']);
        }
        
        // Insert a chat message linking the deal with Transaction ID
        $chat_message = "🤝 Deal Initiated! I want to purchase your listing '" . $data['channel_title'] . "' for $" . number_format((float)$data['channel_price'], 2) . ". Transaction ID: " . $transaction_id;
        
        $stmt = $pdo->prepare("
            INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
            VALUES (?, ?, ?, 'text', 0, NOW(), NOW())
        ");
        $stmt->execute([$chat_id, $buyer_id, $chat_message]);
        
        // Update chat updatedAt, lastMessageTime and lastMessage
        $stmt = $pdo->prepare("
            UPDATE chats 
            SET updatedAt = NOW(), lastMessageTime = NOW(), lastMessage = ?
            WHERE id = ?
        ");
        $stmt->execute([$chat_message, $chat_id]);

        // Link chat_id in deals table
        $stmt = $pdo->prepare("UPDATE deals SET chat_id = ? WHERE id = ?");
        $stmt->execute([$chat_id, $deal_id]);
        
        // Commit transaction
        $pdo->commit();

        // Trigger in-app notification & email for deal creation
        triggerDealNotificationAndEmail($deal_id, 'pending');
        
        return [
            'success' => true,
            'deal_id' => $deal_id,
            'transaction_id' => $transaction_id,
            'chat_id' => (int)$chat_id,
            'message' => 'Deal created successfully'
        ];
        
    } catch (Exception $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// Function to get deals for current user
function getDeals($user_id = null) {
    try {
        // Get database connection
        $pdo = Database::getConnection();
        
        if (!$user_id) {
            $currentUser = getCurrentUser();
            if (!$currentUser) {
                throw new Exception("Authentication required");
            }
            $user_id = $currentUser['userId'];
        }
        
        $stmt = $pdo->prepare("
            SELECT d.*, 
                   buyer.username as buyer_username, buyer.email as buyer_email_actual,
                   seller.username as seller_username, seller.email as seller_email
            FROM deals d
            LEFT JOIN users buyer ON d.buyer_id = buyer.id
            LEFT JOIN users seller ON d.seller_id = seller.id
            WHERE d.buyer_id = ? OR d.seller_id = ?
            ORDER BY d.created_at DESC
        ");
        
        $stmt->execute([$user_id, $user_id]);
        $deals = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return [
            'success' => true,
            'deals' => $deals
        ];
        
    } catch (Exception $e) {
        throw $e;
    }
}

// Main routing logic
try {
    // Get path and method from globals
    $path = $GLOBALS['path'];
    $method = $GLOBALS['method'];
    
    // Debug logging
    error_log("Deals API - Method: $method, Path: $path");
    
    // Handle POST /deals - Create new deal (ignore query parameters like ?action=create)
    if ($method === 'POST' && ($path === '/deals' || strpos($path, '/deals?') === 0)) {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid JSON input']);
            exit;
        }
        
        $result = createDeal($input);
        http_response_code(201);
        echo json_encode($result);
        exit;
    }
    // Handle GET /deals - Get deals for current user
    elseif ($method === 'GET' && $path === '/deals') {
        $result = getDeals();
        http_response_code(200);
        echo json_encode($result);
        exit;
    }
    // Handle GET /deals/{id} - Get specific deal
    elseif ($method === 'GET' && preg_match('/^\/deals\/([^\/]+)$/', $path, $matches)) {
        $deal_param = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        $currentUserId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        $isAdmin = !empty($currentUser['isAdmin']) || in_array($currentUser['role'] ?? '', ['admin', 'manager']);
        
        $pdo = Database::getConnection();
        $cleanParam = trim($deal_param);
        $cleanNormalized = str_replace('-', '', $cleanParam);

        $stmt = $pdo->prepare("
            SELECT d.*, 
                   buyer.username as buyer_username,
                   seller.username as seller_username
            FROM deals d
            LEFT JOIN users buyer ON d.buyer_id = buyer.id
            LEFT JOIN users seller ON d.seller_id = seller.id
            WHERE (d.id = ? 
                OR d.transaction_id = ? 
                OR REPLACE(d.transaction_id, '-', '') = ?
                OR REPLACE(d.transaction_id, '-', '') = ?)
              AND (d.buyer_id = ? OR d.seller_id = ? OR ? = 1)
            ORDER BY d.id DESC
            LIMIT 1
        ");
        
        $stmt->execute([$cleanParam, $cleanParam, $cleanNormalized, $cleanParam, $currentUserId, $currentUserId, $isAdmin ? 1 : 0]);
        $deal = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // If not found by direct param, try checking channel_title or most recent deal for user
        if (!$deal) {
            $channelQuery = $_GET['channel_title'] ?? null;
            if ($channelQuery) {
                $stmt = $pdo->prepare("
                    SELECT d.*, 
                           buyer.username as buyer_username,
                           seller.username as seller_username
                    FROM deals d
                    LEFT JOIN users buyer ON d.buyer_id = buyer.id
                    LEFT JOIN users seller ON d.seller_id = seller.id
                    WHERE d.channel_title = ? AND (d.buyer_id = ? OR d.seller_id = ? OR ? = 1)
                    ORDER BY d.id DESC
                    LIMIT 1
                ");
                $stmt->execute([$channelQuery, $currentUserId, $currentUserId, $isAdmin ? 1 : 0]);
                $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }
        
        if (!$deal) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Deal not found']);
            exit;
        }
        
        http_response_code(200);
        echo json_encode(['success' => true, 'deal' => $deal]);
        exit;
    }
    // Handle PUT /deals/{id}/seller-agree - Seller agrees to deal terms
    elseif ($method === 'PUT' && preg_match('/^\/deals\/([^\/]+)\/seller-agree$/', $path, $matches)) {
        $deal_param = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required. Please log in again.']);
            exit;
        }
        $currentUserId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        $isAdmin = !empty($currentUser['isAdmin']) || in_array($currentUser['role'] ?? '', ['admin', 'manager']);
        
        try {
            $pdo = Database::getConnection();

            // Read request body for fallback identifiers
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $fallbackTxn = trim($body['transaction_id'] ?? $_GET['transaction_id'] ?? '');
            $fallbackDealId = trim((string)($body['deal_id'] ?? $_GET['deal_id'] ?? ''));
            $channelTitle = trim($body['channel_title'] ?? '');

            $cleanParam = trim($deal_param);
            $cleanNormalized = str_replace('-', '', $cleanParam);
            
            // 1. Find deal by route param
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE id = ? 
                   OR transaction_id = ? 
                   OR REPLACE(transaction_id, '-', '') = ?
                   OR REPLACE(transaction_id, '-', '') = ?
                LIMIT 1
            ");
            $stmt->execute([$cleanParam, $cleanParam, $cleanNormalized, $cleanParam]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);

            // 2. Fallback: match by fallbackTxn from request payload
            if (!$deal && !empty($fallbackTxn)) {
                $normTxn = str_replace('-', '', $fallbackTxn);
                $stmt = $pdo->prepare("
                    SELECT * FROM deals 
                    WHERE transaction_id = ? 
                       OR REPLACE(transaction_id, '-', '') = ?
                       OR id = ?
                    LIMIT 1
                ");
                $stmt->execute([$fallbackTxn, $normTxn, $fallbackTxn]);
                $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            // 3. Fallback: match by fallbackDealId
            if (!$deal && !empty($fallbackDealId) && is_numeric($fallbackDealId)) {
                $stmt = $pdo->prepare("SELECT * FROM deals WHERE id = ? LIMIT 1");
                $stmt->execute([(int)$fallbackDealId]);
                $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            // 4. Fallback: search recent active deal for this seller
            if (!$deal && !empty($currentUserId)) {
                if (!empty($channelTitle)) {
                    $stmt = $pdo->prepare("
                        SELECT * FROM deals 
                        WHERE seller_id = ? AND channel_title = ? 
                        ORDER BY id DESC LIMIT 1
                    ");
                    $stmt->execute([$currentUserId, $channelTitle]);
                    $deal = $stmt->fetch(PDO::FETCH_ASSOC);
                }
                if (!$deal) {
                    $stmt = $pdo->prepare("
                        SELECT * FROM deals 
                        WHERE seller_id = ? AND (seller_agreed IS NULL OR seller_agreed = 0)
                        ORDER BY id DESC LIMIT 1
                    ");
                    $stmt->execute([$currentUserId]);
                    $deal = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            }
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found.']);
                exit;
            }
            
            $deal_id = (int)$deal['id'];
            $isSeller = ((int)$deal['seller_id'] === $currentUserId);
            
            if (!$isSeller && !$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'You are not authorized as the seller for this deal.']);
                exit;
            }
            
            if (!empty($deal['seller_agreed'])) {
                http_response_code(200);
                echo json_encode([
                    'success' => true,
                    'message' => 'You have already agreed to the deal terms.',
                    'deal_status' => $deal['deal_status'] ?? 'terms_agreed'
                ]);
                exit;
            }
            
            // Update deal to mark seller as agreed
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("
                UPDATE deals 
                SET seller_agreed = TRUE, seller_agreed_at = NOW(), deal_status = 'terms_agreed', updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);
            
            // Add history record safely
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                    VALUES (?, 'seller_agreed', ?, 'Seller agreed to the deal terms and payment methods')
                ");
                $stmt->execute([$deal_id, $currentUserId]);
            } catch (\Throwable $th) {
                error_log('deal_history insert error: ' . $th->getMessage());
            }
            
            $pdo->commit();
            
            try {
                triggerDealNotificationAndEmail($deal_id, 'terms_agreed');
            } catch (\Throwable $th) {
                error_log('Notification error: ' . $th->getMessage());
            }
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Successfully agreed to deal terms',
                'deal_status' => 'terms_agreed'
            ]);
            exit;
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Seller agree error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle GET /deals/seller - Get deals where current user is the seller
    elseif ($method === 'GET' && $path === '/deals/seller') {
        try {
            $currentUser = getCurrentUser();
            if (!$currentUser) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Authentication required']);
                exit;
            }
            
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT d.*, 
                       buyer.username as buyer_username, buyer.email as buyer_email_actual,
                       dpm.payment_method_id, dpm.payment_method_name, dpm.payment_method_category
                FROM deals d
                LEFT JOIN users buyer ON d.buyer_id = buyer.id
                LEFT JOIN deal_payment_methods dpm ON d.id = dpm.deal_id
                WHERE d.seller_id = ?
                ORDER BY d.created_at DESC
            ");
            
            $stmt->execute([$currentUser['userId']]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Group payment methods by deal
            $deals = [];
            foreach ($results as $row) {
                $deal_id = $row['id'];
                if (!isset($deals[$deal_id])) {
                    $deals[$deal_id] = [
                        'id' => $row['id'],
                        'transaction_id' => $row['transaction_id'],
                        'buyer_id' => $row['buyer_id'],
                        'seller_id' => $row['seller_id'],
                        'channel_id' => $row['channel_id'],
                        'channel_title' => $row['channel_title'],
                        'channel_price' => $row['channel_price'],
                        'escrow_fee' => $row['escrow_fee'],
                        'transaction_type' => $row['transaction_type'],
                        'buyer_payment_methods' => !empty($row['buyer_payment_methods']) ? 
                            (is_string($row['buyer_payment_methods']) ? 
                                json_decode($row['buyer_payment_methods'], true) ?: explode(',', $row['buyer_payment_methods']) 
                                : $row['buyer_payment_methods']) 
                            : [],
                        'seller_agreed' => (bool)($row['seller_agreed'] ?? false),
                        'seller_agreed_at' => $row['seller_agreed_at'],
                        'buyer_agreed' => (bool)($row['buyer_agreed'] ?? false),
                        'buyer_agreed_at' => $row['buyer_agreed_at'],
                        'deal_status' => $row['deal_status'],
                        'assigned_email' => $row['assigned_email'] ?? null,
                        'transaction_fee_paid' => (bool)($row['transaction_fee_paid'] ?? false),
                        'transaction_fee_paid_at' => $row['transaction_fee_paid_at'] ?? null,
                        'transaction_fee_paid_by' => $row['transaction_fee_paid_by'] ?? null,
                        'transaction_fee_payment_method' => $row['transaction_fee_payment_method'] ?? null,
                        'agent_email_sent' => (bool)($row['agent_email_sent'] ?? false),
                        'agent_email_sent_at' => $row['agent_email_sent_at'] ?? null,
                        'seller_gave_rights' => (bool)($row['seller_gave_rights'] ?? false),
                        'seller_gave_rights_at' => $row['seller_gave_rights_at'] ?? null,
                        'seller_made_primary_owner' => (bool)($row['seller_made_primary_owner'] ?? false),
                        'seller_made_primary_owner_at' => $row['seller_made_primary_owner_at'] ?? null,
                        'buyer_paid_seller' => (bool)($row['buyer_paid_seller'] ?? false),
                        'buyer_paid_seller_at' => $row['buyer_paid_seller_at'] ?? null,
                        'seller_confirmed_payment' => (bool)($row['seller_confirmed_payment'] ?? false),
                        'seller_confirmed_payment_at' => $row['seller_confirmed_payment_at'] ?? null,
                        'timer_completed' => (bool)($row['timer_completed'] ?? false),
                        'created_at' => $row['created_at'],
                        'updated_at' => $row['updated_at'],
                        'buyer_username' => $row['buyer_username'],
                        'seller_name' => $row['seller_username'] ?? '',
                        'seller_email' => $row['seller_email'] ?? '',
                        'payment_methods' => []
                    ];
                }
                
                if ($row['payment_method_id']) {
                    $deals[$deal_id]['payment_methods'][] = [
                        'id' => $row['payment_method_id'],
                        'name' => $row['payment_method_name'],
                        'category' => $row['payment_method_category']
                    ];
                }
            }
            
            $deals = array_values($deals);
            
            http_response_code(200);
            echo json_encode(['success' => true, 'deals' => $deals]);
            exit;
            
        } catch (Exception $e) {
            error_log('Get seller deals error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle GET /deals/buyer - Get deals where current user is the buyer
    elseif ($method === 'GET' && $path === '/deals/buyer') {
        try {
            $currentUser = getCurrentUser();
            if (!$currentUser) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Authentication required']);
                exit;
            }
            
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT d.*, 
                       seller.username as seller_username, seller.email as seller_email_actual,
                       dpm.payment_method_id, dpm.payment_method_name, dpm.payment_method_category
                FROM deals d
                LEFT JOIN users seller ON d.seller_id = seller.id
                LEFT JOIN deal_payment_methods dpm ON d.id = dpm.deal_id
                WHERE d.buyer_id = ?
                ORDER BY d.created_at DESC
            ");
            
            $stmt->execute([$currentUser['userId']]);
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Group payment methods by deal
            $deals = [];
            foreach ($results as $row) {
                $deal_id = $row['id'];
                if (!isset($deals[$deal_id])) {
                    $deals[$deal_id] = [
                        'id' => $row['id'],
                        'transaction_id' => $row['transaction_id'],
                        'buyer_id' => $row['buyer_id'],
                        'seller_id' => $row['seller_id'],
                        'channel_id' => $row['channel_id'],
                        'channel_title' => $row['channel_title'],
                        'channel_price' => $row['channel_price'],
                        'escrow_fee' => $row['escrow_fee'],
                        'transaction_type' => $row['transaction_type'],
                        'buyer_payment_methods' => !empty($row['buyer_payment_methods']) ? 
                            (is_string($row['buyer_payment_methods']) ? 
                                json_decode($row['buyer_payment_methods'], true) ?: explode(',', $row['buyer_payment_methods']) 
                                : $row['buyer_payment_methods']) 
                            : [],
                        'seller_agreed' => (bool)($row['seller_agreed'] ?? false),
                        'seller_agreed_at' => $row['seller_agreed_at'],
                        'buyer_agreed' => (bool)($row['buyer_agreed'] ?? false),
                        'buyer_agreed_at' => $row['buyer_agreed_at'],
                        'deal_status' => $row['deal_status'],
                        'assigned_email' => $row['assigned_email'] ?? null,
                        'transaction_fee_paid' => (bool)($row['transaction_fee_paid'] ?? false),
                        'transaction_fee_paid_at' => $row['transaction_fee_paid_at'],
                        'transaction_fee_paid_by' => $row['transaction_fee_paid_by'],
                        'transaction_fee_payment_method' => $row['transaction_fee_payment_method'],
                        'agent_email_sent' => (bool)($row['agent_email_sent'] ?? false),
                        'agent_email_sent_at' => $row['agent_email_sent_at'],
                        'seller_gave_rights' => (bool)($row['seller_gave_rights'] ?? false),
                        'seller_gave_rights_at' => $row['seller_gave_rights_at'],
                        'seller_made_primary_owner' => (bool)($row['seller_made_primary_owner'] ?? false),
                        'seller_made_primary_owner_at' => $row['seller_made_primary_owner_at'],
                        'buyer_paid_seller' => (bool)($row['buyer_paid_seller'] ?? false),
                        'buyer_paid_seller_at' => $row['buyer_paid_seller_at'],
                        'seller_confirmed_payment' => (bool)($row['seller_confirmed_payment'] ?? false),
                        'seller_confirmed_payment_at' => $row['seller_confirmed_payment_at'] ?? null,
                        'platform_type' => $row['platform_type'],
                        'timer_completed' => (bool)($row['timer_completed'] ?? false),
                        'created_at' => $row['created_at'],
                        'updated_at' => $row['updated_at'],
                        'seller_username' => $row['seller_username'],
                        'seller_name' => $row['seller_username'] ?? '',
                        'seller_email' => $row['seller_email_actual'] ?? '',
                        'payment_methods' => []
                    ];
                }
                
                if ($row['payment_method_id']) {
                    $deals[$deal_id]['payment_methods'][] = [
                        'id' => $row['payment_method_id'],
                        'name' => $row['payment_method_name'],
                        'category' => $row['payment_method_category']
                    ];
                }
            }
            
            $deals = array_values($deals);
            
            http_response_code(200);
            echo json_encode(['success' => true, 'deals' => $deals]);
            exit;
            
        } catch (Exception $e) {
            error_log('Get buyer deals error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle POST /deals/{id}/pay-transaction-fee - Pay transaction fee
    elseif ($method === 'POST' && preg_match('/^\/deals\/(\d+)\/pay-transaction-fee$/', $path, $matches)) {
        $deal_id = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid JSON input']);
            exit;
        }
        
        if (!isset($input['payment_method']) || !isset($input['payer_type'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Missing payment_method or payer_type']);
            exit;
        }
        
        $payment_method = $input['payment_method']; // 'stripe' or 'crypto'
        $payer_type = $input['payer_type']; // 'buyer' or 'seller'
        
        if (!in_array($payment_method, ['stripe', 'crypto'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid payment method']);
            exit;
        }
        
        if (!in_array($payer_type, ['buyer', 'seller'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid payer type']);
            exit;
        }
        
        try {
            $pdo = Database::getConnection();
            
            // Verify this user is either buyer or seller for this deal
            $stmt = $pdo->prepare("SELECT * FROM deals WHERE id = ? AND (buyer_id = ? OR seller_id = ?)");
            $stmt->execute([$deal_id, $currentUser['userId'], $currentUser['userId']]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            
            // Check if both parties have agreed to terms
            if (!$deal['buyer_agreed'] || !$deal['seller_agreed']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Both parties must agree to terms before payment']);
                exit;
            }
            
            // Check if transaction fee is already paid
            if ($deal['transaction_fee_paid']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Transaction fee has already been paid']);
                exit;
            }
            
            // Verify payer type matches current user role
            $is_buyer = ($deal['buyer_id'] == $currentUser['userId']);
            $is_seller = ($deal['seller_id'] == $currentUser['userId']);
            
            if (($payer_type === 'buyer' && !$is_buyer) || ($payer_type === 'seller' && !$is_seller)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Payer type does not match your role in this deal']);
                exit;
            }
            
            // TODO: Integrate with actual payment processors (Stripe/Crypto)
            // IMPORTANT: Do NOT automatically mark as paid - wait for actual payment confirmation
            
            if ($payment_method === 'crypto') {
                // For crypto payments, do NOT mark as paid immediately
                // The payment will be marked as paid when the NOWPayments webhook confirms it
                
                $pdo->beginTransaction();
                
                // Update deal status to indicate payment is being processed
                $stmt = $pdo->prepare("
                    UPDATE deals 
                    SET deal_status = 'payment_pending',
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$deal_id]);
                
                // Add to deal history
                $historyStmt = $pdo->prepare("
                    INSERT INTO deal_history (deal_id, action_type, action_by, action_description, created_at)
                    VALUES (?, 'note_added', ?, ?, NOW())
                ");
                $historyStmt->execute([
                    $deal_id, 
                    $currentUser['userId'], 
                    "Crypto payment initiated by {$payer_type}. Waiting for payment confirmation."
                ]);
                
                $pdo->commit();
                
                triggerDealNotificationAndEmail($deal_id, 'payment_pending');
                
                http_response_code(200);
                echo json_encode([
                    'success' => true, 
                    'message' => 'Crypto payment initiated. Please complete the payment. The transaction will be confirmed automatically when payment is received.',
                    'payment_status' => 'pending',
                    'next_step' => 'Complete the crypto payment. You will be notified when the payment is confirmed.'
                ]);
                
            } else {
                // For Stripe payments, implement actual Stripe integration here
                // For now, simulate successful payment (TODO: implement real Stripe)
                
                $pdo->beginTransaction();
                
                $stmt = $pdo->prepare("
                    UPDATE deals 
                    SET transaction_fee_paid = TRUE, 
                        transaction_fee_paid_at = NOW(), 
                        transaction_fee_paid_by = ?,
                        transaction_fee_payment_method = ?,
                        deal_status = 'fee_paid',
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$payer_type, $payment_method, $deal_id]);
            
                // Add history record
                $stmt = $pdo->prepare("
                    INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                    VALUES (?, 'fee_paid', ?, ?)
                ");
                $action_description = "Transaction fee paid via $payment_method by $payer_type";
                $stmt->execute([$deal_id, $currentUser['userId'], $action_description]);
                
                // Consume reduced escrow fee perk from referral rewards if available
                try {
                    require_once __DIR__ . '/../services/ReferralService.php';
                    ReferralService::useReducedFeeDeal($currentUser['userId']);
                } catch (Throwable $e) {}
                
                // After fee payment, allocate agent email from pool and send to seller via chat
                try {
                    $admin_email = $_ENV['admin_email'] ?? 'novaflowa4@gmail.com';
                    $assigned_email = null;

                    try {
                        require_once __DIR__ . '/../services/EmailAllocationService.php';
                        $allocRes = EmailAllocationService::assignEmailToDeal(
                            $deal_id,
                            $deal['platform_type'] ?? 'youtube',
                            $deal['channel_title'] ?? '',
                            $deal['buyer_id'] ?? 0
                        );
                        if (!empty($allocRes['success']) && !empty($allocRes['email']['email_address'])) {
                            $admin_email = $allocRes['email']['email_address'];
                            $assigned_email = $admin_email;
                        }
                    } catch (Throwable $allocEx) {
                        error_log('EmailAllocationService error in fee payment: ' . $allocEx->getMessage());
                    }
                    
                    // Find the chat for this deal (based on seller and channel)
                    $stmt = $pdo->prepare("
                        SELECT c.id as chat_id FROM chats c
                        INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                        INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                        WHERE c.type = 'ad_inquiry'
                        AND cp1.userId = ? AND cp1.isActive = 1
                        AND cp2.userId = ? AND cp2.isActive = 1
                        AND cp1.chatId = cp2.chatId
                        LIMIT 1
                    ");
                    $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                    $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($chat) {
                        // Send automatic message with agent email
                        $message_content = "🎉 Great news! The transaction fee has been paid and your deal is now proceeding to the next step.\n\n📧 **Agent Email for Account Rights**: {$admin_email}\n\nPlease add this email as a manager/collaborator to your account so our agent can verify everything and facilitate the secure transfer. Once you've given rights to this email, please confirm below.\n\n⚠️ **Important**: Only give manager/collaborator access, NOT ownership. Our agent will handle the ownership transfer securely.";
                        
                        // Insert system message
                        $stmt = $pdo->prepare("
                            INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                            VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                        ");
                        $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);
                        
                        // Update chat last message
                        $stmt = $pdo->prepare("
                            UPDATE chats SET lastMessage = ?, lastMessageTime = NOW(), updatedAt = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute(['System: Agent email provided for account access', $chat['chat_id']]);
                    }
                    
                    // Update deal with agent email sent status and assigned_email
                    $stmt = $pdo->prepare("
                        UPDATE deals 
                        SET agent_email_sent = TRUE,
                            agent_email_sent_at = NOW(),
                            assigned_email = COALESCE(?, assigned_email, ?),
                            deal_status = 'agent_access_pending',
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$assigned_email, $admin_email, $deal_id]);
                    
                    // Add history record for agent email sent
                    $stmt = $pdo->prepare("
                        INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                        VALUES (?, 'agent_email_sent', 1, ?)
                    ");
                    $action_desc = "Agent email ({$admin_email}) sent to seller via chat";
                    $stmt->execute([$deal_id, $action_desc]);
                    
                } catch (Exception $e) {
                    error_log('Error sending agent email: ' . $e->getMessage());
                    // Don't fail the payment if agent email fails
                }
                
                $pdo->commit();
                
                triggerDealNotificationAndEmail($deal_id, 'agent_access_pending');
                
                http_response_code(200);
                echo json_encode([
                    'success' => true, 
                    'message' => 'Transaction fee paid successfully. Agent email has been sent to the seller.',
                    'deal_status' => 'agent_access_pending',
                    'payment_method' => $payment_method,
                    'paid_by' => $payer_type,
                    'agent_email_sent' => true
                ]);
            } // Close the else block for Stripe payments
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Transaction fee payment error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle POST /deals/{id}/admin-bypass-fee - Admin bypasses escrow fee payment (no payment gateway)
    elseif ($method === 'POST' && (preg_match('/^\/deals\/(\d+)\/admin-bypass-fee$/', $path, $matches) || preg_match('/^\/admin\/deals\/(\d+)\/admin-bypass-fee$/', $path, $matches))) {
        $deal_id = (int)$matches[1];

        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }

        // Strict admin-only gate
        $isAdminUser = !empty($currentUser['isAdmin'])
            || in_array($currentUser['role'] ?? '', ['admin', 'manager'])
            || checkAdminAccess($currentUser);

        if (!$isAdminUser) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Admin access required to bypass fee payment']);
            exit;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $reason = isset($input['reason']) ? trim($input['reason']) : 'Admin bypass — no payment gateway';

        try {
            $pdo = Database::getConnection();

            // Fetch deal (admin can access any deal)
            $stmt = $pdo->prepare("SELECT * FROM deals WHERE id = ? LIMIT 1");
            $stmt->execute([$deal_id]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found']);
                exit;
            }

            if ($deal['transaction_fee_paid']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Transaction fee has already been paid for this deal']);
                exit;
            }

            $pdo->beginTransaction();

            // Mark fee as paid via admin bypass
            $stmt = $pdo->prepare("
                UPDATE deals
                SET transaction_fee_paid = TRUE,
                    transaction_fee_paid_at = NOW(),
                    transaction_fee_paid_by = 'admin_bypass',
                    transaction_fee_payment_method = 'admin_bypass',
                    deal_status = 'fee_paid',
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);

            // Record in deal history
            $historyStmt = $pdo->prepare("
                INSERT INTO deal_history (deal_id, action_type, action_by, action_description, created_at)
                VALUES (?, 'fee_paid', ?, ?, NOW())
            ");
            $adminId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 1);
            $historyStmt->execute([
                $deal_id,
                $adminId,
                "⚡ Admin Fee Bypass by {$currentUser['username']}: {$reason}"
            ]);

            // Allocate Gmail from pool and send agent email to seller via chat
            try {
                $admin_email = $_ENV['admin_email'] ?? 'novaflowa4@gmail.com';
                $assigned_email = null;

                try {
                    require_once __DIR__ . '/../services/EmailAllocationService.php';
                    $allocRes = EmailAllocationService::assignEmailToDeal(
                        $deal_id,
                        $deal['platform_type'] ?? 'youtube',
                        $deal['channel_title'] ?? '',
                        $deal['buyer_id'] ?? 0
                    );
                    if (!empty($allocRes['success']) && !empty($allocRes['email']['email_address'])) {
                        $admin_email = $allocRes['email']['email_address'];
                        $assigned_email = $admin_email;
                    }
                } catch (Throwable $allocEx) {
                    error_log('EmailAllocationService error in admin bypass: ' . $allocEx->getMessage());
                }

                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE c.type = 'ad_inquiry'
                    AND cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($chat) {
                    $message_content = "🎉 Great news! The transaction fee has been cleared (admin-approved) and your deal is now proceeding to the next step.\n\n📧 **Agent Email for Account Rights**: {$admin_email}\n\nPlease add this email as a manager/collaborator to your account so our agent can verify everything and facilitate the secure transfer. Once you've given rights to this email, please confirm below.\n\n⚠️ **Important**: Only give manager/collaborator access, NOT ownership. Our agent will handle the ownership transfer securely.";

                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                        VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);

                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = ?, lastMessageTime = NOW(), updatedAt = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute(['System: Agent email provided for account access', $chat['chat_id']]);
                }

                // Advance deal to agent_access_pending
                $stmt = $pdo->prepare("
                    UPDATE deals
                    SET agent_email_sent = TRUE,
                        agent_email_sent_at = NOW(),
                        assigned_email = COALESCE(?, assigned_email, ?),
                        deal_status = 'agent_access_pending',
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$assigned_email, $admin_email, $deal_id]);

                $historyStmt2 = $pdo->prepare("
                    INSERT INTO deal_history (deal_id, action_type, action_by, action_description, created_at)
                    VALUES (?, 'agent_email_sent', ?, ?, NOW())
                ");
                $historyStmt2->execute([
                    $deal_id,
                    $adminId,
                    "Agent email ({$admin_email}) dispatched to seller after admin bypass"
                ]);

            } catch (Exception $emailErr) {
                error_log('Admin bypass — agent email error: ' . $emailErr->getMessage());
                // Don't fail the bypass if the email dispatch errors
            }

            $pdo->commit();

            triggerDealNotificationAndEmail($deal_id, 'agent_access_pending');

            http_response_code(200);
            echo json_encode([
                'success' => true,
                'message' => 'Escrow fee bypassed by admin. Deal is now advancing to the next stage.',
                'deal_status' => 'agent_access_pending',
                'bypassed_by' => $currentUser['username'],
                'reason' => $reason
            ]);

        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Admin bypass fee error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle POST /deals/{id}/confirm-rights - Seller confirms they gave rights to agent
    elseif ($method === 'POST' && preg_match('/^\/deals\/([^\/]+)\/confirm-rights$/', $path, $matches)) {
        $deal_param = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        $currentUserId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        $isAdmin = !empty($currentUser['isAdmin']) || in_array($currentUser['role'] ?? '', ['admin', 'manager']);
        
        try {
            $pdo = Database::getConnection();
            
            // Get deal and verify seller access
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE (id = ? OR transaction_id = ?) AND (seller_id = ? OR ? = 1)
                LIMIT 1
            ");
            $stmt->execute([$deal_param, $deal_param, $currentUserId, $isAdmin ? 1 : 0]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            $deal_id = (int)$deal['id'];
            
            // Check if transaction fee is paid and agent email was sent
            if (!$deal['transaction_fee_paid'] || !$deal['agent_email_sent']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Transaction fee must be paid and agent email sent before confirming rights']);
                exit;
            }
            
            // Check if rights already confirmed
            if ($deal['seller_gave_rights']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Rights have already been confirmed']);
                exit;
            }
            
            $pdo->beginTransaction();
            
            // Get platform type from channel_title or set default
            $platform_type = 'unknown';
            if (stripos($deal['channel_title'], 'youtube') !== false || stripos($deal['channel_title'], 'yt') !== false) {
                $platform_type = 'youtube';
            } elseif (stripos($deal['channel_title'], 'tiktok') !== false) {
                $platform_type = 'tiktok';
            } elseif (stripos($deal['channel_title'], 'instagram') !== false) {
                $platform_type = 'instagram';
            } elseif (stripos($deal['channel_title'], 'twitter') !== false) {
                $platform_type = 'twitter';
            } elseif (stripos($deal['channel_title'], 'facebook') !== false) {
                $platform_type = 'facebook';
            }
            
            // Determine if timer is needed (only YouTube requires 7-day timer)
            $requires_timer = ($platform_type === 'youtube');
            $new_status = $requires_timer ? 'waiting_promotion_timer' : 'agent_access_confirmed';
            
            // Calculate timer expiry (7 days for YouTube)
            $timer_expires_at = $requires_timer ? date('Y-m-d H:i:s', strtotime('+7 days')) : null;
            
            // Update deal with rights confirmation and timer logic
            if ($requires_timer) {
                $stmt = $pdo->prepare("
                    UPDATE deals 
                    SET seller_gave_rights = TRUE,
                        seller_gave_rights_at = NOW(),
                        platform_type = ?,
                        rights_timer_started_at = NOW(),
                        rights_timer_expires_at = ?,
                        deal_status = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$platform_type, $timer_expires_at, $new_status, $deal_id]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE deals 
                    SET seller_gave_rights = TRUE,
                        seller_gave_rights_at = NOW(),
                        platform_type = ?,
                        timer_completed = TRUE,
                        deal_status = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$platform_type, $new_status, $deal_id]);
            }
            
            // Add history record
            $stmt = $pdo->prepare("
                INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                VALUES (?, 'seller_gave_rights', ?, ?)
            ");
            $action_description = "Seller confirmed giving rights to agent";
            $stmt->execute([$deal_id, $currentUser['userId'], $action_description]);
            
            // Add timer history if needed
            if ($requires_timer) {
                $stmt = $pdo->prepare("
                    INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                    VALUES (?, 'timer_started', ?, ?)
                ");
                $timer_description = "7-day YouTube promotion timer started. Seller must wait 7 days before promoting agent to primary owner.";
                $stmt->execute([$deal_id, $currentUser['userId'], $timer_description]);
            }
            
            // Send confirmation message to chat
            try {
                // Find the chat for this deal
                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE c.type = 'ad_inquiry'
                    AND cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($chat) {
                    // Create different messages based on platform and timer requirement
                    if ($requires_timer) {
                        $message_content = "✅ **Rights Confirmed - YouTube Timer Started!**\n\n" .
                            "The seller has confirmed giving account access to our agent.\n\n" .
                            "⏰ **Important**: Since this is a YouTube channel, you must wait **7 days** before promoting the agent to Primary Owner. This is YouTube's standard requirement.\n\n" .
                            "📅 **Timer expires on**: " . date('M j, Y \a\t g:i A', strtotime($timer_expires_at)) . "\n\n" .
                            "**Next Steps:**\n" .
                            "1. Agent will verify account access\n" .
                            "2. Wait for the 7-day timer to complete\n" .
                            "3. You'll receive a notification when it's time to promote the agent\n" .
                            "4. Promote agent from Owner to Primary Owner\n" .
                            "5. Confirm promotion to complete the transfer\n\n" .
                            "🔔 You will be notified when the timer is complete and you can proceed with the promotion.";
                    } else {
                        $platform_name = ucfirst($platform_type);
                        $message_content = "✅ **Rights Confirmed - Ready to Proceed!**\n\n" .
                            "The seller has confirmed giving account access to our agent.\n\n" .
                            "✨ **Great news**: {$platform_name} channels don't require a waiting period. The transfer can proceed immediately!\n\n" .
                            "**Next Steps:**\n" .
                            "1. Agent will verify account access\n" .
                            "2. Promote agent to Primary Owner (you can do this now)\n" .
                            "3. Confirm promotion to complete the transfer\n\n" .
                            "🚀 You can now proceed with promoting the agent to Primary Owner when ready.";
                    }
                    
                    // Insert system message
                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                        VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);
                    
                    // Update chat last message
                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = ?, lastMessageTime = NOW(), updatedAt = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute(['System: Seller confirmed agent access rights', $chat['chat_id']]);
                }
            } catch (Exception $e) {
                error_log('Error sending rights confirmation message: ' . $e->getMessage());
                // Don't fail the confirmation if message fails
            }
            
            $pdo->commit();
            
            triggerDealNotificationAndEmail($deal_id, $new_status);
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Rights confirmation successful. The agent will now verify the account.',
                'deal_status' => 'agent_access_confirmed',
                'seller_gave_rights' => true
            ]);
            exit;
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Rights confirmation error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle POST /deals/{id}/confirm-primary-owner - Seller confirms they made agent primary owner
    elseif ($method === 'POST' && preg_match('/^\/deals\/([^\/]+)\/confirm-primary-owner$/', $path, $matches)) {
        $deal_param = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        $currentUserId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        $isAdmin = !empty($currentUser['isAdmin']) || in_array($currentUser['role'] ?? '', ['admin', 'manager']);
        
        try {
            $pdo = Database::getConnection();
            
            // Get deal and verify seller access (or admin)
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE (id = ? OR transaction_id = ?) AND (seller_id = ? OR ? = 1)
                LIMIT 1
            ");
            $stmt->execute([$deal_param, $deal_param, $currentUserId, $isAdmin ? 1 : 0]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($deal) {
                $deal_id = (int)$deal['id'];
            }
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            
            // Check if seller has given rights
            if (!$deal['seller_gave_rights']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'You must first confirm giving rights to the agent']);
                exit;
            }
            
            // Check if primary owner already confirmed
            if ($deal['seller_made_primary_owner']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Primary owner promotion has already been confirmed']);
                exit;
            }
            
            // For YouTube, check if timer is complete
            if ($deal['platform_type'] === 'youtube') {
                $current_time = time();
                $timer_expires = strtotime($deal['rights_timer_expires_at']);
                
                if ($current_time < $timer_expires) {
                    $remaining_time = $timer_expires - $current_time;
                    $remaining_days = ceil($remaining_time / (24 * 60 * 60));
                    http_response_code(400);
                    echo json_encode([
                        'success' => false, 
                        'message' => "You must wait {$remaining_days} more day(s) before promoting the agent to primary owner. Timer expires on " . date('M j, Y \a\t g:i A', $timer_expires),
                        'timer_expires_at' => $deal['rights_timer_expires_at'],
                        'remaining_seconds' => $remaining_time
                    ]);
                    exit;
                }
            }
            
            $pdo->beginTransaction();
            
            // Update deal with primary owner confirmation
            $stmt = $pdo->prepare("
                UPDATE deals 
                SET seller_made_primary_owner = TRUE,
                    seller_made_primary_owner_at = NOW(),
                    timer_completed = TRUE,
                    deal_status = 'promotion_timer_complete',
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);
            
            // Add history record
            $stmt = $pdo->prepare("
                INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                VALUES (?, 'seller_made_primary_owner', ?, ?)
            ");
            $action_description = "Seller confirmed promoting agent to primary owner";
            $stmt->execute([$deal_id, $currentUser['userId'], $action_description]);
            
            // Send confirmation message to chat
            try {
                // Find the chat for this deal
                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE c.type = 'ad_inquiry'
                    AND cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($chat) {
                    $platform_name = ucfirst($deal['platform_type']);
                    $message_content = "🎉 **Primary Owner Promotion Confirmed!**\n\n" .
                        "The seller has successfully promoted our agent to Primary Owner of the {$platform_name} channel.\n\n" .
                        "✅ **Channel transfer is now complete!**\n\n" .
                        "**What happens next:**\n" .
                        "1. Agent will verify primary ownership status\n" .
                        "2. Final account details will be prepared\n" .
                        "3. Buyer will receive full account access\n" .
                        "4. Escrow payment will be processed\n\n" .
                        "🎯 The deal is now in its final stages. Thank you for your cooperation!";
                    
                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, createdAt)
                        VALUES (?, 'system', ?, 'system', NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], $message_content]);
                    
                    // Update chat last message
                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = ?, lastMessageTime = NOW(), updatedAt = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute(['System: Primary owner promotion confirmed', $chat['chat_id']]);
                }
            } catch (Exception $e) {
                error_log('Error sending primary owner confirmation message: ' . $e->getMessage());
                // Don't fail the confirmation if message fails
            }
            
            $pdo->commit();
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Primary owner promotion confirmed successfully. The channel transfer is now complete!',
                'deal_status' => 'promotion_timer_complete',
                'seller_made_primary_owner' => true
            ]);
            exit;
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Primary owner confirmation error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    
    // Handle POST /deals/{id}/mark-primary-owner-made - Admin confirms agent has been made primary owner
    elseif ($method === 'POST' && (preg_match('/^\/deals\/([^\/]+)\/mark-primary-owner-made$/', $path, $matches) || preg_match('/^\/admin\/deals\/([^\/]+)\/mark-primary-owner-made$/', $path, $matches))) {
        $deal_param = $matches[1];
        
        error_log("=== MARK PRIMARY OWNER MADE ENDPOINT CALLED ===");
        error_log("Deal ID: " . $deal_id);
        error_log("Request Path: " . $path);
        error_log("Request Method: " . $method);
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            error_log("Authentication failed - no current user");
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        
        error_log("Current user authenticated: " . json_encode($currentUser));
        
        // Check if user is admin using .env file
        $isAdmin = checkAdminAccess($currentUser);
        error_log("Admin check result: " . ($isAdmin ? 'true' : 'false'));
        
        if (!$isAdmin) {
            error_log("Admin access denied for user: " . $currentUser['email']);
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Admin access required']);
            exit;
        }
        
        try {
            $pdo = Database::getConnection();
            $pdo->beginTransaction();
            
            // Get deal details
            $stmt = $pdo->prepare("
                SELECT d.*, 
                       seller.username as seller_username,
                       buyer.username as buyer_username
                FROM deals d
                LEFT JOIN users seller ON d.seller_id = seller.id
                LEFT JOIN users buyer ON d.buyer_id = buyer.id
                WHERE (d.id = ? OR d.transaction_id = ?)
                LIMIT 1
            ");
            $stmt->execute([$deal_param, $deal_param]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($deal) {
                $deal_id = (int)$deal['id'];
            }
            
            if (!$deal) {
                throw new Exception('Deal not found');
            }
            
            // Validate that seller has given rights and agent is not already marked as primary owner
            if (!$deal['seller_gave_rights']) {
                throw new Exception('Seller has not given agent access yet');
            }
            
            if ($deal['seller_made_primary_owner']) {
                throw new Exception('Agent is already marked as primary owner');
            }
            
            // Update deal to mark that seller has made agent primary owner
            $stmt = $pdo->prepare("
                UPDATE deals 
                SET seller_made_primary_owner = TRUE,
                    seller_made_primary_owner_at = NOW(),
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);
            
            // Send ownership confirmation message to chat (same mechanism as rights confirmation)
            try {
                // Find the chat for this deal
                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE c.type = 'ad_inquiry'
                    AND cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($chat) {
                    // Create ownership confirmation message
                    $message_content = "🎉 **AGENT OWNERSHIP CONFIRMED** 🎉\n\n" .
                        "Great news! Our agent has successfully been made the Primary Owner of the channel.\n\n" .
                        "**Channel**: {$deal['channel_title']}\n" .
                        "**Transaction ID**: #{$deal_id}\n" .
                        "**Status**: Agent now has full control\n\n" .
                        "📸 **Next Steps:**\n" .
                        "1. Agent will take final screenshots of the account\n" .
                        "2. Agent will remove all seller access and secure the account\n" .
                        "3. Screenshots will be shared in this chat as proof\n" .
                        "4. Buyer can then proceed with payment to seller\n\n" .
                        "💰 **For the Buyer**: Once you see the screenshots confirming agent control, you can safely pay the seller via your agreed payment method and then click \"I HAVE PAID THE SELLER\" button in your deal interface.\n\n" .
                        "🔒 **Security**: The account is now fully secured under our agent's control until final transfer to buyer.";
                    
                    // Insert system message
                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                        VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);
                    
                    // Update chat last message
                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = ?, lastMessageTime = NOW(), updatedAt = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute(['Admin: Agent ownership confirmed - ready for payment', $chat['chat_id']]);
                }
            } catch (Exception $e) {
                error_log('Error sending ownership confirmation message: ' . $e->getMessage());
                // Don't fail the confirmation if message fails
            }
            
            $pdo->commit();
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Primary owner status confirmed successfully',
                'deal_id' => $deal_id,
                'transaction_id' => $deal['transaction_id']
            ]);
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Mark primary owner made error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    
    // Handle POST /deals/{id}/confirm-payment-to-seller - Buyer confirms they paid the seller
    elseif ($method === 'POST' && preg_match('/^\/deals\/(\d+)\/confirm-payment-to-seller$/', $path, $matches)) {
        $deal_id = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        
        try {
            $pdo = Database::getConnection();
            
            // Get deal and verify buyer access
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE id = ? AND buyer_id = ?
            ");
            $stmt->execute([$deal_id, $currentUser['userId']]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            
            // Check if agent has been made primary owner
            if (!$deal['seller_made_primary_owner']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Agent must be made primary owner before confirming payment']);
                exit;
            }
            
            // Check if payment already confirmed
            if ($deal['buyer_paid_seller']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Payment to seller has already been confirmed']);
                exit;
            }
            
            $pdo->beginTransaction();
            
            // Update deal with payment confirmation
            $stmt = $pdo->prepare("
                UPDATE deals 
                SET buyer_paid_seller = TRUE,
                    buyer_paid_seller_at = NOW(),
                    deal_status = 'buyer_paid_seller',
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);
            
            // Add history record
            $stmt = $pdo->prepare("
                INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                VALUES (?, 'buyer_paid_seller', ?, ?)
            ");
            $action_description = "Buyer confirmed payment to seller";
            $stmt->execute([$deal_id, $currentUser['userId'], $action_description]);
            
            // Send notification to chat about final transfer
            try {
                // Find the chat for this deal (based on seller and buyer)
                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    ORDER BY c.createdAt DESC
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($chat) {
                    // Send final transfer message
                    $message_content = "🎉 **PAYMENT CONFIRMED - FINAL TRANSFER INITIATED** 🎉\n\n" .
                        "The buyer has confirmed payment to the seller!\n\n" .
                        "**Channel**: {$deal['channel_title']}\n" .
                        "**Transaction ID**: #{$deal_id}\n" .
                        "**Status**: Ready for Final Transfer\n\n" .
                        "🔄 **Final Steps in Progress:**\n" .
                        "1. ✅ Agent verified ownership\n" .
                        "2. ✅ Buyer paid seller\n" .
                        "3. 🔄 Agent preparing account transfer to buyer\n" .
                        "4. ⏳ Buyer will receive final account credentials\n\n" .
                        "📧 **For the Buyer**: You will receive the account login details shortly. Please check your email and this chat for updates.\n\n" .
                        "✅ **Transaction Complete**: This deal will be marked as completed once the account transfer is finalized.";
                    
                    // Insert system message
                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                        VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);
                    
                    // Update chat's last message
                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = 'Payment confirmed - Final transfer initiated', lastMessageTime = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$chat['chat_id']]);
                }
            } catch (Exception $e) {
                error_log('Error sending payment confirmation notification: ' . $e->getMessage());
                // Don't fail the payment confirmation if chat notification fails
            }
            
            $pdo->commit();
            
            triggerDealNotificationAndEmail($deal_id, 'buyer_paid_seller');
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Payment to seller confirmed successfully',
                'transaction_id' => $deal['transaction_id'],
                'deal_status' => 'buyer_paid_seller'
            ]);
            exit;
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Payment confirmation error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle POST /deals/{id}/buyer-paid-seller - Alias for buyer confirms they paid the seller
    elseif ($method === 'POST' && preg_match('/^\/deals\/([^\/]+)\/buyer-paid-seller$/', $path, $matches)) {
        $deal_param = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        $currentUserId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        $isAdmin = !empty($currentUser['isAdmin']) || in_array($currentUser['role'] ?? '', ['admin', 'manager']);
        
        try {
            $pdo = Database::getConnection();
            
            // Get deal and verify buyer access (or admin)
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE (id = ? OR transaction_id = ?) AND (buyer_id = ? OR ? = 1)
                LIMIT 1
            ");
            $stmt->execute([$deal_param, $deal_param, $currentUserId, $isAdmin ? 1 : 0]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($deal) {
                $deal_id = (int)$deal['id'];
            }
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            
            // Check if agent has been made primary owner
            if (!$deal['seller_made_primary_owner']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Agent must be made primary owner before confirming payment']);
                exit;
            }
            
            // Check if payment already confirmed
            if ($deal['buyer_paid_seller']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Payment to seller has already been confirmed']);
                exit;
            }
            
            $pdo->beginTransaction();
            
            // Update deal with payment confirmation
            $stmt = $pdo->prepare("
                UPDATE deals 
                SET buyer_paid_seller = TRUE,
                    buyer_paid_seller_at = NOW(),
                    deal_status = 'buyer_paid_seller',
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);
            
            // Add history record
            $stmt = $pdo->prepare("
                INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                VALUES (?, 'buyer_paid_seller', ?, ?)
            ");
            $action_description = "Buyer confirmed payment to seller via payment interface";
            $stmt->execute([$deal_id, $currentUser['userId'], $action_description]);
            
            // Send notification to chat about payment confirmation
            try {
                // Find the chat for this deal
                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    ORDER BY c.createdAt DESC
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($chat) {
                    // Send payment confirmation message
                    $message_content = "💰 **BUYER PAYMENT CONFIRMED** 💰\n\n" .
                        "The buyer has confirmed that they have paid the seller!\n\n" .
                        "**Channel**: {$deal['channel_title']}\n" .
                        "**Amount**: $" . number_format($deal['channel_price'], 2) . "\n" .
                        "**Transaction ID**: #{$deal_id}\n\n" .
                        "🎉 **Transaction Status**: Payment Complete!\n\n" .
                        "📋 **What happens next:**\n" .
                        "1. ✅ Agent has channel ownership\n" .
                        "2. ✅ Buyer has paid seller\n" .
                        "3. 🔄 Agent will finalize account transfer\n" .
                        "4. 📧 Buyer will receive account credentials\n\n" .
                        "🔒 **For the Seller**: You should have received payment via your agreed method.\n" .
                        "📬 **For the Buyer**: Final account details will be provided shortly!\n\n" .
                        "✅ Thank you for using our secure marketplace!";
                    
                    // Insert system message
                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                        VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);
                    
                    // Update chat's last message
                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = 'Buyer confirmed payment to seller', lastMessageTime = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$chat['chat_id']]);
                }
            } catch (Exception $e) {
                error_log('Error sending payment confirmation notification: ' . $e->getMessage());
                // Don't fail the payment confirmation if chat notification fails
            }
            
            $pdo->commit();
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Payment confirmation successful',
                'transaction_id' => $deal['transaction_id'],
                'deal_status' => 'buyer_paid_seller'
            ]);
            exit;
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Payment confirmation error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle POST /deals/{id}/seller-confirmed-payment - Seller confirms they received payment from buyer
    elseif ($method === 'POST' && preg_match('/^\/deals\/([^\/]+)\/seller-confirmed-payment$/', $path, $matches)) {
        $deal_param = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        $currentUserId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        $isAdmin = !empty($currentUser['isAdmin']) || in_array($currentUser['role'] ?? '', ['admin', 'manager']);
        
        try {
            $pdo = Database::getConnection();
            
            // Get deal and verify seller access
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE (id = ? OR transaction_id = ?) AND (seller_id = ? OR ? = 1)
                LIMIT 1
            ");
            $stmt->execute([$deal_param, $deal_param, $currentUserId, $isAdmin ? 1 : 0]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            $deal_id = (int)$deal['id'];
            
            // Check if buyer has confirmed payment
            if (!$deal['buyer_paid_seller']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Buyer must confirm payment first']);
                exit;
            }
            
            // Check if seller already confirmed payment
            if ($deal['seller_confirmed_payment']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'You have already confirmed receiving payment']);
                exit;
            }
            
            $pdo->beginTransaction();
            
            // Update deal with seller payment confirmation
            $stmt = $pdo->prepare("
                UPDATE deals 
                SET seller_confirmed_payment = TRUE,
                    seller_confirmed_payment_at = NOW(),
                    deal_status = 'seller_confirmed_payment',
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);
            
            // Add history record
            $stmt = $pdo->prepare("
                INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                VALUES (?, 'seller_confirmed_payment', ?, ?)
            ");
            $action_description = "Seller confirmed receiving payment from buyer";
            $stmt->execute([$deal_id, $currentUser['userId'], $action_description]);
            
            // Send notification to chat about payment confirmation
            try {
                // Find the chat for this deal
                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    ORDER BY c.createdAt DESC
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($chat) {
                    // Send payment received confirmation message
                    $message_content = "✅ **SELLER PAYMENT CONFIRMED** ✅\n\n" .
                        "The seller has confirmed that they have received payment from the buyer!\n\n" .
                        "**Channel**: {$deal['channel_title']}\n" .
                        "**Amount**: $" . number_format($deal['channel_price'], 2) . "\n" .
                        "**Transaction ID**: #{$deal_id}\n\n" .
                        "🎉 **Payment Status**: COMPLETE!\n\n" .
                        "📋 **Final Steps:**\n" .
                        "1. ✅ Agent has channel ownership\n" .
                        "2. ✅ Buyer has paid seller\n" .
                        "3. ✅ Seller has confirmed receiving payment\n" .
                        "4. 🔄 Agent will now finalize account transfer\n" .
                        "5. 📧 Buyer will receive final account credentials\n\n" .
                        "🎊 **Congratulations!** Both parties have confirmed payment completion.\n" .
                        "The deal is now in its final stage. Our agent will complete the account transfer process.\n\n" .
                        "✅ Thank you for using our secure marketplace!";
                    
                    // Insert system message
                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                        VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);
                    
                    // Update chat's last message
                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = 'Seller confirmed receiving payment', lastMessageTime = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$chat['chat_id']]);
                }
            } catch (Exception $e) {
                error_log('Error sending seller payment confirmation notification: ' . $e->getMessage());
                // Don't fail the confirmation if chat notification fails
            }
            
            $pdo->commit();
            
            triggerDealNotificationAndEmail($deal_id, 'seller_confirmed_payment');
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Payment receipt confirmation successful',
                'transaction_id' => $deal['transaction_id'],
                'deal_status' => 'seller_confirmed_payment'
            ]);
            exit;
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Seller payment confirmation error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle GET /deals/{id}/status - Get deal status and timer information
    elseif ($method === 'GET' && preg_match('/^\/deals\/([^\/]+)\/status$/', $path, $matches)) {
        $deal_param = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        $currentUserId = (int)($currentUser['userId'] ?? $currentUser['id'] ?? 0);
        $isAdmin = !empty($currentUser['isAdmin']) || in_array($currentUser['role'] ?? '', ['admin', 'manager']);
        
        try {
            $pdo = Database::getConnection();
            
            // Get deal and verify user access (either buyer, seller, or admin)
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE (id = ? OR transaction_id = ?) AND (seller_id = ? OR buyer_id = ? OR ? = 1)
                LIMIT 1
            ");
            $stmt->execute([$deal_param, $deal_param, $currentUserId, $currentUserId, $isAdmin ? 1 : 0]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            
            $assignedEmail = $deal['assigned_email'] ?? null;
            if (!$assignedEmail) {
                try {
                    $allocStmt = $pdo->prepare("
                        SELECT e.email_address 
                        FROM email_pool_allocations a
                        JOIN email_pool e ON a.email_id = e.id
                        WHERE a.deal_id = ?
                        ORDER BY a.created_at DESC
                        LIMIT 1
                    ");
                    $allocStmt->execute([$deal['id']]);
                    $allocRow = $allocStmt->fetch(PDO::FETCH_ASSOC);
                    if ($allocRow && !empty($allocRow['email_address'])) {
                        $assignedEmail = $allocRow['email_address'];
                    }
                } catch (Throwable $e) {
                    // ignore
                }
            }

            // Auto-assign from pool if deal fee is paid (or rights pending) and no email assigned yet
            if (!$assignedEmail && (!empty($deal['transaction_fee_paid']) || in_array($deal['deal_status'], ['fee_paid', 'agent_access_pending', 'waiting_promotion_timer', 'timer_completed']))) {
                try {
                    require_once __DIR__ . '/../services/EmailAllocationService.php';
                    $allocRes = EmailAllocationService::assignEmailToDeal(
                        $deal['id'],
                        $deal['platform_type'] ?? 'youtube',
                        $deal['channel_title'] ?? '',
                        $deal['buyer_id'] ?? 0
                    );
                    if (!empty($allocRes['success']) && !empty($allocRes['email']['email_address'])) {
                        $assignedEmail = $allocRes['email']['email_address'];
                    }
                } catch (Throwable $allocErr) {
                    error_log('Auto email allocation error on status check: ' . $allocErr->getMessage());
                }
            }

            $response = [
                'success' => true,
                'deal_id' => $deal['id'],
                'deal_status' => $deal['deal_status'],
                'seller_agreed' => (bool)($deal['seller_agreed'] ?? false),
                'seller_agreed_at' => $deal['seller_agreed_at'] ?? null,
                'buyer_agreed' => (bool)($deal['buyer_agreed'] ?? false),
                'buyer_agreed_at' => $deal['buyer_agreed_at'] ?? null,
                'platform_type' => $deal['platform_type'],
                'assigned_email' => $assignedEmail,
                'transaction_fee_paid' => (bool)$deal['transaction_fee_paid'],
                'transaction_fee_paid_by' => $deal['transaction_fee_paid_by'],
                'seller_gave_rights' => (bool)$deal['seller_gave_rights'],
                'seller_made_primary_owner' => (bool)$deal['seller_made_primary_owner'],
                'buyer_paid_seller' => (bool)$deal['buyer_paid_seller'],
                'seller_confirmed_payment' => (bool)$deal['seller_confirmed_payment'],
                'timer_completed' => (bool)$deal['timer_completed'],
                'rights_timer_started_at' => $deal['rights_timer_started_at'],
                'rights_timer_expires_at' => $deal['rights_timer_expires_at'],
                'seller_made_primary_owner_at' => $deal['seller_made_primary_owner_at'],
                'buyer_paid_seller_at' => $deal['buyer_paid_seller_at'],
                'seller_confirmed_payment_at' => $deal['seller_confirmed_payment_at'],
                'is_seller' => $deal['seller_id'] == $currentUser['userId'],
                'is_buyer' => $deal['buyer_id'] == $currentUser['userId']
            ];
            
            // Add timer calculation for active timers
            if ($deal['rights_timer_expires_at'] && !$deal['timer_completed']) {
                $current_time = time();
                $timer_expires = strtotime($deal['rights_timer_expires_at']);
                $remaining_time = $timer_expires - $current_time;
                
                $response['timer_remaining_seconds'] = max(0, $remaining_time);
                $response['timer_remaining_days'] = max(0, ceil($remaining_time / (24 * 60 * 60)));
                $response['timer_expired'] = $remaining_time <= 0;
                
                if ($remaining_time > 0) {
                    $response['timer_expires_formatted'] = date('M j, Y \a\t g:i A', $timer_expires);
                }
            }
            
            http_response_code(200);
            echo json_encode($response);
            exit;
            
        } catch (Exception $e) {
            error_log('Deal status error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Handle POST /deals/{id}/confirm-payment-to-seller - Buyer confirms they paid the seller
    elseif ($method === 'POST' && preg_match('/^\/deals\/(\d+)\/confirm-payment-to-seller$/', $path, $matches)) {
        $deal_id = $matches[1];
        
        $currentUser = getCurrentUser();
        if (!$currentUser) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required']);
            exit;
        }
        
        try {
            $pdo = Database::getConnection();
            
            // Get deal and verify buyer access
            $stmt = $pdo->prepare("
                SELECT * FROM deals 
                WHERE id = ? AND buyer_id = ?
            ");
            $stmt->execute([$deal_id, $currentUser['userId']]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found or access denied']);
                exit;
            }
            
            // Check if seller has made agent primary owner
            if (!$deal['seller_made_primary_owner']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Cannot confirm payment until agent ownership is confirmed']);
                exit;
            }
            
            // Check if payment already confirmed
            if ($deal['buyer_paid_seller']) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Payment to seller has already been confirmed']);
                exit;
            }
            
            $pdo->beginTransaction();
            
            // Update deal with buyer payment confirmation
            $stmt = $pdo->prepare("
                UPDATE deals 
                SET buyer_paid_seller = TRUE,
                    buyer_paid_seller_at = NOW(),
                    deal_status = 'payment_confirmed',
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$deal_id]);
            
            // Add history record
            $stmt = $pdo->prepare("
                INSERT INTO deal_history (deal_id, action_type, action_by, action_description)
                VALUES (?, 'buyer_paid_seller', ?, ?)
            ");
            $action_description = "Buyer confirmed payment to seller via agreed payment method";
            $stmt->execute([$deal_id, $currentUser['userId'], $action_description]);
            
            // Send notification message to chat
            try {
                // Find the chat for this deal (based on buyer and seller)
                $stmt = $pdo->prepare("
                    SELECT c.id as chat_id FROM chats c
                    INNER JOIN chat_participants cp1 ON c.id = cp1.chatId
                    INNER JOIN chat_participants cp2 ON c.id = cp2.chatId
                    WHERE cp1.userId = ? AND cp1.isActive = 1
                    AND cp2.userId = ? AND cp2.isActive = 1
                    AND cp1.chatId = cp2.chatId
                    ORDER BY c.createdAt DESC
                    LIMIT 1
                ");
                $stmt->execute([$deal['buyer_id'], $deal['seller_id']]);
                $chat = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($chat) {
                    $message_content = "💰 **PAYMENT TO SELLER CONFIRMED** 💰\n\n" .
                        "The buyer has confirmed that they have paid the seller via the agreed payment method.\n\n" .
                        "**Channel**: {$deal['channel_title']}\n" .
                        "**Transaction ID**: #{$deal_id}\n" .
                        "**Amount**: \${$deal['channel_price']}\n" .
                        "**Status**: Payment Confirmed\n\n" .
                        "🎯 **Final Step**: Our agent will now proceed with the final account transfer to the buyer and complete the transaction.\n\n" .
                        "✅ **Transaction Status**: Almost Complete!";
                    
                    // Insert system message
                    $stmt = $pdo->prepare("
                        INSERT INTO messages (chatId, senderId, content, messageType, isRead, createdAt, updatedAt)
                        VALUES (?, ?, ?, 'system', 0, NOW(), NOW())
                    ");
                    $stmt->execute([$chat['chat_id'], getSystemUserId($pdo), $message_content]);
                    
                    // Update chat's last message
                    $stmt = $pdo->prepare("
                        UPDATE chats SET lastMessage = ?, lastMessageTime = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$message_content, $chat['chat_id']]);
                }
            } catch (Exception $e) {
                error_log('Error sending payment confirmation message: ' . $e->getMessage());
                // Don't fail the confirmation if message fails
            }
            
            $pdo->commit();
            
            // Release Email Pool allocation so capacity slot is freed
            try {
                require_once __DIR__ . '/../services/EmailAllocationService.php';
                EmailAllocationService::releaseDealAllocation($deal_id, 'completed');
            } catch (Throwable $e) {
                error_log('Failed to release email allocation on payment_confirmed for deal ' . $deal_id . ': ' . $e->getMessage());
            }
            
            triggerDealNotificationAndEmail($deal_id, 'payment_confirmed');
            
            http_response_code(200);
            echo json_encode([
                'success' => true, 
                'message' => 'Payment to seller confirmed successfully.',
                'transaction_id' => $deal['transaction_id'],
                'deal_status' => 'payment_confirmed'
            ]);
            exit;
            
        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Payment to seller confirmation error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    // Review/rating endpoint for a completed deal: POST /api/deals/{id}/review
    else if (preg_match('/^\/deals\/(\d+)\/review$/', $path, $matches) && $method === 'POST') {
        try {
            $deal_id = (int)$matches[1];
            $currentUser = getCurrentUser();
            if (!$currentUser) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Authentication required']);
                exit;
            }
            $userId = (int)$currentUser['userId'];
            $input = json_decode(file_get_contents('php://input'), true);
            $rating = strtolower(trim($input['rating'] ?? 'none'));
            $comment = trim($input['comment'] ?? '');

            if (!in_array($rating, ['positive', 'negative', 'none'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid rating. Allowed: positive, negative, none']);
                exit;
            }

            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT id, buyer_id, seller_id, deal_status FROM deals WHERE id = ?");
            $stmt->execute([$deal_id]);
            $deal = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$deal) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Deal not found']);
                exit;
            }

            // Must be participant (buyer or seller)
            if ($userId !== (int)$deal['buyer_id'] && $userId !== (int)$deal['seller_id']) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized to review this deal']);
                exit;
            }

            $upd = $pdo->prepare("UPDATE deals SET rating = ?, review_comment = ?, reviewed_at = NOW() WHERE id = ?");
            $upd->execute([$rating, $comment, $deal_id]);

            http_response_code(200);
            echo json_encode([
                'success' => true,
                'message' => 'Deal review submitted successfully',
                'rating' => $rating
            ]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
    else {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Deals endpoint not found: ' . $path]);
        exit;
    }
    
} catch (Exception $e) {
    error_log('Deals API Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
    exit;
}
?>
