<?php
require_once __DIR__ . '/../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['logged_in'])) { http_response_code(403); exit('Login required'); }
$db=Database::getInstance();
$uid=(int)$_SESSION['user_id'];
$role=(string)$_SESSION['role'];
if ($role !== 'agent' && $role !== 'manager') { http_response_code(403); exit('News for Agents is managed from the Admin Panel.'); }
$title=trim((string)($_POST['headline']??''));
$content=trim((string)($_POST['news']??''));
if ($title==='' || $content==='') { echo "<script>alert('Headline and news are required.');history.back();</script>"; exit; }
$target=$role==='manager' ? 'agent' : 'client';
$db->query("INSERT INTO news (author_id,title,content,target_role,status,published_at) VALUES (?,?,?,?, 'published', UTC_TIMESTAMP())",[$uid,$title,$content,$target]);
logActivity($uid,'news_created',"Published news for $target: $title");
$back=$role==='manager' ? '/ints/manager/NewsMaster.html' : '/ints/agent/NewsMaster.html';
header('Location: '.$back); exit;
