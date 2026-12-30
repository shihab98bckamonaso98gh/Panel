<?php

require_once __DIR__ . '/../../../api/config.php';
require_once __DIR__ . '/../../response-ui.php';

session_name(SESSION_NAME);
session_start();

function backWithMessage($message) {
    if (rtx_is_ajax_request()) {
        echo json_encode(['success' => false, 'message' => $message]);
    } else {
        rtx_action_page(false, (string)$message, 'Agent Add Failed', 'Agents', '/ints/manager/Agents.html');
    }
    exit;
}

if (
    empty($_SESSION['logged_in']) ||
    ($_SESSION['role'] ?? '') !== 'manager'
) {
    backWithMessage('Manager login required');
}

$username = trim($_POST['username'] ?? '');
$password = $_POST['password'] ?? '';
$email    = trim($_POST['email'] ?? '');

$fullName = trim($_POST['name'] ?? '');
$phone    = trim($_POST['contact'] ?? '');
$company  = trim($_POST['cname'] ?? '');
$address  = trim($_POST['address'] ?? '');

$rangeId  = (int)($_POST['range'] ?? 0);
$qty      = (int)($_POST['qty'] ?? 0);

if ($rangeId > 0 && $qty > 100000) {
    backWithMessage('Quantity must be between 1 and 100000.');
}

if (!preg_match('/^[A-Za-z0-9_]{6,15}$/', $username)) {
    backWithMessage('Username must be 6-15 characters.');
}

if (strlen($password) < 6) {
    backWithMessage('Password must be at least 6 characters.');
}

if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    backWithMessage('Invalid email address.');
}

$db = Database::getInstance();
$managerId = (int)$_SESSION['user_id'];

$stmt = $db->query(
    "SELECT id FROM users WHERE username = ? LIMIT 1",
    [$username]
);

if ($stmt->fetch()) {
    backWithMessage('Username already exists.');
}

$hashedPassword = generateHash($password);
$apiToken = generateToken();

$db->beginTransaction();

try {

    $db->query(
        "INSERT INTO users
        (username, password, email, role, parent_id, status, api_token)
        VALUES (?, ?, ?, 'agent', ?, 'active', ?)",
        [
            $username,
            $hashedPassword,
            $email ?: null,
            $managerId,
            $apiToken
        ]
    );

    $agentId = (int)$db->lastInsertId();

    $db->query(
        "INSERT INTO user_profiles
        (user_id, full_name, phone, address, company)
        VALUES (?, ?, ?, ?, ?)",
        [
            $agentId,
            $fullName,
            $phone,
            $address,
            $company
        ]
    );

    $db->query(
        "INSERT INTO user_balances (user_id, currency, balance)
        VALUES
        (?, 'USD', 0),
        (?, 'EUR', 0),
        (?, 'GBP', 0)",
        [$agentId, $agentId, $agentId]
    );

    $allocated = 0;

    if ($rangeId > 0 && $qty > 0) {
        $range = $db->query(
            "SELECT id, range_name FROM sms_ranges WHERE id = ? AND status = 'active' LIMIT 1",
            [$rangeId]
        )->fetch();

        if ($range) {
            $rows = $db->query(
                "SELECT n.id FROM sms_numbers n
                 WHERE n.range_id = ? AND n.assigned_to IS NULL
                   AND n.status = 'available' AND n.is_test = 0
                 ORDER BY n.id ASC LIMIT " . $qty . " FOR UPDATE",
                [$rangeId]
            )->fetchAll();

            $ids = array_map('intval', array_column($rows, 'id'));

            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $params = [$agentId];
                foreach ($ids as $id) $params[] = $id;

                $st = $db->query(
                    "UPDATE sms_numbers
                     SET assigned_to = ?, assigned_at = UTC_TIMESTAMP(), status = 'assigned'
                     WHERE id IN ($ph) AND assigned_to IS NULL AND status = 'available'",
                    $params
                );

                $allocated = (int)$st->rowCount();

                $db->query(
                    "UPDATE sms_ranges SET available_numbers = (SELECT COUNT(*) FROM sms_numbers WHERE range_id = ? AND assigned_to IS NULL AND status = 'available') WHERE id = ?",
                    [$rangeId, $rangeId]
                );
            }
        }
    }

    $db->commit();

    if (rtx_is_ajax_request()) {
        echo json_encode(['success' => true, 'message' => 'Agent added.']);
    } else {
        rtx_action_page(true, 'Agent added.', 'Agent Added', 'Agents', '/ints/manager/Agents.html');
    }
    exit;

} catch (Throwable $e) {

    if ($db->getConnection()->inTransaction()) {
        $db->rollBack();
    }

    backWithMessage('Agent creation failed: ' . $e->getMessage());
}
