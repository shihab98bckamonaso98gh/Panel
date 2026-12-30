<?php
require_once __DIR__ . '/../../../api/config.php';
header('Content-Type: text/html; charset=UTF-8');
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'agent') {
    http_response_code(403);
    exit('<span class="text-error">Agent login required.</span>');
}

$db = Database::getInstance();
$uid = (int)$_SESSION['user_id'];
$rid = (int)($_POST['rid'] ?? 0);
$qty = (int)($_POST['qty'] ?? 0);
$term = trim((string)($_POST['payterm'] ?? ''));
$cols = ['1/1'=>'payout_1_1','7/1'=>'payout_7_1','7/7'=>'payout_7_7','30/45'=>'payout_30_45'];

if ($rid < 1 || $qty < 1 || $qty > 200 || !isset($cols[$term])) {
    http_response_code(400);
    exit('<span class="text-error">Invalid request. Quantity must be between 1 and 200.</span>');
}

$r = $db->query(
    "SELECT r.*, m.id request_manager_id
     FROM sms_ranges r
     JOIN users a ON a.id=? AND a.role='agent' AND a.status='active'
     JOIN users m ON m.id=a.parent_id AND m.role='manager' AND m.status='active'
     WHERE r.id=? AND r.status='active' LIMIT 1",
    [$uid, $rid]
)->fetch();
if (!$r) {
    http_response_code(404);
    exit('<span class="text-error">Range is unavailable.</span>');
}
if (array_key_exists('request_enabled', $r) && (int)$r['request_enabled'] !== 1) {
    http_response_code(403);
    exit('<span class="text-warning">Admin has disabled requests for this range.</span>');
}
if ($r[$cols[$term]] === null || $r[$cols[$term]] === '') {
    http_response_code(400);
    exit('<span class="text-error">That payment term is not available for this range.</span>');
}
if (!payTermEnabled($r, $term)) {
    http_response_code(403);
    exit('<span class="text-warning">Admin has turned off this payment term for this range.</span>');
}
if (empty($r['request_manager_id'])) {
    http_response_code(409);
    exit('<span class="text-error">Your Manager account is not available. Contact Admin.</span>');
}

$reqLimit = rangeRequestLimit($r);
if ($reqLimit !== null && agentRangeRequestCount($db, $uid, $rid) >= $reqLimit) {
    http_response_code(403);
    exit('<span class="text-warning">Request limit reached for this range. Contact your Manager or Admin for more.</span>');
}

$available = (int)$db->query(
    "SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available' AND is_test=0",
    [$rid]
)->fetch()['c'];
if ($qty > $available) {
    http_response_code(409);
    exit('<span class="text-error">Only '.number_format($available).' number(s) are currently available.</span>');
}

$payout = (float)$r[$cols[$term]];
$activityId = 0;
$allocatedIds = [];

try {
    $db->beginTransaction();

    $limitTableReady = $reqLimit !== null && dbTableExists($db, 'sms_range_agent_requests');
    if ($limitTableReady) {
        // Ensure a counter row exists, then lock it so concurrent requests can't both slip past the cap.
        $db->query(
            "INSERT INTO sms_range_agent_requests (range_id, agent_id, request_count) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE range_id = range_id",
            [$rid, $uid]
        );
        $counterRow = $db->query(
            "SELECT request_count FROM sms_range_agent_requests WHERE range_id=? AND agent_id=? FOR UPDATE",
            [$rid, $uid]
        )->fetch();
        $usedNow = (int)($counterRow['request_count'] ?? 0);
        if ($usedNow >= $reqLimit) {
            $db->rollBack();
            http_response_code(403);
            exit('<span class="text-warning">Request limit reached for this range ('.$usedNow.' of '.$reqLimit.'). Contact your Manager or Admin for more.</span>');
        }
    }

    $rows = $db->query(
        "SELECT id FROM sms_numbers
         WHERE range_id=? AND assigned_to IS NULL AND status='available' AND is_test=0
         ORDER BY id ASC LIMIT ".$qty." FOR UPDATE",
        [$rid]
    )->fetchAll();
    $allocatedIds = array_map('intval', array_column($rows, 'id'));

    if (count($allocatedIds) < $qty) {
        $db->rollBack();
        http_response_code(409);
        exit('<span class="text-warning">Only '.count($allocatedIds).' number(s) are currently available. Please try a lower quantity.</span>');
    }

    $ph = implode(',', array_fill(0, count($allocatedIds), '?'));
    $params = array_merge([$uid, $term, $payout], $allocatedIds);
    $st = $db->query(
        "UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned',pay_term=?,payout_rate=?
         WHERE id IN ($ph) AND assigned_to IS NULL AND status='available'",
        $params
    );
    if ((int)$st->rowCount() !== count($allocatedIds)) {
        $db->rollBack();
        http_response_code(409);
        exit('<span class="text-warning">Some numbers were just taken by another request. Please try again.</span>');
    }

    $db->query(
        "UPDATE sms_ranges SET available_numbers=(SELECT COUNT(*) FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available') WHERE id=?",
        [$rid, $rid]
    );

    $payload = json_encode([
        'targets' => [['id' => $uid, 'username' => $_SESSION['username'] ?? '', 'count' => count($allocatedIds)]],
        'range_ids' => [$rid],
        'range_names' => [$r['range_name']],
        'qty_each' => $qty,
        'pay_term' => $term,
        'payout' => $payout,
        'total' => count($allocatedIds),
        'number_ids' => $allocatedIds
    ], JSON_UNESCAPED_UNICODE);

    $db->query(
        "INSERT INTO user_activity (user_id,action,description,ip_address,user_agent) VALUES (?, 'bulk_allocate', ?, ?, ?)",
        [$uid, $payload, $_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null]
    );
    $activityId = (int)$db->lastInsertId();

    if ($limitTableReady) {
        $db->query(
            "UPDATE sms_range_agent_requests SET request_count = request_count + 1, last_requested_at = UTC_TIMESTAMP() WHERE range_id=? AND agent_id=?",
            [$rid, $uid]
        );
    }

    $db->commit();
} catch (Throwable $e) {
    if ($db->getConnection()->inTransaction()) $db->rollBack();
    error_log('RTX SMS auto request-allocate error: ' . $e->getMessage());
    http_response_code(500);
    exit('<span class="text-error">Request failed. Please try again.</span>');
}

createNotification((int)$r['request_manager_id'], 'Number Request Auto-Allocated', "Agent auto-received ".count($allocatedIds)." number(s) from global range: ".$r['range_name'], 'info');
logActivity($uid, 'number_request', "Auto-allocated ".count($allocatedIds)." number(s) from range ID $rid ($term)");

echo '<div class="request-success-block">'
   . '<div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h3>Numbers Added</h3></div>'
   . '<div class="modal-body">'
   . '<div class="alert alert-success"><strong>'.count($allocatedIds).' number(s) added successfully.</strong></div>'
   . '<a href="res/downloadbulk.php?id='.$activityId.'" class="btn btn-success" onclick="var f=document.createElement(\'iframe\');f.style.display=\'none\';f.src=this.href;document.body.appendChild(f);setTimeout(function(){f.remove();},60000);return false;">'
   . '<i class="icon-download"></i> Download Number</a>'
   . '</div>'
   . '<div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Close</button></div>'
   . '</div>';
