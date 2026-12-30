<?php
require_once __DIR__ . '/../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['logged_in'])) { http_response_code(401); exit('Login required'); }
$db=Database::getInstance(); $uid=(int)$_SESSION['user_id']; $role=(string)$_SESSION['role'];
$action=basename($_SERVER['SCRIPT_NAME']??'', '.php');
function csv_download($name,$headers,$rows){
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="'.$name.'"');
    $o=fopen('php://output','w'); fputcsv($o,$headers); foreach($rows as $r)fputcsv($o,$r); fclose($o); exit;
}
function number_scope($role,$uid,&$p){
    if($role==='manager'){ $p[]=$uid; return "((n.assigned_to IS NULL AND n.status='available' AND r.status='active') OR ".managerOwnerSql('n.assigned_to')."=?)"; }
    if($role==='agent'){ $p[]=$uid;$p[]=$uid; return '(n.assigned_to=? OR n.assigned_to IN (SELECT id FROM users WHERE parent_id=? AND role=\'client\'))'; }
    $p[]=$uid; return 'n.assigned_to=?';
}
function cdr_scope_export($role,$uid,&$p){
    if($role==='manager'){ $p[]=$uid; return managerOwnerSql('c.user_id')."=?"; }
    if($role==='agent'){ $p[]=$uid;$p[]=$uid; return '(c.user_id=? OR c.user_id IN (SELECT id FROM users WHERE parent_id=? AND role=\'client\'))'; }
    $p[]=$uid; return 'c.user_id=?';
}

if($action==='exportsmsnumbers' || $action==='exportsmsnumberstxt'){
    $p=[];$where=number_scope($role,$uid,$p); $fr=(int)($_POST['frange']??$_GET['frange']??0); $fu=(int)($_POST['fagent']??$_POST['fclient']??$_GET['fagent']??$_GET['fclient']??0);
    if($fr){$where.=' AND n.range_id=?';$p[]=$fr;} if($fu){$where.=' AND n.assigned_to=?';$p[]=$fu;}
    $rows=$db->query("SELECT r.range_name,r.prefix,n.number,r.currency,COALESCE(n.pay_term,'1/1') pay_term,COALESCE(NULLIF(n.payout_rate,0),r.payout_1_1) payout,u.username assigned_user,n.status FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id LEFT JOIN users u ON u.id=n.assigned_to WHERE $where ORDER BY r.range_name,n.number",$p)->fetchAll();
    if($action==='exportsmsnumberstxt'){
        header('Content-Type: text/plain; charset=utf-8'); header('Content-Disposition: attachment; filename="rtx-sms-numbers.txt"'); foreach($rows as $x)echo $x['number']."\n"; exit;
    }
    $out=[];foreach($rows as $x)$out[]=[$x['range_name'],$x['prefix'],$x['number'],$x['currency'],$x['pay_term'],$x['payout'],$x['assigned_user']?:'-',$x['status']];
    csv_download('rtx-sms-numbers.csv',['Range','Prefix','Number','Currency','Payment','Payout','Assigned User','Status'],$out);
}

if($action==='exportsmsratecard'){
    $p=[]; if($role==='manager'){$where='1=1';}else{$where="status='active'";}
    $rows=$db->query("SELECT range_name,prefix,test_number,currency,payout_1_1,payout_7_1,payout_7_7,payout_30_45,memo FROM sms_ranges WHERE $where ORDER BY range_name",$p)->fetchAll();
    $out=[];foreach($rows as $x)$out[]=[$x['range_name'],$x['prefix'],$x['test_number'],$x['currency'],$x['payout_1_1'],$x['payout_7_1'],$x['payout_7_7'],$x['payout_30_45'],$x['memo']];
    csv_download('rtx-sms-ratecard.csv',['Range','Prefix','Test Number','Currency','1/1','7/1','7/7','30/45','Memo'],$out);
}

if($action==='exportsmscdr'){
    $p=[];$where=cdr_scope_export($role,$uid,$p);
    $f1=trim((string)($_POST['fdate1']??$_GET['fdate1']??''));$f2=trim((string)($_POST['fdate2']??$_GET['fdate2']??''));$fr=(int)($_POST['frange']??$_GET['frange']??0);$fu=(int)($_POST['fagent']??$_POST['fclient']??$_GET['fagent']??$_GET['fclient']??0);$fn=trim((string)($_POST['fnum']??$_GET['fnum']??''));$fc=trim((string)($_POST['fcli']??$_GET['fcli']??''));
    if($f1!==''){$where.=' AND c.date_time>=?';$p[]=$f1;} if($f2!==''){$where.=' AND c.date_time<=?';$p[]=$f2;} if($fr){$where.=' AND c.range_id=?';$p[]=$fr;} if($fu){$where.=' AND c.user_id=?';$p[]=$fu;} if($fn!==''){$where.=' AND c.number LIKE ?';$p[]='%'.$fn.'%';} if($fc!==''){$where.=' AND c.cli LIKE ?';$p[]='%'.$fc.'%';}
    $rows=$db->query("SELECT c.date_time,r.range_name,c.number,c.cli,u.username,c.sms_count,c.sms_type,c.currency,c.my_payout,c.user_payout,c.profit FROM sms_cdr c LEFT JOIN sms_ranges r ON r.id=c.range_id LEFT JOIN users u ON u.id=c.user_id WHERE $where ORDER BY c.date_time DESC",$p)->fetchAll();
    $out=[];foreach($rows as $x)$out[]=array_values($x); csv_download('rtx-sms-cdr.csv',['Date','Range','Number','CLI','User','SMS','Type','Currency','My Payout','User Payout','Profit'],$out);
}

http_response_code(404); echo 'Unsupported export';
