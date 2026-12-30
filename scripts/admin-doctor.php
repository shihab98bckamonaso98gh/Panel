<?php
/**
 * RTX SMS Admin diagnostic (read-only).
 * Usage: php scripts/admin-doctor.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../public/api/config.php';

$db = Database::getInstance();

function doctorTable(Database $db, string $table): bool {
    $r = $db->query(
        "SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?",
        [$table]
    )->fetch();
    return (int)($r['c'] ?? 0) > 0;
}
function doctorColumn(Database $db, string $table, string $column): bool {
    $r = $db->query(
        "SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?",
        [$table,$column]
    )->fetch();
    return (int)($r['c'] ?? 0) > 0;
}

try {
    echo "RTX SMS Admin Doctor\n";
    echo "====================\n";
    echo "Database: ".DB_NAME." @ ".DB_HOST.":".DB_PORT."\n\n";

    $requiredTables = [
        'users','user_profiles','user_balances','sms_ranges','sms_numbers','sms_cdr',
        'payment_requests','news','notifications','user_activity','system_settings','smpp_config'
    ];

    $ok = true;
    foreach ($requiredTables as $table) {
        $exists = doctorTable($db,$table);
        echo str_pad($table, 22).($exists ? "OK" : "MISSING")."\n";
        if (!$exists) $ok = false;
    }

    echo "\nRequired columns\n";
    $columns = [
        ['users','role'],
        ['users','parent_id'],
        ['sms_ranges','manager_id'],
        ['sms_ranges','request_enabled'],
        ['user_profiles','skype_id'],
        ['user_profiles','country'],
        ['sms_numbers','assigned_to'],
        ['sms_numbers','pay_term'],
        ['sms_numbers','payout_rate'],
        ['sms_cdr','otp_detected'],
        ['sms_cdr','smpp_status'],
    ];
    foreach ($columns as [$table,$column]) {
        $exists = doctorTable($db,$table) && doctorColumn($db,$table,$column);
        echo str_pad($table.'.'.$column, 32).($exists ? "OK" : "MISSING")."\n";
        if (!$exists) $ok = false;
    }

    echo "\nAccount totals\n";
    foreach (['admin','manager','agent','client','test'] as $role) {
        $c = (int)$db->query("SELECT COUNT(*) c FROM users WHERE role=?",[$role])->fetch()['c'];
        echo str_pad(ucfirst($role), 12).$c."\n";
    }

    if (doctorTable($db,'sms_numbers')) {
        $c=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers")->fetch()['c'];
        echo str_pad('Numbers', 12).$c."\n";
    }
    if (doctorTable($db,'sms_ranges')) {
        $c=(int)$db->query("SELECT COUNT(*) c FROM sms_ranges")->fetch()['c'];
        echo str_pad('Ranges', 12).$c."\n";
        $legacy=(int)$db->query("SELECT COUNT(*) c FROM sms_ranges r LEFT JOIN users u ON u.id=r.manager_id WHERE COALESCE(u.role,'')<>'admin'")->fetch()['c'];
        echo str_pad('Legacy-owned ranges', 22).$legacy.($legacy===0 ? " OK" : " (run setup.php)")."\n";
        if($legacy!==0) $ok=false;
    }

    echo "\nResult: ".($ok ? "ADMIN SCHEMA READY" : "SETUP REQUIRED")."\n";
    if (!$ok) echo "Run: php scripts/setup.php\n";
    exit($ok ? 0 : 2);
} catch (Throwable $e) {
    fwrite(STDERR, "Doctor failed: ".$e->getMessage()."\n");
    exit(1);
}
