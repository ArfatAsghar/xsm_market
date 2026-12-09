<?php
// Load environment variables
require_once __DIR__ . '/env.php';

// Load .env file
loadEnv();

class Database {
    private static $connection = null;
    private static $host;
    private static $dbname;
    private static $username;
    private static $password;
    
    public static function init() {
        self::$host = getenv('DB_HOST');
        self::$dbname = getenv('DB_NAME');
        self::$username = getenv('DB_USER');
        self::$password = getenv('DB_PASSWORD');
        
        // Validate required environment variables
        if (!self::$host || !self::$dbname || !self::$username) {
            error_log('❌ Missing required database environment variables');
            error_log('DB_HOST: ' . (self::$host ?: 'NOT SET'));
            error_log('DB_NAME: ' . (self::$dbname ?: 'NOT SET'));
            error_log('DB_USER: ' . (self::$username ?: 'NOT SET'));
            error_log('DB_PASSWORD: ' . (self::$password ? 'SET' : 'NOT SET'));
            throw new Exception('Database configuration incomplete. Please set DB_HOST, DB_NAME, DB_USER, and DB_PASSWORD environment variables.');
        }
    }
    
    public static function getConnection() {
        if (self::$connection === null) {
            self::init();
            
            try {
                $dsn = "mysql:host=" . self::$host . ";dbname=" . self::$dbname . ";charset=utf8mb4";
                self::$connection = new PDO($dsn, self::$username, self::$password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]);
                
                // Set charset and timezone
                self::$connection->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
                self::$connection->exec("SET time_zone = '+00:00'");
                
                // Run auto-migrations once per schema version (lock file avoids 30+ SHOW queries on every request)
                $schemaLock = rtrim(sys_get_temp_dir(), '/\\') . '/xsm_schema_v4_' . md5((string)self::$host . '_' . (string)self::$dbname) . '.lock';
                if (!file_exists($schemaLock)) {
                    try {
                        self::runSchemaUpdates(self::$connection);
                        @file_put_contents($schemaLock, (string)time());
                    } catch (Throwable $schemaErr) {
                        error_log('⚠️ Schema update warning (non-fatal, API continues): ' . $schemaErr->getMessage());
                    }
                }
                
                error_log('✅ Database connection established successfully');
            } catch (Throwable $e) {
                error_log('❌ Database connection failed: ' . $e->getMessage());
                throw new Exception('Database connection failed: ' . $e->getMessage());
            }
        }
        
        return self::$connection;
    }
    
    // Helper: safely check if a table exists
    private static function tableExists($pdo, $table) {
        try {
            $r = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table));
            return $r && $r->rowCount() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    // Helper: safely get columns for a table
    private static function getColumns($pdo, $table) {
        try {
            return $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            error_log("getColumns($table) failed: " . $e->getMessage());
            return [];
        }
    }

    // Helper: safely add a column if it doesn't exist
    private static function addColumnIfMissing($pdo, $table, $column, $definition) {
        try {
            $cols = self::getColumns($pdo, $table);
            if (!in_array($column, $cols)) {
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN $column $definition");
                error_log("Added '$column' column to $table table");
            }
        } catch (Throwable $e) {
            error_log("addColumnIfMissing($table, $column) failed: " . $e->getMessage());
        }
    }

    private static function runSchemaUpdates($pdo) {
        // Ensure fast marketplace index on ads(status, createdAt)
        try {
            $idx = $pdo->query("SHOW INDEX FROM ads WHERE Key_name = 'idx_ads_status_created'");
            if ($idx && $idx->rowCount() === 0) {
                $pdo->exec("CREATE INDEX idx_ads_status_created ON ads (status, createdAt)");
            }
        } catch (Throwable $e) {
            // Non-fatal
        }

        // Each block is independently wrapped — one failure never stops the rest

        // ── chats table ──────────────────────────────────────────────────────────
        if (self::tableExists($pdo, 'chats')) {
            self::addColumnIfMissing($pdo, 'chats', 'support_requested', 'TINYINT(1) DEFAULT 0');
            self::addColumnIfMissing($pdo, 'chats', 'support_requested_at', 'DATETIME NULL');
            self::addColumnIfMissing($pdo, 'chats', 'unread_count', 'INT DEFAULT 0');
        }

        // ── chat_participants table ───────────────────────────────────────────────
        if (self::tableExists($pdo, 'chat_participants')) {
            self::addColumnIfMissing($pdo, 'chat_participants', 'isActive', 'TINYINT(1) DEFAULT 1');
            self::addColumnIfMissing($pdo, 'chat_participants', 'lastSeenAt', 'DATETIME NULL');

            // Ensure unique key on (chatId, userId) so ON DUPLICATE KEY UPDATE works reliably
            try {
                $idxCheck = $pdo->query("SHOW INDEX FROM chat_participants WHERE Key_name = 'chat_user_unique'");
                if (!$idxCheck->fetch()) {
                    // Clean duplicate rows first
                    $pdo->exec("
                        DELETE c1 FROM chat_participants c1
                        INNER JOIN chat_participants c2 
                        WHERE c1.id > c2.id AND c1.chatId = c2.chatId AND c1.userId = c2.userId
                    ");
                    $pdo->exec("ALTER TABLE chat_participants ADD UNIQUE KEY `chat_user_unique` (`chatId`, `userId`)");
                }
            } catch (Throwable $e) {
                error_log('chat_participants unique key check: ' . $e->getMessage());
            }
        }

        // ── deals table ──────────────────────────────────────────────────────────
        if (self::tableExists($pdo, 'deals')) {
            self::addColumnIfMissing($pdo, 'deals', 'transaction_id', 'VARCHAR(50) NULL');
            self::addColumnIfMissing($pdo, 'deals', 'rating', "VARCHAR(20) DEFAULT 'none'");
            self::addColumnIfMissing($pdo, 'deals', 'review_comment', 'TEXT NULL');
            self::addColumnIfMissing($pdo, 'deals', 'reviewed_at', 'DATETIME NULL');

            // Backfill TXN IDs — two separate exec() calls (PDO doesn't support multi-statement)
            try {
                $pdo->exec("UPDATE deals SET transaction_id = CONCAT('TXN', LPAD(CAST(REPLACE(REPLACE(REPLACE(transaction_id, 'TXN-', ''), 'TXN', ''), 'XSM', '') AS UNSIGNED), 4, '0')) WHERE transaction_id IS NOT NULL AND transaction_id != '' AND transaction_id NOT LIKE 'TXN%'");
                $pdo->exec("UPDATE deals SET transaction_id = CONCAT('TXN', LPAD(id, 4, '0')) WHERE transaction_id IS NULL OR transaction_id = '' OR transaction_id = '0'");
            } catch (Throwable $e) {
                error_log('TXN backfill warning: ' . $e->getMessage());
            }

            // Backfill existing deal notifications to point directly to /chat?chatId=...
            try {
                $pdo->exec("
                    UPDATE notifications n
                    INNER JOIN deals d ON (n.userId = d.buyer_id OR n.userId = d.seller_id)
                    SET n.link = CONCAT('/chat?chatId=', d.chat_id)
                    WHERE n.type = 'deal' 
                      AND d.chat_id IS NOT NULL 
                      AND d.chat_id > 0
                      AND (n.link = '/my-deals' OR n.link = '/seller-deals' OR n.link IS NULL)
                ");
            } catch (Throwable $e) {
                error_log('Notification link backfill warning: ' . $e->getMessage());
            }
        }

        // ── ads table ────────────────────────────────────────────────────────────
        if (self::tableExists($pdo, 'ads')) {
            self::addColumnIfMissing($pdo, 'ads', 'preferredPaymentMethods', 'TEXT NULL');
            self::addColumnIfMissing($pdo, 'ads', 'isBanned', 'TINYINT(1) DEFAULT 0');
            self::addColumnIfMissing($pdo, 'ads', 'banReason', 'VARCHAR(500) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'ads', 'bannedAt', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'ads', 'bannedBy', 'INT NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'ads', 'verificationCode', 'VARCHAR(50) NULL DEFAULT NULL');
        }

        // ── users table ──────────────────────────────────────────────────────────
        if (self::tableExists($pdo, 'users')) {
            self::addColumnIfMissing($pdo, 'users', 'isBanned', 'TINYINT(1) DEFAULT 0');
            self::addColumnIfMissing($pdo, 'users', 'banReason', 'VARCHAR(500) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'bannedAt', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'bannedBy', 'INT NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'banExpires', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'role', "VARCHAR(20) DEFAULT 'user'");
            self::addColumnIfMissing($pdo, 'users', 'lastSeenAt', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'isOnline', 'TINYINT(1) DEFAULT 0');
            self::addColumnIfMissing($pdo, 'users', 'lastSeen', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'vipUntil', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'displayName', 'VARCHAR(100) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'lastUnreadReminderAt', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'referral_code', 'VARCHAR(50) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'referred_by', 'INT NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'referral_credit_balance', 'DECIMAL(10,2) NOT NULL DEFAULT 0.00');
            self::addColumnIfMissing($pdo, 'users', 'kyc_status', "VARCHAR(20) NOT NULL DEFAULT 'unverified'");
            self::addColumnIfMissing($pdo, 'users', 'kyc_submitted_at', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'kyc_reviewed_at', 'DATETIME NULL DEFAULT NULL');
            // IP columns referenced in referral fraud-detection (must exist for that query to work)
            self::addColumnIfMissing($pdo, 'users', 'lastLoginIp', 'VARCHAR(50) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'users', 'registrationIp', 'VARCHAR(50) NULL DEFAULT NULL');

            // Set admin role for existing admins
            try {
                $pdo->exec("UPDATE users SET role = 'admin' WHERE isAdmin = 1 AND (role IS NULL OR role = 'user')");
            } catch (Throwable $e) {
                error_log('Admin role backfill warning: ' . $e->getMessage());
            }
        }

        // ── messages table ───────────────────────────────────────────────────────
        if (self::tableExists($pdo, 'messages')) {
            self::addColumnIfMissing($pdo, 'messages', 'status', "ENUM('sent','delivered','read','agent_viewed') NOT NULL DEFAULT 'sent'");
            self::addColumnIfMissing($pdo, 'messages', 'readAt', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'messages', 'deliveredAt', 'DATETIME NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'messages', 'staffDisplayName', 'VARCHAR(100) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'messages', 'isStaffMessage', 'TINYINT(1) NOT NULL DEFAULT 0');
        }

        // ── vip_purchases table ──────────────────────────────────────────────────
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS vip_purchases (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                months INT NOT NULL DEFAULT 1,
                amount DECIMAL(10, 2) NOT NULL DEFAULT 10.00,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
            self::addColumnIfMissing($pdo, 'vip_purchases', 'payment_id', 'VARCHAR(255) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'vip_purchases', 'payment_status', 'VARCHAR(50) NOT NULL DEFAULT "completed"');
            self::addColumnIfMissing($pdo, 'vip_purchases', 'pay_currency', 'VARCHAR(50) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'vip_purchases', 'pay_amount', 'DECIMAL(20, 8) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'vip_purchases', 'pay_address', 'TEXT NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'vip_purchases', 'payment_url', 'TEXT NULL DEFAULT NULL');
        } catch (Throwable $e) {
            error_log('vip_purchases create warning: ' . $e->getMessage());
        }

        // ── website_updates table ────────────────────────────────────────────────
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS website_updates (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                description TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
            // Seed defaults if empty
            $count = $pdo->query("SELECT COUNT(*) FROM website_updates")->fetchColumn();
            if ($count == 0) {
                $pdo->exec("INSERT INTO website_updates (title, description) VALUES
                    ('🚀 Welcome to XSM Market', 'Experience secure social media account trading with 100% verified escrow protection.'),
                    ('⚡ Real-Time Notifications Active', 'Receive instant deal stage updates, in-app audio alerts, and direct message notifications.')");
            }
        } catch (Throwable $e) {
            error_log('website_updates create/seed warning: ' . $e->getMessage());
        }

        // ── notifications table ──────────────────────────────────────────────────
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                id INT AUTO_INCREMENT PRIMARY KEY,
                userId INT NOT NULL,
                type VARCHAR(50) NOT NULL DEFAULT 'system',
                title VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                link VARCHAR(500) NULL DEFAULT NULL,
                isRead TINYINT(1) NOT NULL DEFAULT 0,
                createdAt TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_userId (userId),
                INDEX idx_isRead (isRead),
                INDEX idx_createdAt (createdAt)
            )");
            $pdo->exec("ALTER TABLE notifications MODIFY COLUMN type VARCHAR(50) NOT NULL DEFAULT 'system'");
        } catch (Throwable $e) {
            error_log('notifications create warning: ' . $e->getMessage());
        }

        // ── Email Pool Manager tables ─────────────────────────────────────────────
        try {
            // 1. Primary email pool table
            $pdo->exec("CREATE TABLE IF NOT EXISTS email_pool (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email_address VARCHAR(255) NOT NULL UNIQUE,
                status ENUM('enabled', 'disabled') NOT NULL DEFAULT 'enabled',
                platform ENUM('both', 'youtube', 'tiktok') NOT NULL DEFAULT 'both',
                max_active_deals INT NOT NULL DEFAULT 5,
                max_brand_accounts INT NOT NULL DEFAULT 5,
                notes TEXT NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_pool_status (status),
                INDEX idx_pool_platform (platform)
            )");

            // 2. Active & historical deal allocations
            $pdo->exec("CREATE TABLE IF NOT EXISTS email_pool_allocations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email_id INT NOT NULL,
                deal_id INT NOT NULL,
                buyer_id INT NOT NULL,
                platform ENUM('youtube', 'tiktok', 'other') NOT NULL DEFAULT 'youtube',
                account_identifier VARCHAR(255) NULL DEFAULT NULL,
                allocation_type ENUM('brand_account', 'tiktok_account', 'deal_general') NOT NULL DEFAULT 'deal_general',
                status ENUM('active', 'completed', 'cancelled', 'reassigned') NOT NULL DEFAULT 'active',
                assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                completed_at DATETIME NULL DEFAULT NULL,
                reassigned_to_email_id INT NULL DEFAULT NULL,
                reassignment_reason TEXT NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_alloc_email_id (email_id),
                INDEX idx_alloc_deal_id (deal_id),
                INDEX idx_alloc_status (status)
            )");

            // 3. YouTube Brand accounts tracking
            $pdo->exec("CREATE TABLE IF NOT EXISTS email_pool_brand_accounts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email_id INT NOT NULL,
                deal_id INT NOT NULL,
                buyer_id INT NOT NULL,
                brand_name VARCHAR(255) NOT NULL,
                platform VARCHAR(50) NOT NULL DEFAULT 'youtube',
                status ENUM('active', 'completed', 'transferred', 'removed') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_brand_email_id (email_id),
                INDEX idx_brand_deal_id (deal_id),
                INDEX idx_brand_status (status)
            )");

            // 4. Audit history log
            $pdo->exec("CREATE TABLE IF NOT EXISTS email_pool_history (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email_id INT NOT NULL,
                admin_id INT NULL DEFAULT NULL,
                action VARCHAR(100) NOT NULL,
                old_value TEXT NULL DEFAULT NULL,
                new_value TEXT NULL DEFAULT NULL,
                details TEXT NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_hist_email_id (email_id)
            )");

            // 5. Settings table
            $pdo->exec("CREATE TABLE IF NOT EXISTS email_pool_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT NOT NULL
            )");

            // Add columns to deals table if missing
            if (self::tableExists($pdo, 'deals')) {
                self::addColumnIfMissing($pdo, 'deals', 'assigned_email_id', 'INT NULL DEFAULT NULL');
                self::addColumnIfMissing($pdo, 'deals', 'assigned_email', 'VARCHAR(255) NULL DEFAULT NULL');
            }

            // Seed default settings if empty
            $settingsCount = $pdo->query("SELECT COUNT(*) FROM email_pool_settings")->fetchColumn();
            if ($settingsCount == 0) {
                $defaults = [
                    ['default_max_capacity', '5'],
                    ['default_max_brand_accounts', '5'],
                    ['allocation_method', 'least_used'], // least_used, first_available, round_robin
                    ['auto_assignment_enabled', '1'],
                    ['allow_manager_access', '0'],
                    ['low_capacity_threshold', '1'],
                    ['no_available_email_alert', '1']
                ];
                $setStmt = $pdo->prepare("INSERT INTO email_pool_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                foreach ($defaults as $pair) {
                    $setStmt->execute($pair);
                }
            }
        } catch (Throwable $e) {
            error_log('email_pool tables create warning: ' . $e->getMessage());
        }

        // ── Referral System & KYC Tables ──────────────────────────────────────────
        try {
            // 1. referral_settings
            $pdo->exec("CREATE TABLE IF NOT EXISTS referral_settings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                setting_key VARCHAR(100) NOT NULL UNIQUE,
                setting_value TEXT NOT NULL,
                description VARCHAR(255) NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )");

            $refDefaults = [
                ['kyc_pin_reward', '1', 'Number of Free Pins granted for KYC approval (both parties)'],
                ['pin_duration_hours', '72', 'Duration of Free Pin in hours (72h)'],
                ['vip_credit_amount', '1.00', 'USD Referral Credit awarded per referred user who buys VIP ($1.00)'],
                ['vip_free_bumps', '5', 'Free Bumps awarded when a referred user buys VIP (5 bumps)'],
                ['vip_coupon_amount', '2.00', 'VIP Discount Coupon credit amount ($2.00)'],
                ['reduced_fee_deals_count', '3', 'Number of future deals eligible for reduced escrow fee (3 deals)'],
                ['milestone_5_pins', '2', 'Free Pins awarded for reaching 5 qualified referrals'],
                ['milestone_10_bumps', '5', 'Free Bumps awarded for reaching 10 qualified referrals'],
                ['milestone_25_vip_months', '1', 'Months of VIP membership awarded for 25 qualified referrals'],
                ['milestone_50_badge', 'Referral Champion', 'Badge title awarded for 50 qualified referrals']
            ];
            $refStmt = $pdo->prepare("INSERT INTO referral_settings (setting_key, setting_value, description) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE description = VALUES(description)");
            foreach ($refDefaults as $rDef) {
                $refStmt->execute($rDef);
            }

            // 2. referrals
            $pdo->exec("CREATE TABLE IF NOT EXISTS referrals (
                id INT AUTO_INCREMENT PRIMARY KEY,
                referrer_id INT NOT NULL,
                referred_user_id INT NOT NULL,
                referral_code VARCHAR(50) NOT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'registered',
                kyc_reward_granted TINYINT(1) NOT NULL DEFAULT 0,
                kyc_reward_granted_at DATETIME NULL,
                vip_reward_granted TINYINT(1) NOT NULL DEFAULT 0,
                vip_reward_granted_at DATETIME NULL,
                is_suspicious TINYINT(1) NOT NULL DEFAULT 0,
                suspicious_reason VARCHAR(255) NULL,
                ip_address VARCHAR(50) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY unique_referred (referred_user_id),
                INDEX idx_referrer (referrer_id),
                INDEX idx_status (status)
            )");

            // 3. user_rewards
            $pdo->exec("CREATE TABLE IF NOT EXISTS user_rewards (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                reward_type VARCHAR(50) NOT NULL,
                quantity INT NOT NULL DEFAULT 1,
                used_quantity INT NOT NULL DEFAULT 0,
                expires_at DATETIME NULL,
                source_referral_id INT NULL,
                source_description VARCHAR(255) NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_rewards (user_id, reward_type, status)
            )");

            // 4. referral_credit_transactions
            $pdo->exec("CREATE TABLE IF NOT EXISTS referral_credit_transactions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                amount DECIMAL(10,2) NOT NULL,
                balance_after DECIMAL(10,2) NOT NULL,
                type VARCHAR(50) NOT NULL,
                description VARCHAR(255) NOT NULL,
                related_referral_id INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_credits (user_id, created_at)
            )");

            // 5. user_kyc
            $pdo->exec("CREATE TABLE IF NOT EXISTS user_kyc (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                document_type VARCHAR(50) NOT NULL,
                document_url TEXT NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                admin_notes TEXT NULL,
                rejection_reason VARCHAR(255) NULL,
                reviewed_by INT NULL,
                reviewed_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_user_kyc_user (user_id),
                INDEX idx_user_kyc_status (status)
            )");

            self::addColumnIfMissing($pdo, 'user_kyc', 'id_number', 'VARCHAR(100) NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'user_kyc', 'front_image_url', 'TEXT NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'user_kyc', 'back_image_url', 'TEXT NULL DEFAULT NULL');
            self::addColumnIfMissing($pdo, 'user_kyc', 'selfie_image_url', 'TEXT NULL DEFAULT NULL');

            if (self::tableExists($pdo, 'users')) {
                self::addColumnIfMissing($pdo, 'users', 'kyc_id_number', 'VARCHAR(100) NULL DEFAULT NULL');
                self::addColumnIfMissing($pdo, 'users', 'kyc_status', 'VARCHAR(50) NOT NULL DEFAULT "unverified"');
            }
        } catch (Throwable $e) {
            error_log('Referral & KYC tables create warning: ' . $e->getMessage());
        }

        // ── social_media_cache table cleanup ──────────────────────────────────
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `social_media_cache` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `url_hash` CHAR(32) NOT NULL COMMENT 'MD5 hash of lowercase normalized URL',
                `platform` VARCHAR(30) NOT NULL,
                `channel_url` VARCHAR(500) NOT NULL,
                `cached_data` MEDIUMTEXT NOT NULL COMMENT 'JSON-encoded profile data',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `expires_at` DATETIME NOT NULL COMMENT 'Expiration timestamp (24h TTL)',
                UNIQUE KEY `idx_url_hash_unique` (`url_hash`),
                INDEX `idx_expires_at` (`expires_at`),
                INDEX `idx_platform` (`platform`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            // Clear any old legacy cache rows so verification is always 100% fresh
            $pdo->exec("TRUNCATE TABLE `social_media_cache`");
        } catch (Throwable $e) {
            error_log('social_media_cache table warning: ' . $e->getMessage());
        }

        // ── Telegram notification columns on users & app_settings ─────────────
        try {
            if (self::tableExists($pdo, 'users')) {
                self::addColumnIfMissing($pdo, 'users', 'telegram_chat_id', 'VARCHAR(64) NULL DEFAULT NULL');
                self::addColumnIfMissing($pdo, 'users', 'telegram_username', 'VARCHAR(100) NULL DEFAULT NULL');
                self::addColumnIfMissing($pdo, 'users', 'telegram_linked_at', 'DATETIME NULL DEFAULT NULL');
                self::addColumnIfMissing($pdo, 'users', 'telegram_link_token', 'VARCHAR(64) NULL DEFAULT NULL');
                self::addColumnIfMissing($pdo, 'users', 'telegram_notifications_enabled', 'TINYINT(1) NOT NULL DEFAULT 1');
                self::addColumnIfMissing($pdo, 'users', 'telegram_pref_messages', 'TINYINT(1) NOT NULL DEFAULT 1');
                self::addColumnIfMissing($pdo, 'users', 'telegram_pref_deals', 'TINYINT(1) NOT NULL DEFAULT 1');
                self::addColumnIfMissing($pdo, 'users', 'telegram_pref_listings', 'TINYINT(1) NOT NULL DEFAULT 1');
                self::addColumnIfMissing($pdo, 'users', 'telegram_pref_kyc', 'TINYINT(1) NOT NULL DEFAULT 1');
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS `app_settings` (
                `setting_key` VARCHAR(100) PRIMARY KEY,
                `setting_value` TEXT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('Telegram schema warning: ' . $e->getMessage());
        }

        // ── Wallet & Top-Up System tables ─────────────────────────────────────
        try {
            if (self::tableExists($pdo, 'users')) {
                self::addColumnIfMissing($pdo, 'users', 'wallet_balance', 'DECIMAL(10,2) NOT NULL DEFAULT 0.00');
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS `wallet_topups` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `amount` DECIMAL(10,2) NOT NULL,
                `method` VARCHAR(50) NOT NULL DEFAULT 'nowpayments',
                `payment_id` VARCHAR(120) NULL,
                `pay_currency` VARCHAR(30) NULL,
                `pay_amount` VARCHAR(60) NULL,
                `pay_address` VARCHAR(255) NULL,
                `network` VARCHAR(50) NULL,
                `tx_reference` VARCHAR(255) NULL,
                `status` ENUM('pending','completed','rejected','expired') NOT NULL DEFAULT 'pending',
                `admin_note` TEXT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_wallet_topups_user` (`user_id`),
                INDEX `idx_wallet_topups_status` (`status`),
                INDEX `idx_wallet_topups_payment` (`payment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS `wallet_transactions` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `type` VARCHAR(40) NOT NULL,
                `direction` ENUM('credit','debit') NOT NULL,
                `amount` DECIMAL(10,2) NOT NULL,
                `balance_before` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                `balance_after` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                `reference_id` VARCHAR(120) NULL,
                `description` VARCHAR(255) NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_wallet_tx_user` (`user_id`),
                INDEX `idx_wallet_tx_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('Wallet schema warning: ' . $e->getMessage());
        }
    }

    public static function testConnection() {
        try {
            $pdo = self::getConnection();
            $stmt = $pdo->query('SELECT 1');
            return true;
        } catch (Exception $e) {
            error_log('Database test failed: ' . $e->getMessage());
            return false;
        }
    }
    
    public static function beginTransaction() {
        return self::getConnection()->beginTransaction();
    }
    
    public static function commit() {
        return self::getConnection()->commit();
    }
    
    public static function rollback() {
        return self::getConnection()->rollback();
    }
    
    public static function lastInsertId() {
        return self::getConnection()->lastInsertId();
    }
}
?>
