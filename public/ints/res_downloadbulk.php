<?php
require_once __DIR__ . '/../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['logged_in'])) { http_response_code(403); exit('Login required'); }
$db=Database::getInstance(); $uid=(int)$_SESSION['user_id']; $id=(int)($_GET['id']??0);
$row=$db->query("SELECT description,created_at FROM user_activity WHERE id=? AND user_id=? AND action='bulk_allocate' LIMIT 1",[$id,$uid])->fetch();
if(!$row){http_response_code(404);exit('Allocation record not found');}
$d=json_decode($row['description'],true); $ids=array_values(array_filter(array_map('intval',$d['number_ids']??[])));
header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: attachment; filename="rtx_sms_bulk_'.date('Ymd_His').'.txt"');
if(!$ids) exit;
$ph=implode(',',array_fill(0,count($ids),'?'));
foreach($db->query("SELECT number FROM sms_numbers WHERE id IN ($ph) ORDER BY id",$ids)->fetchAll() as $n) echo $n['number']."\n";
