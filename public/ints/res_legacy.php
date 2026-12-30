<?php
require_once __DIR__ . '/../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

function out_json($v, $code=200){ http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($v); exit; }
function dt_out($rows=[], $total=null){
    $echo=(int)($_GET['sEcho'] ?? $_GET['draw'] ?? 1); $total=$total ?? count($rows);
    out_json(['sEcho'=>$echo,'iTotalRecords'=>$total,'iTotalDisplayRecords'=>$total,'aaData'=>$rows,'draw'=>$echo,'recordsTotal'=>$total,'recordsFiltered'=>$total,'data'=>$rows]);
}
function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function page_args(){
    $start=max(0,(int)($_GET['iDisplayStart'] ?? $_GET['start'] ?? 0));
    $len=(int)($_GET['iDisplayLength'] ?? $_GET['length'] ?? 25); if($len<1 || $len>2000) $len=25;
    $search=trim((string)($_GET['sSearch'] ?? ($_GET['search']['value'] ?? '')));
    return [$start,$len,$search];
}
function cdr_scope($role,$uid,&$params,$alias='c'){
    if($role==='manager'){ $params[]=$uid; return managerOwnerSql("$alias.user_id")."=?"; }
    if($role==='agent'){ $params[]=$uid; $params[]=$uid; return "($alias.user_id=? OR $alias.user_id IN (SELECT id FROM users WHERE parent_id=?))"; }
    $params[]=$uid; return "$alias.user_id=?";
}

if (empty($_SESSION['logged_in'])) {
    $f=basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    if(str_starts_with($f,'aj_')) out_json(['results'=>[],'pagination'=>['more'=>false]]);
    dt_out([],0);
}
$db=Database::getInstance(); $uid=(int)$_SESSION['user_id']; $role=(string)$_SESSION['role'];
$file=basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
[$start,$len,$search]=page_args();

try {
switch($file){
case 'aj_agents':
case 'aj_clients':
    $want=$file==='aj_agents'?'agent':'client'; $q=trim((string)($_GET['q']??'')); $page=max(1,(int)($_GET['page']??1)); $max=max(1,min(100,(int)($_GET['max']??25))); $off=($page-1)*$max;
    if($want==='agent'){ $where="u.role='agent' AND u.parent_id=? AND u.status='active'"; $p=[$uid]; }
    else if($role==='agent'){ $where="u.role='client' AND u.parent_id=? AND u.status='active'"; $p=[$uid]; }
    else { $where="u.role='client' AND u.parent_id IN (SELECT id FROM users WHERE role='agent' AND parent_id=?) AND u.status='active'"; $p=[$uid]; }
    if($q!==''){ $where.=" AND (u.username LIKE ? OR p.full_name LIKE ?)"; $p[]="%$q%"; $p[]="%$q%"; }
    $st=$db->query("SELECT u.id,u.username AS title FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id WHERE $where ORDER BY u.username LIMIT $off,$max",$p); $r=$st->fetchAll();
    $ct=(int)$db->query("SELECT COUNT(*) c FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id WHERE $where",$p)->fetch()['c'];
    out_json(['results'=>$r,'pagination'=>['more'=>($off+$max)<$ct]]);

case 'aj_smsranges':
case 'aj_smstestranges':
    $q=trim((string)($_GET['q']??'')); $page=max(1,(int)($_GET['page']??1)); $max=max(1,min(100,(int)($_GET['max']??25))); $off=($page-1)*$max; $p=[];
    if($role==='manager'){
        $where="r.status='active'";
    } elseif($role==='agent'){
        $where="r.status='active' AND r.id IN (SELECT DISTINCT range_id FROM sms_numbers WHERE assigned_to=?)"; $p[]=$uid;
    } else {
        $where="r.status='active' AND r.id IN (SELECT DISTINCT range_id FROM sms_numbers WHERE assigned_to=?)"; $p[]=$uid;
    }
    if($file==='aj_smstestranges') $where.=" AND r.test_number IS NOT NULL AND r.test_number<>''";
    if($q!==''){ $where.=" AND (r.range_name LIKE ? OR r.prefix LIKE ?)"; $p[]="%$q%"; $p[]="%$q%"; }
    $r=$db->query("SELECT r.id,r.range_name title FROM sms_ranges r WHERE $where ORDER BY r.range_name LIMIT $off,$max",$p)->fetchAll();
    $ct=(int)$db->query("SELECT COUNT(*) c FROM sms_ranges r WHERE $where",$p)->fetch()['c'];
    out_json(['results'=>$r,'pagination'=>['more'=>($off+$max)<$ct]]);

case 'data_clients':
    if($role==='manager'){ $where="u.role='agent' AND u.parent_id=?"; $p=[$uid]; }
    elseif($role==='agent'){ $where="u.role='client' AND u.parent_id=?"; $p=[$uid]; }
    else dt_out([],0);
    if($search!==''){ $where.=" AND (u.username LIKE ? OR p.full_name LIKE ? OR u.email LIKE ? OR p.phone LIKE ?)"; for($i=0;$i<4;$i++)$p[]="%$search%"; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id WHERE $where",$p)->fetch()['c'];
    $rows=[]; foreach($db->query("SELECT u.id,u.username,u.email,u.status,p.full_name,p.phone,p.address,p.company,p.skype_id,p.country FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id WHERE $where ORDER BY u.username LIMIT $start,$len",$p)->fetchAll() as $x){
        $id=(int)$x['id']; $active=$x['status']==='active'?"<span class='label label-success'>Yes</span>":"<span class='label label-important'>No</span>";
        // Keep the real DB id and the complete profile data on the row. The Manager
        // edit modal can therefore open even if the legacy edit AJAX endpoint is
        // unavailable/misconfigured; saving still goes through editagent.php.
        $clientPayload=base64_encode(json_encode([
            'id'=>$id,'username'=>$x['username']??'','email'=>$x['email']??'','status'=>$x['status']??'active',
            'full_name'=>$x['full_name']??'','phone'=>$x['phone']??'','address'=>$x['address']??'',
            'company'=>$x['company']??'','skype'=>$x['skype_id']??'','country'=>$x['country']??''
        ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        $clientHref=($role==='manager')?'Agents.html#':'Clients.html#';
        $act="<a href='$clientHref' id='view' info='$id' class='btn btn-mini btn-info'><i class='icon-eye-open'></i></a> <a href='$clientHref' id='edit' info='$id' data-client='$clientPayload' class='btn btn-mini btn-warning'><i class='icon-edit'></i></a>";
        $rows[]=["<input type='checkbox' class='checkbox' value='$id'>",esc($x['username']),esc($x['full_name']?:'-'),esc($x['email']?:'-'),esc($x['phone']?:'-'),esc($x['skype_id']?:'-'),$active,$act];
    } dt_out($rows,$total);

case 'data_smsnumbers':
    $p=[]; if($role==='manager'){ $where="((n.assigned_to IS NULL AND n.status='available' AND r.status='active') OR ".managerOwnerSql('n.assigned_to')."=?)"; $p[]=$uid; } elseif($role==='agent'){ $where='(n.assigned_to=? OR n.assigned_to IN (SELECT id FROM users WHERE parent_id=? AND role=\'client\'))'; $p[]=$uid;$p[]=$uid; } else { $where='n.assigned_to=?'; $p[]=$uid; }
    $fr=(int)($_GET['frange']??0); $fc=(int)($_GET['fclient']??0); if($fr){$where.=' AND n.range_id=?';$p[]=$fr;} if($fc){$where.=' AND n.assigned_to=?';$p[]=$fc;}
    if($search!==''){ $where.=' AND (n.number LIKE ? OR r.range_name LIKE ? OR u.username LIKE ?)'; for($i=0;$i<3;$i++)$p[]="%$search%"; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id LEFT JOIN users u ON u.id=n.assigned_to WHERE $where",$p)->fetch()['c'];

    // My SMS Numbers supports 10 / 25 / 50 / All.  The shared page parser
    // intentionally caps other legacy tables, so handle this page locally.
    $requestedLen=(int)($_GET['iDisplayLength'] ?? $_GET['length'] ?? 25);
    $allRows=($requestedLen===-1);
    if(!$allRows){
        $allowed=[10,25,50];
        $smsLen=in_array($requestedLen,$allowed,true)?$requestedLen:25;
        $limitSql=" LIMIT $start,$smsLen";
    } else {
        $limitSql='';
    }

    // Resolve the Agent's own client IDs directly (rather than trusting the
    // joined role below), so the Client column reliably shows the client's
    // username for every number actually assigned to one of them.
    $agentClientIds=[];
    if($role==='agent'){
        foreach($db->query("SELECT id FROM users WHERE parent_id=? AND role='client'",[$uid])->fetchAll() as $cu) $agentClientIds[(int)$cu['id']]=true;
    }

    $rows=[];
    $sql="SELECT n.id,n.number,n.is_test,n.assigned_to,r.range_name,r.prefix,r.payout_1_1,u.username
          FROM sms_numbers n
          JOIN sms_ranges r ON r.id=n.range_id
          LEFT JOIN users u ON u.id=n.assigned_to
          WHERE $where
          ORDER BY r.range_name,n.number".$limitSql;
    foreach($db->query($sql,$p)->fetchAll() as $x){
        $pay=number_format((float)($x['payout_1_1']??0),4);
        $test=$x['is_test']?' <span class="label label-important">Test</span>':'';
        if($role==='client'){
            $rows[]=[esc($x['range_name']),esc($x['prefix']),esc($x['number']).$test,'1/1',$pay,'-'];
        } else {
            // On an Agent page, the Client column must be blank until the
            // number is actually assigned to one of that Agent's clients.
            $assignedName=($role==='agent' && !isset($agentClientIds[(int)$x['assigned_to']])) ? '-' : ($x['username']?:'-');
            $rows[]=["<input type='checkbox' class='checkbox' value='".(int)$x['id']."'>",esc($x['range_name']),esc($x['prefix']),esc($x['number']).$test,$pay,esc($assignedName),$pay,'-'];
        }
    }
    dt_out($rows,$total);

case 'data_smsranges':
case 'data_smsratecard':
case 'data_smstestnumbers':
    // The Test role's SMS Test Numbers page must use the same number inventory
    // as My SMS Numbers, limited to numbers flagged as test numbers. All other
    // roles keep the existing range-based behavior unchanged.
    if($file==='data_smstestnumbers' && $role==='test'){
        // Test role: show active gateway/test numbers from the shared test inventory.
        // Do not require the number to be assigned to the logged-in Test user.
        $p=[];
        $where="n.is_test=1 AND n.status='available' AND r.status='active'";
        if($search!==''){
            $where.=' AND (n.number LIKE ? OR r.range_name LIKE ? OR r.prefix LIKE ?)';
            $p[]="%$search%"; $p[]="%$search%"; $p[]="%$search%";
        }
        $total=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id WHERE $where",$p)->fetch()['c'];
        $rows=[];
        $sql="SELECT n.number, r.range_name, r.prefix, r.payout_1_1
              FROM sms_numbers n
              JOIN sms_ranges r ON r.id=n.range_id
              WHERE $where
              ORDER BY r.range_name,n.number
              LIMIT $start,$len";
        foreach($db->query($sql,$p)->fetchAll() as $x){
            $rows[]=[esc($x['range_name']),esc($x['prefix']),esc($x['number']),$x['payout_1_1']??'-','-'];
        }
        dt_out($rows,$total);
    }
    $p=[];
    if($role==='manager'){
        $where='1=1';
    } elseif($role==='agent'){
        $where="r.status='active'";
    } else {
        $where="r.status='active' AND r.id IN (SELECT DISTINCT range_id FROM sms_numbers WHERE assigned_to=?)"; $p[]=$uid;
    }
    if($file==='data_smstestnumbers') $where.=" AND r.test_number IS NOT NULL AND r.test_number<>''";
    if($search!==''){ $where.=' AND (r.range_name LIKE ? OR r.prefix LIKE ?)';$p[]="%$search%";$p[]="%$search%"; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM sms_ranges r WHERE $where",$p)->fetch()['c']; $rows=[];
    foreach($db->query("SELECT r.* FROM sms_ranges r WHERE $where ORDER BY r.range_name LIMIT $start,$len",$p)->fetchAll() as $x){
      $p11=$x['payout_1_1']??'-';$p71=$x['payout_7_1']??'-';$p77=$x['payout_7_7']??'-';$p3045=$x['payout_30_45']??'-';
      if($file==='data_smstestnumbers') $rows[]=[esc($x['range_name']),esc($x['prefix']),esc($x['test_number']?:'-'),$p11,'-'];
      elseif($file==='data_smsratecard') $rows[]=[esc($x['range_name']),esc($x['prefix']),esc($x['test_number']?:'-'),esc($x['currency']),$p11,$p71,$p77,'-','-','-','-',$p3045,'-'];
      elseif($role==='manager') $rows[]=[esc($x['range_name']),esc($x['prefix']),number_format((int)$x['available_numbers']).'/'.number_format((int)$x['total_numbers']),esc($x['test_number']?:'-'),esc($x['currency']),$p11,$p71,$p77,$p3045,esc($x['memo']?:'-'),'-'];
      else {
        $requestEnabled=!array_key_exists('request_enabled',$x) || (int)$x['request_enabled']===1;
        $available=(int)($x['available_numbers']??0);
        if($role==='agent'){
          if(!$requestEnabled) $action="<span class='label label-important'>Request Off</span>";
          else $action="<a href='#' id='request' info='".(int)$x['id']."' class='btn btn-mini btn-info'>Request</a>";
          $rows[]=[esc($x['range_name']),esc($x['prefix']),esc($x['test_number']?:'-'),esc($x['currency']),$p11,$p71,$p77,$p3045,esc($x['memo']?:'-'),$action];
        } else {
          $action='-';
          $rows[]=[esc($x['range_name']),esc($x['prefix']),number_format($available),esc($x['test_number']?:'-'),esc($x['currency']),$p11,$p71,$p77,$p3045,esc($x['memo']?:'-'),$action];
        }
      }
    } dt_out($rows,$total);

case 'data_news':
    $p=[]; if($role==='manager' || $role==='agent'){ $where='n.author_id=?';$p[]=$uid; } else { $where="n.status='published' AND (n.target_role='all' OR n.target_role=?)";$p[]=$role; }
    $fdate1=trim((string)($_GET['fdate1']??'')); $fdate2=trim((string)($_GET['fdate2']??''));
    if($fdate1!==''){ $where.=' AND n.created_at>=?'; $p[]=$fdate1; }
    if($fdate2!==''){ $where.=' AND n.created_at<=?'; $p[]=$fdate2; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM news n WHERE $where",$p)->fetch()['c']; $rows=[]; foreach($db->query("SELECT n.* FROM news n WHERE $where ORDER BY n.created_at DESC LIMIT $start,$len",$p)->fetchAll() as $x){$id=(int)$x['id'];$msg=esc($x['content']);$rows[]=["<input type='checkbox' class='checkbox' value='$id'>",esc($x['published_at']?:$x['created_at']),esc($x['title']),substr(strip_tags($x['content']),0,100),"<a href='#' id='view' data='$msg' class='btn btn-mini btn-info'>View</a>"]; } dt_out($rows,$total);

case 'data_myactivity':
    $p=[$uid]; $where='a.user_id=?';
    $fdate1=trim((string)($_GET['fdate1']??'')); $fdate2=trim((string)($_GET['fdate2']??''));
    if($fdate1!==''){ $where.=' AND a.created_at>=?'; $p[]=$fdate1; }
    if($fdate2!==''){ $where.=' AND a.created_at<=?'; $p[]=$fdate2; }
    if($search!==''){ $where.=' AND (a.action LIKE ? OR a.description LIKE ?)';$p[]="%$search%";$p[]="%$search%"; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM user_activity a WHERE $where",$p)->fetch()['c'];$rows=[];foreach($db->query("SELECT * FROM user_activity a WHERE $where ORDER BY created_at DESC LIMIT $start,$len",$p)->fetchAll() as $x)$rows[]=[esc($x['created_at']),esc($x['action']),esc($x['description']?:'-'),esc($x['ip_address']?:'-')];dt_out($rows,$total);

case 'data_notifications':
    $p=[$uid];$where='user_id=?';
    $fdate1=trim((string)($_GET['fdate1']??'')); $fdate2=trim((string)($_GET['fdate2']??''));
    if($fdate1!==''){ $where.=' AND created_at>=?'; $p[]=$fdate1; }
    if($fdate2!==''){ $where.=' AND created_at<=?'; $p[]=$fdate2; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM notifications WHERE $where",$p)->fetch()['c'];$rows=[];foreach($db->query("SELECT * FROM notifications WHERE $where ORDER BY created_at DESC LIMIT $start,$len",$p)->fetchAll() as $x){$msg=esc($x['message']);$rows[]=[esc($x['created_at']),esc($x['title']),"<a href='#' id='view' info='".(int)$x['id']."' data='$msg'>".substr(strip_tags($x['message']),0,80)."</a>"]; }dt_out($rows,$total);

case 'readnotifications':
    $id=(int)($_POST['id']??0); if($id)$db->query('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?',[$id,$uid]);out_json(['success'=>true]);

case 'data_paymentrequests':
    $p=[]; if($role==='manager'){ $where='(p.user_id=? OR p.user_id IN (SELECT id FROM users WHERE parent_id=? OR parent_id IN (SELECT id FROM users WHERE parent_id=?)))';$p=[$uid,$uid,$uid]; } else {$where='p.user_id=?';$p=[$uid];}
    $fdate1=trim((string)($_GET['fdate1']??'')); $fdate2=trim((string)($_GET['fdate2']??''));
    if($fdate1!==''){ $where.=' AND p.created_at>=?'; $p[]=$fdate1; }
    if($fdate2!==''){ $where.=' AND p.created_at<=?'; $p[]=$fdate2; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM payment_requests p WHERE $where",$p)->fetch()['c'];$rows=[];foreach($db->query("SELECT p.* FROM payment_requests p WHERE $where ORDER BY created_at DESC LIMIT $start,$len",$p)->fetchAll() as $x)$rows[]=[esc($x['created_at']),esc($x['currency']),number_format((float)$x['amount'],2),esc($x['status']),esc($x['method']?:'-'),esc($x['details']?:'-'),$x['status']==='completed'?number_format((float)$x['amount'],2):'0.00','-',esc($x['processed_at']?:$x['updated_at'])];dt_out($rows,$total);

case 'data_creditnotes':
    $p=[]; if($role==='manager'){ $where='(c.user_id=? OR c.user_id IN (SELECT id FROM users WHERE parent_id=? OR parent_id IN (SELECT id FROM users WHERE parent_id=?)))';$p=[$uid,$uid,$uid]; } else {$where='c.user_id=?';$p=[$uid];}
    $fdate1=trim((string)($_GET['fdate1']??'')); $fdate2=trim((string)($_GET['fdate2']??''));
    if($fdate1!==''){ $where.=' AND c.created_at>=?'; $p[]=$fdate1; }
    if($fdate2!==''){ $where.=' AND c.created_at<=?'; $p[]=$fdate2; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM credit_notes c WHERE $where",$p)->fetch()['c'];$rows=[];foreach($db->query("SELECT c.*,u.username FROM credit_notes c LEFT JOIN users u ON u.id=c.user_id WHERE $where ORDER BY c.created_at DESC LIMIT $start,$len",$p)->fetchAll() as $x)$rows[]=[esc($x['created_at']),esc($x['username']?:'-'),esc($x['type']),esc($x['currency']),number_format((float)$x['amount'],4),'-','Completed','-'];dt_out($rows,$total);

case 'data_smsrangestats':
case 'data_smsagentstats':
case 'data_smsclientstats':
case 'data_smsnumberstats':
    $p=[];
    $scope=cdr_scope($role,$uid,$p,'c');

    // Role-aware payout expressions. A client CDR stores the Agent override in
    // agent_payout; an Agent-owned CDR stores the Agent payout in user_payout.
    if($role==='agent'){
        $myExpr="CASE WHEN u.role='client' THEN c.agent_payout ELSE c.user_payout END";
        $outExpr="CASE WHEN u.role='client' THEN c.user_payout ELSE 0 END";
    } elseif($role==='client'){
        $myExpr='c.user_payout';
        $outExpr='0';
    } else {
        $myExpr='c.my_payout';
        $outExpr="CASE WHEN u.role='client' THEN c.agent_payout ELSE c.user_payout END";
    }

    if($file==='data_smsagentstats' && $role==='manager'){
        // Group client traffic under its parent Agent so the Manager's Agent
        // report does not incorrectly show Client usernames as Agents.
        $group="CASE WHEN u.role='client' THEN u.parent_id ELSE u.id END, CASE WHEN u.role='client' THEN pu.username ELSE u.username END, c.currency";
        $sel="CASE WHEN u.role='client' THEN pu.username ELSE u.username END label";
        $fa=(int)($_GET['fagent']??0);
        if($fa){ $scope.=" AND (CASE WHEN u.role='client' THEN u.parent_id ELSE u.id END)=?"; $p[]=$fa; }
    } elseif($file==='data_smsclientstats' && $role==='agent'){
        $scope.=" AND u.role='client' AND u.parent_id=?"; $p[]=$uid;
        $group='c.user_id,u.username,c.currency'; $sel='u.username label';
        $fc=(int)($_GET['fclient']??0);
        if($fc){$scope.=' AND c.user_id=?';$p[]=$fc;}
    } elseif($file==='data_smsrangestats'){
        $group='c.range_id,r.range_name,c.currency'; $sel='r.range_name label';
    } elseif($file==='data_smsnumberstats'){
        $group='c.number,c.currency'; $sel='c.number label';
    } else {
        // Fallback for role/page combinations not normally exposed by the UI.
        $group='c.user_id,u.username,c.currency'; $sel='u.username label';
    }

    $sql="SELECT $sel,c.currency,SUM(c.sms_count) sms,SUM($myExpr) myp,SUM($outExpr) up
          FROM sms_cdr c
          LEFT JOIN sms_ranges r ON r.id=c.range_id
          LEFT JOIN users u ON u.id=c.user_id
          LEFT JOIN users pu ON pu.id=u.parent_id
          WHERE $scope
          GROUP BY $group
          ORDER BY sms DESC
          LIMIT $start,$len";
    $rows=[];
    foreach($db->query($sql,$p)->fetchAll() as $x){
        $rows[]=[esc($x['label']?:'-'),(int)$x['sms'],esc($x['currency']),number_format((float)$x['myp'],4),number_format((float)$x['up'],4)];
    }
    dt_out($rows,count($rows));

case 'data_smscdr':
case 'data_testsmscdr':
    $p=[];
    $where=cdr_scope($role,$uid,$p,'c');
    if($file==='data_testsmscdr') $where.=" AND c.sms_type='test'";

    // Apply the filters already present in the legacy UI.
    $fdate1=trim((string)($_GET['fdate1']??''));
    $fdate2=trim((string)($_GET['fdate2']??''));
    $frange=(int)($_GET['frange']??0);
    $fuser=(int)($_GET[$role==='manager'?'fagent':'fclient']??0);
    $fnum=trim((string)($_GET['fnum']??''));
    $fcli=trim((string)($_GET['fcli']??''));
    if($fdate1!==''){ $where.=' AND c.date_time>=?'; $p[]=$fdate1; }
    if($fdate2!==''){ $where.=' AND c.date_time<=?'; $p[]=$fdate2; }
    if($frange){ $where.=' AND c.range_id=?'; $p[]=$frange; }
    if($fuser){
        if($role==='manager'){
            $where.=" AND (CASE WHEN u.role='client' THEN u.parent_id ELSE u.id END)=?";
        } else {
            $where.=' AND c.user_id=?';
        }
        $p[]=$fuser;
    }
    if($fnum!==''){ $where.=' AND c.number LIKE ?'; $p[]='%'.$fnum.'%'; }
    if($fcli!==''){ $where.=' AND c.cli LIKE ?'; $p[]='%'.$fcli.'%'; }
    if($search!==''){
        $where.=' AND (c.number LIKE ? OR c.cli LIKE ? OR r.range_name LIKE ? OR u.username LIKE ? OR pu.username LIKE ?)';
        for($i=0;$i<5;$i++) $p[]='%'.$search.'%';
    }

    $joins=" FROM sms_cdr c
             LEFT JOIN sms_ranges r ON r.id=c.range_id
             LEFT JOIN users u ON u.id=c.user_id
             LEFT JOIN users pu ON pu.id=u.parent_id ";
    $total=(int)$db->query("SELECT COUNT(*) c $joins WHERE $where",$p)->fetch()['c'];
    $rows=[];
    $sql="SELECT c.*,r.range_name,u.username,u.role user_role,pu.username parent_username
          $joins WHERE $where ORDER BY c.date_time DESC LIMIT $start,$len";
    foreach($db->query($sql,$p)->fetchAll() as $x){
        if($file==='data_testsmscdr'){
            $rows[]=[esc($x['date_time']),esc($x['range_name']?:'-'),esc($x['number']),esc($x['cli']?:'-'),(int)$x['sms_count']];
            continue;
        }
        if($role==='client'){
            $rows[]=[esc($x['date_time']),esc($x['range_name']?:'-'),esc($x['number']),esc($x['cli']?:'-'),(int)$x['sms_count'],esc($x['currency']),number_format((float)$x['user_payout'],4)];
        } elseif($role==='agent'){
            $clientName=$x['user_role']==='client' ? ($x['username']?:'-') : '-';
            $myPayout=$x['user_role']==='client' ? (float)$x['agent_payout'] : (float)$x['user_payout'];
            $clientPayout=$x['user_role']==='client' ? (float)$x['user_payout'] : 0.0;
            $rows[]=[esc($x['date_time']),esc($x['range_name']?:'-'),esc($x['number']),esc($x['cli']?:'-'),esc($clientName),(int)$x['sms_count'],esc($x['currency']),number_format($myPayout,4),number_format($clientPayout,4)];
        } else {
            $agentName=$x['user_role']==='client' ? ($x['parent_username']?:'-') : ($x['username']?:'-');
            $agentPayout=$x['user_role']==='client' ? (float)$x['agent_payout'] : (float)$x['user_payout'];
            $view=(string)($_GET['view']??'reports');
            if($view==='stats'){
                $rows[]=[esc($x['date_time']),esc($x['range_name']?:'-'),esc($x['number']),esc($x['cli']?:'-'),esc($agentName),(int)$x['sms_count'],esc($x['currency']),number_format((float)$x['my_payout'],4),number_format($agentPayout,4)];
            } else {
                $rows[]=[esc($x['date_time']),esc($x['range_name']?:'-'),esc($x['number']),esc($x['cli']?:'-'),esc($agentName),(int)$x['sms_count'],esc($x['sms_type']),esc($x['currency']),number_format((float)$x['my_payout'],4),number_format($agentPayout,4)];
            }
        }
    }

    // The legacy CDR pages expect one hidden summary row at the end of aaData.
    // Supplying it prevents the UI from treating the last real CDR as totals.
    if($file==='data_smscdr'){
        $agg=$db->query(
            "SELECT c.currency,
                    SUM(c.sms_count) sms,
                    SUM(c.my_payout) manager_in,
                    SUM(CASE WHEN u.role='client' THEN c.agent_payout ELSE c.user_payout END) manager_out,
                    SUM(CASE WHEN u.role='client' THEN c.agent_payout ELSE c.user_payout END) agent_in,
                    SUM(CASE WHEN u.role='client' THEN c.user_payout ELSE 0 END) agent_out,
                    SUM(c.user_payout) client_in,
                    SUM(c.profit) stored_profit
             $joins WHERE $where GROUP BY c.currency",
            $p
        )->fetchAll();
        $cur=['USD'=>['sms'=>0,'in'=>0.0,'out'=>0.0,'profit'=>0.0], 'EUR'=>['sms'=>0,'in'=>0.0,'out'=>0.0,'profit'=>0.0], 'GBP'=>['sms'=>0,'in'=>0.0,'out'=>0.0,'profit'=>0.0]];
        $allSms=0;
        foreach($agg as $a){
            $c=$a['currency']; if(!isset($cur[$c])) continue;
            $sms=(int)$a['sms']; $allSms+=$sms; $cur[$c]['sms']=$sms;
            if($role==='manager'){
                $cur[$c]['in']=(float)$a['manager_in']; $cur[$c]['out']=(float)$a['manager_out']; $cur[$c]['profit']=(float)$a['stored_profit'];
            } elseif($role==='agent'){
                $cur[$c]['in']=(float)$a['agent_in']; $cur[$c]['out']=(float)$a['agent_out']; $cur[$c]['profit']=$cur[$c]['in']-$cur[$c]['out'];
            } else {
                $cur[$c]['in']=(float)$a['client_in'];
            }
        }
        if($role==='client'){
            $summary=[]; foreach(['USD','EUR','GBP'] as $c) $summary[]=number_format($cur[$c]['in'],4,'.',''); $summary[]=(string)$allSms;
            $ncols=7;
        } else {
            $summary=[];
            foreach(['USD','EUR','GBP'] as $c) $summary[]=number_format($cur[$c]['in'],4,'.','');
            foreach(['USD','EUR','GBP'] as $c) $summary[]=number_format($cur[$c]['out'],4,'.','');
            foreach(['USD','EUR','GBP'] as $c) $summary[]=number_format($cur[$c]['profit'],4,'.','');
            foreach(['USD','EUR','GBP'] as $c){ $pct=$cur[$c]['in']!=0 ? ($cur[$c]['profit']/$cur[$c]['in']*100) : 0; $summary[]=number_format($pct,2,'.',''); }
            $summary[]=(string)$allSms;
            $ncols=$role==='manager' && (string)($_GET['view']??'reports')!=='stats' ? 10 : 9;
        }
        $hidden=[implode(',',$summary)]; while(count($hidden)<$ncols) $hidden[]='';
        $rows[]=$hidden;
    }
    dt_out($rows,$total);

case 'data_smsbulkallocations':
    $where="a.user_id=? AND a.action='bulk_allocate'"; $p=[$uid];
    $total=(int)$db->query("SELECT COUNT(*) c FROM user_activity a WHERE $where",$p)->fetch()['c'];
    $rows=[];
    foreach($db->query("SELECT a.id,a.created_at,a.description FROM user_activity a WHERE $where ORDER BY a.created_at DESC LIMIT $start,$len",$p)->fetchAll() as $x){
        $d=json_decode($x['description'],true); if(!is_array($d)) $d=[];
        $names=[]; foreach(($d['targets']??[]) as $t) if(!empty($t['username'])) $names[]=$t['username'];
        $rows[]=[esc($x['created_at']),esc($names?implode(', ',$names):'-'),(int)($d['qty_each']??0),(int)($d['total']??0),"<a class='btn btn-mini btn-info' href='res/downloadbulk.php?id=".(int)$x['id']."'>Download</a>"];
    }
    dt_out($rows,$total);

default:
    if(str_starts_with($file,'data_')) dt_out([],0);
    if(str_starts_with($file,'aj_')) out_json(['results'=>[],'pagination'=>['more'=>false]]);
    out_json(['success'=>false,'message'=>'Backend endpoint is not implemented in this source package'],200);
}
} catch(Throwable $e){
    error_log('legacy res error '.$file.': '.$e->getMessage());
    if(str_starts_with($file,'aj_')) out_json(['results'=>[],'pagination'=>['more'=>false]]);
    dt_out([],0);
}
