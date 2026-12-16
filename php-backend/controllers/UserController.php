<?php
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/Response.php';

class UserController {
    
    // Helper function to check if username is available (case-insensitive)
    private static function isUsernameAvailable($username, $currentUserId = null) {
        $pdo = Database::getConnection();
        $sql = "SELECT id FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))";
        $params = [$username];
        
        if ($currentUserId) {
            $sql .= " AND id != ?";
            $params[] = $currentUserId;
        }
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() === 0;
    }

    // Safely ensure account settings / deletion columns exist on users table
    public static function ensureAccountSettingsColumns($pdo) {
        static $checked = false;
        if ($checked) return;
        $checked = true;

        $columnsToEnsure = [
            'fullName' => "ALTER TABLE users ADD COLUMN fullName VARCHAR(100) NULL",
            'displayName' => "ALTER TABLE users ADD COLUMN displayName VARCHAR(100) NULL",
            'usernameChanged' => "ALTER TABLE users ADD COLUMN usernameChanged TINYINT(1) NOT NULL DEFAULT 0",
            'usernameChangedAt' => "ALTER TABLE users ADD COLUMN usernameChangedAt DATETIME NULL",
            'lastDisplayNameChange' => "ALTER TABLE users ADD COLUMN lastDisplayNameChange DATETIME NULL",
            'deletedAt' => "ALTER TABLE users ADD COLUMN deletedAt DATETIME NULL",
            'scheduledPermanentDeleteAt' => "ALTER TABLE users ADD COLUMN scheduledPermanentDeleteAt DATETIME NULL",
            'deleteAccountOTP' => "ALTER TABLE users ADD COLUMN deleteAccountOTP VARCHAR(10) NULL",
            'deleteAccountOTPExpires' => "ALTER TABLE users ADD COLUMN deleteAccountOTPExpires DATETIME NULL"
        ];

        try {
            $existingCols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            error_log("SHOW COLUMNS FROM users failed: " . $e->getMessage());
            $existingCols = [];
        }

        foreach ($columnsToEnsure as $col => $alterSql) {
            if (!in_array($col, $existingCols, true)) {
                try {
                    $pdo->exec($alterSql);
                } catch (Throwable $e) {
                    error_log("Column add failed for {$col}: " . $e->getMessage());
                }
            }
        }
    }

    // Permanently delete accounts whose 10-day temporary deletion grace period has expired
    public static function purgeExpiredDeletedAccounts($pdo) {
        try {
            self::ensureAccountSettingsColumns($pdo);
            $stmt = $pdo->query("SELECT id FROM users WHERE deletedAt IS NOT NULL AND scheduledPermanentDeleteAt IS NOT NULL AND scheduledPermanentDeleteAt <= NOW() LIMIT 20");
            $expiredIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($expiredIds as $uid) {
                $delStmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
                $delStmt->execute([(int)$uid]);
                error_log("Permanently deleted expired user account ID: {$uid}");
            }
        } catch (Throwable $e) {
            error_log('Purge expired deleted accounts error: ' . $e->getMessage());
        }
    }

    // Compute 2-month display name change cooldown metadata
    private static function getDisplayNameCooldownInfo($lastDisplayNameChange) {
        if (empty($lastDisplayNameChange)) {
            return [
                'cooldownActive' => false,
                'canChangeDisplayName' => true,
                'daysRemaining' => 0,
                'nextAllowedDate' => null,
                'lastDisplayNameChange' => null
            ];
        }
        try {
            $lastChange = new DateTime($lastDisplayNameChange);
            $nextAllowed = clone $lastChange;
            $nextAllowed->add(new DateInterval('P2M'));
            $now = new DateTime();

            if ($now < $nextAllowed) {
                $diff = $now->diff($nextAllowed);
                $daysRemaining = max(1, (int)$diff->days);
                return [
                    'cooldownActive' => true,
                    'canChangeDisplayName' => false,
                    'daysRemaining' => $daysRemaining,
                    'nextAllowedDate' => $nextAllowed->format('c'),
                    'lastDisplayNameChange' => $lastChange->format('c')
                ];
            }
        } catch (Throwable $e) {
            error_log('Display name cooldown parse error: ' . $e->getMessage());
        }

        return [
            'cooldownActive' => false,
            'canChangeDisplayName' => true,
            'daysRemaining' => 0,
            'nextAllowedDate' => null,
            'lastDisplayNameChange' => $lastDisplayNameChange
        ];
    }
    
    // Calculate dynamic average response time for a user based on chat reply history
    public static function calculateAverageResponseTime($userId) {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT AVG(diff_seconds) as avg_seconds, COUNT(*) as total_replies
                FROM (
                    SELECT TIMESTAMPDIFF(SECOND, m1.createdAt, m2.createdAt) as diff_seconds
                    FROM messages m1
                    JOIN messages m2 ON m1.chatId = m2.chatId 
                        AND m2.id = (
                            SELECT MIN(id) 
                            FROM messages 
                            WHERE chatId = m1.chatId 
                              AND id > m1.id 
                              AND senderId = ?
                        )
                    WHERE m1.senderId != ?
                      AND TIMESTAMPDIFF(SECOND, m1.createdAt, m2.createdAt) >= 0
                      AND TIMESTAMPDIFF(SECOND, m1.createdAt, m2.createdAt) <= 604800
                ) response_times
            ");
            $stmt->execute([(int)$userId, (int)$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$row || $row['avg_seconds'] === null || (int)$row['total_replies'] === 0) {
                return "Usually replies within a few hours";
            }
            
            $avgSec = (float)$row['avg_seconds'];
            
            if ($avgSec < 120) {
                return "Usually replies in a few minutes";
            } elseif ($avgSec < 3600) {
                $mins = max(1, (int)round($avgSec / 60));
                return "Usually replies in {$mins} " . ($mins === 1 ? "minute" : "minutes");
            } elseif ($avgSec < 86400) {
                $hours = max(1, (int)round($avgSec / 3600));
                return "Usually replies in {$hours} " . ($hours === 1 ? "hour" : "hours");
            } else {
                $days = max(1, (int)round($avgSec / 86400));
                return "Usually replies in {$days} " . ($days === 1 ? "day" : "days");
            }
        } catch (Throwable $e) {
            error_log('Error calculating response time: ' . $e->getMessage());
            return "Usually replies within a few hours";
        }
    }

    // ── Seller Profile Card: 5 Metrics Calculation ───────────────────────────
    public static function calculateSellerMetrics($userId) {
        try {
            $pdo = Database::getConnection();
            $userId = (int)$userId;

            // Check VIP status
            $userStmt = $pdo->prepare("SELECT vipUntil FROM users WHERE id = ?");
            $userStmt->execute([$userId]);
            $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);
            $isVip = !empty($userRow['vipUntil']) && strtotime($userRow['vipUntil']) > time();
            $vipMultiplier = $isVip ? 2 : 1;

            // Fetch all completed deals for this seller
            $dealsStmt = $pdo->prepare("
                SELECT id, buyer_id, seller_id, channel_price, rating, review_comment, reviewed_at, created_at, updated_at
                FROM deals
                WHERE (seller_id = ? OR buyer_id = ?)
                  AND deal_status IN ('completed', 'payment_completed', 'deal_completed')
                ORDER BY created_at ASC
            ");
            $dealsStmt->execute([$userId, $userId]);
            $completedDeals = $dealsStmt->fetchAll(PDO::FETCH_ASSOC);

            $totalCompletedDeals = count($completedDeals);
            $positiveReviews = 0;
            $noReviews = 0;
            $negativeReviews = 0;
            $tradingVolume = 0;
            $reputationScore = 0;
            $thisMonthPoints = 0;

            $firstDayOfMonth = date('Y-m-01 00:00:00');

            // Track completed deal counts per buyer to identify returning partners
            $buyerDealCounts = [];
            $buyerPreviousDealsCount = [];

            foreach ($completedDeals as $d) {
                $counterpartyId = ((int)$d['seller_id'] === $userId) ? (int)$d['buyer_id'] : (int)$d['seller_id'];
                $priorDeals = $buyerDealCounts[$counterpartyId] ?? 0;
                $buyerPreviousDealsCount[$d['id']] = $priorDeals;
                $buyerDealCounts[$counterpartyId] = $priorDeals + 1;
            }

            // Count unique returning partners (buyers who completed 2+ deals with this user)
            $returningPartnersCount = 0;
            foreach ($buyerDealCounts as $bId => $count) {
                if ($count >= 2) {
                    $returningPartnersCount++;
                }
            }

            foreach ($completedDeals as $d) {
                $price = (float)($d['channel_price'] ?? 0);
                $tradingVolume += $price;

                $rating = strtolower(trim($d['rating'] ?? 'none'));
                if ($rating === 'positive') {
                    $positiveReviews++;
                    $basePoints = 50; // Positive Review = +50 points
                } elseif ($rating === 'negative') {
                    $negativeReviews++;
                    $basePoints = -100; // Negative Review = -100 points
                } else {
                    $noReviews++;
                    $basePoints = $price; // No review = +deal price points ($100 deal -> 100 points)
                }

                // Returning Partner bonus (+20 if buyer has completed prior deal(s))
                $isReturningPartnerDeal = ($buyerPreviousDealsCount[$d['id']] ?? 0) > 0;
                if ($isReturningPartnerDeal) {
                    $basePoints += 20;
                }

                // VIP Multiplier (x2)
                $dealPoints = $basePoints * $vipMultiplier;
                $reputationScore += $dealPoints;

                // Check if deal/review happened this month
                $dealDate = !empty($d['reviewed_at']) ? $d['reviewed_at'] : $d['created_at'];
                if (!empty($dealDate) && $dealDate >= $firstDayOfMonth) {
                    $thisMonthPoints += $dealPoints;
                }
            }

            $recentReviews = [];
            foreach (array_slice(array_reverse($completedDeals), 0, 15) as $rd) {
                $rating = strtolower(trim($rd['rating'] ?? 'none'));
                $recentReviews[] = [
                    'id' => (int)$rd['id'],
                    'rating' => $rating,
                    'comment' => $rd['review_comment'] ?? '',
                    'price' => (float)($rd['channel_price'] ?? 0),
                    'date' => !empty($rd['reviewed_at']) ? substr($rd['reviewed_at'], 0, 10) : substr($rd['created_at'], 0, 10)
                ];
            }

            // 💬 Response Time Calculation (Median of latest 50 conversations)
            $responseTimeSec = self::calculateMedianResponseTimeSeconds($userId);
            $responseTimeFormatted = self::formatResponseTimeRange($responseTimeSec);

            return [
                'reputationScore' => (int)$reputationScore,
                'thisMonthPoints' => (int)$thisMonthPoints,
                'completedDeals' => (int)$totalCompletedDeals,
                'positiveReviews' => (int)$positiveReviews,
                'noReviews' => (int)$noReviews,
                'negativeReviews' => (int)$negativeReviews,
                'tradingVolume' => (float)$tradingVolume,
                'returningPartners' => (int)$returningPartnersCount,
                'responseTime' => $responseTimeFormatted,
                'medianResponseSeconds' => $responseTimeSec,
                'recentReviews' => $recentReviews
            ];
        } catch (Throwable $e) {
            error_log('Error calculating seller metrics: ' . $e->getMessage());
            return [
                'reputationScore' => 0,
                'thisMonthPoints' => 0,
                'completedDeals' => 0,
                'positiveReviews' => 0,
                'noReviews' => 0,
                'negativeReviews' => 0,
                'tradingVolume' => 0,
                'returningPartners' => 0,
                'responseTime' => '⚡ Under 15 min',
                'medianResponseSeconds' => 600,
                'recentReviews' => []
            ];
        }
    }

    private static function calculateMedianResponseTimeSeconds($userId) {
        try {
            $pdo = Database::getConnection();
            $userId = (int)$userId;

            $chatsStmt = $pdo->prepare("
                SELECT DISTINCT chatId
                FROM messages
                WHERE (senderId = ? OR chatId IN (SELECT id FROM chats WHERE support_requested = 0))
                ORDER BY createdAt DESC
                LIMIT 100
            ");
            $chatsStmt->execute([$userId]);
            $chatIds = $chatsStmt->fetchAll(PDO::FETCH_COLUMN);

            if (empty($chatIds)) {
                return 600;
            }

            $responseTimesSec = [];

            foreach (array_slice($chatIds, 0, 50) as $cId) {
                $msgStmt = $pdo->prepare("
                    SELECT id, senderId, createdAt, isStaffMessage
                    FROM messages
                    WHERE chatId = ?
                    ORDER BY id ASC
                ");
                $msgStmt->execute([$cId]);
                $msgs = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

                $firstIncomingTime = null;

                foreach ($msgs as $m) {
                    if (!empty($m['isStaffMessage'])) continue;

                    $senderId = (int)$m['senderId'];
                    $msgTime = strtotime($m['createdAt']);

                    if ($senderId !== $userId) {
                        if ($firstIncomingTime === null) {
                            $firstIncomingTime = $msgTime;
                        }
                    } else {
                        if ($firstIncomingTime !== null) {
                            $diff = max(0, $msgTime - $firstIncomingTime);
                            $responseTimesSec[] = $diff;
                            $firstIncomingTime = null;
                            break;
                        }
                    }
                }
            }

            if (empty($responseTimesSec)) {
                return 600;
            }

            sort($responseTimesSec);
            $count = count($responseTimesSec);
            $middle = (int)floor($count / 2);

            if ($count % 2 === 0) {
                $median = ($responseTimesSec[$middle - 1] + $responseTimesSec[$middle]) / 2;
            } else {
                $median = $responseTimesSec[$middle];
            }

            return (float)$median;
        } catch (Throwable $e) {
            error_log('Median response time error: ' . $e->getMessage());
            return 600;
        }
    }

    private static function formatResponseTimeRange($seconds) {
        $mins = $seconds / 60;
        if ($mins < 5) {
            return '⚡ Under 5 min';
        } elseif ($mins < 15) {
            return '🟢 Under 15 min';
        } elseif ($mins < 60) {
            return '🟡 Under 1 hour';
        } elseif ($mins < 1440) {
            return '🟠 Within a few hours';
        } else {
            return '🔴 Usually Replies Within 1+ Day';
        }
    }

    // Get user profile
    // Get user profile
    public function getProfile() {
        try {
            $user = AuthMiddleware::authenticate();
            $pdo = Database::getConnection();
            self::ensureAccountSettingsColumns($pdo);
            self::purgeExpiredDeletedAccounts($pdo);
            
            $stmt = $pdo->prepare("
                SELECT id, username, fullName, displayName, email, profilePicture, description, isEmailVerified, authProvider, role, createdAt, vipUntil, isBanned, banReason, banExpires, bannedAt, kyc_status, usernameChanged, usernameChangedAt, lastDisplayNameChange
                FROM users WHERE id = ?
            ");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$userData) {
                Response::error('User not found', 404);
                return;
            }

            $vipUntil = $userData['vipUntil'];
            $isVip = !empty($vipUntil) && strtotime($vipUntil) > time();
            $avgResponseTime = self::calculateAverageResponseTime($userData['id']);

            // If VIP has expired, send a one-time in-app bell notification
            if (!$isVip && !empty($vipUntil)) {
                try {
                    $pdo = Database::getConnection();
                    $nCheck = $pdo->prepare("
                        SELECT id FROM notifications
                        WHERE userId = ? AND type = 'vip' AND title LIKE '%Expired%'
                        AND createdAt >= ?
                        LIMIT 1
                    ");
                    $nCheck->execute([(int)$userData['id'], $vipUntil]);
                    if (!$nCheck->fetch()) {
                        $pdo->prepare("
                            INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                            VALUES (?, 'vip', 'VIP Membership Expired 👑',
                                    'Your VIP membership period has finished. You can renew your VIP badge anytime from your profile!',
                                    '/profile', 0, NOW())
                        ")->execute([(int)$userData['id']]);
                    }
                } catch (Throwable $e) {
                    error_log('VIP expiry notification error: ' . $e->getMessage());
                }
            }
            
            $sellerMetrics = self::calculateSellerMetrics($userData['id']);
            $displayNameCooldown = self::getDisplayNameCooldownInfo($userData['lastDisplayNameChange'] ?? null);

            Response::json([
                'user' => [
                    'id' => (int)$userData['id'],
                    'username' => $userData['username'],
                    'fullName' => $userData['fullName'] ?? ($userData['displayName'] ?? null),
                    'displayName' => $userData['displayName'] ?? ($userData['fullName'] ?? null),
                    'email' => $userData['email'],
                    'profilePicture' => $userData['profilePicture'],
                    'description' => $userData['description'],
                    'isEmailVerified' => (bool)$userData['isEmailVerified'],
                    'authProvider' => $userData['authProvider'],
                    'role' => $userData['role'] ?? 'user',
                    'createdAt' => $userData['createdAt'],
                    'vipUntil' => $vipUntil,
                    'isVip' => $isVip,
                    'averageResponseTime' => $avgResponseTime,
                    'sellerMetrics' => $sellerMetrics,
                    'isBanned' => (bool)($userData['isBanned'] ?? false),
                    'banReason' => $userData['banReason'] ?? null,
                    'banExpires' => $userData['banExpires'] ?? null,
                    'bannedAt' => $userData['bannedAt'] ?? null,
                    'kyc_status' => $userData['kyc_status'] ?? 'unverified',
                    'usernameChanged' => (bool)($userData['usernameChanged'] ?? false),
                    'usernameChangedAt' => $userData['usernameChangedAt'] ?? null,
                    'lastDisplayNameChange' => $userData['lastDisplayNameChange'] ?? null,
                    'displayNameCooldown' => $displayNameCooldown
                ]
            ]);
        } catch (Exception $e) {
            error_log('Get profile error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }
    
    // Update username
    public function updateUsername() {
        try {
            $user = AuthMiddleware::authenticate();

            // Managers cannot change their own username — only admin can assign it
            if (isset($user['role']) && $user['role'] === 'manager') {
                Response::error('Managers cannot change their username. Contact admin.', 403);
                return;
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $username = $input['username'] ?? null;
            
            // Validation
            if (!$username) {
                Response::error('Username is required', 400);
                return;
            }
            
            if (strlen($username) < 3 || strlen($username) > 50) {
                Response::error('Username must be between 3 and 50 characters', 400);
                return;
            }
            
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
                Response::error('Username can only contain letters, numbers, and underscores', 400);
                return;
            }
            
            // Check if username is available
            if (!self::isUsernameAvailable($username, $user['id'])) {
                Response::error('Username is already taken', 400);
                return;
            }
            
            $pdo = Database::getConnection();
            self::ensureAccountSettingsColumns($pdo);

            $checkStmt = $pdo->prepare("SELECT username, usernameChanged FROM users WHERE id = ?");
            $checkStmt->execute([$user['id']]);
            $curr = $checkStmt->fetch(PDO::FETCH_ASSOC);
            if ($curr && !empty($curr['usernameChanged'])) {
                Response::error('Username can only be changed once and is now permanent.', 403);
                return;
            }
            
            // Update username and mark as permanent
            $stmt = $pdo->prepare("UPDATE users SET username = ?, usernameChanged = 1, usernameChangedAt = NOW() WHERE id = ?");
            $stmt->execute([$username, $user['id']]);
            
            // Get updated user data
            $stmt = $pdo->prepare("
                SELECT id, username, email, profilePicture, description, isEmailVerified, authProvider, role, vipUntil, isBanned, banReason, banExpires, bannedAt
                FROM users WHERE id = ?
            ");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            $vipUntil = $userData['vipUntil'] ?? null;
            $isVip = !empty($vipUntil) && strtotime($vipUntil) > time();
            
            error_log("Username updated for user {$user['id']}: -> $username");
            
            Response::success([
                'message' => 'Username updated successfully',
                'user' => [
                    'id' => (int)$userData['id'],
                    'username' => $userData['username'],
                    'email' => $userData['email'],
                    'profilePicture' => $userData['profilePicture'],
                    'description' => $userData['description'],
                    'isEmailVerified' => (bool)$userData['isEmailVerified'],
                    'authProvider' => $userData['authProvider'],
                    'role' => $userData['role'] ?? 'user',
                    'vipUntil' => $vipUntil,
                    'isVip' => $isVip,
                    'isBanned' => (bool)($userData['isBanned'] ?? false),
                    'banReason' => $userData['banReason'] ?? null,
                    'banExpires' => $userData['banExpires'] ?? null,
                    'bannedAt' => $userData['bannedAt'] ?? null
                ]
            ]);
        } catch (Exception $e) {
            error_log('Update username error: ' . $e->getMessage());
            if (strpos($e->getMessage(), 'Duplicate entry') !== false) {
                Response::error('Username is already taken', 400);
            } else {
                Response::error('Server error: ' . $e->getMessage(), 500);
            }
        }
    }
    
    // Update profile picture
    public function updateProfilePicture() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            $profilePicture = $input['profilePicture'] ?? '';
            
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("UPDATE users SET profilePicture = ? WHERE id = ?");
            $stmt->execute([$profilePicture, $user['id']]);
            
            // Get updated user data
            $stmt = $pdo->prepare("
                SELECT id, username, email, profilePicture, description, isEmailVerified, authProvider, role, vipUntil, isBanned, banReason, banExpires, bannedAt
                FROM users WHERE id = ?
            ");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            $vipUntil = $userData['vipUntil'] ?? null;
            $isVip = !empty($vipUntil) && strtotime($vipUntil) > time();
            
            error_log("Profile picture updated for user {$user['id']}");
            
            Response::success([
                'message' => 'Profile picture updated successfully',
                'user' => [
                    'id' => (int)$userData['id'],
                    'username' => $userData['username'],
                    'email' => $userData['email'],
                    'profilePicture' => $userData['profilePicture'],
                    'description' => $userData['description'],
                    'isEmailVerified' => (bool)$userData['isEmailVerified'],
                    'authProvider' => $userData['authProvider'],
                    'role' => $userData['role'] ?? 'user',
                    'vipUntil' => $vipUntil,
                    'isVip' => $isVip,
                    'isBanned' => (bool)($userData['isBanned'] ?? false),
                    'banReason' => $userData['banReason'] ?? null,
                    'banExpires' => $userData['banExpires'] ?? null,
                    'bannedAt' => $userData['bannedAt'] ?? null
                ]
            ]);
        } catch (Exception $e) {
            error_log('Update profile picture error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }
    
    // Update full profile (username and profile picture)
    public function updateProfile() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            
            $username = isset($input['username']) ? trim($input['username']) : null;
            $displayNameInput = $input['displayName'] ?? ($input['fullName'] ?? null);
            $displayName = $displayNameInput !== null ? trim($displayNameInput) : null;
            $profilePicture = $input['profilePicture'] ?? null;
            $description = $input['description'] ?? null;
            
            $updates = [];
            $params = [];
            $changes = [];
            
            $pdo = Database::getConnection();
            self::ensureAccountSettingsColumns($pdo);
            
            // Get current user data
            $stmt = $pdo->prepare("SELECT username, fullName, displayName, profilePicture, description, usernameChanged, lastDisplayNameChange FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $currentUser = $stmt->fetch(PDO::FETCH_ASSOC);
            
            // Managers cannot change their own username — only admin can assign it
            if ($username !== null && isset($user['role']) && $user['role'] === 'manager') {
                $username = null;
            }

            // Update username if provided and different (allowed ONCE, then permanent)
            if ($username !== null && $username !== '' && strcasecmp($username, $currentUser['username']) !== 0) {
                if (!empty($currentUser['usernameChanged'])) {
                    Response::error('Username can only be changed once and is now permanent.', 403);
                    return;
                }

                if (strlen($username) < 3 || strlen($username) > 50) {
                    Response::error('Username must be between 3 and 50 characters', 400);
                    return;
                }
                
                if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
                    Response::error('Username can only contain letters, numbers, and underscores', 400);
                    return;
                }
                
                if (!self::isUsernameAvailable($username, $user['id'])) {
                    Response::error('Username is already taken', 400);
                    return;
                }
                
                $updates[] = "username = ?";
                $params[] = $username;
                $updates[] = "usernameChanged = 1";
                $updates[] = "usernameChangedAt = NOW()";
                $changes[] = "username: {$currentUser['username']} -> $username";
            }

            // Update Display Name / Full Name if provided and different (allowed once every 2 months)
            $currentDisplayName = $currentUser['fullName'] ?? ($currentUser['displayName'] ?? '');
            if ($displayName !== null && $displayName !== $currentDisplayName) {
                if (strlen($displayName) < 2 || strlen($displayName) > 60) {
                    Response::error('Display name must be between 2 and 60 characters', 400);
                    return;
                }

                $cooldownInfo = self::getDisplayNameCooldownInfo($currentUser['lastDisplayNameChange'] ?? null);
                if ($cooldownInfo['cooldownActive']) {
                    $nextDateFormatted = date('Y-m-d', strtotime($cooldownInfo['nextAllowedDate']));
                    Response::error(
                        "Display name can only be changed once every 2 months. You can change it again in {$cooldownInfo['daysRemaining']} days (after {$nextDateFormatted}).",
                        429,
                        $cooldownInfo
                    );
                    return;
                }

                $updates[] = "fullName = ?";
                $params[] = $displayName;
                $updates[] = "displayName = ?";
                $params[] = $displayName;
                $updates[] = "lastDisplayNameChange = NOW()";
                $changes[] = "displayName updated";
            }

            // Update profile picture if provided and different
            if ($profilePicture !== null && $profilePicture !== ($currentUser['profilePicture'] ?? null)) {
                $updates[] = "profilePicture = ?";
                $params[] = $profilePicture;
                $changes[] = 'profile picture updated';
            }

            // Update description if provided and different
            if ($description !== null && $description !== ($currentUser['description'] ?? null)) {
                $updates[] = "description = ?";
                $params[] = $description;
                $changes[] = 'description updated';
            }
            
            // Apply updates if any
            if (!empty($updates)) {
                $sql = "UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?";
                $params[] = $user['id'];
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                
                error_log("Profile updated for user {$user['id']}: " . implode(', ', $changes));
            }
            
            // Get updated user data
            $stmt = $pdo->prepare("
                SELECT id, username, fullName, displayName, email, profilePicture, description, isEmailVerified, authProvider, role, vipUntil, isBanned, banReason, banExpires, bannedAt, usernameChanged, usernameChangedAt, lastDisplayNameChange
                FROM users WHERE id = ?
            ");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            $vipUntil = $userData['vipUntil'] ?? null;
            $isVip = !empty($vipUntil) && strtotime($vipUntil) > time();
            $displayNameCooldown = self::getDisplayNameCooldownInfo($userData['lastDisplayNameChange'] ?? null);
            
            Response::success([
                'message' => 'Profile updated successfully',
                'user' => [
                    'id' => (int)$userData['id'],
                    'username' => $userData['username'],
                    'fullName' => $userData['fullName'] ?? ($userData['displayName'] ?? null),
                    'displayName' => $userData['displayName'] ?? ($userData['fullName'] ?? null),
                    'email' => $userData['email'],
                    'profilePicture' => $userData['profilePicture'],
                    'description' => $userData['description'],
                    'isEmailVerified' => (bool)$userData['isEmailVerified'],
                    'authProvider' => $userData['authProvider'],
                    'role' => $userData['role'] ?? 'user',
                    'vipUntil' => $vipUntil,
                    'isVip' => $isVip,
                    'isBanned' => (bool)($userData['isBanned'] ?? false),
                    'banReason' => $userData['banReason'] ?? null,
                    'banExpires' => $userData['banExpires'] ?? null,
                    'bannedAt' => $userData['bannedAt'] ?? null,
                    'usernameChanged' => (bool)($userData['usernameChanged'] ?? false),
                    'usernameChangedAt' => $userData['usernameChangedAt'] ?? null,
                    'lastDisplayNameChange' => $userData['lastDisplayNameChange'] ?? null,
                    'displayNameCooldown' => $displayNameCooldown
                ]
            ]);
        } catch (Exception $e) {
            error_log('Update profile error: ' . $e->getMessage());
            if (strpos($e->getMessage(), 'Duplicate entry') !== false) {
                Response::error('Username is already taken', 400);
            } else {
                Response::error('Server error: ' . $e->getMessage(), 500);
            }
        }
    }
    
    // Check username availability
    public function checkUsernameAvailability() {
        try {
            $user = AuthMiddleware::authenticate();
            $username = $_GET['username'] ?? null;
            
            if (!$username) {
                Response::error('Username is required', 400);
                return;
            }
            
            if (strlen($username) < 3 || strlen($username) > 50) {
                Response::json([
                    'available' => false,
                    'message' => 'Username must be between 3 and 50 characters'
                ], 400);
                return;
            }
            
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
                Response::json([
                    'available' => false,
                    'message' => 'Username can only contain letters, numbers, and underscores'
                ], 400);
                return;
            }
            
            $isAvailable = self::isUsernameAvailable($username, $user['id']);
            
            Response::json([
                'available' => $isAvailable,
                'message' => $isAvailable ? 'Username is available' : 'Username is already taken'
            ]);
        } catch (Exception $e) {
            error_log('Check username availability error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }
    
    // Change password
    public function changePassword() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            
            $currentPassword = $input['currentPassword'] ?? null;
            $newPassword = $input['newPassword'] ?? null;
            
            // Validation
            if (!$newPassword) {
                Response::error('New password is required', 400);
                return;
            }
            
            if (strlen($newPassword) < 6) {
                Response::error('New password must be at least 6 characters long', 400);
                return;
            }
            
            $pdo = Database::getConnection();
            
            // Get current user data
            $stmt = $pdo->prepare("SELECT password, authProvider FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$userData) {
                Response::error('User not found', 404);
                return;
            }
            
            // Handle Google users (they can set password without providing current password)
            if ($userData['authProvider'] === 'google') {
                if ($currentPassword) {
                    Response::error('This account was created with Google OAuth. Please use "Sign in with Google" instead. To set a password for email login, leave the current password field empty.', 400, [
                        'authProvider' => 'google'
                    ]);
                    return;
                }
                
                // Set password for Google user (keep authProvider as 'google' but now they have password)
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                $stmt->execute([$hashedPassword, $user['id']]);
                
                error_log("Password set for Google user {$user['id']}, can now login with email/password too");
                
                Response::json([
                    'message' => 'Password set successfully! You can now login with email/password in addition to Google.'
                ]);
                return;
            }
            
            // Handle email users (existing password required)
            if ($userData['authProvider'] === 'email') {
                if (!$currentPassword) {
                    Response::error('Current password is required', 400);
                    return;
                }
                
                // Verify current password
                if (!password_verify($currentPassword, $userData['password'])) {
                    Response::error('Current password is incorrect', 400);
                    return;
                }
            }
            
            // Update password
            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$hashedPassword, $user['id']]);
            
            error_log("Password changed for user {$user['id']}");
            
            Response::json(['message' => 'Password changed successfully']);
        } catch (Exception $e) {
            error_log('Change password error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // Change email - Step 1: Request email change and send verification
    public function requestEmailChange() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            
            $newEmail = $input['newEmail'] ?? null;
            
            if (!$newEmail) {
                Response::error('New email is required', 400);
                return;
            }

            $newEmail = filter_var(trim($newEmail), FILTER_VALIDATE_EMAIL);
            if (!$newEmail) {
                Response::error('Invalid email format', 400);
                return;
            }

            $pdo = Database::getConnection();

            // Check if new email is already in use
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $stmt->execute([$newEmail, $user['id']]);
            if ($stmt->fetch()) {
                Response::error('Email is already in use', 400);
                return;
            }

            // Get current user info and check cooldown
            $stmt = $pdo->prepare("SELECT username, email, lastEmailChange FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$userData) {
                Response::error('User not found', 404);
                return;
            }

            // Check 14-day cooldown period
            if ($userData['lastEmailChange']) {
                $lastChange = new DateTime($userData['lastEmailChange']);
                $now = new DateTime();
                $daysSinceLastChange = $now->diff($lastChange)->days;
                
                if ($daysSinceLastChange < 14) {
                    $daysRemaining = 14 - $daysSinceLastChange;
                    $nextAllowed = clone $lastChange;
                    $nextAllowed->add(new DateInterval('P14D'));
                    
                    Response::error("Email change is on cooldown. You can change your email again in {$daysRemaining} days (after {$nextAllowed->format('Y-m-d H:i:s')})", 429, [
                        'cooldownActive' => true,
                        'daysRemaining' => $daysRemaining,
                        'nextAllowedDate' => $nextAllowed->format('c'),
                        'lastEmailChange' => $lastChange->format('c')
                    ]);
                    return;
                }
            }

            // Generate verification token and current email OTP (Step 1)
            $verificationToken = bin2hex(random_bytes(32));
            $currentEmailOTP = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $currentEmailOTPExpires = date('Y-m-d H:i:s', strtotime('+15 minutes'));

            // Store email change request (Step 1: verify current email)
            $stmt = $pdo->prepare("
                UPDATE users 
                SET pendingEmail = ?, emailChangeToken = ?, 
                    currentEmailOTP = ?, currentEmailOTPExpires = ?,
                    currentEmailVerified = 0, emailChangeRequestedAt = NOW(),
                    newEmailOTP = NULL, newEmailOTPExpires = NULL
                WHERE id = ?
            ");
            $stmt->execute([$newEmail, $verificationToken, $currentEmailOTP, $currentEmailOTPExpires, $user['id']]);

            // Send verification email to CURRENT email address first
            require_once __DIR__ . '/../utils/EmailService.php';
            $emailService = new EmailService();
            $emailSent = $emailService->sendCurrentEmailVerification($userData['email'], $currentEmailOTP, $userData['username'], $newEmail);

            if ($emailSent) {
                Response::json([
                    'message' => 'Verification email sent to your current email address. Please check your inbox.',
                    'step' => 'verify_current_email',
                    'currentEmail' => $userData['email'],
                    'pendingEmail' => $newEmail,
                    'verificationToken' => $verificationToken
                ]);
            } else {
                Response::error('Failed to send verification email', 500);
            }

        } catch (Exception $e) {
            error_log('Request email change error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // Verify current email - Step 1 of email change
    public function verifyCurrentEmail() {
        try {
            $input = json_decode(file_get_contents('php://input'), true);
            
            $otp = $input['otp'] ?? null;

            if (!$otp) {
                Response::error('OTP is required', 400);
                return;
            }

            $pdo = Database::getConnection();

            // Find user with matching current email OTP - no auth required, just check OTP
            $stmt = $pdo->prepare("
                SELECT id, username, email, pendingEmail, currentEmailOTP, currentEmailOTPExpires, emailChangeToken
                FROM users 
                WHERE currentEmailOTP = ? AND currentEmailOTPExpires > NOW()
            ");
            $stmt->execute([$otp]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData) {
                // Check if there's an expired verification for this OTP
                $expiredStmt = $pdo->prepare("
                    SELECT id, currentEmailOTPExpires 
                    FROM users 
                    WHERE currentEmailOTP = ?
                ");
                $expiredStmt->execute([$otp]);
                $expiredData = $expiredStmt->fetch(PDO::FETCH_ASSOC);
                
                if ($expiredData) {
                    // Clean up expired verification data
                    $cleanupStmt = $pdo->prepare("
                        UPDATE users 
                        SET pendingEmail = NULL, emailChangeToken = NULL, 
                            currentEmailOTP = NULL, currentEmailOTPExpires = NULL,
                            currentEmailVerified = 0, emailChangeRequestedAt = NULL,
                            newEmailOTP = NULL, newEmailOTPExpires = NULL
                        WHERE id = ?
                    ");
                    $cleanupStmt->execute([$expiredData['id']]);
                    
                    Response::error('Your verification code has expired. Please request a new email change to get a fresh verification code.', 400, [
                        'expired' => true,
                        'needNewRequest' => true
                    ]);
                } else {
                    Response::error('Invalid verification code. Please check the code and try again.', 400);
                }
                return;
            }

            // Generate OTP for new email (Step 2)
            $newEmailOTP = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $newEmailOTPExpires = date('Y-m-d H:i:s', strtotime('+15 minutes'));

            // Mark current email as verified and generate new email OTP
            $stmt = $pdo->prepare("
                UPDATE users 
                SET currentEmailVerified = 1, currentEmailOTP = NULL, currentEmailOTPExpires = NULL,
                    newEmailOTP = ?, newEmailOTPExpires = ?
                WHERE id = ?
            ");
            $stmt->execute([$newEmailOTP, $newEmailOTPExpires, $userData['id']]);

            // Send verification email to NEW email address
            require_once __DIR__ . '/../utils/EmailService.php';
            $emailService = new EmailService();
            $emailSent = $emailService->sendNewEmailVerification($userData['pendingEmail'], $newEmailOTP, $userData['username']);

            if ($emailSent) {
                Response::json([
                    'message' => 'Current email verified! Now check your new email for the final verification code.',
                    'step' => 'verify_new_email',
                    'newEmail' => $userData['pendingEmail'],
                    'verificationToken' => $userData['emailChangeToken']
                ]);
            } else {
                Response::error('Current email verified but failed to send verification email to new address', 500);
            }

        } catch (Exception $e) {
            error_log('Current email verification error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // Verify new email - Step 2 of email change (final step)
    public function verifyNewEmail() {
        try {
            $input = json_decode(file_get_contents('php://input'), true);
            
            $otp = $input['otp'] ?? null;

            if (!$otp) {
                Response::error('OTP is required', 400);
                return;
            }

            $pdo = Database::getConnection();

            // Find user with matching new email OTP and current email already verified
            $stmt = $pdo->prepare("
                SELECT id, username, email, pendingEmail, newEmailOTP, newEmailOTPExpires, currentEmailVerified
                FROM users 
                WHERE newEmailOTP = ? AND newEmailOTPExpires > NOW() 
                AND currentEmailVerified = 1
            ");
            $stmt->execute([$otp]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData) {
                // Check if there's a user with this OTP but current email not verified
                $currentCheckStmt = $pdo->prepare("
                    SELECT currentEmailVerified 
                    FROM users 
                    WHERE newEmailOTP = ?
                ");
                $currentCheckStmt->execute([$otp]);
                $currentCheck = $currentCheckStmt->fetch(PDO::FETCH_ASSOC);
                
                if ($currentCheck && !$currentCheck['currentEmailVerified']) {
                    Response::error('You must verify your current email first before verifying the new email', 400);
                    return;
                }
                
                Response::error('Invalid or expired verification code', 400);
                return;
            }

            $oldEmail = $userData['email'];
            $newEmail = $userData['pendingEmail'];

            // Complete email change: update email and clear all pending data
            $stmt = $pdo->prepare("
                UPDATE users 
                SET email = ?, pendingEmail = NULL, emailChangeToken = NULL, 
                    currentEmailOTP = NULL, currentEmailOTPExpires = NULL,
                    newEmailOTP = NULL, newEmailOTPExpires = NULL,
                    currentEmailVerified = 0, emailChangeRequestedAt = NULL,
                    isEmailVerified = 1, lastEmailChange = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$newEmail, $userData['id']]);

            // Send confirmation emails to both old and new addresses
            require_once __DIR__ . '/../utils/EmailService.php';
            $emailService = new EmailService();
            $emailService->sendEmailChangeNotification($oldEmail, $newEmail, $userData['username']);
            $emailService->sendEmailChangeConfirmation($newEmail, $userData['username']);

            Response::json([
                'message' => 'Email address successfully changed! You can now use your new email to log in.',
                'oldEmail' => $oldEmail,
                'newEmail' => $newEmail
            ]);

        } catch (Exception $e) {
            error_log('New email verification error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // Legacy method for backward compatibility - now redirects to dual verification
    public function verifyEmailChange() {
        Response::error('This endpoint has been updated. Please use the new dual verification system: /verify-current-email followed by /verify-new-email', 410);
    }

    // Secure password change - Step 1: Request password change and send verification
    public function requestPasswordChange() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            
            $currentPassword = $input['currentPassword'] ?? null;
            $newPassword = $input['newPassword'] ?? null;
            
            // Validation
            if (!$newPassword) {
                Response::error('New password is required', 400);
                return;
            }
            
            if (strlen($newPassword) < 6) {
                Response::error('New password must be at least 6 characters long', 400);
                return;
            }

            $pdo = Database::getConnection();

            // Get current user data and check cooldown
            $stmt = $pdo->prepare("SELECT username, email, password, authProvider, lastPasswordChange FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$userData) {
                Response::error('User not found', 404);
                return;
            }

            // Check 48-hour cooldown period
            if ($userData['lastPasswordChange']) {
                $lastChange = new DateTime($userData['lastPasswordChange']);
                $now = new DateTime();
                $hoursSinceLastChange = $now->diff($lastChange)->h + ($now->diff($lastChange)->days * 24);
                
                if ($hoursSinceLastChange < 48) {
                    $hoursRemaining = 48 - $hoursSinceLastChange;
                    $nextAllowed = clone $lastChange;
                    $nextAllowed->add(new DateInterval('PT48H'));
                    
                    Response::error("Password change is on cooldown. You can change your password again in {$hoursRemaining} hours (after {$nextAllowed->format('Y-m-d H:i:s')})", 429, [
                        'cooldownActive' => true,
                        'hoursRemaining' => $hoursRemaining,
                        'nextAllowedDate' => $nextAllowed->format('c'),
                        'lastPasswordChange' => $lastChange->format('c')
                    ]);
                    return;
                }
            }

            // Handle Google users vs Email users
            $isGoogleUser = $userData['authProvider'] === 'google';
            
            if (!$isGoogleUser) {
                // For email users, verify current password
                if (!$currentPassword) {
                    Response::error('Current password is required', 400);
                    return;
                }
                
                if (!password_verify($currentPassword, $userData['password'])) {
                    Response::error('Current password is incorrect', 400);
                    return;
                }
            } else {
                // For Google users setting password for first time, current password not needed
                if ($currentPassword) {
                    Response::error('This account was created with Google OAuth. Leave current password empty to set a new password.', 400);
                    return;
                }
            }

            // Generate verification token and OTP
            $verificationToken = bin2hex(random_bytes(32));
            $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $otpExpires = date('Y-m-d H:i:s', strtotime('+15 minutes'));

            // Hash the new password and store it temporarily
            $hashedNewPassword = password_hash($newPassword, PASSWORD_DEFAULT);

            // Store password change request
            $stmt = $pdo->prepare("
                UPDATE users 
                SET pendingPassword = ?, passwordChangeToken = ?, emailOTP = ?, otpExpires = ? 
                WHERE id = ?
            ");
            $stmt->execute([$hashedNewPassword, $verificationToken, $otp, $otpExpires, $user['id']]);

            // Send verification email to user's current email
            require_once __DIR__ . '/../utils/EmailService.php';
            $emailService = new EmailService();
            $emailSent = $emailService->sendPasswordChangeVerification($userData['email'], $otp, $userData['username'], $verificationToken, $isGoogleUser);

            if ($emailSent) {
                Response::json([
                    'message' => 'Password change verification email sent',
                    'email' => $userData['email'],
                    'verificationToken' => $verificationToken,
                    'isGoogleUser' => $isGoogleUser
                ]);
            } else {
                Response::error('Failed to send verification email', 500);
            }

        } catch (Exception $e) {
            error_log('Request password change error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // Secure password change - Step 2: Verify and complete password change
    public function verifyPasswordChange() {
        try {
            $input = json_decode(file_get_contents('php://input'), true);
            
            $token = $input['token'] ?? null;
            $otp = $input['otp'] ?? null;

            if (!$token || !$otp) {
                Response::error('Token and OTP are required', 400);
                return;
            }

            $pdo = Database::getConnection();

            // Find user with matching token and OTP
            $stmt = $pdo->prepare("
                SELECT id, username, email, pendingPassword, emailOTP, otpExpires, authProvider 
                FROM users 
                WHERE passwordChangeToken = ? AND emailOTP = ? AND otpExpires > NOW()
            ");
            $stmt->execute([$token, $otp]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData) {
                Response::error('Invalid or expired verification code', 400);
                return;
            }

            $newHashedPassword = $userData['pendingPassword'];
            $isGoogleUser = $userData['authProvider'] === 'google';

            // Update password and clear pending change data, set cooldown timestamp
            $stmt = $pdo->prepare("
                UPDATE users 
                SET password = ?, pendingPassword = NULL, passwordChangeToken = NULL, 
                    emailOTP = NULL, otpExpires = NULL, lastPasswordChange = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$newHashedPassword, $userData['id']]);

            // Send confirmation email
            require_once __DIR__ . '/../utils/EmailService.php';
            $emailService = new EmailService();
            $emailService->sendPasswordChangeNotification($userData['email'], $userData['username'], $isGoogleUser);

            Response::json([
                'message' => $isGoogleUser ? 'Password set successfully! You can now login with email/password.' : 'Password changed successfully!',
                'isGoogleUser' => $isGoogleUser
            ]);

        } catch (Exception $e) {
            error_log('Verify password change error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    public function getEmailChangeCooldown() {
        try {
            $user = AuthMiddleware::authenticate();
            $pdo = Database::getConnection();

            // Get user's last email change
            $stmt = $pdo->prepare("SELECT lastEmailChange FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData || !$userData['lastEmailChange']) {
                Response::success([
                    'cooldownActive' => false,
                    'canChangeEmail' => true
                ]);
                return;
            }

            $lastChange = new DateTime($userData['lastEmailChange']);
            $now = new DateTime();
            $daysSinceLastChange = $now->diff($lastChange)->days;
            $hoursSinceLastChange = $now->diff($lastChange)->h + ($daysSinceLastChange * 24);
            $minutesSinceLastChange = $now->diff($lastChange)->i + ($hoursSinceLastChange * 60);
            $secondsSinceLastChange = $now->diff($lastChange)->s + ($minutesSinceLastChange * 60);

            if ($daysSinceLastChange < 14) {
                $daysRemaining = 14 - $daysSinceLastChange;
                $nextAllowed = clone $lastChange;
                $nextAllowed->add(new DateInterval('P14D'));
                
                // Calculate precise time remaining
                $timeRemaining = $now->diff($nextAllowed);
                
                Response::success([
                    'cooldownActive' => true,
                    'canChangeEmail' => false,
                    'daysRemaining' => $daysRemaining,
                    'timeRemaining' => [
                        'days' => $timeRemaining->days,
                        'hours' => $timeRemaining->h,
                        'minutes' => $timeRemaining->i,
                        'seconds' => $timeRemaining->s,
                        'totalSeconds' => $secondsSinceLastChange
                    ],
                    'nextAllowedDate' => $nextAllowed->format('c'),
                    'lastEmailChange' => $lastChange->format('c')
                ]);
            } else {
                Response::success([
                    'cooldownActive' => false,
                    'canChangeEmail' => true
                ]);
            }

        } catch (Exception $e) {
            error_log('Get email change cooldown error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    public function getPasswordChangeCooldown() {
        try {
            $user = AuthMiddleware::authenticate();
            $pdo = Database::getConnection();

            // Get user's last password change
            $stmt = $pdo->prepare("SELECT lastPasswordChange FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData || !$userData['lastPasswordChange']) {
                Response::success([
                    'cooldownActive' => false,
                    'canChangePassword' => true
                ]);
                return;
            }

            $lastChange = new DateTime($userData['lastPasswordChange']);
            $now = new DateTime();
            $hoursSinceLastChange = $now->diff($lastChange)->h + ($now->diff($lastChange)->days * 24);
            $minutesSinceLastChange = $now->diff($lastChange)->i + ($hoursSinceLastChange * 60);
            $secondsSinceLastChange = $now->diff($lastChange)->s + ($minutesSinceLastChange * 60);

            if ($hoursSinceLastChange < 48) {
                $hoursRemaining = 48 - $hoursSinceLastChange;
                $nextAllowed = clone $lastChange;
                $nextAllowed->add(new DateInterval('PT48H'));
                
                // Calculate precise time remaining
                $timeRemaining = $now->diff($nextAllowed);
                
                Response::success([
                    'cooldownActive' => true,
                    'canChangePassword' => false,
                    'hoursRemaining' => $hoursRemaining,
                    'timeRemaining' => [
                        'days' => $timeRemaining->days,
                        'hours' => $timeRemaining->h,
                        'minutes' => $timeRemaining->i,
                        'seconds' => $timeRemaining->s,
                        'totalSeconds' => $secondsSinceLastChange
                    ],
                    'nextAllowedDate' => $nextAllowed->format('c'),
                    'lastPasswordChange' => $lastChange->format('c')
                ]);
            } else {
                Response::success([
                    'cooldownActive' => false,
                    'canChangePassword' => true
                ]);
            }

        } catch (Exception $e) {
            error_log('Get password change cooldown error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // Get public user profile by username
public function getUserByUsername($username) {
    try {
        if (!$username) {
            Response::error('Username required', 400);
            return;
        }

        $username = urldecode(trim($username));
        $pdo = Database::getConnection();
        self::ensureAccountSettingsColumns($pdo);
        self::purgeExpiredDeletedAccounts($pdo);

        // Find user by username (exclude accounts pending deletion)
        $stmt = $pdo->prepare("
            SELECT id, username, fullName, displayName, profilePicture, description, isEmailVerified, createdAt, vipUntil, lastSeenAt, isOnline, kyc_status, usernameChanged, lastDisplayNameChange
            FROM users
            WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) AND deletedAt IS NULL
            LIMIT 1
        ");
        $stmt->execute([$username]);
        $userData = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$userData) {
            Response::error('User not found', 404);
            return;
        }

        // Compute VIP status
        $vipUntil = $userData['vipUntil'] ?? null;
        $isVip = !empty($vipUntil) && strtotime($vipUntil) > time();
        $avgResponseTime = self::calculateAverageResponseTime($userData['id']);

        // Compute online status and last seen
        $lastSeenAt = $userData['lastSeenAt'] ?? null;
        $isOnline = false;
        if (!empty($lastSeenAt)) {
            $diffSeconds = time() - strtotime($lastSeenAt);
            if ($diffSeconds <= 300) { // active within 5 minutes
                $isOnline = true;
            }
        }
        if (!empty($userData['isOnline'])) {
            $isOnline = true;
        }

        // Get active listing count for this user
        $adCount = 0;
        try {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) as count
                FROM ads
                WHERE userId = ?
                AND (
                    status = 1
                    OR status = '1'
                    OR status = 'active'
                    OR status IS NULL
                )
            ");
            $stmt->execute([$userData['id']]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $adCount = (int)($result['count'] ?? 0);
        } catch (Exception $e) {
            error_log('Error counting user ads: ' . $e->getMessage());
        }

        // Compute seller profile card 5 metrics
        $sellerMetrics = self::calculateSellerMetrics($userData['id']);

        // Compute KYC verification status
        $kycStatus = $userData['kyc_status'] ?? 'unverified';
        $isKycVerified = in_array(strtolower($kycStatus), ['approved', 'verified']);

        $displayNameCooldown = self::getDisplayNameCooldownInfo($userData['lastDisplayNameChange'] ?? null);

        // Return public information
        $publicUser = [
            'id' => (int)$userData['id'],
            'username' => $userData['username'],
            'fullName' => $userData['fullName'] ?? ($userData['displayName'] ?? null),
            'profilePicture' => $userData['profilePicture'] ?? null,
            'description' => $userData['description'] ?? null,
            'createdAt' => $userData['createdAt'],
            'isEmailVerified' => (bool)$userData['isEmailVerified'],
            'adCount' => $adCount,
            'vipUntil' => $vipUntil,
            'isVip' => $isVip,
            'averageResponseTime' => $avgResponseTime,
            'sellerMetrics' => $sellerMetrics,
            'lastSeenAt' => $lastSeenAt,
            'isOnline' => $isOnline,
            'isKycVerified' => $isKycVerified,
            'usernameChanged' => (bool)($userData['usernameChanged'] ?? false),
            'lastDisplayNameChange' => $userData['lastDisplayNameChange'] ?? null,
            'displayNameCooldown' => $displayNameCooldown
        ];

        Response::json([
            'success' => true,
            'data' => $publicUser
        ]);
    } catch (Exception $e) {
        error_log('Error getting user by username: ' . $e->getMessage());
        Response::error('Server error', 500);
    }
    }

    // ── VIP: Buy VIP Subscription ─────────────────────────────────────────────
    public function buyVip() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            $months = (int)($input['months'] ?? 1);

            // Validate months
            if (!in_array($months, [1, 2, 3])) {
                Response::error('Invalid subscription duration. Choose 1, 2, or 3 months.', 400);
                return;
            }

            // Pricing
            $prices = [1 => 10.00, 2 => 18.00, 3 => 25.00];
            $price = $prices[$months];

            $pdo = Database::getConnection();

            // Verify payment authorization BEFORE granting VIP:
            // Only Admins/Managers OR users paying 100% with referral credits + coupon can use this endpoint.
            $isAdminOrManager = !empty($user['isAdmin']) || in_array($user['role'] ?? '', ['admin', 'manager'], true);

            require_once __DIR__ . '/../services/ReferralService.php';
            $useCoupon = !empty($input['useCoupon']) || !empty($input['use_coupon']);
            $couponDiscount = 0;
            if ($useCoupon && ReferralService::getVipCouponCount($user['id']) > 0) {
                $couponDiscount = 2.00;
            }

            $netPrice = max(0, $price - $couponDiscount);
            $requestedCredits = floatval($input['useCredits'] ?? $input['use_credits'] ?? 0);
            $useCredits = min($netPrice, max(0, $requestedCredits));

            if (!$isAdminOrManager && ($netPrice - $useCredits) > 0.01) {
                Response::error('Payment required. Please pay via Crypto, Wallet Balance, or full Referral Credits.', 400);
                return;
            }

            if (!$isAdminOrManager && $useCredits > 0) {
                $creditApplied = ReferralService::applyCredit($user['id'], $useCredits, "Applied referral credit towards {$months} month(s) VIP purchase");
                if (!$creditApplied) {
                    Response::error('Insufficient referral credit balance', 400);
                    return;
                }
            }
            if (!$isAdminOrManager && $couponDiscount > 0) {
                ReferralService::useVipCoupon($user['id']);
            }

            // Fetch current vipUntil
            $stmt = $pdo->prepare("SELECT vipUntil FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            // Calculate new vipUntil (extend if still active, else start from now)
            $currentVipUntil = $row['vipUntil'] ?? null;
            if (!empty($currentVipUntil) && strtotime($currentVipUntil) > time()) {
                $base = new DateTime($currentVipUntil);
            } else {
                $base = new DateTime();
            }
            $base->modify("+{$months} months");
            $newVipUntil = $base->format('Y-m-d H:i:s');

            // Update user
            $update = $pdo->prepare("UPDATE users SET vipUntil = ? WHERE id = ?");
            $update->execute([$newVipUntil, $user['id']]);

            // Log purchase in vip_purchases
            try {
                $logStmt = $pdo->prepare("INSERT INTO vip_purchases (user_id, months, amount) VALUES (?, ?, ?)");
                $logStmt->execute([$user['id'], $months, $price]);
            } catch (Exception $logEx) {
                error_log("Failed to log vip_purchases: " . $logEx->getMessage());
            }

            // Trigger referral reward for the user's referrer (User A gets $1 credit + coupon + 5 bumps + 3 fee deals)
            try {
                ReferralService::rewardVipPurchase($user['id'], $months, $price);
            } catch (Throwable $refVipEx) {
                error_log('Referral VIP reward error: ' . $refVipEx->getMessage());
            }

            // In-app bell notification for VIP purchase
            try {
                $pdo->prepare("
                    INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                    VALUES (?, 'vip', 'VIP Status Activated 👑',
                            'Congratulations! Your VIP membership has been activated for {$months} month(s) until {$newVipUntil}. Enjoy your exclusive VIP badge and perks!',
                            '/profile', 0, NOW())
                ")->execute([(int)$user['id']]);
            } catch (Throwable $notifEx) {
                error_log('VIP purchase notification error: ' . $notifEx->getMessage());
            }

            if (class_exists('NotificationHelper')) {
                try {
                    $vipBuyer = $user['username'] ?? "User #{$user['id']}";
                    NotificationHelper::notifyAdmin(
                        "VIP Membership Activated",
                        "User: @{$vipBuyer}\nDuration: {$months} month(s)\nPrice: \${$price}\nActive Until: {$newVipUntil}",
                        '/admin-dashboard',
                        '👑 View in Admin Panel'
                    );
                } catch (Throwable $tgEx) {}
            }

            Response::json([
                'success' => true,
                'message' => "VIP activated for {$months} month(s)!",
                'vipUntil' => $newVipUntil,
                'isVip' => true,
                'price' => $price,
                'couponDiscount' => $couponDiscount,
                'creditsUsed' => $useCredits,
                'months' => $months
            ]);
        } catch (Exception $e) {
            error_log('Buy VIP error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // ── VIP: Create Crypto Payment via NOWPayments ──────────────────────────
    public function createVipCryptoPayment() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            $months = (int)($input['months'] ?? 1);
            $payCurrency = strtolower(trim($input['pay_currency'] ?? 'usdttrc20'));

            if (!in_array($months, [1, 2, 3])) {
                Response::error('Invalid subscription duration. Choose 1, 2, or 3 months.', 400);
                return;
            }

            $prices = [1 => 10.00, 2 => 18.00, 3 => 25.00];
            $price = $prices[$months];

            require_once __DIR__ . '/../services/ReferralService.php';
            $useCoupon = !empty($input['use_coupon']) || !empty($input['useCoupon']);
            $couponDiscount = 0;
            if ($useCoupon && ReferralService::getVipCouponCount($user['id']) > 0) {
                $couponDiscount = 2.00;
            }

            $payable = max(0, $price - $couponDiscount);
            $requestedCredits = floatval($input['useCredits'] ?? $input['use_credits'] ?? 0);
            $appliedCredits = min($payable, max(0, $requestedCredits));
            $finalPrice = max(0, $payable - $appliedCredits);

            // If coupon + credits cover 100% of price, activate VIP directly!
            if ($finalPrice <= 0) {
                if ($couponDiscount > 0) {
                    ReferralService::useVipCoupon($user['id']);
                }
                if ($appliedCredits > 0) {
                    ReferralService::applyCredit($user['id'], $appliedCredits, "VIP membership ({$months} month(s)) paid with referral credits");
                }

                $pdo = Database::getConnection();
                $stmt = $pdo->prepare("SELECT vipUntil FROM users WHERE id = ?");
                $stmt->execute([$user['id']]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);

                $currentVipUntil = $row['vipUntil'] ?? null;
                $base = (!empty($currentVipUntil) && strtotime($currentVipUntil) > time()) ? new DateTime($currentVipUntil) : new DateTime();
                $base->modify("+{$months} months");
                $newVipUntil = $base->format('Y-m-d H:i:s');

                $pdo->prepare("UPDATE users SET vipUntil = ? WHERE id = ?")->execute([$newVipUntil, $user['id']]);

                try {
                    $pdo->prepare("INSERT INTO vip_purchases (user_id, months, amount, payment_status) VALUES (?, ?, ?, 'completed')")
                        ->execute([$user['id'], $months, 0.00]);
                } catch (Throwable $e) {}

                try {
                    ReferralService::rewardVipPurchase($user['id'], $months, $price);
                } catch (Throwable $e) {}

                try {
                    $pdo->prepare("
                        INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                        VALUES (?, 'vip', 'VIP Status Activated 👑',
                                'Congratulations! Your VIP membership has been activated for {$months} month(s) until {$newVipUntil} using your referral rewards!',
                                '/profile', 0, NOW())
                    ")->execute([(int)$user['id']]);
                } catch (Throwable $notifEx) {}

                if (class_exists('NotificationHelper')) {
                    try {
                        $vipBuyer = $user['username'] ?? "User #{$user['id']}";
                        NotificationHelper::notifyAdmin(
                            "VIP Membership Activated (Rewards)",
                            "User: @{$vipBuyer}\nDuration: {$months} month(s)\nActive Until: {$newVipUntil}",
                            '/admin-dashboard',
                            '👑 View in Admin Panel'
                        );
                    } catch (Throwable $tgEx) {}
                }

                Response::json([
                    'success' => true,
                    'paidInFull' => true,
                    'message' => "VIP membership activated successfully with credits/coupons!",
                    'vipUntil' => $newVipUntil
                ]);
                return;
            }

            require_once __DIR__ . '/../utils/NOWPaymentsAPI.php';
            $nowPayments = new NOWPaymentsAPI();
            $orderId = "vip_{$user['id']}_{$months}_" . time();

            $paymentData = [
                'price_amount' => $finalPrice,
                'price_currency' => 'usd',
                'pay_currency' => $payCurrency,
                'order_id' => $orderId,
                'order_description' => "XSM Market VIP Membership ({$months} Month" . ($months > 1 ? 's' : '') . ")",
                'customer_email' => $user['email'] ?? null
            ];

            $paymentResponse = $nowPayments->createPayment($paymentData);

            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                INSERT INTO vip_purchases 
                (user_id, months, amount, payment_id, payment_status, pay_currency, pay_amount, pay_address, payment_url)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $user['id'],
                $months,
                $price,
                $paymentResponse['payment_id'] ?? null,
                $paymentResponse['payment_status'] ?? 'waiting',
                $paymentResponse['pay_currency'] ?? $payCurrency,
                $paymentResponse['pay_amount'] ?? null,
                $paymentResponse['pay_address'] ?? null,
                $paymentResponse['payment_url'] ?? null
            ]);

            Response::json([
                'success' => true,
                'payment' => [
                    'payment_id' => $paymentResponse['payment_id'] ?? null,
                    'pay_address' => $paymentResponse['pay_address'] ?? null,
                    'pay_amount' => $paymentResponse['pay_amount'] ?? null,
                    'pay_currency' => $paymentResponse['pay_currency'] ?? $payCurrency,
                    'price_amount' => $price,
                    'price_currency' => 'usd',
                    'order_id' => $orderId,
                    'status' => $paymentResponse['payment_status'] ?? 'waiting',
                    'payment_url' => $paymentResponse['payment_url'] ?? null,
                    'qr_code_url' => $paymentResponse['qr_code_url'] ?? null
                ]
            ]);
        } catch (Exception $e) {
            error_log('createVipCryptoPayment error: ' . $e->getMessage());
            Response::error('Failed to initialize crypto payment: ' . $e->getMessage(), 500);
        }
    }

    // ── VIP: Check Crypto Payment Status ────────────────────────────────────
    public function getVipPaymentStatus($paymentId) {
        try {
            $user = AuthMiddleware::authenticate();
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("SELECT * FROM vip_purchases WHERE payment_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$paymentId, $user['id']]);
            $purchase = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$purchase) {
                Response::error('Payment record not found', 404);
                return;
            }

            require_once __DIR__ . '/../utils/NOWPaymentsAPI.php';
            $nowPayments = new NOWPaymentsAPI();
            $statusRes = $nowPayments->getPaymentStatus($paymentId);
            $status = $statusRes['payment_status'] ?? $purchase['payment_status'] ?? 'waiting';

            $newVipUntil = null;
            $activated = false;

            if (in_array($status, ['finished', 'confirmed'])) {
                // If not already marked finished in our db, activate VIP now
                if ($purchase['payment_status'] !== 'finished') {
                    $uStmt = $pdo->prepare("SELECT vipUntil FROM users WHERE id = ?");
                    $uStmt->execute([$user['id']]);
                    $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);

                    $currentVipUntil = $uRow['vipUntil'] ?? null;
                    if (!empty($currentVipUntil) && strtotime($currentVipUntil) > time()) {
                        $base = new DateTime($currentVipUntil);
                    } else {
                        $base = new DateTime();
                    }
                    $base->modify("+{$purchase['months']} months");
                    $newVipUntil = $base->format('Y-m-d H:i:s');

                    $pdo->prepare("UPDATE users SET vipUntil = ? WHERE id = ?")->execute([$newVipUntil, $user['id']]);
                    $pdo->prepare("UPDATE vip_purchases SET payment_status = ? WHERE payment_id = ?")->execute([$status, $paymentId]);

                    // Notification
                    try {
                        $pdo->prepare("
                            INSERT INTO notifications (userId, type, title, message, link, isRead, createdAt)
                            VALUES (?, 'vip', 'VIP Status Activated 👑',
                                    'Crypto payment confirmed! Your VIP membership is now active until {$newVipUntil}.',
                                    '/profile', 0, NOW())
                        ")->execute([(int)$user['id']]);
                    } catch (Throwable $e) {}

                    $activated = true;
                } else {
                    $uStmt = $pdo->prepare("SELECT vipUntil FROM users WHERE id = ?");
                    $uStmt->execute([$user['id']]);
                    $newVipUntil = $uStmt->fetchColumn();
                    $activated = true;
                }
            } else {
                $pdo->prepare("UPDATE vip_purchases SET payment_status = ? WHERE payment_id = ?")->execute([$status, $paymentId]);
            }

            Response::json([
                'success' => true,
                'status' => $status,
                'isVip' => $activated,
                'vipUntil' => $newVipUntil,
                'actually_paid' => $statusRes['actually_paid'] ?? null,
                'pay_currency' => $statusRes['pay_currency'] ?? $purchase['pay_currency']
            ]);
        } catch (Exception $e) {
            error_log('getVipPaymentStatus error: ' . $e->getMessage());
            Response::error('Failed to check payment status: ' . $e->getMessage(), 500);
        }
    }

    // ── VIP: Get Buyer Stats (VIP status + repeat buyer) ─────────────────────
    public function getBuyerStats() {
        try {
            $user = AuthMiddleware::authenticate();
            $pdo = Database::getConnection();

            // Get vipUntil
            $stmt = $pdo->prepare("SELECT vipUntil FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $vipUntil = $row['vipUntil'] ?? null;
            $isVip = !empty($vipUntil) && strtotime($vipUntil) > time();

            // Count completed deals where this user is buyer
            $dealStmt = $pdo->prepare("
                SELECT COUNT(*) as cnt FROM deals
                WHERE buyer_id = ? AND deal_status IN ('completed', 'payment_confirmed')
            ");
            $dealStmt->execute([$user['id']]);
            $dealRow = $dealStmt->fetch(PDO::FETCH_ASSOC);
            $completedDeals = (int)($dealRow['cnt'] ?? 0);
            $isRepeatBuyer = $completedDeals >= 3;

            // Determine discount tier label
            if ($isVip && $isRepeatBuyer) {
                $tier = 'vip_repeat';
            } elseif ($isVip) {
                $tier = 'vip';
            } elseif ($isRepeatBuyer) {
                $tier = 'repeat';
            } else {
                $tier = 'standard';
            }

            Response::json([
                'success' => true,
                'isVip' => $isVip,
                'vipUntil' => $vipUntil,
                'completedDeals' => $completedDeals,
                'isRepeatBuyer' => $isRepeatBuyer,
                'tier' => $tier
            ]);
        } catch (Exception $e) {
            error_log('Get buyer stats error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    // ── Account Deletion (OTP Verification + 10-Day Temporary Delete -> Permanent) ──
    public function requestAccountDeletion() {
        try {
            $user = AuthMiddleware::authenticate();
            $pdo = Database::getConnection();
            self::ensureAccountSettingsColumns($pdo);

            $stmt = $pdo->prepare("SELECT id, username, email, deletedAt FROM users WHERE id = ?");
            $stmt->execute([$user['id']]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData) {
                Response::error('User not found', 404);
                return;
            }

            if (!empty($userData['deletedAt'])) {
                Response::error('This account is already scheduled for deletion.', 400);
                return;
            }

            $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $otpExpires = date('Y-m-d H:i:s', strtotime('+15 minutes'));

            $upd = $pdo->prepare("UPDATE users SET deleteAccountOTP = ?, deleteAccountOTPExpires = ? WHERE id = ?");
            $upd->execute([$otp, $otpExpires, $userData['id']]);

            require_once __DIR__ . '/../utils/EmailService.php';
            $emailService = new EmailService();
            $subject = 'XSM Market - Account Deletion Confirmation Code';
            $htmlBody = "
                <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; background: #111; color: #fff; padding: 24px; border-radius: 12px; border: 1px solid #333;'>
                    <h2 style='color: #ef4444; margin-top: 0;'>Account Deletion Request</h2>
                    <p>Hello <strong>{$userData['username']}</strong>,</p>
                    <p>We received a request to temporarily delete your XSM Market account. Your account will be deactivated for <strong>10 days</strong>, after which it will be <strong>permanently deleted</strong>.</p>
                    <div style='background: #1f1f1f; border: 1px solid #ef4444; padding: 16px; border-radius: 8px; text-align: center; margin: 20px 0;'>
                        <span style='font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #facc15;'>{$otp}</span>
                    </div>
                    <p style='color: #aaa; font-size: 13px;'>This verification code expires in 15 minutes. If you did not request this, please ignore this email and change your password immediately.</p>
                </div>
            ";
            $textBody = "Hello {$userData['username']},\n\nYour XSM Market account deletion OTP is: {$otp}\nThis code expires in 15 minutes.\nYour account will be temporarily deleted for 10 days before permanent deletion.\n";

            $emailSent = $emailService->sendEmail($userData['email'], $subject, $htmlBody, $textBody);
            if (!$emailSent) {
                Response::error('Failed to send deletion verification OTP email', 500);
                return;
            }

            Response::json([
                'success' => true,
                'message' => 'Verification OTP sent to your email address.',
                'email' => $userData['email']
            ]);
        } catch (Exception $e) {
            error_log('Request account deletion error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }

    public function confirmAccountDeletion() {
        try {
            $user = AuthMiddleware::authenticate();
            $input = json_decode(file_get_contents('php://input'), true);
            $otp = trim($input['otp'] ?? '');

            if (!$otp) {
                Response::error('Verification OTP is required', 400);
                return;
            }

            $pdo = Database::getConnection();
            self::ensureAccountSettingsColumns($pdo);

            $stmt = $pdo->prepare("
                SELECT id, username, email, deleteAccountOTP, deleteAccountOTPExpires
                FROM users
                WHERE id = ? AND deleteAccountOTP = ? AND deleteAccountOTPExpires > NOW()
            ");
            $stmt->execute([$user['id'], $otp]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData) {
                Response::error('Invalid or expired verification OTP', 400);
                return;
            }

            $deletedAt = date('Y-m-d H:i:s');
            $permanentDeleteAt = date('Y-m-d H:i:s', strtotime('+10 days'));

            $upd = $pdo->prepare("
                UPDATE users
                SET deletedAt = ?,
                    scheduledPermanentDeleteAt = ?,
                    deleteAccountOTP = NULL,
                    deleteAccountOTPExpires = NULL,
                    isOnline = 0
                WHERE id = ?
            ");
            $upd->execute([$deletedAt, $permanentDeleteAt, $userData['id']]);

            Response::json([
                'success' => true,
                'message' => 'Your account has been temporarily deleted for 10 days. After 10 days it will be permanently deleted.',
                'deletedAt' => $deletedAt,
                'scheduledPermanentDeleteAt' => $permanentDeleteAt
            ]);
        } catch (Exception $e) {
            error_log('Confirm account deletion error: ' . $e->getMessage());
            Response::error('Server error: ' . $e->getMessage(), 500);
        }
    }
}
