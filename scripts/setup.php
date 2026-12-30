<?php
/**
 * RTX SMS one-command database upgrade + default Admin bootstrap.
 *
 * Usage:
 *   php scripts/setup.php
 *   php scripts/setup.php <admin-username> <admin-password> [admin-email]
 *
 * Defaults:
 *   username: admin
 *   password: RTXAdmin@2026!
 *   email:    admin@rtxsms.local
 *
 * This script is idempotent. Re-running it upgrades missing Admin/SMPP schema
 * pieces and resets the selected Admin account to the supplied credentials.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../public/api/config.php';

$username = trim($argv[1] ?? 'admin');
$password = (string)($argv[2] ?? 'RTXAdmin@2026!');
$email    = trim($argv[3] ?? 'admin@rtxsms.local');

if (!preg_match('/^[A-Za-z0-9_.-]{3,100}$/', $username)) {
    fwrite(STDERR, "Invalid Admin username. Use 3-100 letters, numbers, dot, dash or underscore.\n");
    exit(1);
}
if (strlen($password) < 10) {
    fwrite(STDERR, "Admin password must be at least 10 characters.\n");
    exit(1);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid Admin email.\n");
    exit(1);
}

$db = Database::getInstance();
$pdo = $db->getConnection();

function setupColumnExists(Database $db, string $table, string $column): bool {
    $r = $db->query(
        "SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?",
        [$table, $column]
    )->fetch();
    return (int)($r['c'] ?? 0) > 0;
}
function setupIndexExists(Database $db, string $table, string $index): bool {
    $r = $db->query(
        "SELECT COUNT(*) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?",
        [$table, $index]
    )->fetch();
    return (int)($r['c'] ?? 0) > 0;
}
function setupTableExists(Database $db, string $table): bool {
    $r = $db->query(
        "SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?",
        [$table]
    )->fetch();
    return (int)($r['c'] ?? 0) > 0;
}

try {
    if (!setupTableExists($db, 'users')) {
        throw new RuntimeException("The users table does not exist. For a fresh database import database/schema.sql first, then run this script again.");
    }

    // Top-level Admin role.
    $db->query("ALTER TABLE users MODIFY COLUMN role ENUM('admin','manager','agent','client','test') NOT NULL DEFAULT 'client'");

    // Extended Manager/Agent profile fields used by the Admin create-account form.
    if (setupTableExists($db, 'user_profiles') && !setupColumnExists($db, 'user_profiles', 'skype_id')) {
        $db->query("ALTER TABLE user_profiles ADD COLUMN skype_id VARCHAR(100) DEFAULT NULL AFTER company");
    }
    if (setupTableExists($db, 'user_profiles') && !setupColumnExists($db, 'user_profiles', 'country')) {
        $db->query("ALTER TABLE user_profiles ADD COLUMN country VARCHAR(120) DEFAULT NULL AFTER skype_id");
    }

    // Admin can independently enable/disable Agent number requests per range.
    if (setupTableExists($db, 'sms_ranges') && !setupColumnExists($db, 'sms_ranges', 'request_enabled')) {
        $db->query("ALTER TABLE sms_ranges ADD COLUMN request_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER status");
    }

    // Admin can cap how many separate request submissions one Agent may make for a range.
    // NULL/0 = unlimited, so existing ranges are unaffected until Admin sets a limit.
    if (setupTableExists($db, 'sms_ranges') && !setupColumnExists($db, 'sms_ranges', 'max_requests_per_agent')) {
        $db->query("ALTER TABLE sms_ranges ADD COLUMN max_requests_per_agent INT UNSIGNED DEFAULT NULL AFTER request_enabled");
    }
    if (!setupTableExists($db, 'sms_range_agent_requests')) {
        $db->query("CREATE TABLE sms_range_agent_requests (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          range_id INT UNSIGNED NOT NULL,
          agent_id INT UNSIGNED NOT NULL,
          request_count INT UNSIGNED NOT NULL DEFAULT 0,
          last_requested_at DATETIME DEFAULT NULL,
          created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
          updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uk_range_agent (range_id, agent_id),
          KEY idx_agent (agent_id),
          CONSTRAINT fk_rar_range FOREIGN KEY (range_id) REFERENCES sms_ranges(id) ON DELETE CASCADE,
          CONSTRAINT fk_rar_agent FOREIGN KEY (agent_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // OTP event metadata used by the Admin statistics page.
    if (setupTableExists($db, 'sms_cdr') && !setupColumnExists($db, 'sms_cdr', 'otp_detected')) {
        $db->query("ALTER TABLE sms_cdr ADD COLUMN otp_detected TINYINT(1) NOT NULL DEFAULT 0 AFTER sms_type");
    }
    if (setupTableExists($db, 'sms_cdr') && !setupIndexExists($db, 'sms_cdr', 'idx_otp_detected')) {
        $db->query("ALTER TABLE sms_cdr ADD INDEX idx_otp_detected (otp_detected)");
    }

    // Global Admin settings.
    $db->query("CREATE TABLE IF NOT EXISTS system_settings (
      setting_key VARCHAR(100) NOT NULL,
      setting_value TEXT DEFAULT NULL,
      setting_type ENUM('string','number','boolean') NOT NULL DEFAULT 'string',
      updated_by INT UNSIGNED DEFAULT NULL,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (setting_key),
      KEY idx_settings_updated_by (updated_by),
      CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $settings = [
        ['site_name','RTX SMS','string'],
        ['minimum_withdrawal_usd','10','number'],
        ['minimum_withdrawal_eur','10','number'],
        ['minimum_withdrawal_gbp','10','number'],
        ['payment_requests_enabled','1','boolean'],
        ['maintenance_mode','0','boolean'],
        ['default_page_size','25','number'],
        ['support_note','','string'],
    ];
    foreach ($settings as $row) {
        $db->query(
            "INSERT INTO system_settings (setting_key,setting_value,setting_type) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_key=VALUES(setting_key)",
            $row
        );
    }

    // Admin-owned SMPP configuration used by the Admin panel.
    $db->query("CREATE TABLE IF NOT EXISTS smpp_config (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      config_name VARCHAR(50) NOT NULL DEFAULT 'primary',
      inbound_host VARCHAR(100) NOT NULL DEFAULT '0.0.0.0',
      inbound_port INT UNSIGNED NOT NULL DEFAULT 2775,
      inbound_system_id VARCHAR(50) NOT NULL,
      inbound_password VARCHAR(255) NOT NULL,
      status ENUM('active','inactive','maintenance') NOT NULL DEFAULT 'inactive',
      total_received BIGINT UNSIGNED NOT NULL DEFAULT 0,
      last_received_at DATETIME DEFAULT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      created_by INT UNSIGNED DEFAULT NULL,
      PRIMARY KEY (id),
      KEY idx_smpp_config_status (status),
      KEY idx_smpp_config_created_by (created_by),
      CONSTRAINT fk_smpp_config_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if (setupTableExists($db, 'sms_cdr')) {
        $db->query("CREATE TABLE IF NOT EXISTS smpp_cdr (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          message_id VARCHAR(100) NOT NULL,
          source_addr VARCHAR(50) NOT NULL,
          destination_addr VARCHAR(50) NOT NULL,
          short_message TEXT,
          message_status ENUM('delivered','failed','pending') NOT NULL DEFAULT 'delivered',
          submit_date DATETIME NOT NULL,
          done_date DATETIME DEFAULT NULL,
          cdr_id BIGINT UNSIGNED DEFAULT NULL,
          connector_id VARCHAR(50) DEFAULT NULL,
          route_id VARCHAR(50) DEFAULT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          KEY idx_smpp_cdr_destination (destination_addr),
          KEY idx_smpp_cdr_source (source_addr),
          KEY idx_smpp_cdr_submit_date (submit_date),
          KEY idx_smpp_cdr_message_id (message_id),
          KEY idx_smpp_cdr_cdr_id (cdr_id),
          CONSTRAINT fk_smpp_cdr_main FOREIGN KEY (cdr_id) REFERENCES sms_cdr(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    $db->query("CREATE TABLE IF NOT EXISTS smpp_users (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      username VARCHAR(50) NOT NULL,
      password_hash VARCHAR(255) NOT NULL,
      supplier_name VARCHAR(100) DEFAULT NULL,
      supplier_contact VARCHAR(100) DEFAULT NULL,
      bind_type ENUM('TX','RX','TR') NOT NULL DEFAULT 'TR',
      max_connections INT UNSIGNED NOT NULL DEFAULT 10,
      allowed_ranges TEXT DEFAULT NULL,
      status ENUM('active','suspended','disabled') NOT NULL DEFAULT 'active',
      total_messages BIGINT UNSIGNED NOT NULL DEFAULT 0,
      last_connected_at DATETIME DEFAULT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      created_by INT UNSIGNED DEFAULT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY uk_smpp_users_username (username),
      KEY idx_smpp_users_created_by (created_by),
      CONSTRAINT fk_smpp_users_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->beginTransaction();
    try {
        $existing = $db->query("SELECT id FROM users WHERE username=? LIMIT 1", [$username])->fetch();
        if ($existing) {
            $id = (int)$existing['id'];
            $db->query(
                "UPDATE users SET password=?,email=?,role='admin',parent_id=NULL,status='active' WHERE id=?",
                [generateHash($password), $email ?: null, $id]
            );
            $mode = 'updated/promoted';
        } else {
            $db->query(
                "INSERT INTO users (username,password,email,role,parent_id,status,api_token) VALUES (?,?,?,'admin',NULL,'active',?)",
                [$username, generateHash($password), $email ?: null, generateToken()]
            );
            $id = (int)$db->lastInsertId();
            $mode = 'created';
        }

        $db->query(
            "INSERT INTO user_profiles (user_id,full_name,timezone) VALUES (?,?,'UTC') ON DUPLICATE KEY UPDATE full_name=VALUES(full_name)",
            [$id, 'System Administrator']
        );
        foreach (['USD','EUR','GBP'] as $currency) {
            $db->query(
                "INSERT INTO user_balances (user_id,currency,balance) VALUES (?,?,0) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)",
                [$id, $currency]
            );
        }
        // Bring legacy root Managers under the Admin hierarchy without changing Agents/Clients.
        $db->query("UPDATE users SET parent_id=? WHERE role='manager' AND parent_id IS NULL AND id<>?", [$id, $id]);

        // Ranges are global inventory. Keep the legacy NOT NULL manager_id/FK
        // for compatibility, but make the Admin the technical owner so every
        // Manager can see the same Admin-created range pool.
        if (setupTableExists($db, 'sms_ranges')) {
            $db->query("UPDATE sms_ranges SET manager_id=? WHERE manager_id<>?", [$id, $id]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $managerCount = (int)$db->query("SELECT COUNT(*) c FROM users WHERE role='manager'")->fetch()['c'];
    $agentCount = (int)$db->query("SELECT COUNT(*) c FROM users WHERE role='agent'")->fetch()['c'];
    $clientCount = (int)$db->query("SELECT COUNT(*) c FROM users WHERE role='client'")->fetch()['c'];

    echo "\nRTX SMS setup completed successfully.\n";
    echo "Admin account $mode (ID $id).\n";
    echo "Detected accounts: Managers $managerCount | Agents $agentCount | Clients $clientCount\n";
    if (setupTableExists($db, 'sms_ranges')) {
        $rangeCount=(int)$db->query("SELECT COUNT(*) c FROM sms_ranges")->fetch()['c'];
        echo "Global ranges: $rangeCount (Admin-owned; visible to every Manager)\n";
    }
    echo "Admin login: /adminlogin\n";
    echo "Username: $username\n";
    echo "Password: $password\n";
    echo "\nRun this diagnostic any time Admin totals look wrong:\n";
    echo "php scripts/admin-doctor.php\n";
    echo "\nChange the default password after the first login by running:\n";
    echo "php scripts/create-admin.php $username 'YOUR_NEW_STRONG_PASSWORD' " . ($email ?: 'admin@example.com') . "\n\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Setup failed: " . $e->getMessage() . "\n");
    exit(1);
}
