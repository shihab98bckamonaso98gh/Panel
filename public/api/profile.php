<?php
/** RTX SMS - User Profile API */
require_once __DIR__ . '/config.php';
session_name(SESSION_NAME); if(session_status()!==PHP_SESSION_ACTIVE)session_start();
if(empty($_SESSION['logged_in'])) jsonResponse(['error'=>'Unauthorized'],401);
$userId=(int)$_SESSION['user_id']; $db=Database::getInstance();
$method=$_SERVER['REQUEST_METHOD']; $action=$_GET['action']??'get';

if($method==='GET'){
    if($action==='token'){
        $u=$db->query('SELECT api_token FROM users WHERE id=?',[$userId])->fetch();
        jsonResponse(['success'=>true,'api_token'=>$u['api_token']??null]);
    }
    if($action==='activity'){
        $limit=max(1,min(200,(int)($_GET['limit']??50)));$offset=max(0,(int)($_GET['start']??0));
        $rows=$db->query("SELECT * FROM user_activity WHERE user_id=? ORDER BY created_at DESC LIMIT $offset,$limit",[$userId])->fetchAll();
        $total=(int)$db->query('SELECT COUNT(*) c FROM user_activity WHERE user_id=?',[$userId])->fetch()['c'];
        jsonResponse(['success'=>true,'data'=>$rows,'total'=>$total]);
    }
    $p=$db->query("SELECT u.id,u.username,u.email,u.role,u.status,u.api_token,u.created_at,u.last_login,p.full_name,p.phone,p.address,p.company,p.timezone,p.avatar FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id WHERE u.id=?",[$userId])->fetch();
    if(!$p) jsonResponse(['error'=>'Profile not found'],404);
    $p['balances']=$db->query('SELECT currency,balance FROM user_balances WHERE user_id=?',[$userId])->fetchAll(PDO::FETCH_KEY_PAIR);
    if(!empty($_SESSION['parent_id'])) $p['parent']=$db->query('SELECT id,username,email FROM users WHERE id=?',[(int)$_SESSION['parent_id']])->fetch()?:null;
    jsonResponse(['success'=>true,'profile'=>$p]);
}

if($method!=='POST') jsonResponse(['error'=>'Method not allowed'],405);
$input=getJsonInput(); if(empty($input))$input=$_POST;

if($action==='update'){
    $fullName=trim((string)($input['full_name']??$input['name']??''));
    $phone=trim((string)($input['phone']??$input['contact']??''));
    $address=trim((string)($input['address']??''));
    $company=trim((string)($input['company']??$input['cname']??''));
    $timezone=trim((string)($input['timezone']??'UTC')) ?: 'UTC';
    $email=trim((string)($input['email']??''));
    if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)) jsonResponse(['error'=>'Invalid email address'],400);
    $exists=$db->query('SELECT id FROM user_profiles WHERE user_id=?',[$userId])->fetch();
    if($exists) $db->query('UPDATE user_profiles SET full_name=?,phone=?,address=?,company=?,timezone=? WHERE user_id=?',[$fullName,$phone,$address,$company,$timezone,$userId]);
    else $db->query('INSERT INTO user_profiles (user_id,full_name,phone,address,company,timezone) VALUES (?,?,?,?,?,?)',[$userId,$fullName,$phone,$address,$company,$timezone]);
    if($email!=='') $db->query('UPDATE users SET email=? WHERE id=?',[$email,$userId]);
    logActivity($userId,'profile_update','Updated profile information');
    jsonResponse(['success'=>true,'message'=>'Profile updated successfully']);
}

if($action==='password'){
    $current=(string)($input['current_password']??$input['opassword']??'');
    $new=(string)($input['new_password']??$input['npassword']??'');
    $confirm=(string)($input['confirm_password']??$input['cpassword']??'');
    if(strlen($new)<6) jsonResponse(['error'=>'Password must be at least 6 characters'],400);
    if($new!==$confirm) jsonResponse(['error'=>'Passwords do not match'],400);
    $u=$db->query('SELECT password FROM users WHERE id=?',[$userId])->fetch();
    if(!$u||!hash_equals((string)$u['password'],generateHash($current))) jsonResponse(['error'=>'Current password is incorrect'],400);
    $db->query('UPDATE users SET password=? WHERE id=?',[generateHash($new),$userId]);
    logActivity($userId,'password_change','Changed password');
    jsonResponse(['success'=>true,'message'=>'Password changed successfully']);
}

if($action==='token'){
    $token=generateToken();$db->query('UPDATE users SET api_token=? WHERE id=?',[$token,$userId]);logActivity($userId,'token_regenerate','Regenerated API token');jsonResponse(['success'=>true,'api_token'=>$token]);
}
jsonResponse(['error'=>'Invalid action'],400);
