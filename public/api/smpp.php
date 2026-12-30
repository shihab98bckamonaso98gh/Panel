<?php
/**
 * RTX SMS - SMPP Webhook API
 * Receives incoming SMS from Jasmin SMPP Gateway
 * Processes CDR, calculates payouts, updates balances
 */

require_once __DIR__ . '/config.php';

$db = Database::getInstance();
$userId = null;
$role = null;

function requireAuth() {
    global $db, $userId, $role;
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name(SESSION_NAME);
        session_start();
    }
    if (!empty($_SESSION['logged_in']) && !empty($_SESSION['user_id'])) {
        $userId = (int)$_SESSION['user_id'];
        $role = (string)($_SESSION['role'] ?? 'client');
        return true;
    }
    $token = getAuthToken();
    if ($token) {
        $user = validateApiToken($token);
        if ($user) {
            $userId = (int)$user['id'];
            $role = (string)$user['role'];
            return true;
        }
    }
    jsonResponse(['error' => 'Unauthorized'], 401);
}

$action = $_GET['action'] ?? $_POST['action'] ?? 'receive';

// For receive action, only accept POST requests
if ($action === 'receive' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed. Use POST for receive action'], 405);
}

// Verify API key for receive action (Jasmin will call this with API key)
if ($action === 'receive') {
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? '';
    $validApiKey = (string)(getenv('SMPP_WEBHOOK_KEY') ?: '');

    if ($validApiKey === '') {
        jsonResponse(['error' => 'SMPP webhook is not configured'], 503);
    }
    if (!hash_equals($validApiKey, (string)$apiKey)) {
        jsonResponse(['error' => 'Invalid API key'], 401);
    }
}

// Get JSON input
$input = getJsonInput();
if (empty($input)) {
    $input = array_merge($_GET, $_POST);
}

switch ($action) {
    case 'receive':
        receiveSms($input);
        break;
    case 'status':
        // Connection details are Admin-only after SMPP Config was moved to Admin Panel.
        requireAuth();
        if ($role !== 'admin') jsonResponse(['error' => 'Admin access required'], 403);
        getSmppStatus();
        break;
    case 'stats':
        // Require authentication for stats
        requireAuth();
        getSmppStats();
        break;
    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}

/**
 * Receive incoming SMS from Jasmin
 */
function receiveSms($data) {
    global $db;
    
    // Extract SMS details from Jasmin webhook
    $messageId = sanitize($data['message_id'] ?? uniqid('sms_', true));
    $sourceAddr = sanitize($data['source_addr'] ?? $data['from'] ?? '');
    $destAddr = sanitize($data['destination_addr'] ?? $data['to'] ?? '');
    $shortMessage = sanitize($data['short_message'] ?? $data['message'] ?? '');
    $submitDate = $data['submit_date'] ?? $data['timestamp'] ?? date('Y-m-d H:i:s');
    $connectorId = sanitize($data['connector_id'] ?? '');
    
    if (empty($sourceAddr) || empty($destAddr)) {
        jsonResponse(['error' => 'Missing source or destination'], 400);
    }
    
    // Log raw SMPP CDR
    $db->query(
        "INSERT INTO smpp_cdr (message_id, source_addr, destination_addr, short_message, message_status, submit_date, connector_id)
         VALUES (?, ?, ?, ?, 'delivered', ?, ?)",
        [$messageId, $sourceAddr, $destAddr, $shortMessage, $submitDate, $connectorId]
    );
    $smppCdrId = $db->lastInsertId();
    
    // Find the number and its owner
    $stmt = $db->query(
        "SELECT n.*, r.id as range_id, r.range_name, r.currency,
                r.payout_1_1, r.payout_7_1, r.payout_7_7, r.payout_30_45,
                n.pay_term, n.payout_rate
         FROM sms_numbers n
         JOIN sms_ranges r ON n.range_id = r.id
         WHERE n.number = ? AND n.status = 'assigned'",
        [$destAddr]
    );
    $number = $stmt->fetch();
    
    if (!$number) {
        // Number not found or not assigned - log but don't error
        logActivity(null, 'sms_unknown_number', "SMS received for unknown/unassigned number: $destAddr");
        jsonResponse([
            'success' => true,
            'message' => 'SMS logged but number not assigned',
            'smpp_cdr_id' => $smppCdrId
        ]);
    }
    
    // Resolve the assigned user hierarchy.
    $assignedUserId = (int)$number['assigned_to'];
    $stmt = $db->query("SELECT id, username, parent_id, role FROM users WHERE id = ?", [$assignedUserId]);
    $assignedUser = $stmt->fetch();
    if (!$assignedUser) {
        jsonResponse(['error' => 'Assigned user not found'], 404);
    }

    $agentId = null;
    if ($assignedUser['role'] === 'client' && !empty($assignedUser['parent_id'])) {
        $agent = $db->query("SELECT id, username, role FROM users WHERE id = ? AND role='agent'", [(int)$assignedUser['parent_id']])->fetch();
        $agentId = $agent ? (int)$agent['id'] : null;
    }
    $managerId = resolveManagerIdForUser($assignedUserId);

    // Assigned number payout follows the selected payment term.
    $payTerm = $number['pay_term'] ?: '1/1';
    $payoutColumn = [
        '1/1' => 'payout_1_1',
        '7/1' => 'payout_7_1',
        '7/7' => 'payout_7_7',
        '30/45' => 'payout_30_45'
    ][$payTerm] ?? 'payout_1_1';
    $assignedPayout = (float)($number['payout_rate'] ?: ($number[$payoutColumn] ?? $number['payout_1_1'] ?? 0));

    // Preserve the existing override model without inventing extra UI settings.
    $agentPayout = $agentId ? ($assignedPayout * 0.10) : 0.0;
    $managerPayout = $managerId ? ($assignedPayout * 0.05) : 0.0;

    // Main CDR uses the columns defined by database/schema.sql.
    $db->query(
        "INSERT INTO sms_cdr
         (date_time, range_id, number, cli, user_id, sms_count, sms_type, currency,
          my_payout, user_payout, agent_payout, profit, smpp_message_id, smpp_status,
          connector_id, processed_at)
         VALUES (?, ?, ?, ?, ?, 1, 'general', ?, ?, ?, ?, 0, ?, 'delivered', ?, NOW())",
        [
            $submitDate,
            $number['range_id'],
            $destAddr,
            $sourceAddr,
            $assignedUserId,
            $number['currency'],
            $managerPayout,
            $assignedPayout,
            $agentPayout,
            $messageId,
            $connectorId
        ]
    );
    $cdrId = $db->lastInsertId();

    // Update SMPP CDR with link
    $db->query("UPDATE smpp_cdr SET cdr_id = ? WHERE id = ?", [$cdrId, $smppCdrId]);
    
    // Update balances
    $db->beginTransaction();
    
    try {
        // Update client balance
        $db->query(
            "INSERT INTO user_balances (user_id, currency, balance) 
             VALUES (?, ?, ?) 
             ON DUPLICATE KEY UPDATE balance = balance + ?",
            [$assignedUserId, $number['currency'], $assignedPayout, $assignedPayout]
        );
        
        // Update agent balance
        if ($agentId && $agentPayout > 0) {
            $db->query(
                "INSERT INTO user_balances (user_id, currency, balance) 
                 VALUES (?, ?, ?) 
                 ON DUPLICATE KEY UPDATE balance = balance + ?",
                [$agentId, $number['currency'], $agentPayout, $agentPayout]
            );
        }
        
        // Update manager balance
        if ($managerPayout > 0 && $managerId) {
            $db->query(
                "INSERT INTO user_balances (user_id, currency, balance) 
                 VALUES (?, ?, ?) 
                 ON DUPLICATE KEY UPDATE balance = balance + ?",
                [$managerId, $number['currency'], $managerPayout, $managerPayout]
            );
        }
        
        // Update SMPP config stats
        $db->query(
            "UPDATE smpp_config SET total_received = total_received + 1, last_received_at = NOW() WHERE status = 'active'"
        );
        
        $db->commit();
        
    } catch (Exception $e) {
        $db->rollBack();
        logActivity(null, 'smpp_balance_error', "Failed to update balances for SMS $messageId: " . $e->getMessage());
        jsonResponse(['error' => 'Failed to update balances'], 500);
    }
    
    // Log activity
    logActivity($assignedUserId, 'sms_received', "SMS received on {$number['range_name']}: $destAddr from $sourceAddr");
    
    // Create notifications
    createNotification($assignedUserId, 'SMS Received', "New SMS on $destAddr from $sourceAddr", 'info');
    
    if ($agentId) {
        createNotification($agentId, 'Client SMS', "Client received SMS on $destAddr", 'info');
    }
    
    // Return success
    jsonResponse([
        'success' => true,
        'message' => 'SMS processed successfully',
        'data' => [
            'cdr_id' => $cdrId,
            'smpp_cdr_id' => $smppCdrId,
            'number' => $destAddr,
            'range' => $number['range_name'],
            'client_id' => $assignedUserId,
            'agent_id' => $agentId,
            'manager_id' => $managerId,
            'payouts' => [
                'client' => $assignedPayout,
                'agent' => $agentPayout,
                'manager' => $managerPayout,
                'currency' => $number['currency']
            ]
        ]
    ]);
}

/**
 * Get SMPP server status
 */
function getSmppStatus() {
    global $db;
    
    // Check if Jasmin is running
    $jasminRunning = false;
    if (function_exists('exec')) {
        $pid = @exec('pgrep -f jasmind');
        if ($pid) $jasminRunning = true;
    }
    
    // SMPP tables are installed by database/migrations/smpp_tables.sql.
    // Status remains usable before that optional migration is installed.
    $config = null;
    $hourlyCount = 0;
    $dailyCount = 0;
    try {
        $stmt = $db->query("SELECT * FROM smpp_config WHERE status = 'active' LIMIT 1");
        $config = $stmt->fetch();

        $stmt = $db->query("SELECT COUNT(*) as count FROM smpp_cdr WHERE submit_date >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)");
        $hourlyCount = (int)$stmt->fetch()['count'];

        $stmt = $db->query("SELECT COUNT(*) as count FROM smpp_cdr WHERE submit_date >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)");
        $dailyCount = (int)$stmt->fetch()['count'];
    } catch (Throwable $e) {
        // Optional SMPP migration/config not installed yet.
    }
    
    jsonResponse([
        'success' => true,
        'status' => [
            'jasmin_running' => $jasminRunning,
            'smpp_port' => 2775,
            'config' => $config ? [
                'name' => $config['config_name'],
                'host' => $config['inbound_host'],
                'port' => $config['inbound_port'],
                'system_id' => $config['inbound_system_id'],
                'total_received' => (int)$config['total_received'],
                'last_received' => $config['last_received_at']
            ] : null,
            'stats' => [
                'hourly' => $hourlyCount,
                'daily' => $dailyCount
            ]
        ]
    ]);
}

/**
 * Get SMPP statistics for dashboard
 */
function getSmppStats() {
    global $db, $userId, $role;
    
    $today = date('Y-m-d');
    $thisMonth = date('Y-m');
    
    $stats = [];

    try {
    if ($role === 'manager') {
        // Manager sees all
        $stmt = $db->query("SELECT COUNT(*) as count FROM smpp_cdr WHERE DATE(submit_date) = ?", [$today]);
        $stats['today'] = (int)$stmt->fetch()['count'];
        
        $stmt = $db->query("SELECT COUNT(*) as count FROM smpp_cdr WHERE DATE_FORMAT(submit_date, '%Y-%m') = ?", [$thisMonth]);
        $stats['month'] = (int)$stmt->fetch()['count'];
        
        // By range
        $stmt = $db->query(
            "SELECT r.range_name, COUNT(*) as count
             FROM smpp_cdr s
             JOIN sms_cdr c ON s.cdr_id = c.id
             JOIN sms_ranges r ON c.range_id = r.id
             WHERE DATE_FORMAT(s.submit_date, '%Y-%m') = ?
             GROUP BY r.id
             ORDER BY count DESC
             LIMIT 5",
            [$thisMonth]
        );
        $stats['by_range'] = $stmt->fetchAll();
        
    } elseif ($role === 'agent') {
        // Agent sees their numbers + clients
        $stmt = $db->query(
            "SELECT COUNT(*) as count FROM smpp_cdr s
             JOIN sms_cdr c ON s.cdr_id = c.id
             WHERE DATE(s.submit_date) = ?
             AND (c.user_id = ? OR c.user_id IN (SELECT id FROM users WHERE parent_id = ?))",
            [$today, $userId, $userId]
        );
        $stats['today'] = (int)$stmt->fetch()['count'];
        
    } else {
        // Client sees only their numbers
        $stmt = $db->query(
            "SELECT COUNT(*) as count FROM smpp_cdr s
             JOIN sms_cdr c ON s.cdr_id = c.id
             WHERE DATE(s.submit_date) = ? AND c.user_id = ?",
            [$today, $userId]
        );
        $stats['today'] = (int)$stmt->fetch()['count'];
    }
    } catch (Throwable $e) {
        $stats = ['today' => 0, 'month' => 0, 'by_range' => []];
    }
    
    jsonResponse(['success' => true, 'stats' => $stats]);
}
