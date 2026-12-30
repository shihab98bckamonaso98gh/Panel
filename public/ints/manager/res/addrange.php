<?php
require_once __DIR__ . '/../../../api/config.php';
require_once __DIR__ . '/../../response-ui.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
http_response_code(403);
$message = 'SMS ranges and number uploads are managed by Admin only. Managers can only assign Admin-provided numbers to their own Agents.';
if (rtx_is_ajax_request()) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success'=>false,'message'=>$message], JSON_UNESCAPED_UNICODE);
} else {
    rtx_action_page(false, $message, 'SMS Range Action', 'SMS Ranges', '/ints/manager/SMSRanges.html');
}
