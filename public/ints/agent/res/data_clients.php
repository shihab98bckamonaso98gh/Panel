<?php
/**
 * RTX SMS - Agent Clients DataTables endpoint
 *
 * This endpoint is intentionally standalone instead of relying on the shared
 * legacy router. It always scopes the result to the currently logged-in Agent
 * using users.parent_id = agent user id.
 */
require_once __DIR__ . '/../../../api/config.php';

session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

header('Content-Type: application/json; charset=UTF-8');

function clients_json(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'agent') {
    clients_json([
        'sEcho' => (int)($_GET['sEcho'] ?? $_GET['draw'] ?? 1),
        'iTotalRecords' => 0,
        'iTotalDisplayRecords' => 0,
        'aaData' => [],
        'draw' => (int)($_GET['draw'] ?? $_GET['sEcho'] ?? 1),
        'recordsTotal' => 0,
        'recordsFiltered' => 0,
        'data' => []
    ], 403);
}

$db = Database::getInstance();
$agentId = (int)($_SESSION['user_id'] ?? 0);
$draw = (int)($_GET['sEcho'] ?? $_GET['draw'] ?? 1);
$start = max(0, (int)($_GET['iDisplayStart'] ?? $_GET['start'] ?? 0));
$length = (int)($_GET['iDisplayLength'] ?? $_GET['length'] ?? 25);
if ($length === -1) $length = 2000;
if ($length < 1) $length = 25;
if ($length > 2000) $length = 2000;

$search = trim((string)($_GET['sSearch'] ?? ''));
if ($search === '' && isset($_GET['search']) && is_array($_GET['search'])) {
    $search = trim((string)($_GET['search']['value'] ?? ''));
}

try {
    // Important: clients belong directly to the logged-in Agent.
    $where = "u.role = 'client' AND u.parent_id = ?";
    $baseParams = [$agentId];

    if ($search !== '') {
        $where .= " AND (u.username LIKE ? OR u.email LIKE ? OR p.full_name LIKE ? OR p.phone LIKE ? OR p.company LIKE ? OR p.skype_id LIKE ? OR p.country LIKE ?)";
        $needle = '%' . $search . '%';
        for ($i = 0; $i < 7; $i++) $baseParams[] = $needle;
    }

    $totalSql = "SELECT COUNT(*) AS c
                 FROM users u
                 LEFT JOIN user_profiles p ON p.user_id = u.id
                 WHERE $where";
    $total = (int)$db->query($totalSql, $baseParams)->fetch()['c'];

    $sql = "SELECT
                u.id,
                u.username,
                u.email,
                u.status,
                p.full_name,
                p.phone,
                p.company,
                p.skype_id,
                p.country
            FROM users u
            LEFT JOIN user_profiles p ON p.user_id = u.id
            WHERE $where
            ORDER BY u.id DESC
            LIMIT $start, $length";

    $rows = [];
    foreach ($db->query($sql, $baseParams)->fetchAll() as $x) {
        $id = (int)$x['id'];
        $active = ($x['status'] ?? '') === 'active'
            ? "<span class='label label-success'>Yes</span>"
            : "<span class='label label-important'>No</span>";

        $payload = base64_encode(json_encode([
            'id' => $id,
            'username' => $x['username'] ?? '',
            'email' => $x['email'] ?? '',
            'status' => $x['status'] ?? 'active',
            'full_name' => $x['full_name'] ?? '',
            'phone' => $x['phone'] ?? '',
            'company' => $x['company'] ?? '',
            'skype' => $x['skype_id'] ?? '',
            'country' => $x['country'] ?? ''
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $href = 'Clients.html#';
        $action = "<a href='$href' id='view' info='$id' class='btn btn-mini btn-info'><i class='icon-eye-open'></i></a> " .
                  "<a href='$href' id='edit' info='$id' data-client='$payload' class='btn btn-mini btn-warning'><i class='icon-edit'></i></a>";

        $rows[] = [
            "<input type='checkbox' class='checkbox' value='$id'>",
            htmlspecialchars((string)($x['username'] ?? ''), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($x['full_name'] ?: '-'), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($x['email'] ?: '-'), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($x['phone'] ?: '-'), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($x['skype_id'] ?: '-'), ENT_QUOTES, 'UTF-8'),
            $active,
            $action
        ];
    }

    clients_json([
        'sEcho' => $draw,
        'iTotalRecords' => $total,
        'iTotalDisplayRecords' => $total,
        'aaData' => $rows,
        'draw' => $draw,
        'recordsTotal' => $total,
        'recordsFiltered' => $total,
        'data' => $rows
    ]);
} catch (Throwable $e) {
    error_log('RTX Agent Clients DataTables: ' . $e->getMessage());
    clients_json([
        'sEcho' => $draw,
        'iTotalRecords' => 0,
        'iTotalDisplayRecords' => 0,
        'aaData' => [],
        'draw' => $draw,
        'recordsTotal' => 0,
        'recordsFiltered' => 0,
        'data' => [],
        'error' => 'Unable to load clients.'
    ], 500);
}
