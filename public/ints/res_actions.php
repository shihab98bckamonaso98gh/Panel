<?php
require_once __DIR__ . '/../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

if (empty($_SESSION['logged_in'])) { http_response_code(401); exit('Login required'); }
$db = Database::getInstance();
$uid = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];
$action = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ids_from_post(){
    $v=$_POST['cbarr']??[]; if(!is_array($v))$v=[$v];
    return array_values(array_unique(array_filter(array_map('intval',$v))));
}
function child_user($db,$uid,$role,$id){
    if($role==='manager') $want='agent'; elseif($role==='agent') $want='client'; else return false;
    return $db->query("SELECT u.*,p.full_name,p.phone,p.address,p.company,p.skype_id,p.country,p.timezone FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id WHERE u.id=? AND u.parent_id=? AND u.role=? LIMIT 1",[$id,$uid,$want])->fetch();
}
function modal_header($title){ echo '<div class="modal-header"><button type="button" class="close" data-dismiss="modal">×</button><h3>'.h($title).'</h3></div>'; }
function rtx_country_list(){
    return ['Afghanistan','Aland Islands','Albania','Algeria','American Samoa','Andorra','Angola','Anguilla','Antarctica','Antigua and Barbuda','Argentina','Armenia','Aruba','Australia','Austria','Azerbaijan','Bahamas','Bahrain','Bangladesh','Barbados','Belarus','Belgium','Belize','Benin','Bermuda','Bhutan','Bolivia','Bonaire, Sint Eustatius and Saba','Bosnia and Herzegovina','Botswana','Bouvet Island','Brazil','British Indian Ocean Territory','Brunei','Bulgaria','Burkina Faso','Burundi','Cambodia','Cameroon','Canada','Cape Verde','Cayman Islands','Central African Republic','Chad','Chile','China','Christmas Island','Cocos (Keeling) Islands','Colombia','Comoros','Congo','Cook Islands','Costa Rica',"Cote d'ivoire (Ivory Coast)",'Croatia','Cuba','Curacao','Cyprus','Czech Republic','Democratic Republic of the Congo','Denmark','Djibouti','Dominica','Dominican Republic','Ecuador','Egypt','El Salvador','Equatorial Guinea','Eritrea','Estonia','Ethiopia','Falkland Islands (Malvinas)','Faroe Islands','Fiji','Finland','France','French Guiana','French Polynesia','French Southern Territories','Gabon','Gambia','Georgia','Germany','Ghana','Gibraltar','Greece','Greenland','Grenada','Guadaloupe','Guam','Guatemala','Guernsey','Guinea','Guinea-Bissau','Guyana','Haiti','Heard Island and McDonald Islands','Honduras','Hong Kong','Hungary','Iceland','India','Indonesia','Iran','Iraq','Ireland','Isle of Man','Israel','Italy','Jamaica','Japan','Jersey','Jordan','Kazakhstan','Kenya','Kiribati','Kosovo','Kuwait','Kyrgyzstan','Laos','Latvia','Lebanon','Lesotho','Liberia','Libya','Liechtenstein','Lithuania','Luxembourg','Macao','Macedonia','Madagascar','Malawi','Malaysia','Maldives','Mali','Malta','Marshall Islands','Martinique','Mauritania','Mauritius','Mayotte','Mexico','Micronesia','Moldava','Monaco','Mongolia','Montenegro','Montserrat','Morocco','Mozambique','Myanmar (Burma)','Namibia','Nauru','Nepal','Netherlands','New Caledonia','New Zealand','Nicaragua','Niger','Nigeria','Niue','Norfolk Island','North Korea','Northern Mariana Islands','Norway','Oman','Pakistan','Palau','Palestine','Panama','Papua New Guinea','Paraguay','Peru','Phillipines','Pitcairn','Poland','Portugal','Puerto Rico','Qatar','Reunion','Romania','Russia','Rwanda','Saint Barthelemy','Saint Helena','Saint Kitts and Nevis','Saint Lucia','Saint Martin','Saint Pierre and Miquelon','Saint Vincent and the Grenadines','Samoa','San Marino','Sao Tome and Principe','Saudi Arabia','Senegal','Serbia','Seychelles','Sierra Leone','Singapore','Sint Maarten','Slovakia','Slovenia','Solomon Islands','Somalia','South Africa','South Georgia and the South Sandwich Islands','South Korea','South Sudan','Spain','Sri Lanka','Sudan','Suriname','Svalbard and Jan Mayen','Swaziland','Sweden','Switzerland','Syria','Taiwan','Tajikistan','Tanzania','Thailand','Timor-Leste (East Timor)','Togo','Tokelau','Tonga','Trinidad and Tobago','Tunisia','Turkey','Turkmenistan','Turks and Caicos Islands','Tuvalu','Uganda','Ukraine','United Arab Emirates','United Kingdom','United States','United States Minor Outlying Islands','Uruguay','Uzbekistan','Vanuatu','Vatican City','Venezuela','Vietnam','Virgin Islands, British','Virgin Islands, US','Wallis and Futuna','Western Sahara','Yemen','Zambia','Zimbabwe'];
}

switch($action){
case 'viewclient':
    $id=(int)($_POST['id']??0); $u=child_user($db,$uid,$role,$id);
    if(!$u){ http_response_code(404); exit('<div class="alert alert-danger">User not found.</div>'); }
    $cnt=(int)$db->query('SELECT COUNT(*) c FROM sms_numbers WHERE assigned_to=?',[$id])->fetch()['c'];
    modal_header(($role==='manager'?'Agent':'Client').' Details');
    echo '<div class="modal-body"><table class="table table-bordered">';
    foreach(['Username'=>$u['username'],'Name'=>$u['full_name']?:'-','Email'=>$u['email']?:'-','Skype'=>$u['skype_id']?:'-','Phone'=>$u['phone']?:'-','Company'=>$u['company']?:'-','Address'=>$u['address']?:'-','Country'=>$u['country']?:'-','Status'=>$u['status'],'Assigned Numbers'=>$cnt] as $k=>$v) echo '<tr><th>'.h($k).'</th><td>'.h($v).'</td></tr>';
    echo '</table></div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Close</button></div>'; exit;

case 'editclient':
    $id=(int)($_POST['id']??0); $u=child_user($db,$uid,$role,$id);
    if(!$u){ http_response_code(404); exit('<div class="alert alert-danger">User not found.</div>'); }
    if(isset($_POST['save'])){
        $username=trim($_POST['username']??'');
        if(!preg_match('/^[A-Za-z0-9_]{6,15}$/',$username)) exit('<div class="alert alert-danger">Username must be 6-15 letters, numbers or underscore.</div>');
        if($username!==$u['username'] && $db->query('SELECT id FROM users WHERE username=? AND id<>? LIMIT 1',[$username,$id])->fetch()) exit('<div class="alert alert-danger">Username already exists.</div>');
        $email=trim($_POST['email']??''); if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)) exit('<div class="alert alert-danger">Invalid email.</div>');
        $status=$_POST['status']??'active'; if(!in_array($status,['active','inactive','suspended'],true))$status='active';
        $db->query('UPDATE users SET username=?,email=?,status=? WHERE id=? AND parent_id=?',[$username,$email?:null,$status,$id,$uid]);
        $db->query('UPDATE user_profiles SET full_name=?,phone=?,company=?,address=?,skype_id=?,country=? WHERE user_id=?',[trim($_POST['full_name']??''),trim($_POST['phone']??''),trim($_POST['company']??''),trim($_POST['address']??''),trim($_POST['skype']??''),trim($_POST['country']??''),$id]);
        $pw=(string)($_POST['password']??''); if($pw!==''){ if(strlen($pw)<6) exit('<div class="alert alert-danger">Password must be at least 6 characters.</div>'); $db->query('UPDATE users SET password=? WHERE id=?',[generateHash($pw),$id]); }
        logActivity($uid,'user_updated','Updated user: '.$username);
        echo '<script>alert("User updated successfully");location.reload();</script>'; exit;
    }
    modal_header('Edit '.($role==='manager'?'Agent':'Client'));
    echo '<form method="post" action="res/editclient.php"><div class="modal-body"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="save" value="1">';
    echo '<p><label><strong>Username</strong></label><input class="input-xlarge" style="width:95%" type="text" name="username" value="'.h($u['username']).'" required pattern="^[A-Za-z0-9_]{6,15}$" /></p>';
    $fields=[['full_name','Name',$u['full_name']],['email','Email',$u['email']],['skype','Skype ID',$u['skype_id']],['phone','Phone',$u['phone']],['company','Company',$u['company']]];
    foreach($fields as [$n,$l,$v]) echo '<p><label><strong>'.h($l).'</strong></label><input class="input-xlarge" style="width:95%" type="text" name="'.h($n).'" value="'.h($v).'" /></p>';
    echo '<p><label><strong>Address</strong></label><textarea class="input-xlarge" style="width:95%" name="address">'.h($u['address']).'</textarea></p>';
    echo '<p><label><strong>Country</strong></label><select name="country" style="width:100%">';
    echo '<option value="">Select Country</option>';
    foreach(rtx_country_list() as $c) echo '<option value="'.h($c).'"'.($u['country']===$c?' selected':'').'>'.h($c).'</option>';
    echo '</select></p>';
    echo '<p><label><strong>Status</strong></label><select name="status" style="width:100%">'; foreach(['active','inactive','suspended'] as $s) echo '<option value="'.$s.'"'.($u['status']===$s?' selected':'').'>'.ucfirst($s).'</option>'; echo '</select></p>';
    echo '<p><label><strong>New Password</strong> <small>(leave blank to keep current)</small></label><input class="input-xlarge" style="width:95%" type="password" name="password" pattern=".{6,}" title="Minimum 6 characters" /></p></div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div></form>'; exit;

case 'removeallclients':
    if(!in_array($role,['manager','agent'],true)){http_response_code(403);exit('Not allowed');}
    $ids=ids_from_post(); $removed=0; $skipped=0;
    foreach($ids as $id){
        $u=child_user($db,$uid,$role,$id); if(!$u){$skipped++;continue;}
        $db->query("UPDATE sms_numbers SET assigned_to=NULL,assigned_at=NULL,status='available' WHERE assigned_to=?",[$id]);
        $subChildren=$db->query('SELECT id FROM users WHERE parent_id=?',[$id])->fetchAll();
        foreach($subChildren as $sc){
            $scid=(int)$sc['id'];
            $db->query("UPDATE sms_numbers SET assigned_to=NULL,assigned_at=NULL,status='available' WHERE assigned_to=?",[$scid]);
            $db->query('DELETE FROM users WHERE id=?',[$scid]);
        }
        $db->query('DELETE FROM users WHERE id=?',[$id]);
        logActivity($uid,'user_deleted','Deleted '.$u['role'].': '.$u['username'].($subChildren?' (and '.count($subChildren).' child account(s))':''));
        $removed++;
    }
    echo "Removed $removed user(s)".($skipped?"; $skipped skipped.":'.'); exit;

case 'unassignallsmsnumbers':
    if(!in_array($role,['manager','agent'],true)){http_response_code(403);exit('Not allowed');}
    $ids=ids_from_post(); if(!$ids)exit('No numbers selected.'); $ph=implode(',',array_fill(0,count($ids),'?'));
    if($role==='manager'){
        $params=$ids; $params[]=$uid;
        $db->query("UPDATE sms_numbers n JOIN users a ON a.id=n.assigned_to SET n.assigned_to=NULL,n.assigned_at=NULL,n.status='available' WHERE n.id IN ($ph) AND a.role='agent' AND a.parent_id=?",$params);
    } else {
        $params=array_merge([$uid],$ids,[$uid]);
        $db->query("UPDATE sms_numbers n SET n.assigned_to=?,n.assigned_at=UTC_TIMESTAMP(),n.status='assigned' WHERE n.id IN ($ph) AND n.assigned_to IN (SELECT id FROM users WHERE parent_id=? AND role='client')",$params);
    }
    echo 'OK'; exit;

case 'returnallsmsnumbers':
    if(!in_array($role,['manager','agent'],true)){http_response_code(403);exit('Not allowed');}
    $ids=ids_from_post(); if(!$ids)exit('No numbers selected.'); $ph=implode(',',array_fill(0,count($ids),'?'));
    if($role==='manager'){
        $params=$ids; $params[]=$uid;
        $db->query("UPDATE sms_numbers n JOIN users a ON a.id=n.assigned_to SET n.assigned_to=NULL,n.assigned_at=NULL,n.status='available' WHERE n.id IN ($ph) AND a.role='agent' AND a.parent_id=?",$params);
    } else {
        $params=$ids; $params[]=$uid; $params[]=$uid;
        $db->query("UPDATE sms_numbers n SET n.assigned_to=NULL,n.assigned_at=NULL,n.status='available' WHERE n.id IN ($ph) AND (n.assigned_to=? OR n.assigned_to IN (SELECT id FROM users WHERE parent_id=? AND role='client'))",$params);
    }
    echo 'OK'; exit;

case 'allocatesmsnumber':
    if(!in_array($role,['manager','agent'],true)){http_response_code(403);exit('Not allowed');}
    $id=(int)($_POST['id']??0);
    if(!$id) exit('<div class="alert alert-danger">Invalid number.</div>');

    if(isset($_POST['save'])){
        $target=(int)($_POST['target_id']??0);
        if(!$target) exit('<div class="alert alert-danger">Please select a user.</div>');
        $child=child_user($db,$uid,$role,$target);
        if(!$child) exit('<div class="alert alert-danger">Invalid user.</div>');

        if($role==='manager'){
            $term=(string)($_POST['pay_term']??'1/1');
            $map=['1/1'=>'payout_1_1','7/1'=>'payout_7_1','7/7'=>'payout_7_7','30/45'=>'payout_30_45'];
            if(!isset($map[$term])) $term='1/1';
            $p11Enabled=dbColumnExists($db,'sms_ranges','payout_1_1_enabled')?'r.payout_1_1_enabled':'1 payout_1_1_enabled';
            $p71Enabled=dbColumnExists($db,'sms_ranges','payout_7_1_enabled')?'r.payout_7_1_enabled':'1 payout_7_1_enabled';
            $p77Enabled=dbColumnExists($db,'sms_ranges','payout_7_7_enabled')?'r.payout_7_7_enabled':'1 payout_7_7_enabled';
            $p3045Enabled=dbColumnExists($db,'sms_ranges','payout_30_45_enabled')?'r.payout_30_45_enabled':'1 payout_30_45_enabled';
            $row=$db->query("SELECT n.id,r.{$map[$term]} payout,$p11Enabled,$p71Enabled,$p77Enabled,$p3045Enabled FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id WHERE n.id=? AND r.status='active' AND n.assigned_to IS NULL AND n.status='available' AND n.is_test=0 LIMIT 1",[$id])->fetch();
            if(!$row) exit('<div class="alert alert-danger">Number not found.</div>');
            if(!payTermEnabled($row,$term)) exit('<div class="alert alert-danger">Admin has turned off this payment term for this range.</div>');
            $st=$db->query("UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned',pay_term=?,payout_rate=? WHERE id=? AND assigned_to IS NULL AND status='available'",[$target,$term,(float)$row['payout'],$id]);
            if((int)$st->rowCount()!==1) exit('<div class="alert alert-warning">This number was already assigned by another Manager. Refresh and try another number.</div>');
        } else {
            $row=$db->query("SELECT id FROM sms_numbers WHERE id=? AND assigned_to=? LIMIT 1",[$id,$uid])->fetch();
            if(!$row) exit('<div class="alert alert-danger">Number is not assigned to this Agent.</div>');
            $db->query("UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned' WHERE id=?",[$target,$id]);
        }
        logActivity($uid,'number_allocated','Allocated SMS number ID '.$id.' to user ID '.$target);
        echo '<script>alert("Number allocated successfully");location.reload();</script>'; exit;
    }

    if($role==='manager'){
        $num=$db->query("SELECT n.id,n.number,n.pay_term,n.range_id,r.range_name FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id WHERE n.id=? AND r.status='active' AND n.assigned_to IS NULL AND n.status='available' AND n.is_test=0 LIMIT 1",[$id])->fetch();
    } else {
        $num=$db->query("SELECT n.id,n.number,n.pay_term,n.range_id,r.range_name FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id WHERE n.id=? AND n.assigned_to=? LIMIT 1",[$id,$uid])->fetch();
    }
    if(!$num) exit('<div class="alert alert-danger">Number not found.</div>');
    $wantRole=$role==='manager'?'agent':'client';
    $children=$db->query("SELECT id,username FROM users WHERE parent_id=? AND role=? AND status='active' ORDER BY username",[$uid,$wantRole])->fetchAll();
    modal_header('Allocate SMS Number');
    echo '<form method="post" action="res/allocatesmsnumber.php"><div class="modal-body"><input type="hidden" name="save" value="1"><input type="hidden" name="id" value="'.$id.'"><p><strong>'.h($num['range_name']).'</strong><br>'.h($num['number']).'</p><label><strong>Select '.ucfirst($wantRole).'</strong></label><select name="target_id" style="width:100%" required><option value="">Select '.ucfirst($wantRole).'</option>';
    foreach($children as $c) echo '<option value="'.(int)$c['id'].'">'.h($c['username']).'</option>';
    echo '</select>';
    if($role==='manager'){
        $range=$db->query("SELECT * FROM sms_ranges WHERE id=? LIMIT 1",[$num['range_id']])->fetch();
        $terms=activePayTerms($range?:[]);
        echo '<p style="margin-top:15px"><label><strong>Select Payment</strong></label><select name="pay_term" style="width:100%">';
        foreach($terms as $t=>$rate) echo '<option value="'.h($t).'"'.(($num['pay_term']?:'1/1')===$t?' selected':'').'>'.h($t).' — '.h($rate).'</option>';
        echo '</select></p>';
    }
    echo '</div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Allocate</button></div></form>'; exit;

case 'assignallsmsnumber':
    if($role!=='agent'){http_response_code(403);exit('Agent login required');}
    if(isset($_POST['save'])){
        $client=(int)($_POST['client_id']??0); $ids=array_values(array_filter(array_map('intval',explode(',',$_POST['ids']??''))));
        $cu=child_user($db,$uid,$role,$client); if(!$cu||!$ids)exit('<div class="alert alert-danger">Invalid client or selection.</div>');
        $ph=implode(',',array_fill(0,count($ids),'?')); $params=array_merge([$client],$ids,[$uid]);
        $db->query("UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned' WHERE id IN ($ph) AND assigned_to=?",$params);
        echo '<script>alert("Numbers assigned successfully");location.reload();</script>';exit;
    }
    $ids=ids_from_post(); if(!$ids)exit('<div class="alert alert-danger">No numbers selected.</div>');
    $clients=$db->query("SELECT id,username FROM users WHERE role='client' AND parent_id=? AND status='active' ORDER BY username",[$uid])->fetchAll();
    modal_header('Assign SMS Numbers'); echo '<form method="post" action="res/assignallsmsnumber.php"><div class="modal-body"><p>Selected Numbers: <strong>'.count($ids).'</strong></p><input type="hidden" name="ids" value="'.h(implode(',',$ids)).'"><label><strong>Select Client</strong></label><select name="client_id" style="width:100%" required><option value="">Select Client</option>'; foreach($clients as $c) echo '<option value="'.(int)$c['id'].'">'.h($c['username']).'</option>'; echo '</select></div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Cancel</button><button type="submit" name="save" value="1" class="btn btn-primary">Assign Numbers</button></div></form>'; exit;

case 'removeallnews':
    if($role!=='agent' && $role!=='manager'){http_response_code(403);exit('News for Agents is managed from the Admin Panel.');}
    $ids=ids_from_post(); if(!$ids)exit('No news selected.'); $ph=implode(',',array_fill(0,count($ids),'?')); $params=$ids;$params[]=$uid; $db->query("DELETE FROM news WHERE id IN ($ph) AND author_id=?",$params); echo 'OK';exit;

case 'viewpaymentdetails':
    $id=(int)($_POST['id'] ?? $_POST['info'] ?? 0); $params=[$id]; $where='p.id=?';
    if($role==='manager'){ $where.=' AND (p.user_id=? OR p.user_id IN (SELECT id FROM users WHERE parent_id=? OR parent_id IN (SELECT id FROM users WHERE parent_id=?)))'; array_push($params,$uid,$uid,$uid); }
    else { $where.=' AND p.user_id=?'; $params[]=$uid; }
    $p=$db->query("SELECT p.*,u.username FROM payment_requests p LEFT JOIN users u ON u.id=p.user_id WHERE $where LIMIT 1",$params)->fetch(); if(!$p){http_response_code(404);exit('<div class="alert alert-danger">Payment request not found.</div>');}
    modal_header('Payment Details'); echo '<div class="modal-body"><table class="table table-bordered">'; foreach(['User'=>$p['username'],'Date'=>$p['created_at'],'Currency'=>$p['currency'],'Amount'=>$p['amount'],'Status'=>$p['status'],'Method'=>$p['method']?:'-','Details'=>$p['details']?:'-'] as $k=>$v)echo '<tr><th>'.h($k).'</th><td>'.h($v).'</td></tr>'; echo '</table></div><div class="modal-footer"><button class="btn" data-dismiss="modal">Close</button></div>';exit;

default:
    http_response_code(404); echo 'Unsupported action';
}
