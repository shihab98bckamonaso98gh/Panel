<?php
require_once __DIR__ . '/../api/config.php';
session_name(SESSION_NAME); if(session_status()!==PHP_SESSION_ACTIVE)session_start();
if(empty($_SESSION['logged_in'])){header('Location:/ints/login');exit;}
$db=Database::getInstance();$uid=(int)$_SESSION['user_id'];$role=(string)$_SESSION['role'];$action=$_POST['action']??'';
$back='/ints/'.$role.'/Profile.html';
function finish_profile($m,$back){$j=json_encode($m,JSON_UNESCAPED_UNICODE);$b=json_encode($back);echo "<script>alert($j);window.location.href=$b;</script>";exit;}
if($action==='updateprofile'){
 $email=trim($_POST['email']??'');if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))finish_profile('Invalid email address.',$back);
 $name=trim($_POST['name']??'');$phone=trim($_POST['contact']??'');$company=trim($_POST['company']??'');$address=trim($_POST['address']??'');
 $db->query('UPDATE users SET email=? WHERE id=?',[$email?:null,$uid]);
 $exists=$db->query('SELECT id FROM user_profiles WHERE user_id=?',[$uid])->fetch();
 if($exists)$db->query('UPDATE user_profiles SET full_name=?,phone=?,company=?,address=? WHERE user_id=?',[$name,$phone,$company,$address,$uid]);
 else $db->query('INSERT INTO user_profiles (user_id,full_name,phone,company,address) VALUES (?,?,?,?,?)',[$uid,$name,$phone,$company,$address]);
 logActivity($uid,'profile_update','Updated profile information');finish_profile('Profile updated successfully.',$back);
}
if($action==='updatepassword'){
 $old=(string)($_POST['opassword']??'');$new=(string)($_POST['npassword']??'');$confirm=(string)($_POST['cpassword']??'');
 if(strlen($new)<6)finish_profile('New password must be at least 6 characters.',$back);if($new!==$confirm)finish_profile('New passwords do not match.',$back);
 $u=$db->query('SELECT password FROM users WHERE id=?',[$uid])->fetch();if(!$u||!hash_equals((string)$u['password'],generateHash($old)))finish_profile('Current password is incorrect.',$back);
 $db->query('UPDATE users SET password=? WHERE id=?',[generateHash($new),$uid]);logActivity($uid,'password_change','Changed password');finish_profile('Password changed successfully.',$back);
}
finish_profile('Invalid request.',$back);
