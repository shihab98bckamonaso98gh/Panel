<?php
require_once __DIR__ . '/../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['manager','agent'], true)) {
    http_response_code(403);
    exit('Login required');
}

$db = Database::getInstance();
$uid = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];
$back = $role === 'manager' ? '/ints/manager/SMSBulkAllocations.html' : '/ints/agent/SMSBulkAllocations.html';

function bulk_back($message, $ok=true) {
    global $back;
    if ($ok) {
        $url = $back . (str_contains($back, '?') ? '&' : '?') . 'allocated=' . rawurlencode($message);
        header('Location: ' . $url, true, 302);
        exit;
    }
    $msg = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $url = json_encode($back);
    echo '<script>alert('.$msg.');window.location.href='.$url.';</script>';
    exit;
}

$ranges = $_POST['range'] ?? [];
$targets = $_POST['client'] ?? [];
if (!is_array($ranges)) $ranges = [$ranges];
if (!is_array($targets)) $targets = [$targets];
$ranges = array_values(array_unique(array_filter(array_map('intval', $ranges))));
$targets = array_values(array_unique(array_filter(array_map('intval', $targets))));
$qty = (int)($_POST['qty'] ?? 0);
$payTerm = trim((string)($_POST['payterm'] ?? ''));
$payout = (float)($_POST['payout'] ?? 0);

if (!$ranges) bulk_back('Please select at least one Range.', false);
if (!$targets) bulk_back('Please select at least one '.($role==='manager'?'Agent':'Client').'.', false);
if ($qty < 1 || $qty > 100000) bulk_back('Quantity must be between 1 and 100000.', false);
if (!in_array($payTerm, ['1/1','7/1','7/7','30/45'], true)) bulk_back('Please select a valid payment term.', false);
if ($payout < 0) bulk_back('Payout cannot be negative.', false);

$targetRole = $role === 'manager' ? 'agent' : 'client';
$validTargets = [];
foreach ($targets as $targetId) {
    $u = $db->query(
        "SELECT id,username FROM users WHERE id=? AND parent_id=? AND role=? AND status='active' LIMIT 1",
        [$targetId,$uid,$targetRole]
    )->fetch();
    if ($u) $validTargets[(int)$u['id']] = $u['username'];
}
if (!$validTargets) bulk_back('No valid target account was selected.', false);

$validRanges = [];
foreach ($ranges as $rangeId) {
    if ($role === 'manager') {
        $r = $db->query("SELECT * FROM sms_ranges WHERE id=? AND status='active' LIMIT 1", [$rangeId])->fetch();
        if ($r && !payTermEnabled($r, $payTerm)) {
            bulk_back('Admin has turned off the '.$payTerm.' payment term for range "'.$r['range_name'].'". Choose a different term or range.', false);
        }
    } else {
        $r = $db->query(
            "SELECT r.id,r.range_name FROM sms_ranges r WHERE r.id=? AND EXISTS(SELECT 1 FROM sms_numbers n WHERE n.range_id=r.id AND n.assigned_to=?) LIMIT 1",
            [$rangeId,$uid]
        )->fetch();
    }
    if ($r) $validRanges[(int)$r['id']] = $r['range_name'];
}
if (!$validRanges) bulk_back('No selected Range contains numbers you can allocate.', false);

$allNumberIds = [];
$totalAllocated = 0;
$allocations = [];

try {
    $db->beginTransaction();

    foreach ($validTargets as $targetId => $username) {
        $targetCount = 0;
        foreach ($validRanges as $rangeId => $rangeName) {
            if ($role === 'manager') {
                $rows = $db->query(
                    "SELECT n.id FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id
                     WHERE n.range_id=? AND r.status='active' AND n.assigned_to IS NULL
                       AND n.status='available' AND n.is_test=0
                     ORDER BY n.id ASC LIMIT ".$qty." FOR UPDATE",
                    [$rangeId]
                )->fetchAll();
            } else {
                $rows = $db->query(
                    "SELECT id FROM sms_numbers
                     WHERE range_id=? AND assigned_to=? AND status='assigned' AND is_test=0
                     ORDER BY id ASC LIMIT ".$qty,
                    [$rangeId,$uid]
                )->fetchAll();
            }

            $ids = array_map('intval', array_column($rows, 'id'));
            if (!$ids) continue;
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $params = [$targetId,$payTerm,$payout];
            foreach ($ids as $id) $params[] = $id;

            if ($role === 'manager') {
                $st = $db->query(
                    "UPDATE sms_numbers
                     SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned',pay_term=?,payout_rate=?
                     WHERE id IN ($ph) AND assigned_to IS NULL AND status='available'",
                    $params
                );
                if ((int)$st->rowCount() !== count($ids)) {
                    throw new RuntimeException('Some global-pool numbers were taken by another Manager. Refresh and try again.');
                }
            } else {
                $params[] = $uid;
                $db->query(
                    "UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned',pay_term=?,payout_rate=?
                     WHERE id IN ($ph) AND assigned_to=?",
                    $params
                );
            }

            $allNumberIds = array_merge($allNumberIds, $ids);
            $targetCount += count($ids);
            $totalAllocated += count($ids);
        }
        if ($targetCount) $allocations[] = ['id'=>$targetId,'username'=>$username,'count'=>$targetCount];
    }

    if (!$totalAllocated) {
        $db->rollBack();
        bulk_back('No available numbers were found for the selected Range(s).', false);
    }

    if ($role === 'manager') {
        foreach (array_keys($validRanges) as $rangeId) {
            $db->query(
                "UPDATE sms_ranges SET available_numbers=(SELECT COUNT(*) FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available') WHERE id=?",
                [$rangeId,$rangeId]
            );
        }
    }

    $payload = json_encode([
        'targets'=>$allocations,
        'range_ids'=>array_keys($validRanges),
        'range_names'=>array_values($validRanges),
        'qty_each'=>$qty,
        'pay_term'=>$payTerm,
        'payout'=>$payout,
        'total'=>$totalAllocated,
        'number_ids'=>$allNumberIds
    ], JSON_UNESCAPED_UNICODE);

    $db->query(
        "INSERT INTO user_activity (user_id,action,description,ip_address,user_agent) VALUES (?, 'bulk_allocate', ?, ?, ?)",
        [$uid,$payload,$_SERVER['REMOTE_ADDR']??null,$_SERVER['HTTP_USER_AGENT']??null]
    );

    $db->commit();
    bulk_back($totalAllocated.' number(s) allocated successfully.');
} catch (Throwable $e) {
    if ($db->getConnection()->inTransaction()) $db->rollBack();
    error_log('RTX SMS bulk allocation error: '.$e->getMessage());
    bulk_back(APP_DEBUG ? $e->getMessage() : 'Bulk allocation failed. Please try again.', false);
}
