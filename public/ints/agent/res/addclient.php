<?php
require_once __DIR__ . '/../../../api/config.php';
require_once __DIR__ . '/../../response-ui.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
function back($m){
    if (rtx_is_ajax_request()) {
        echo json_encode(['success'=>false,'message'=>$m],JSON_UNESCAPED_UNICODE);
    } else {
        rtx_action_page(false, (string)$m, 'Client Add Failed', 'Clients', '/ints/agent/Clients.html');
    }
    exit;
}
if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'agent') { http_response_code(403); back('Agent login required'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') back('Invalid request');
$username=trim($_POST['username']??''); $password=(string)($_POST['password']??''); $email=trim($_POST['email']??'');
$name=trim($_POST['name']??''); $phone=trim($_POST['contact']??''); $company=trim($_POST['cname']??''); $address=trim($_POST['address']??'');
if(!preg_match('/^[A-Za-z0-9_]{6,15}$/',$username)) back('Username must be 6-15 letters, numbers or underscore.');
if(strlen($password)<6) back('Password must be at least 6 characters.');
if($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) back('Invalid email address.');
$db=Database::getInstance(); $agentId=(int)$_SESSION['user_id'];
if($db->query('SELECT id FROM users WHERE username=? LIMIT 1',[$username])->fetch()) back('Username already exists.');
$db->beginTransaction();
try{
 $db->query("INSERT INTO users (username,password,email,role,parent_id,status,api_token) VALUES (?,?,?,'client',?,'active',?)",[$username,generateHash($password),$email?:null,$agentId,generateToken()]);
 $id=(int)$db->lastInsertId();
 $db->query('INSERT INTO user_profiles (user_id,full_name,phone,address,company) VALUES (?,?,?,?,?)',[$id,$name?:null,$phone?:null,$address?:null,$company?:null]);
 $db->query("INSERT INTO user_balances (user_id,currency,balance) VALUES (?,'USD',0),(?,'EUR',0),(?,'GBP',0)",[$id,$id,$id]);
 $db->commit(); logActivity($agentId,'user_created',"Created client: $username"); createNotification($id,'Account Created','Your account has been created. Welcome to RTX SMS!','success');
 if (rtx_is_ajax_request()) {
    echo json_encode(['success'=>true,'message'=>'Client Added.']);
} else {
    rtx_action_page(true, 'Client Added.', 'Client Added', 'Clients', '/ints/agent/Clients.html');
}
exit;
}catch(Throwable $e){if($db->getConnection()->inTransaction())$db->rollBack(); back(APP_DEBUG?$e->getMessage():'Client creation failed.');}
