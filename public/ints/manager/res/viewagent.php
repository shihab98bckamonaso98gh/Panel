<?php
require_once __DIR__ . '/../../../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'manager') {
    http_response_code(403);
    exit('<div class="alert alert-danger">Manager login required.</div>');
}

$db = Database::getInstance();
$uid = (int)$_SESSION['user_id'];
$id = (int)($_POST['id'] ?? $_POST['info'] ?? 0);

$agent = $db->query(
    "SELECT u.*, p.full_name, p.phone, p.address, p.company, p.skype_id, p.country
     FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id
     WHERE u.id = ? AND u.parent_id = ? AND u.role = 'agent' LIMIT 1",
    [$id, $uid]
)->fetch();

if (!$agent) {
    http_response_code(404);
    exit('<div class="alert alert-danger">Agent not found.</div>');
}

$numCount = (int)$db->query('SELECT COUNT(*) c FROM sms_numbers WHERE assigned_to=?', [$id])->fetch()['c'];
$clientCount = (int)$db->query("SELECT COUNT(*) c FROM users WHERE parent_id=? AND role='client'", [$id])->fetch()['c'];

echo '<div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h3>Agent Details</h3></div>';
echo '<div class="modal-body"><table class="table table-bordered">';
$rows = [
    'Username' => $agent['username'],
    'Name' => $agent['full_name'] ?: '-',
    'Email' => $agent['email'] ?: '-',
    'Skype' => $agent['skype_id'] ?: '-',
    'Contact' => $agent['phone'] ?: '-',
    'Company' => $agent['company'] ?: '-',
    'Address' => $agent['address'] ?: '-',
    'Country' => $agent['country'] ?: '-',
    'Status' => ucfirst($agent['status']),
    'Assigned Numbers' => $numCount,
    'Clients' => $clientCount,
];
foreach ($rows as $k => $v) {
    echo '<tr><th>' . h($k) . '</th><td>' . h($v) . '</td></tr>';
}
echo '</table></div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Close</button></div>';
