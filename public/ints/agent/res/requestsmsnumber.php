<?php
require_once __DIR__ . '/../../../api/config.php';
header('Content-Type: text/html; charset=UTF-8');
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'agent') {
    http_response_code(403);
    exit('<div class="alert alert-error">Agent login required.</div>');
}

$db = Database::getInstance();
$uid = (int)$_SESSION['user_id'];
$rid = (int)($_POST['rid'] ?? 0);
if ($rid < 1) {
    http_response_code(400);
    exit('<div class="alert alert-error">Invalid range.</div>');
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
    exit('<div class="alert alert-error">Range not found or inactive.</div>');
}

$requestEnabled = array_key_exists('request_enabled', $r) ? (int)$r['request_enabled'] === 1 : true;
if (!$requestEnabled) {
    http_response_code(403);
    exit('<div class="alert alert-warning"><strong>Request is disabled.</strong> Admin has turned off number requests for this range.</div>');
}

$reqLimit = rangeRequestLimit($r);
$reqUsed = $reqLimit !== null ? agentRangeRequestCount($db, $uid, $rid) : 0;
if ($reqLimit !== null && $reqUsed >= $reqLimit) {
    http_response_code(403);
    exit('<div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h3>Request Numbers</h3></div><div class="modal-body"><p style="text-align:center;padding:20px 10px">In Order to Request numbers of this range please contact your Manager or Admin. Thanks!</p></div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Close</button></div>');
}

$available = (int)$db->query(
    "SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available' AND is_test=0",
    [$rid]
)->fetch()['c'];
if ($available < 1) {
    http_response_code(409);
    exit('<div class="alert alert-warning">No available numbers in this range right now.</div>');
}

function reqEh($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$terms = activePayTerms($r);
$maxQty = 200;
?>
<div class="modal-header">
  <button type="button" class="close" data-dismiss="modal">×</button>
  <h3>Request Numbers</h3>
</div>
<div class="modal-body">
  <div class="alert alert-info" style="margin-bottom:15px">
    <strong><?=reqEh($r['range_name'])?></strong> · Prefix <?=reqEh($r['prefix'])?>
  </div>
  <input type="hidden" id="rid" value="<?=$rid?>">

  <label><strong>Payment Term</strong></label>
  <select id="payterm" style="width:100%">
    <option value="">Please Select a payterm</option>
    <?php foreach ($terms as $label=>$value): ?>
      <option value="<?=reqEh($label)?>"><?=reqEh($label)?> — <?=reqEh($r['currency'])?> <?=reqEh($value)?></option>
    <?php endforeach; ?>
  </select>

  <br><br>
  <label><strong>Quantity</strong></label>
  <select id="qty" style="width:100%">
    <?php for ($q=1; $q<=$maxQty; $q++): ?>
      <option value="<?=$q?>"<?=$q===1?' selected':''?>><?=$q?></option>
    <?php endfor; ?>
  </select>
  <small class="help-block">Select any quantity from 1 to 200.</small>
  <?php if ($reqLimit !== null): ?>
  <div class="alert alert-info" style="margin-top:12px">You have used <?=$reqUsed?> of <?=$reqLimit?> allowed request(s) for this range.</div>
  <?php endif; ?>

  <div id="spinner" style="display:none;margin-top:12px"><i class="icon-refresh"></i> Processing request...</div>
  <div id="nres" style="margin-top:12px"></div>
</div>
<div class="modal-footer">
  <button type="button" class="btn" data-dismiss="modal">Close</button>
  <button type="button" id="requestnum" class="btn btn-primary">Request</button>
</div>
