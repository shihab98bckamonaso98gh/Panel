<?php
/**
 * Create, promote or reset an RTX SMS Admin account from the command line.
 * Usage: php scripts/create-admin.php <username> <password> [email]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../public/api/config.php';

$username = trim($argv[1] ?? '');
$password = (string)($argv[2] ?? '');
$email = trim($argv[3] ?? '');

if (!preg_match('/^[A-Za-z0-9_.-]{3,100}$/', $username) || strlen($password) < 8) {
    fwrite(STDERR, "Usage: php scripts/create-admin.php <username> <password-min-8-chars> [email]\n");
    exit(1);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email.\n");
    exit(1);
}

try {
    $db = Database::getInstance();

    // Self-heal older databases that did not yet allow the Admin role.
    $db->query("ALTER TABLE users MODIFY COLUMN role ENUM('admin','manager','agent','client','test') NOT NULL DEFAULT 'client'");

    $existing = $db->query("SELECT id FROM users WHERE username=? LIMIT 1", [$username])->fetch();
    if ($existing) {
        $id = (int)$existing['id'];
        $db->query(
            "UPDATE users SET password=?,email=?,role='admin',parent_id=NULL,status='active' WHERE id=?",
            [generateHash($password), $email ?: null, $id]
        );
        $message = "Promoted/reset existing account '$username' to Admin (ID $id).";
    } else {
        $db->query(
            "INSERT INTO users (username,password,email,role,parent_id,status,api_token) VALUES (?,?,?,'admin',NULL,'active',?)",
            [$username, generateHash($password), $email ?: null, generateToken()]
        );
        $id = (int)$db->lastInsertId();
        $message = "Created Admin '$username' (ID $id).";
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

    // Preserve the intended hierarchy for legacy root Managers.
    $db->query("UPDATE users SET parent_id=? WHERE role='manager' AND parent_id IS NULL AND id<>?", [$id, $id]);

    echo $message . "\n";
    echo "Admin login: /adminlogin\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Admin setup failed: " . $e->getMessage() . "\n");
    exit(1);
}
