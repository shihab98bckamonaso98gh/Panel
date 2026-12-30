<?php
/**
 * RTX SMS - Admin API
 * Global administration for managers, agents, clients, SMS ranges, number inventory,
 * SMS metadata, payment requests and system settings.
 *
 * Security note: inbound SMS bodies and verification codes are intentionally
 * not returned or stored here. The API exposes only an otp_detected flag.
 */

require_once __DIR__ . '/config.php';

session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'admin') {
    jsonResponse(['error' => 'Admin access required'], 403);
}

$db = Database::getInstance();
$adminId = (int)$_SESSION['user_id'];
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = preg_replace('/[^a-z0-9_-]/i', '', $_GET['action'] ?? 'summary');

function adminInput(): array {
    $input = getJsonInput();
    if (!is_array($input) || !$input) $input = $_POST;
    return is_array($input) ? $input : [];
}

function adminLimit($value, int $default = 100, int $max = 500): int {
    $n = (int)$value;
    if ($n < 1) return $default;
    return min($n, $max);
}

function adminOffset($value): int {
    return max(0, (int)$value);
}

function adminCleanString($value, int $maxLen = 255): string {
    $value = trim((string)$value);
    if (function_exists('mb_substr')) return mb_substr($value, 0, $maxLen);
    return substr($value, 0, $maxLen);
}

function adminBool($value): int {
    return in_array(strtolower((string)$value), ['1','true','yes','on'], true) ? 1 : 0;
}

function adminNormalizeSmsNumber($value): string {
    $value = (string)$value;
    $value = preg_replace('/^\xEF\xBB\xBF/', '', $value);
    $value = str_replace("\xC2\xA0", ' ', $value);
    $value = trim($value);
    if (preg_match('/^=\s*[\"\'](.+)[\"\']$/u', $value, $m)) $value = $m[1];
    $value = ltrim($value, "'\"");
    $value = rtrim($value, "'\"");
    $value = preg_replace('/[\s\-().]/u', '', $value);
    return trim($value);
}

function adminParseUploadedNumbers(array $file): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return [];
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['txt','csv'], true)) jsonResponse(['error' => 'Only TXT and CSV number files are supported'], 400);
    if ((int)($file['size'] ?? 0) > 10 * 1024 * 1024) jsonResponse(['error' => 'Numbers file is too large (maximum 10 MB)'], 400);
    $content = @file_get_contents((string)$file['tmp_name']);
    if ($content === false) jsonResponse(['error' => 'Could not read uploaded numbers file'], 400);
    $rows = preg_split('/\R/u', $content);
    $numbers = [];
    foreach ($rows as $i => $line) {
        $line = trim((string)$line);
        if ($line === '') continue;
        if ($ext === 'csv') {
            $parts = str_getcsv($line);
            $raw = (string)($parts[0] ?? '');
            $header = preg_replace('/^\xEF\xBB\xBF/', '', trim($raw));
            if ($i === 0 && preg_match('/^(number|phone|msisdn)$/i', $header)) continue;
            $number = adminNormalizeSmsNumber($raw);
        } else {
            $number = adminNormalizeSmsNumber($line);
        }
        if ($number === '' || !preg_match('/^\+?[0-9]{4,30}$/', $number)) continue;
        $numbers[$number] = true;
    }
    return array_keys($numbers);
}

function adminRoleParentValid(Database $db, string $role, ?int $parentId): bool {
    if ($role === 'manager') return true;
    if ($role === 'test') {
        // Test accounts are separate top-level accounts owned by Admin.
        return true;
    }
    if ($role === 'agent') {
        if (!$parentId) return false;
        return (bool)$db->query("SELECT id FROM users WHERE id=? AND role='manager' AND status='active' LIMIT 1", [$parentId])->fetch();
    }
    if ($role === 'client') {
        if (!$parentId) return false;
        return (bool)$db->query("SELECT id FROM users WHERE id=? AND role='agent' AND status='active' LIMIT 1", [$parentId])->fetch();
    }
    return false;
}

function adminSetting(Database $db, string $key, $fallback = null) {
    $row = $db->query("SELECT setting_value FROM system_settings WHERE setting_key=? LIMIT 1", [$key])->fetch();
    return $row ? $row['setting_value'] : $fallback;
}

function adminTableExists(Database $db, string $table): bool {
    try {
        $row = $db->query(
            "SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?",
            [$table]
        )->fetch();
        return (int)($row['c'] ?? 0) > 0;
    } catch (Throwable $e) {
        error_log('Admin table check failed for '.$table.': '.$e->getMessage());
        return false;
    }
}

function adminColumnExists(Database $db, string $table, string $column): bool {
    try {
        $row = $db->query(
            "SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?",
            [$table, $column]
        )->fetch();
        return (int)($row['c'] ?? 0) > 0;
    } catch (Throwable $e) {
        error_log('Admin column check failed for '.$table.'.'.$column.': '.$e->getMessage());
        return false;
    }
}

/**
 * Dashboard queries must never make the whole Admin overview blank just because
 * an optional/legacy table is missing. These helpers return safe fallbacks and
 * keep the core Manager/Agent/Client counters available.
 */
function adminSafeScalar(Database $db, string $sql, array $params = [], $fallback = 0, ?array &$warnings = null, string $label = '') {
    try {
        $row = $db->query($sql, $params)->fetch();
        if (!$row) return $fallback;
        $value = array_values($row)[0] ?? $fallback;
        return is_numeric($value) ? $value + 0 : $fallback;
    } catch (Throwable $e) {
        error_log('Admin safe scalar failed'.($label ? " [$label]" : '').': '.$e->getMessage());
        if ($warnings !== null && $label !== '') $warnings[] = $label;
        return $fallback;
    }
}

function adminSafeRows(Database $db, string $sql, array $params = [], ?array &$warnings = null, string $label = ''): array {
    try {
        $rows = $db->query($sql, $params)->fetchAll();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        error_log('Admin safe rows failed'.($label ? " [$label]" : '').': '.$e->getMessage());
        if ($warnings !== null && $label !== '') $warnings[] = $label;
        return [];
    }
}

function adminNotifyActiveAgents(Database $db, string $title): void {
    $rows = $db->query("SELECT id FROM users WHERE role='agent' AND status='active'")->fetchAll();
    foreach ($rows as $row) {
        createNotification((int)$row['id'], 'New Announcement', $title, 'info');
    }
}


function adminSmppControl(Database $db): void {
    $out = ['installed'=>adminTableExists($db,'smpp_config'),'jasmin_running'=>false,'active_config'=>null,'configs'=>[],'stats'=>['hourly'=>0,'daily'=>0]];
    if (function_exists('exec')) {
        $pid = @exec('pgrep -f jasmind');
        $out['jasmin_running'] = (bool)$pid;
    }
    if (!$out['installed']) { jsonResponse($out); }
    try {
        $rows=$db->query("SELECT id,config_name,inbound_host,inbound_port,inbound_system_id,status,total_received,last_received_at,created_at,updated_at FROM smpp_config ORDER BY id DESC")->fetchAll();
        $out['configs']=$rows;
        foreach($rows as $r){ if($r['status']==='active'){ $out['active_config']=$r; break; } }
        $out['stats']['hourly']=(int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE submit_date>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR)")->fetch()['c'];
        $out['stats']['daily']=(int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE submit_date>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 24 HOUR)")->fetch()['c'];
    } catch(Throwable $e) {
        $out['error']='SMPP tables are not ready. Run database/migrations/smpp_tables.sql first.';
    }
    jsonResponse($out);
}

function adminSmppSaveConfig(Database $db, int $adminId): void {
    if (!adminTableExists($db,'smpp_config')) jsonResponse(['error'=>'SMPP migration is required. Run database/migrations/smpp_tables.sql first.'],503);
    $in=adminInput();
    $id=(int)($in['id']??0);
    $name=adminCleanString($in['config_name']??'primary',50);
    $host=adminCleanString($in['inbound_host']??'0.0.0.0',100);
    $port=max(1,min(65535,(int)($in['inbound_port']??2775)));
    $system=adminCleanString($in['inbound_system_id']??'',50);
    $status=in_array(($in['status']??'inactive'),['active','inactive','maintenance'],true)?$in['status']:'inactive';
    $pass=(string)($in['inbound_password']??'');
    if($name===''||$system==='') jsonResponse(['error'=>'Config name and System ID are required'],422);
    try {
        if($status==='active') $db->query("UPDATE smpp_config SET status='inactive' WHERE id<>?",[$id]);
        if($id>0){
            if($pass!==''){
                $hash=password_hash($pass,PASSWORD_DEFAULT);
                $db->query("UPDATE smpp_config SET config_name=?,inbound_host=?,inbound_port=?,inbound_system_id=?,inbound_password=?,status=?,updated_at=UTC_TIMESTAMP() WHERE id=?",[$name,$host,$port,$system,$hash,$status,$id]);
            } else {
                $db->query("UPDATE smpp_config SET config_name=?,inbound_host=?,inbound_port=?,inbound_system_id=?,status=?,updated_at=UTC_TIMESTAMP() WHERE id=?",[$name,$host,$port,$system,$status,$id]);
            }
        } else {
            if($pass==='') jsonResponse(['error'=>'Password is required for a new SMPP configuration'],422);
            $hash=password_hash($pass,PASSWORD_DEFAULT);
            $db->query("INSERT INTO smpp_config(config_name,inbound_host,inbound_port,inbound_system_id,inbound_password,status,created_by) VALUES(?,?,?,?,?,?,?)",[$name,$host,$port,$system,$hash,$status,$adminId]);
            $id=(int)$db->lastInsertId();
        }
        logActivity($adminId,'smpp_config_save','SMPP configuration updated: '.$name);
        jsonResponse(['success'=>true,'message'=>'SMPP configuration saved','id'=>$id]);
    } catch(Throwable $e) { error_log('SMPP config save: '.$e->getMessage()); jsonResponse(['error'=>'Could not save SMPP configuration'],500); }
}

function adminSmppAccounts(Database $db): void {
    if (!adminTableExists($db,'smpp_users')) jsonResponse(['installed'=>false,'accounts'=>[],'error'=>'Run database/migrations/smpp_tables.sql first.']);
    $rows=$db->query("SELECT id,username,supplier_name,supplier_contact,bind_type,max_connections,allowed_ranges,status,total_messages,last_connected_at,created_at FROM smpp_users ORDER BY id DESC")->fetchAll();
    jsonResponse(['installed'=>true,'accounts'=>$rows]);
}

function adminSmppAccountSave(Database $db, int $adminId): void {
    if (!adminTableExists($db,'smpp_users')) jsonResponse(['error'=>'SMPP migration is required.'],503);
    $in=adminInput(); $id=(int)($in['id']??0);
    $username=adminCleanString($in['username']??'',50);
    $supplier=adminCleanString($in['supplier_name']??'',100);
    $contact=adminCleanString($in['supplier_contact']??'',100);
    $bind=in_array(($in['bind_type']??'TR'),['TX','RX','TR'],true)?$in['bind_type']:'TR';
    $max=max(1,min(1000,(int)($in['max_connections']??10)));
    $status=in_array(($in['status']??'active'),['active','suspended','disabled'],true)?$in['status']:'active';
    $ranges=adminCleanString($in['allowed_ranges']??'',2000);
    $password=(string)($in['password_hash']??'');
    if($username==='') jsonResponse(['error'=>'Username is required'],422);
    try{
        if($id>0){
            if($password!==''){
                $hash=password_hash($password,PASSWORD_DEFAULT);
                $db->query("UPDATE smpp_users SET username=?,supplier_name=?,supplier_contact=?,bind_type=?,max_connections=?,allowed_ranges=?,status=?,password_hash=? WHERE id=?",[$username,$supplier,$contact,$bind,$max,$ranges,$status,$hash,$id]);
            }else{
                $db->query("UPDATE smpp_users SET username=?,supplier_name=?,supplier_contact=?,bind_type=?,max_connections=?,allowed_ranges=?,status=? WHERE id=?",[$username,$supplier,$contact,$bind,$max,$ranges,$status,$id]);
            }
        }else{
            if($password==='') jsonResponse(['error'=>'Password is required for a new SMPP account'],422);
            $hash=password_hash($password,PASSWORD_DEFAULT);
            $db->query("INSERT INTO smpp_users(username,password_hash,supplier_name,supplier_contact,bind_type,max_connections,allowed_ranges,status,created_by) VALUES(?,?,?,?,?,?,?,?,?)",[$username,$hash,$supplier,$contact,$bind,$max,$ranges,$status,$adminId]);
            $id=(int)$db->lastInsertId();
        }
        logActivity($adminId,'smpp_account_save','SMPP account updated: '.$username);
        jsonResponse(['success'=>true,'message'=>'SMPP account saved','id'=>$id]);
    }catch(Throwable $e){error_log('SMPP account save: '.$e->getMessage());jsonResponse(['error'=>'Could not save SMPP account. Username may already exist.'],500);}
}

function adminSmppSessions(Database $db): void {
    if(!adminTableExists($db,'smpp_users')) jsonResponse(['sessions'=>[],'telemetry'=>false]);
    // smpp_users stores the gateway's last-known connection time. This is not a fake live socket list.
    $rows=$db->query("SELECT username,supplier_name,bind_type,total_messages messages,last_connected_at,status FROM smpp_users WHERE status='active' AND last_connected_at IS NOT NULL AND last_connected_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE) ORDER BY last_connected_at DESC")->fetchAll();
    $rows=array_map(function($r){$r['ip']='—';return $r;},$rows);
    jsonResponse(['telemetry'=>true,'sessions'=>$rows]);
}

function adminSmppDlr(Database $db): void {
    if(!adminTableExists($db,'smpp_cdr')) jsonResponse(['delivered'=>0,'pending'=>0,'failed'=>0,'dlr_rate'=>0,'rows'=>[]]);
    $del=(int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE message_status='delivered'")->fetch()['c'];
    $pen=(int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE message_status='pending'")->fetch()['c'];
    $fail=(int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE message_status='failed'")->fetch()['c'];
    $total=$del+$pen+$fail; $rate=$total?round(($del/$total)*100,2):0;
    $rows=$db->query("SELECT message_id,source_addr,destination_addr,message_status,submit_date,connector_id FROM smpp_cdr ORDER BY id DESC LIMIT 100")->fetchAll();
    jsonResponse(['delivered'=>$del,'pending'=>$pen,'failed'=>$fail,'dlr_rate'=>$rate,'rows'=>$rows]);
}

function adminSmppThroughput(Database $db): void {
    if(!adminTableExists($db,'smpp_cdr')) jsonResponse(['current_mps'=>0,'peak_mps'=>0,'total_24h'=>0,'rows'=>[]]);
    $total=(int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE submit_date>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 24 HOUR)")->fetch()['c'];
    $current=(int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE submit_date>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 SECOND)")->fetch()['c'];
    $rows=$db->query("SELECT DATE_FORMAT(submit_date,'%Y-%m-%d %H:%i:00') minute,COUNT(*) messages,ROUND(COUNT(*)/60,2) mps FROM smpp_cdr WHERE submit_date>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 MINUTE) GROUP BY minute ORDER BY minute DESC")->fetchAll();
    $peak=0; foreach($rows as $r){$peak=max($peak,(float)$r['mps']);}
    jsonResponse(['current_mps'=>round($current/60,2),'peak_mps'=>$peak,'total_24h'=>$total,'rows'=>$rows]);
}

function adminSmppSecurity(Database $db): void {
    $events=[];
    if(adminTableExists($db,'smpp_cdr')){
        $rows=$db->query("SELECT submit_date time,'Inbound SMS' event,CONCAT('Message ',message_id,' from ',source_addr) details FROM smpp_cdr ORDER BY id DESC LIMIT 30")->fetchAll();
        $events=$rows;
    }
    jsonResponse(['events'=>$events]);
}

function adminSmppLogs(Database $db): void {
    if(!adminTableExists($db,'smpp_cdr')) jsonResponse(['rows'=>[]]);
    $rows=$db->query("SELECT submit_date time,'Inbound SMS' event,connector_id account,'—' ip,message_status status FROM smpp_cdr ORDER BY id DESC LIMIT 100")->fetchAll();
    jsonResponse(['rows'=>$rows]);
}

switch ($action) {
    case 'summary':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSummary($db);
        break;
    case 'users':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminUsers($db);
        break;
    case 'user-create':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminCreateUser($db, $adminId);
        break;
    case 'user-status':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminUserStatus($db, $adminId);
        break;
    case 'user-delete':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminDeleteUser($db, $adminId);
        break;
    case 'ranges':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminRanges($db);
        break;
    case 'range-save':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSaveRange($db, $adminId);
        break;
    case 'range-delete':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminDeleteRange($db, $adminId);
        break;
    case 'numbers':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminNumbers($db);
        break;
    case 'number-unassign':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminUnassignNumber($db, $adminId);
        break;
    case 'range-return-numbers':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminReturnRangeNumbers($db, $adminId);
        break;
    case 'reports':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminReports($db);
        break;
    case 'payments':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminPayments($db);
        break;
    case 'smpp-control':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppControl($db);
        break;
    case 'smpp-config':
        if ($method !== 'GET' && $method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        if ($method === 'GET') adminSmppControl($db); else adminSmppSaveConfig($db,$adminId);
        break;
    case 'smpp-accounts':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppAccounts($db);
        break;
    case 'smpp-account-save':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppAccountSave($db,$adminId);
        break;
    case 'smpp-sessions':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppSessions($db);
        break;
    case 'smpp-dlr':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppDlr($db);
        break;
    case 'smpp-throughput':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppThroughput($db);
        break;
    case 'smpp-security':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppSecurity($db);
        break;
    case 'smpp-logs':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSmppLogs($db);
        break;
    case 'payment-status':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminPaymentStatus($db, $adminId);
        break;
    case 'integration-settings':
        if ($method === 'GET') adminGetIntegrationSettings($db);
        if ($method === 'POST') adminSaveIntegrationSettings($db, $adminId);
        jsonResponse(['error' => 'Method not allowed'], 405);
        break;
    case 'integration-token':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminGenerateIntegrationToken($db, $adminId);
        break;
    case 'agent-news':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminAgentNews($db);
        break;
    case 'agent-news-save':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminSaveAgentNews($db, $adminId);
        break;
    case 'agent-news-delete':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminDeleteAgentNews($db, $adminId);
        break;
    case 'settings':
        if ($method === 'GET') adminGetSettings($db);
        if ($method === 'POST') adminSaveSettings($db, $adminId);
        jsonResponse(['error' => 'Method not allowed'], 405);
        break;
    case 'activity':
        if ($method !== 'GET') jsonResponse(['error' => 'Method not allowed'], 405);
        adminActivity($db);
        break;
    case 'db-upgrade':
        if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        adminDbUpgrade($db, $adminId);
        break;
    default:
        jsonResponse(['error' => 'Invalid admin action'], 404);
}

function adminSummary(Database $db): void {
    $warnings = [];
    $counts = [
        'manager'=>0,'agent'=>0,'client'=>0,'numbers'=>0,'ranges'=>0,
        'sms_total'=>0,'sms_today'=>0,'otp_total'=>0,'otp_today'=>0,
        'pending_payments'=>0,'active_manager'=>0,'active_agent'=>0,'active_client'=>0,
    ];

    foreach (['manager','agent','client'] as $role) {
        $counts[$role] = (int)adminSafeScalar($db, "SELECT COUNT(*) c FROM users WHERE role=?", [$role], 0, $warnings, $role.'_count');
        $counts['active_'.$role] = (int)adminSafeScalar($db, "SELECT COUNT(*) c FROM users WHERE role=? AND status='active'", [$role], 0, $warnings, 'active_'.$role.'_count');
    }
    if (adminTableExists($db,'sms_numbers')) $counts['numbers']=(int)adminSafeScalar($db,"SELECT COUNT(*) c FROM sms_numbers",[],0,$warnings,'number_count');
    if (adminTableExists($db,'sms_ranges')) $counts['ranges']=(int)adminSafeScalar($db,"SELECT COUNT(*) c FROM sms_ranges",[],0,$warnings,'range_count');

    $hasCdr=adminTableExists($db,'sms_cdr');
    $hasOtp=$hasCdr && adminColumnExists($db,'sms_cdr','otp_detected');
    if ($hasCdr) {
        $counts['sms_total']=(int)adminSafeScalar($db,"SELECT COALESCE(SUM(sms_count),0) c FROM sms_cdr",[],0,$warnings,'sms_total');
        $counts['sms_today']=(int)adminSafeScalar($db,"SELECT COALESCE(SUM(sms_count),0) c FROM sms_cdr WHERE DATE(date_time)=UTC_DATE()",[],0,$warnings,'sms_today');
        if ($hasOtp) {
            $counts['otp_total']=(int)adminSafeScalar($db,"SELECT COALESCE(SUM(otp_detected),0) c FROM sms_cdr",[],0,$warnings,'otp_total');
            $counts['otp_today']=(int)adminSafeScalar($db,"SELECT COALESCE(SUM(otp_detected),0) c FROM sms_cdr WHERE DATE(date_time)=UTC_DATE()",[],0,$warnings,'otp_today');
        }
    }
    if (adminTableExists($db,'payment_requests')) $counts['pending_payments']=(int)adminSafeScalar($db,"SELECT COUNT(*) c FROM payment_requests WHERE status='pending'",[],0,$warnings,'pending_payments');

    $ownerNum = managerOwnerSql('n.assigned_to');
    $ownerCdr = managerOwnerSql('c.user_id');
    $topManagers = adminSafeRows($db,
        "SELECT m.id,m.username,m.status,
                (SELECT COUNT(*) FROM users a WHERE a.role='agent' AND a.parent_id=m.id) agent_count,
                (SELECT COUNT(DISTINCT n.range_id) FROM sms_numbers n WHERE $ownerNum=m.id) range_count,
                (SELECT COUNT(*) FROM sms_numbers n WHERE $ownerNum=m.id) number_count,
                (SELECT COALESCE(SUM(c.sms_count),0) FROM sms_cdr c WHERE $ownerCdr=m.id AND c.date_time>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)) sms_30d
         FROM users m WHERE m.role='manager'
         ORDER BY sms_30d DESC,m.created_at DESC LIMIT 8",
        [],$warnings,'manager_performance');

    $recent=[];
    if ($hasCdr) {
        $otpExpr=$hasOtp?'c.otp_detected':'0';
        $recent=adminSafeRows($db,
            "SELECT c.date_time,c.number,c.cli,c.sms_count,c.sms_type,$otpExpr otp_detected,c.currency,
                    r.range_name,
                    CASE WHEN u.role='agent' THEN mgr1.username WHEN u.role='client' THEN mgr2.username ELSE '-' END manager_name,
                    CASE WHEN u.role='client' THEN pu.username WHEN u.role='agent' THEN u.username ELSE '-' END agent_name,
                    CASE WHEN u.role='client' THEN u.username ELSE '-' END client_name
             FROM sms_cdr c
             LEFT JOIN sms_ranges r ON r.id=c.range_id
             LEFT JOIN users u ON u.id=c.user_id
             LEFT JOIN users pu ON pu.id=u.parent_id
             LEFT JOIN users mgr1 ON mgr1.id=u.parent_id AND u.role='agent'
             LEFT JOIN users mgr2 ON mgr2.id=pu.parent_id AND u.role='client'
             ORDER BY c.date_time DESC LIMIT 12",
            [],$warnings,'recent_sms');
    }

    $warnings=array_values(array_unique($warnings));
    jsonResponse(['success'=>true,'counts'=>$counts,'top_managers'=>$topManagers,'recent_sms'=>$recent,'degraded'=>!empty($warnings),'warnings'=>$warnings]);
}

function adminUsers(Database $db): void {
    $role=adminCleanString($_GET['role'] ?? 'manager',20);
    $status=adminCleanString($_GET['status'] ?? '',20);
    $search=adminCleanString($_GET['search'] ?? '',100);
    $limit=adminLimit($_GET['limit'] ?? 100,100,500);
    $offset=adminOffset($_GET['offset'] ?? 0);
    if (!in_array($role,['manager','agent','client','test'],true)) jsonResponse(['error'=>'Invalid role'],400);

    $hasProfiles=adminTableExists($db,'user_profiles');
    $hasSkype=$hasProfiles && adminColumnExists($db,'user_profiles','skype_id');
    $hasCountry=$hasProfiles && adminColumnExists($db,'user_profiles','country');
    $hasBalances=adminTableExists($db,'user_balances');
    $hasNumbers=adminTableExists($db,'sms_numbers');
    $where='u.role=?'; $params=[$role];
    if (in_array($status,['active','inactive','suspended'],true)) { $where.=' AND u.status=?'; $params[]=$status; }
    if ($search!=='') {
        if ($hasProfiles) {
            $searchParts=["u.username LIKE ?","COALESCE(u.email,'') LIKE ?","COALESCE(p.full_name,'') LIKE ?","COALESCE(p.phone,'') LIKE ?","COALESCE(p.company,'') LIKE ?","COALESCE(p.address,'') LIKE ?"];
            if ($hasSkype) $searchParts[]="COALESCE(p.skype_id,'') LIKE ?";
            if ($hasCountry) $searchParts[]="COALESCE(p.country,'') LIKE ?";
            $where.=' AND ('.implode(' OR ',$searchParts).')';
            foreach($searchParts as $_) $params[]='%'.$search.'%';
        } else {
            $where.=' AND (u.username LIKE ? OR COALESCE(u.email,\'\') LIKE ?)';
            $params[]='%'.$search.'%'; $params[]='%'.$search.'%';
        }
    }
    $profileJoin=$hasProfiles?' LEFT JOIN user_profiles p ON p.user_id=u.id ':'';
    if($hasProfiles){
        $profileSelect='p.full_name,p.phone,p.company,p.address,'.($hasSkype?'p.skype_id':'NULL skype_id').','.($hasCountry?'p.country':'NULL country');
    } else $profileSelect='NULL full_name,NULL phone,NULL company,NULL address,NULL skype_id,NULL country';

    try {
        $total=(int)$db->query("SELECT COUNT(*) c FROM users u $profileJoin WHERE $where",$params)->fetch()['c'];
        $rows=$db->query(
            "SELECT u.id,u.username,u.email,u.role,u.parent_id,u.status,u.last_login,u.created_at,$profileSelect,
                    parent.username parent_username,parent.role parent_role
             FROM users u $profileJoin LEFT JOIN users parent ON parent.id=u.parent_id
             WHERE $where ORDER BY u.created_at DESC,u.id DESC LIMIT $offset,$limit",$params)->fetchAll();
    } catch (Throwable $e) {
        error_log('Admin users primary query failed: '.$e->getMessage());
        $simpleWhere='role=?'; $simpleParams=[$role];
        if (in_array($status,['active','inactive','suspended'],true)) { $simpleWhere.=' AND status=?'; $simpleParams[]=$status; }
        if ($search!=='') { $simpleWhere.=' AND (username LIKE ? OR COALESCE(email,\'\') LIKE ?)'; $simpleParams[]='%'.$search.'%'; $simpleParams[]='%'.$search.'%'; }
        $total=(int)$db->query("SELECT COUNT(*) c FROM users WHERE $simpleWhere",$simpleParams)->fetch()['c'];
        $rows=$db->query("SELECT id,username,email,role,parent_id,status,last_login,created_at,NULL full_name,NULL phone,NULL company,NULL address,NULL skype_id,NULL country,NULL parent_username,NULL parent_role FROM users WHERE $simpleWhere ORDER BY created_at DESC,id DESC LIMIT $offset,$limit",$simpleParams)->fetchAll();
    }

    if ($rows) {
        $ids=array_map('intval',array_column($rows,'id'));
        $ph=implode(',',array_fill(0,count($ids),'?'));
        $children=[]; foreach($db->query("SELECT parent_id,COUNT(*) c FROM users WHERE parent_id IN ($ph) GROUP BY parent_id",$ids)->fetchAll() as $x) $children[(int)$x['parent_id']]=(int)$x['c'];
        $numbers=[]; if($hasNumbers) foreach($db->query("SELECT assigned_to,COUNT(*) c FROM sms_numbers WHERE assigned_to IN ($ph) GROUP BY assigned_to",$ids)->fetchAll() as $x) $numbers[(int)$x['assigned_to']]=(int)$x['c'];
        $balances=[]; if($hasBalances) foreach($db->query("SELECT user_id,currency,balance FROM user_balances WHERE user_id IN ($ph) ORDER BY currency",$ids)->fetchAll() as $x) $balances[(int)$x['user_id']][]=$x['currency'].':'.number_format((float)$x['balance'],4,'.','');
        foreach($rows as &$x){ $id=(int)$x['id']; $x['child_count']=$children[$id]??0; $x['direct_number_count']=$numbers[$id]??0; $x['balances']=isset($balances[$id])?implode(', ',$balances[$id]):''; }
        unset($x);
    }

    jsonResponse(['success'=>true,'total'=>$total,'data'=>$rows]);
}

function adminCreateUser(Database $db, int $adminId): void {
    $in = adminInput();
    $username = adminCleanString($in['username'] ?? '', 100);
    $password = (string)($in['password'] ?? '');
    $email = adminCleanString($in['email'] ?? '', 255);
    $fullName = adminCleanString($in['full_name'] ?? '', 255);
    $phone = adminCleanString($in['phone'] ?? '', 50);
    $skypeId = adminCleanString($in['skype_id'] ?? '', 100);
    $company = adminCleanString($in['company'] ?? '', 255);
    $address = adminCleanString($in['address'] ?? '', 2000);
    $country = adminCleanString($in['country'] ?? '', 120);
    $role = adminCleanString($in['role'] ?? '', 20);
    $parentId = isset($in['parent_id']) && (int)$in['parent_id'] > 0 ? (int)$in['parent_id'] : null;

    if (!preg_match('/^[A-Za-z0-9_.-]{3,100}$/', $username)) jsonResponse(['error'=>'Username must be 3-100 letters, numbers, dot, dash or underscore'],400);
    if (strlen($password) < 8) jsonResponse(['error'=>'Password must be at least 8 characters'],400);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) jsonResponse(['error'=>'Invalid email address'],400);
    if (!in_array($role, ['manager','agent','client','test'], true)) jsonResponse(['error'=>'Invalid role'],400);
    if (!adminRoleParentValid($db, $role, $parentId)) jsonResponse(['error'=>'Select a valid parent account for this role'],400);
    if ($db->query("SELECT id FROM users WHERE username=? LIMIT 1", [$username])->fetch()) jsonResponse(['error'=>'Username already exists'],409);

    // Managers are directly owned by Admin; Agents by Managers; Clients by Agents.
    if (in_array($role, ['manager','test'], true)) $parentId = $adminId;

    $db->beginTransaction();
    try {
        $db->query(
            "INSERT INTO users (username,password,email,role,parent_id,status,api_token) VALUES (?,?,?,?,?,'active',?)",
            [$username, generateHash($password), $email ?: null, $role, $parentId, generateToken()]
        );
        $id = (int)$db->lastInsertId();
        $db->query("INSERT INTO user_profiles (user_id,full_name,phone,address,company) VALUES (?,?,?,?,?)", [$id,$fullName ?: null,$phone ?: null,$address ?: null,$company ?: null]);
        if (adminColumnExists($db, 'user_profiles', 'skype_id')) {
            $db->query("UPDATE user_profiles SET skype_id=? WHERE user_id=?", [$skypeId ?: null,$id]);
        }
        if (adminColumnExists($db, 'user_profiles', 'country')) {
            $db->query("UPDATE user_profiles SET country=? WHERE user_id=?", [$country ?: null,$id]);
        }
        $db->query("INSERT INTO user_balances (user_id,currency,balance) VALUES (?, 'USD',0),(?, 'EUR',0),(?, 'GBP',0)", [$id,$id,$id]);
        $db->commit();
        logActivity($adminId, 'admin_user_created', "Admin created $role: $username");
        jsonResponse(['success'=>true,'message'=>ucfirst($role).' created successfully','id'=>$id]);
    } catch (Throwable $e) {
        if ($db->getConnection()->inTransaction()) $db->rollBack();
        error_log('Admin create user failed: '.$e->getMessage());
        jsonResponse(['error'=>'Could not create user'],500);
    }
}

function adminUserStatus(Database $db, int $adminId): void {
    $in = adminInput();
    $id = (int)($in['id'] ?? 0);
    $status = adminCleanString($in['status'] ?? '', 20);
    if (!$id || !in_array($status, ['active','inactive','suspended'], true)) jsonResponse(['error'=>'Invalid user or status'],400);
    $user = $db->query("SELECT id,username,role FROM users WHERE id=? AND role<>'admin' LIMIT 1", [$id])->fetch();
    if (!$user) jsonResponse(['error'=>'User not found'],404);
    $db->query("UPDATE users SET status=? WHERE id=?", [$status,$id]);
    logActivity($adminId, 'admin_user_status', "Set {$user['role']} {$user['username']} to $status");
    jsonResponse(['success'=>true,'message'=>'Status updated']);
}

function adminDeleteUser(Database $db, int $adminId): void {
    $in=adminInput(); $id=(int)($in['id']??0);
    if(!$id) jsonResponse(['error'=>'Invalid user'],400);
    $user=$db->query("SELECT id,username,role FROM users WHERE id=? AND role<>'admin' LIMIT 1",[$id])->fetch();
    if(!$user) jsonResponse(['error'=>'User not found'],404);
    $children=(int)$db->query("SELECT COUNT(*) c FROM users WHERE parent_id=?",[$id])->fetch()['c'];
    $numbers=adminTableExists($db,'sms_numbers')?(int)$db->query("SELECT COUNT(*) c FROM sms_numbers WHERE assigned_to=?",[$id])->fetch()['c']:0;
    if($children||$numbers) jsonResponse(['error'=>'Cannot delete this user while child accounts or assigned numbers still exist. Suspend the account instead.'],409);
    // Legacy ranges may still point at an old Manager. Re-home them to Admin first so the FK cannot cascade-delete inventory.
    if($user['role']==='manager' && adminTableExists($db,'sms_ranges')) $db->query("UPDATE sms_ranges SET manager_id=? WHERE manager_id=?",[$adminId,$id]);
    $db->query("DELETE FROM users WHERE id=?",[$id]);
    logActivity($adminId,'admin_user_deleted',"Deleted {$user['role']}: {$user['username']}");
    jsonResponse(['success'=>true,'message'=>'User deleted successfully']);
}

function adminRanges(Database $db): void {
    $search=adminCleanString($_GET['search'] ?? '',100);
    $status=adminCleanString($_GET['status'] ?? '',20);
    $limit=adminLimit($_GET['limit'] ?? 100,100,500); $offset=adminOffset($_GET['offset'] ?? 0);
    $where='1=1'; $params=[];
    if($search!==''){ $where.=' AND (r.range_name LIKE ? OR r.prefix LIKE ? OR COALESCE(r.memo,\'\') LIKE ?)'; for($i=0;$i<3;$i++)$params[]='%'.$search.'%'; }
    if(in_array($status,['active','inactive','exhausted'],true)){ $where.=' AND r.status=?'; $params[]=$status; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM sms_ranges r WHERE $where",$params)->fetch()['c'];
    $requestExpr=adminColumnExists($db,'sms_ranges','request_enabled')?'r.request_enabled':'1';
    $maxReqExpr=adminColumnExists($db,'sms_ranges','max_requests_per_agent')?'r.max_requests_per_agent':'NULL';
    $p11Expr=adminColumnExists($db,'sms_ranges','payout_1_1_enabled')?'r.payout_1_1_enabled':'1';
    $p71Expr=adminColumnExists($db,'sms_ranges','payout_7_1_enabled')?'r.payout_7_1_enabled':'1';
    $p77Expr=adminColumnExists($db,'sms_ranges','payout_7_7_enabled')?'r.payout_7_7_enabled':'1';
    $p3045Expr=adminColumnExists($db,'sms_ranges','payout_30_45_enabled')?'r.payout_30_45_enabled':'1';
    $rows=$db->query(
        "SELECT r.id,r.manager_id,r.range_name,r.prefix,r.currency,r.payout_1_1,r.payout_7_1,r.payout_7_7,r.payout_30_45,
                $p11Expr payout_1_1_enabled,$p71Expr payout_7_1_enabled,$p77Expr payout_7_7_enabled,$p3045Expr payout_30_45_enabled,
                r.test_number,r.total_numbers,r.available_numbers,r.memo,r.status,$requestExpr request_enabled,$maxReqExpr max_requests_per_agent,r.created_at,r.updated_at,
                'All Managers' manager_name,'global' manager_status,
                (SELECT COUNT(*) FROM sms_numbers n WHERE n.range_id=r.id) actual_total,
                (SELECT COUNT(*) FROM sms_numbers n WHERE n.range_id=r.id AND n.assigned_to IS NULL AND n.status='available') actual_available,
                (SELECT COUNT(*) FROM sms_numbers n WHERE n.range_id=r.id AND n.assigned_to IS NOT NULL) assigned_numbers
         FROM sms_ranges r WHERE $where ORDER BY r.created_at DESC,r.id DESC LIMIT $offset,$limit",$params)->fetchAll();
    jsonResponse(['success'=>true,'total'=>$total,'data'=>$rows,'scope'=>'all_managers']);
}

function adminSaveRange(Database $db, int $adminId): void {
    $in = adminInput();
    $id = max(0, (int)($in['id'] ?? 0));
    // Ranges are Admin-owned and globally available to every Manager.
    $managerId = $adminId;
    $name = adminCleanString($in['range_name'] ?? $in['rangename'] ?? '', 255);
    $prefix = adminCleanString($in['prefix'] ?? '', 20);
    $currency = strtoupper(adminCleanString($in['currency'] ?? 'USD', 3));
    $status = adminCleanString($in['status'] ?? 'active', 20);
    $requestEnabled = adminBool($in['request_enabled'] ?? 1);
    // How many separate request submissions one Agent may make for this range. Blank/0 = unlimited.
    $maxRequestsRaw = preg_replace('/[^0-9]/', '', (string)($in['max_requests_per_agent'] ?? ''));
    $maxRequestsPerAgent = ($maxRequestsRaw !== '' && (int)$maxRequestsRaw > 0) ? (int)$maxRequestsRaw : null;
    $memo = adminCleanString($in['memo'] ?? '', 2000);
    $testNumber = adminNormalizeSmsNumber($in['test_number'] ?? $in['testnumber'] ?? '');
    $p11 = ($in['payout_1_1'] ?? '') !== '' ? (float)$in['payout_1_1'] : null;
    $p71 = ($in['payout_7_1'] ?? '') !== '' ? (float)$in['payout_7_1'] : null;
    $p77 = ($in['payout_7_7'] ?? '') !== '' ? (float)$in['payout_7_7'] : null;
    $p3045 = ($in['payout_30_45'] ?? '') !== '' ? (float)$in['payout_30_45'] : null;
    // Each payout term has its own independent Admin on/off toggle, separate from whether a rate is set.
    $p11Enabled = adminBool($in['payout_1_1_enabled'] ?? 1);
    $p71Enabled = adminBool($in['payout_7_1_enabled'] ?? 1);
    $p77Enabled = adminBool($in['payout_7_7_enabled'] ?? 1);
    $p3045Enabled = adminBool($in['payout_30_45_enabled'] ?? 1);

    if ($name === '' || $prefix === '') jsonResponse(['error' => 'Range name and prefix are required'], 400);
    if (!preg_match('/^\\+?[0-9]{1,20}$/', $prefix)) jsonResponse(['error' => 'Prefix may contain digits and an optional leading + only'], 400);
    if (!in_array($currency, ['USD','EUR','GBP'], true)) jsonResponse(['error' => 'Invalid currency'], 400);
    if (!in_array($status, ['active','inactive','exhausted'], true)) jsonResponse(['error' => 'Invalid range status'], 400);
    if ($p11 === null || $p11 < 0 || $p71 < 0 || $p77 < 0 || $p3045 < 0) jsonResponse(['error' => 'Payout values must be zero or greater; 1/1 payout is required'], 400);
    if ($testNumber !== '' && !preg_match('/^\\+?[0-9]{4,30}$/', $testNumber)) jsonResponse(['error' => 'Invalid test number'], 400);

    $existing = null;
    if ($id) {
        $existing = $db->query("SELECT * FROM sms_ranges WHERE id=? LIMIT 1", [$id])->fetch();
        if (!$existing) jsonResponse(['error' => 'Range not found'], 404);
    }

    $numbers = [];
    if (isset($_FILES['numbersfile']) && ($_FILES['numbersfile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $numbers = adminParseUploadedNumbers($_FILES['numbersfile']);
        if (!$numbers) jsonResponse(['error' => 'No valid phone numbers were found in the uploaded file'], 400);
    } elseif (!$existing) {
        jsonResponse(['error' => 'Upload a TXT or CSV numbers file when creating a range'], 400);
    }

    if ($testNumber !== '') {
        $testDigits = preg_replace('/\\D+/', '', $testNumber);
        $matched = null;
        foreach ($numbers as $number) {
            if ($number === $testNumber || preg_replace('/\\D+/', '', $number) === $testDigits) { $matched = $number; break; }
        }
        if ($matched !== null) {
            $testNumber = $matched;
        } elseif ($existing) {
            $existingTest = $db->query("SELECT number FROM sms_numbers WHERE range_id=? AND REPLACE(number,'+','')=REPLACE(?,'+','') LIMIT 1", [$id,$testNumber])->fetch();
            if ($existingTest) $testNumber = $existingTest['number'];
            else jsonResponse(['error' => 'Test number must belong to this range or be included in the uploaded number file'], 400);
        } else {
            jsonResponse(['error' => 'Test number must be included in the uploaded number file'], 400);
        }
    }

    $db->beginTransaction();
    try {
        // Base columns always present, plus optional toggle columns only written when the
        // matching migration has been applied (adminColumnExists), so this still works on
        // databases that haven't been upgraded yet.
        $cols = ['manager_id','range_name','prefix','currency','payout_1_1','payout_7_1','payout_7_7','payout_30_45','test_number','memo','status'];
        $vals = [$managerId,$name,$prefix,$currency,$p11,$p71,$p77,$p3045,$testNumber ?: null,$memo ?: null,$status];
        $optionalToggles = [
            'request_enabled' => $requestEnabled,
            'max_requests_per_agent' => $maxRequestsPerAgent,
            'payout_1_1_enabled' => $p11Enabled,
            'payout_7_1_enabled' => $p71Enabled,
            'payout_7_7_enabled' => $p77Enabled,
            'payout_30_45_enabled' => $p3045Enabled,
        ];
        $skippedToggles = [];
        foreach ($optionalToggles as $col => $val) {
            if (adminColumnExists($db,'sms_ranges',$col)) { $cols[] = $col; $vals[] = $val; }
            else { $skippedToggles[] = $col; }
        }

        if ($existing) {
            $setSql = implode(',', array_map(fn($c) => "$c=?", $cols));
            $db->query("UPDATE sms_ranges SET $setSql WHERE id=?", array_merge($vals, [$id]));
            $rangeId = $id;
        } else {
            $placeholders = implode(',', array_fill(0, count($cols), '?'));
            $db->query("INSERT INTO sms_ranges (".implode(',', $cols).") VALUES ($placeholders)", $vals);
            $rangeId = (int)$db->lastInsertId();
        }

        $inserted = 0;
        $duplicates = 0;
        foreach ($numbers as $number) {
            $exists = $db->query("SELECT id FROM sms_numbers WHERE number=? LIMIT 1", [$number])->fetch();
            if ($exists) { $duplicates++; continue; }
            $isTest = ($testNumber !== '' && preg_replace('/\\D+/', '', $number) === preg_replace('/\\D+/', '', $testNumber)) ? 1 : 0;
            $db->query("INSERT INTO sms_numbers (range_id,number,is_test,status) VALUES (?,?,?,'available')", [$rangeId,$number,$isTest]);
            $inserted++;
        }

        if ($testNumber !== '') {
            $matchedRow = $db->query("SELECT id,number FROM sms_numbers WHERE range_id=? AND REPLACE(number,'+','')=REPLACE(?,'+','') LIMIT 1", [$rangeId,$testNumber])->fetch();
            if ($matchedRow) {
                $testNumber = $matchedRow['number'];
                $db->query("UPDATE sms_numbers SET is_test=CASE WHEN id=? THEN 1 ELSE 0 END WHERE range_id=?", [(int)$matchedRow['id'],$rangeId]);
                $db->query("UPDATE sms_ranges SET test_number=? WHERE id=?", [$testNumber,$rangeId]);
            }
        } else {
            $db->query("UPDATE sms_numbers SET is_test=0 WHERE range_id=?", [$rangeId]);
        }

        $counts = $db->query(
            "SELECT COUNT(*) total,SUM(CASE WHEN assigned_to IS NULL AND status='available' THEN 1 ELSE 0 END) available FROM sms_numbers WHERE range_id=?",
            [$rangeId]
        )->fetch();
        $db->query("UPDATE sms_ranges SET total_numbers=?,available_numbers=? WHERE id=?", [(int)($counts['total'] ?? 0),(int)($counts['available'] ?? 0),$rangeId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->getConnection()->inTransaction()) $db->rollBack();
        error_log('Admin range save failed: '.$e->getMessage());
        jsonResponse(['error' => APP_DEBUG ? $e->getMessage() : 'Could not save SMS range'], 500);
    }

    $mode = $existing ? 'updated' : 'created';
    logActivity($adminId, 'admin_range_'.$mode, ucfirst($mode)." global range #$rangeId $name for all Managers; Agent request ".($requestEnabled?'enabled':'disabled')."; imported $inserted number(s), skipped $duplicates duplicate(s)");
    $message = 'Range '.($existing?'updated':'created').' successfully';
    if ($skippedToggles) {
        $message .= ' — NOTE: '.implode(', ', $skippedToggles).' could not be saved because the database is missing that column. Run "php scripts/setup.php" (or apply the matching migration in database/migrations/) then try again.';
    } elseif (adminColumnExists($db, 'sms_ranges', 'max_requests_per_agent')) {
        // Re-read the column we just wrote, straight from the database, so the confirmation
        // reflects what was actually persisted rather than what we merely intended to save.
        $verify = $db->query("SELECT max_requests_per_agent FROM sms_ranges WHERE id=? LIMIT 1", [$rangeId])->fetch();
        $storedLimit = $verify ? $verify['max_requests_per_agent'] : null;
        $message .= ' (Max Requests / Agent saved as: '.(($storedLimit === null || (int)$storedLimit <= 0) ? 'Unlimited' : (int)$storedLimit).')';
    }
    jsonResponse(['success'=>true,'message'=>$message,'id'=>$rangeId,'inserted'=>$inserted,'duplicates'=>$duplicates,'skipped_columns'=>$skippedToggles]);
}

/**
 * One-click, idempotent schema upgrade for SMS-range Admin controls, runnable
 * from inside the Admin panel (no server/CLI access required). Mirrors the
 * guarded ALTER/CREATE statements in scripts/setup.php for just the range
 * feature columns/table, so it's safe to click any number of times.
 */
function adminDbUpgrade(Database $db, int $adminId): void {
    $applied = [];
    $already = [];
    try {
        if (adminTableExists($db, 'sms_ranges')) {
            $columnDefs = [
                'request_enabled' => "ALTER TABLE sms_ranges ADD COLUMN request_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER status",
                'max_requests_per_agent' => "ALTER TABLE sms_ranges ADD COLUMN max_requests_per_agent INT UNSIGNED DEFAULT NULL AFTER request_enabled",
                'payout_1_1_enabled' => "ALTER TABLE sms_ranges ADD COLUMN payout_1_1_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER payout_30_45",
                'payout_7_1_enabled' => "ALTER TABLE sms_ranges ADD COLUMN payout_7_1_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER payout_1_1_enabled",
                'payout_7_7_enabled' => "ALTER TABLE sms_ranges ADD COLUMN payout_7_7_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER payout_7_1_enabled",
                'payout_30_45_enabled' => "ALTER TABLE sms_ranges ADD COLUMN payout_30_45_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER payout_7_7_enabled",
            ];
            foreach ($columnDefs as $col => $sql) {
                if (adminColumnExists($db, 'sms_ranges', $col)) { $already[] = "sms_ranges.$col"; continue; }
                $db->query($sql);
                $applied[] = "sms_ranges.$col";
            }
        } else {
            jsonResponse(['error' => 'sms_ranges table does not exist. Import database/schema.sql first.'], 409);
        }

        if (!adminTableExists($db, 'sms_range_agent_requests')) {
            $db->query("CREATE TABLE sms_range_agent_requests (
              id INT UNSIGNED NOT NULL AUTO_INCREMENT,
              range_id INT UNSIGNED NOT NULL,
              agent_id INT UNSIGNED NOT NULL,
              request_count INT UNSIGNED NOT NULL DEFAULT 0,
              last_requested_at DATETIME DEFAULT NULL,
              created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (id),
              UNIQUE KEY uk_range_agent (range_id, agent_id),
              KEY idx_agent (agent_id),
              CONSTRAINT fk_rar_range FOREIGN KEY (range_id) REFERENCES sms_ranges(id) ON DELETE CASCADE,
              CONSTRAINT fk_rar_agent FOREIGN KEY (agent_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $applied[] = 'sms_range_agent_requests (table)';
        } else {
            $already[] = 'sms_range_agent_requests (table)';
        }
    } catch (Throwable $e) {
        error_log('Admin DB upgrade failed: '.$e->getMessage());
        jsonResponse(['error' => APP_DEBUG ? $e->getMessage() : 'Database upgrade failed. Check server error log.'], 500);
    }

    logActivity($adminId, 'admin_db_upgrade', 'Applied: '.($applied ? implode(', ', $applied) : 'nothing new').'; already present: '.($already ? implode(', ', $already) : 'none'));
    $message = $applied ? ('Database upgraded. Added: '.implode(', ', $applied)) : 'Nothing to upgrade — all columns/tables already exist.';
    jsonResponse(['success' => true, 'message' => $message, 'applied' => $applied, 'already_present' => $already]);
}

function adminDeleteRange(Database $db, int $adminId): void {
    $in=adminInput(); $id=(int)($in['id']??0);
    if(!$id) jsonResponse(['error'=>'Range ID required'],400);
    $range=$db->query("SELECT id,range_name FROM sms_ranges WHERE id=? LIMIT 1",[$id])->fetch();
    if(!$range) jsonResponse(['error'=>'Range not found'],404);
    $assigned=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to IS NOT NULL",[$id])->fetch()['c'];
    if($assigned>0) jsonResponse(['error'=>"Cannot delete this range while $assigned number(s) are assigned. Unassign them first."],409);
    $db->query("DELETE FROM sms_ranges WHERE id=?",[$id]);
    logActivity($adminId,'admin_range_deleted',"Deleted global range #$id {$range['range_name']}");
    jsonResponse(['success'=>true,'message'=>'Range deleted']);
}

function adminNumbers(Database $db): void {
    $search=adminCleanString($_GET['search'] ?? '',100); $managerId=(int)($_GET['manager_id']??0);
    $status=adminCleanString($_GET['status'] ?? '',20); $limit=adminLimit($_GET['limit'] ?? 100); $offset=adminOffset($_GET['offset'] ?? 0);
    $where='1=1'; $params=[];
    if($search!==''){
        $where.=' AND (n.number LIKE ? OR r.range_name LIKE ? OR r.prefix LIKE ? OR au.username LIKE ? OR mgr.username LIKE ?)';
        for($i=0;$i<5;$i++)$params[]='%'.$search.'%';
    }
    if($managerId){ $where.=' AND mgr.id=?'; $params[]=$managerId; }
    if(in_array($status,['available','assigned','reserved'],true)){ $where.=' AND n.status=?'; $params[]=$status; }
    $joins=" FROM sms_numbers n
             JOIN sms_ranges r ON r.id=n.range_id
             LEFT JOIN users au ON au.id=n.assigned_to
             LEFT JOIN users ap ON ap.id=au.parent_id
             LEFT JOIN users mgr ON mgr.id=(CASE WHEN au.role='manager' THEN au.id WHEN au.role='agent' THEN au.parent_id WHEN au.role='client' THEN ap.parent_id ELSE NULL END) ";
    $total=(int)$db->query("SELECT COUNT(*) c $joins WHERE $where",$params)->fetch()['c'];
    $rows=$db->query(
        "SELECT n.id,n.number,n.status,n.pay_term,n.payout_rate,n.is_test,n.assigned_at,
                r.range_name,r.prefix,r.currency,
                mgr.id manager_id,COALESCE(mgr.username,'Global Pool') manager_name,
                au.id assigned_user_id,au.username assigned_username,au.role assigned_role
         $joins WHERE $where ORDER BY n.created_at DESC,n.id DESC LIMIT $offset,$limit",$params)->fetchAll();
    jsonResponse(['success'=>true,'total'=>$total,'data'=>$rows]);
}

function adminUnassignNumber(Database $db, int $adminId): void {
    $in=adminInput(); $id=(int)($in['id']??0);
    if(!$id) jsonResponse(['error'=>'Invalid number'],400);
    $row=$db->query(
        "SELECT n.id,n.number,n.status,au.username assigned_username,au.role assigned_role
         FROM sms_numbers n LEFT JOIN users au ON au.id=n.assigned_to WHERE n.id=? LIMIT 1",[$id])->fetch();
    if(!$row) jsonResponse(['error'=>'Number not found'],404);
    if($row['status']!=='assigned' || !$row['assigned_username']) jsonResponse(['error'=>'This number is not currently assigned to anyone'],409);
    $db->query("UPDATE sms_numbers SET assigned_to=NULL,assigned_at=NULL,status='available' WHERE id=?",[$id]);
    logActivity($adminId,'admin_number_unassigned',"Unassigned SMS number {$row['number']} from {$row['assigned_role']} {$row['assigned_username']}");
    jsonResponse(['success'=>true,'message'=>'Number returned to the available pool']);
}

function adminReturnRangeNumbers(Database $db, int $adminId): void {
    $in=adminInput(); $rangeId=(int)($in['range_id']??0);
    if(!$rangeId) jsonResponse(['error'=>'Range is required'],400);
    $range=$db->query("SELECT id,range_name FROM sms_ranges WHERE id=? LIMIT 1",[$rangeId])->fetch();
    if(!$range) jsonResponse(['error'=>'Range not found'],404);
    $count=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND status='assigned'",[$rangeId])->fetch()['c'];
    if($count===0) jsonResponse(['success'=>true,'message'=>'No assigned numbers in this range. Nothing to return.','returned'=>0]);
    $db->query("UPDATE sms_numbers SET assigned_to=NULL,assigned_at=NULL,status='available' WHERE range_id=? AND status='assigned'",[$rangeId]);
    logActivity($adminId,'admin_range_numbers_returned',"Returned $count number(s) from range {$range['range_name']} to the available pool");
    jsonResponse(['success'=>true,'message'=>"$count number(s) returned to the available pool",'returned'=>$count]);
}

function adminReports(Database $db): void {
    $search=adminCleanString($_GET['search'] ?? '',100); $from=adminCleanString($_GET['from'] ?? '',25); $to=adminCleanString($_GET['to'] ?? '',25);
    $managerId=(int)($_GET['manager_id']??0); $agentId=(int)($_GET['agent_id']??0); $otpOnly=adminBool($_GET['otp_only']??0);
    $limit=adminLimit($_GET['limit'] ?? 100); $offset=adminOffset($_GET['offset'] ?? 0);
    $where='1=1'; $params=[];
    if($from!==''){ $where.=' AND c.date_time>=?'; $params[]=$from; }
    if($to!==''){ $where.=' AND c.date_time<=?'; $params[]=$to; }
    if($managerId){ $where.=' AND mgr.id=?'; $params[]=$managerId; }
    if($agentId){ $where.=" AND (CASE WHEN u.role='client' THEN u.parent_id WHEN u.role='agent' THEN u.id ELSE NULL END)=?"; $params[]=$agentId; }
    if($otpOnly) $where.=' AND c.otp_detected=1';
    if($search!==''){
        $where.=' AND (c.number LIKE ? OR c.cli LIKE ? OR r.range_name LIKE ? OR mgr.username LIKE ? OR u.username LIKE ? OR pu.username LIKE ?)';
        for($i=0;$i<6;$i++)$params[]='%'.$search.'%';
    }
    $joins=" FROM sms_cdr c
             LEFT JOIN sms_ranges r ON r.id=c.range_id
             LEFT JOIN users u ON u.id=c.user_id
             LEFT JOIN users pu ON pu.id=u.parent_id
             LEFT JOIN users mgr ON mgr.id=(CASE WHEN u.role='manager' THEN u.id WHEN u.role='agent' THEN u.parent_id WHEN u.role='client' THEN pu.parent_id ELSE NULL END) ";
    $total=(int)$db->query("SELECT COUNT(*) c $joins WHERE $where",$params)->fetch()['c'];
    $rows=$db->query(
        "SELECT c.id,c.date_time,c.number,c.cli,c.sms_count,c.sms_type,c.otp_detected,c.currency,c.my_payout,c.user_payout,c.agent_payout,c.profit,c.smpp_status,
                r.range_name,mgr.id manager_id,COALESCE(mgr.username,'-') manager_name,
                CASE WHEN u.role='client' THEN pu.id WHEN u.role='agent' THEN u.id ELSE NULL END agent_id,
                CASE WHEN u.role='client' THEN pu.username WHEN u.role='agent' THEN u.username ELSE '-' END agent_name,
                CASE WHEN u.role='client' THEN u.username ELSE '-' END client_name
         $joins WHERE $where ORDER BY c.date_time DESC LIMIT $offset,$limit",$params)->fetchAll();
    $summary=$db->query("SELECT COALESCE(SUM(c.sms_count),0) sms,COALESCE(SUM(c.otp_detected),0) otp,COALESCE(SUM(c.my_payout),0) payout_in,COALESCE(SUM(c.profit),0) profit $joins WHERE $where",$params)->fetch();
    jsonResponse(['success'=>true,'total'=>$total,'summary'=>$summary,'data'=>$rows,'message_content_exposed'=>false]);
}

function adminPayments(Database $db): void {
    $status=adminCleanString($_GET['status'] ?? '',20);
    $limit=adminLimit($_GET['limit'] ?? 100);
    $offset=adminOffset($_GET['offset'] ?? 0);
    $where='1=1';$params=[];
    if(in_array($status,['pending','approved','rejected','completed'],true)){ $where.=' AND p.status=?';$params[]=$status; }
    $total=(int)$db->query("SELECT COUNT(*) c FROM payment_requests p WHERE $where",$params)->fetch()['c'];
    $rows=$db->query(
        "SELECT p.id,p.created_at,p.currency,p.amount,p.method,p.details,p.status,p.processed_at,
                u.username,u.role,par.username parent_username
         FROM payment_requests p JOIN users u ON u.id=p.user_id LEFT JOIN users par ON par.id=u.parent_id
         WHERE $where ORDER BY p.created_at DESC LIMIT $offset,$limit",$params
    )->fetchAll();
    jsonResponse(['success'=>true,'total'=>$total,'data'=>$rows]);
}

function adminPaymentStatus(Database $db,int $adminId): void {
    $in=adminInput();$id=(int)($in['id']??0);$status=adminCleanString($in['status']??'',20);
    if(!$id||!in_array($status,['pending','approved','rejected','completed'],true)) jsonResponse(['error'=>'Invalid payment request or status'],400);
    $row=$db->query("SELECT id,user_id,status FROM payment_requests WHERE id=? LIMIT 1",[$id])->fetch();
    if(!$row) jsonResponse(['error'=>'Payment request not found'],404);
    $processedAt=in_array($status,['approved','rejected','completed'],true)?gmdate('Y-m-d H:i:s'):null;
    $db->query("UPDATE payment_requests SET status=?,processed_by=?,processed_at=? WHERE id=?",[$status,$adminId,$processedAt,$id]);
    createNotification((int)$row['user_id'],'Payment Request Updated','Your payment request status is now '.ucfirst($status),$status==='rejected'?'warning':'info');
    logActivity($adminId,'admin_payment_status',"Payment request #$id set to $status");
    jsonResponse(['success'=>true,'message'=>'Payment request updated']);
}

function adminGetSmppConfig(Database $db): void {
    if (!adminTableExists($db, 'smpp_config')) {
        jsonResponse([
            'success' => true,
            'installed' => false,
            'configs' => [],
            'active_config' => null,
            'stats' => ['hourly' => 0, 'daily' => 0],
            'jasmin_running' => false,
            'message' => 'SMPP tables are not installed. Run database/migrations/admin_smpp_news_upgrade.sql.'
        ]);
    }

    $rows = $db->query(
        "SELECT id,config_name,inbound_host,inbound_port,inbound_system_id,status,total_received,last_received_at,created_at,updated_at,
                CASE WHEN inbound_password IS NULL OR inbound_password='' THEN 0 ELSE 1 END password_configured
         FROM smpp_config
         ORDER BY CASE status WHEN 'active' THEN 0 WHEN 'maintenance' THEN 1 ELSE 2 END,id DESC"
    )->fetchAll();

    $active = null;
    foreach ($rows as $row) {
        if ($row['status'] === 'active') { $active = $row; break; }
    }

    $hourly = 0;
    $daily = 0;
    if (adminTableExists($db, 'smpp_cdr')) {
        $hourly = (int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE submit_date>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR)")->fetch()['c'];
        $daily = (int)$db->query("SELECT COUNT(*) c FROM smpp_cdr WHERE submit_date>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 24 HOUR)")->fetch()['c'];
    }

    $jasminRunning = false;
    if (function_exists('exec')) {
        $out = [];
        $code = 1;
        @exec('pgrep -f jasmind 2>/dev/null', $out, $code);
        $jasminRunning = $code === 0 && !empty($out);
    }

    jsonResponse([
        'success' => true,
        'installed' => true,
        'configs' => $rows,
        'active_config' => $active,
        'stats' => ['hourly' => $hourly, 'daily' => $daily],
        'jasmin_running' => $jasminRunning,
        'connection_info' => [
            'api_port' => defined('JASMIN_API_PORT') ? (string)JASMIN_API_PORT : '1401'
        ]
    ]);
}

function adminSaveSmppConfig(Database $db, int $adminId): void {
    if (!adminTableExists($db, 'smpp_config')) {
        jsonResponse(['error' => 'SMPP tables are not installed. Run database/migrations/admin_smpp_news_upgrade.sql first.'], 409);
    }

    $in = adminInput();
    $id = max(0, (int)($in['id'] ?? 0));
    $name = adminCleanString($in['config_name'] ?? '', 50);
    $host = adminCleanString($in['inbound_host'] ?? '', 100);
    $port = (int)($in['inbound_port'] ?? 0);
    $systemId = adminCleanString($in['inbound_system_id'] ?? '', 50);
    $password = (string)($in['inbound_password'] ?? '');
    $status = adminCleanString($in['status'] ?? 'inactive', 20);

    if ($name === '' || !preg_match('/^[A-Za-z0-9_. -]{1,50}$/', $name)) {
        jsonResponse(['error' => 'Config name may contain letters, numbers, spaces, dot, dash and underscore only'], 400);
    }
    if ($host === '' || preg_match('/[\x00-\x1F\x7F]/', $host)) jsonResponse(['error' => 'Valid inbound host is required'], 400);
    if ($port < 1 || $port > 65535) jsonResponse(['error' => 'Inbound port must be between 1 and 65535'], 400);
    if ($systemId === '') jsonResponse(['error' => 'System ID is required'], 400);
    if (!in_array($status, ['active','inactive','maintenance'], true)) jsonResponse(['error' => 'Invalid SMPP status'], 400);
    if ($password !== '' && strlen($password) < 8) jsonResponse(['error' => 'SMPP password must be at least 8 characters'], 400);

    $existing = null;
    if ($id) {
        $existing = $db->query("SELECT id,config_name FROM smpp_config WHERE id=? LIMIT 1", [$id])->fetch();
        if (!$existing) jsonResponse(['error' => 'SMPP profile not found'], 404);
    }
    if (!$existing && $password === '') jsonResponse(['error' => 'Password is required for a new SMPP profile'], 400);

    $duplicate = $db->query("SELECT id FROM smpp_config WHERE config_name=? AND id<>? LIMIT 1", [$name, $id])->fetch();
    if ($duplicate) jsonResponse(['error' => 'Another SMPP profile already uses this config name'], 409);

    $db->beginTransaction();
    try {
        if ($status === 'active') {
            $db->query("UPDATE smpp_config SET status='inactive' WHERE status='active' AND id<>?", [$id]);
        }

        if ($existing) {
            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $db->query(
                    "UPDATE smpp_config SET config_name=?,inbound_host=?,inbound_port=?,inbound_system_id=?,inbound_password=?,status=? WHERE id=?",
                    [$name,$host,$port,$systemId,$hash,$status,$id]
                );
            } else {
                $db->query(
                    "UPDATE smpp_config SET config_name=?,inbound_host=?,inbound_port=?,inbound_system_id=?,status=? WHERE id=?",
                    [$name,$host,$port,$systemId,$status,$id]
                );
            }
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $db->query(
                "INSERT INTO smpp_config (config_name,inbound_host,inbound_port,inbound_system_id,inbound_password,status,created_by) VALUES (?,?,?,?,?,?,?)",
                [$name,$host,$port,$systemId,$hash,$status,$adminId]
            );
            $id = (int)$db->lastInsertId();
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->getConnection()->inTransaction()) $db->rollBack();
        error_log('Admin SMPP save failed: '.$e->getMessage());
        jsonResponse(['error' => 'Could not save SMPP configuration'], 500);
    }

    logActivity($adminId, 'admin_smpp_config', "Saved SMPP profile: $name ($status)");
    jsonResponse(['success' => true, 'message' => 'SMPP configuration saved', 'id' => $id]);
}

function adminAgentNews(Database $db): void {
    $search = adminCleanString($_GET['search'] ?? '', 100);
    $status = adminCleanString($_GET['status'] ?? '', 20);
    $limit = adminLimit($_GET['limit'] ?? 100, 100, 500);
    $offset = adminOffset($_GET['offset'] ?? 0);
    $where = "n.target_role='agent'";
    $params = [];
    if (in_array($status, ['draft','published','archived'], true)) { $where .= ' AND n.status=?'; $params[] = $status; }
    if ($search !== '') { $where .= ' AND (n.title LIKE ? OR n.content LIKE ? OR u.username LIKE ?)'; $params[]="%$search%"; $params[]="%$search%"; $params[]="%$search%"; }

    $total = (int)$db->query("SELECT COUNT(*) c FROM news n LEFT JOIN users u ON u.id=n.author_id WHERE $where", $params)->fetch()['c'];
    $rows = $db->query(
        "SELECT n.id,n.title,n.content,n.target_role,n.status,n.published_at,n.created_at,n.updated_at,u.username author_name,u.role author_role
         FROM news n LEFT JOIN users u ON u.id=n.author_id
         WHERE $where ORDER BY n.created_at DESC LIMIT $offset,$limit",
        $params
    )->fetchAll();
    jsonResponse(['success' => true, 'total' => $total, 'data' => $rows]);
}

function adminSaveAgentNews(Database $db, int $adminId): void {
    $in = adminInput();
    $id = max(0, (int)($in['id'] ?? 0));
    $title = adminCleanString($in['title'] ?? '', 255);
    $content = adminCleanString($in['content'] ?? '', 10000);
    $status = adminCleanString($in['status'] ?? 'published', 20);
    if ($title === '' || $content === '') jsonResponse(['error' => 'Headline and news content are required'], 400);
    if (!in_array($status, ['draft','published','archived'], true)) jsonResponse(['error' => 'Invalid news status'], 400);

    $notify = false;
    if ($id) {
        $old = $db->query("SELECT id,title,status FROM news WHERE id=? AND target_role='agent' LIMIT 1", [$id])->fetch();
        if (!$old) jsonResponse(['error' => 'Agent news not found'], 404);
        $notify = $status === 'published' && $old['status'] !== 'published';
        if ($notify) {
            $db->query("UPDATE news SET title=?,content=?,status=?,target_role='agent',published_at=UTC_TIMESTAMP() WHERE id=?", [$title,$content,$status,$id]);
        } else {
            $db->query("UPDATE news SET title=?,content=?,status=?,target_role='agent' WHERE id=?", [$title,$content,$status,$id]);
        }
        logActivity($adminId, 'admin_agent_news_updated', "Updated Agent news #$id: $title");
        $message = 'Agent news updated';
    } else {
        $publishedAt = $status === 'published' ? gmdate('Y-m-d H:i:s') : null;
        $db->query(
            "INSERT INTO news (author_id,title,content,target_role,status,published_at) VALUES (?,?,?,'agent',?,?)",
            [$adminId,$title,$content,$status,$publishedAt]
        );
        $id = (int)$db->lastInsertId();
        $notify = $status === 'published';
        logActivity($adminId, 'admin_agent_news_created', "Created Agent news #$id: $title");
        $message = 'Agent news created';
    }

    if ($notify) adminNotifyActiveAgents($db, $title);
    jsonResponse(['success' => true, 'message' => $message, 'id' => $id]);
}

function adminDeleteAgentNews(Database $db, int $adminId): void {
    $in = adminInput();
    $id = (int)($in['id'] ?? 0);
    if (!$id) jsonResponse(['error' => 'News ID required'], 400);
    $row = $db->query("SELECT id,title FROM news WHERE id=? AND target_role='agent' LIMIT 1", [$id])->fetch();
    if (!$row) jsonResponse(['error' => 'Agent news not found'], 404);
    $db->query("DELETE FROM news WHERE id=?", [$id]);
    logActivity($adminId, 'admin_agent_news_deleted', "Deleted Agent news #$id: {$row['title']}");
    jsonResponse(['success' => true, 'message' => 'Agent news deleted']);
}


function adminIntegrationKey(string $type): string {
    return 'integration_'.preg_replace('/[^a-z0-9_-]/i','',strtolower($type));
}
function adminGetIntegrationSettings(Database $db): void {
    $type=adminCleanString($_GET['type']??'',20);
    if(!in_array($type,['http','api','webhook'],true)) jsonResponse(['error'=>'Invalid integration type'],400);
    $key=adminIntegrationKey($type);
    $row=$db->query("SELECT setting_value FROM system_settings WHERE setting_key=? LIMIT 1",[$key])->fetch();
    $cfg=[];
    if($row && $row['setting_value']!==''){ $tmp=json_decode((string)$row['setting_value'],true); if(is_array($tmp))$cfg=$tmp; }
    // Never return secrets to the browser.
    foreach(['api_key','secret'] as $secretKey){if(array_key_exists($secretKey,$cfg))$cfg[$secretKey]='';}
    jsonResponse(['success'=>true,'type'=>$type,'config'=>$cfg]);
}
function adminSaveIntegrationSettings(Database $db,int $adminId): void {
    $in=adminInput(); $type=adminCleanString($in['type']??'',20);
    if(!in_array($type,['http','api','webhook'],true)) jsonResponse(['error'=>'Invalid integration type'],400);
    $cfg=is_array($in['config']??null)?$in['config']:[];
    $allowed=[
      'http'=>['provider_name','status','url','method','api_key','sender_id','timeout','notes'],
      'api'=>['status','version','base_url','rate_limit','scopes'],
      'webhook'=>['url','method','secret','timeout','retries','events']
    ][$type];
    $clean=[];
    foreach($allowed as $k){
      if(array_key_exists($k,$cfg)){
        $v=trim((string)$cfg[$k]);
        if(in_array($k,['url','base_url'],true) && $v!=='' && !filter_var($v,FILTER_VALIDATE_URL)) jsonResponse(['error'=>"$k must be a valid URL"],400);
        if($k==='method' && !in_array(strtoupper($v),['GET','POST','PUT','PATCH','DELETE'],true)) jsonResponse(['error'=>'Invalid HTTP method'],400);
        if(in_array($k,['timeout','retries','rate_limit'],true) && $v!=='' && !is_numeric($v)) jsonResponse(['error'=>"$k must be numeric"],400);
        $clean[$k]=adminCleanString($v,2000);
      }
    }
    // Preserve secrets when the form intentionally leaves them blank.
    $key=adminIntegrationKey($type);
    $old=$db->query("SELECT setting_value FROM system_settings WHERE setting_key=? LIMIT 1",[$key])->fetch();
    $oldCfg=[];
    if($old){$tmp=json_decode((string)$old['setting_value'],true);if(is_array($tmp))$oldCfg=$tmp;}
    foreach(['api_key','secret'] as $secretKey){if(($clean[$secretKey]??'')===''){if(isset($oldCfg[$secretKey]))$clean[$secretKey]=$oldCfg[$secretKey];}}
    $json=json_encode($clean,JSON_UNESCAPED_SLASHES);
    $db->query("INSERT INTO system_settings (setting_key,setting_value,setting_type,updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),setting_type=VALUES(setting_type),updated_by=VALUES(updated_by)",[$key,$json,'json',$adminId]);
    logActivity($adminId,'integration_settings_updated',"Updated $type integration settings");
    jsonResponse(['success'=>true,'message'=>strtoupper($type).' integration settings saved']);
}
function adminGenerateIntegrationToken(Database $db,int $adminId): void {
    $token='rtx_'.bin2hex(random_bytes(24));
    $hash=password_hash($token,PASSWORD_DEFAULT);
    $row=$db->query("SELECT setting_value FROM system_settings WHERE setting_key='integration_api_tokens' LIMIT 1")->fetch();
    $items=[];
    if($row){$tmp=json_decode((string)$row['setting_value'],true);if(is_array($tmp))$items=$tmp;}
    $items[]= ['name'=>'Admin API Token','hash'=>$hash,'created_at'=>gmdate('Y-m-d H:i:s'),'active'=>1];
    $db->query("INSERT INTO system_settings (setting_key,setting_value,setting_type,updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),setting_type=VALUES(setting_type),updated_by=VALUES(updated_by)",['integration_api_tokens',json_encode($items,JSON_UNESCAPED_SLASHES),'json',$adminId]);
    logActivity($adminId,'api_token_created','Generated an Admin API token');
    jsonResponse(['success'=>true,'token'=>$token]);
}

function adminGetSettings(Database $db): void {
    $rows=$db->query("SELECT setting_key,setting_value,setting_type,updated_at FROM system_settings ORDER BY setting_key")->fetchAll();
    $settings=[];
    foreach($rows as $r) $settings[$r['setting_key']] = ['value'=>$r['setting_value'],'type'=>$r['setting_type'],'updated_at'=>$r['updated_at']];
    jsonResponse(['success'=>true,'settings'=>$settings]);
}

function adminSaveSettings(Database $db,int $adminId): void {
    $in=adminInput();
    $allowed=[
        'site_name'=>'string','minimum_withdrawal_usd'=>'number','minimum_withdrawal_eur'=>'number','minimum_withdrawal_gbp'=>'number',
        'payment_requests_enabled'=>'boolean','maintenance_mode'=>'boolean','default_page_size'=>'number','support_note'=>'string'
    ];
    foreach($allowed as $key=>$type){
        if(!array_key_exists($key,$in)) continue;
        $value=$in[$key];
        if($type==='boolean') $value=(string)adminBool($value);
        elseif($type==='number'){
            if(!is_numeric($value)) jsonResponse(['error'=>"$key must be numeric"],400);
            $value=(string)max(0,(float)$value);
        } else $value=adminCleanString($value,$key==='support_note'?1000:255);
        $db->query(
            "INSERT INTO system_settings (setting_key,setting_value,setting_type,updated_by) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),setting_type=VALUES(setting_type),updated_by=VALUES(updated_by)",
            [$key,$value,$type,$adminId]
        );
    }
    logActivity($adminId,'admin_settings_updated','Updated global system settings');
    jsonResponse(['success'=>true,'message'=>'Settings saved']);
}

function adminActivity(Database $db): void {
    $limit=adminLimit($_GET['limit']??100,100,300);
    $rows=$db->query(
        "SELECT a.id,a.created_at,a.action,a.description,a.ip_address,u.username,u.role
         FROM user_activity a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT $limit"
    )->fetchAll();
    jsonResponse(['success'=>true,'data'=>$rows]);
}
