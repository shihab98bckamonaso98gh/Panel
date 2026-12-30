<?php
/**
 * RTX SMS - SMS Numbers API
 * Manage number assignments, requests
 */

require_once __DIR__ . '/config.php';

session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

if (!isset($_SESSION['logged_in']) || !$_SESSION['logged_in']) {
    jsonResponse(['error' => 'Unauthorized'], 401);
}

$userId = $_SESSION['user_id'];
$role = $_SESSION['role'];
$db = Database::getInstance();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? 'list';

switch ($method) {
    case 'GET':
        switch ($action) {
            case 'list':
                listNumbers();
                break;
            case 'datatable':
                getNumbersDatatable();
                break;
            case 'available':
                getAvailableNumbers();
                break;
            case 'my':
                getMyNumbers();
                break;
            case 'requests':
                getMyRequests();
                break;
            default:
                listNumbers();
        }
        break;
    case 'POST':
        switch ($action) {
            case 'request':
                requestNumbers();
                break;
            case 'assign':
                assignNumbers();
                break;
            case 'unassign':
                unassignNumbers();
                break;
            case 'approve':
                approveRequest();
                break;
            case 'reject':
                rejectRequest();
                break;
            default:
                jsonResponse(['error' => 'Invalid action'], 400);
        }
        break;
    default:
        jsonResponse(['error' => 'Method not allowed'], 405);
}

/**
 * List all numbers (manager view)
 */
function listNumbers() {
    global $db, $userId, $role;
    
    $rangeId = (int)($_GET['range_id'] ?? 0);
    
    if ($role === 'manager') {
        if ($rangeId) {
            $stmt = $db->query(
                "SELECT n.*, u.username as assigned_username, r.range_name 
                 FROM sms_numbers n 
                 LEFT JOIN users u ON n.assigned_to = u.id 
                 LEFT JOIN sms_ranges r ON n.range_id = r.id 
                 WHERE n.range_id = ?
                   AND ((n.assigned_to IS NULL AND n.status='available' AND r.status='active') OR " . managerOwnerSql('n.assigned_to') . " = ?)
                 ORDER BY n.number",
                [$rangeId, $userId]
            );
        } else {
            $stmt = $db->query(
                "SELECT n.*, u.username as assigned_username, r.range_name 
                 FROM sms_numbers n 
                 LEFT JOIN users u ON n.assigned_to = u.id 
                 LEFT JOIN sms_ranges r ON n.range_id = r.id 
                 WHERE ((n.assigned_to IS NULL AND n.status='available' AND r.status='active') OR " . managerOwnerSql('n.assigned_to') . " = ?)
                 ORDER BY r.range_name, n.number",
                [$userId]
            );
        }
    } elseif ($role === 'agent') {
        // Agent sees numbers assigned to them or their clients
        $stmt = $db->query(
            "SELECT n.*, u.username as assigned_username, r.range_name 
             FROM sms_numbers n 
             LEFT JOIN users u ON n.assigned_to = u.id 
             LEFT JOIN sms_ranges r ON n.range_id = r.id 
             WHERE n.assigned_to = ? OR n.assigned_to IN (SELECT id FROM users WHERE parent_id = ?)
             ORDER BY r.range_name, n.number",
            [$userId, $userId]
        );
    } else {
        // Client sees only their numbers
        $stmt = $db->query(
            "SELECT n.*, r.range_name 
             FROM sms_numbers n 
             LEFT JOIN sms_ranges r ON n.range_id = r.id 
             WHERE n.assigned_to = ?
             ORDER BY r.range_name, n.number",
            [$userId]
        );
    }
    
    $numbers = $stmt->fetchAll();
    jsonResponse(['success' => true, 'data' => $numbers]);
}

/**
 * Get numbers for DataTables
 */
function getNumbersDatatable() {
    global $db, $userId, $role;
    
    $draw = (int)($_GET['draw'] ?? 1);
    $start = (int)($_GET['start'] ?? 0);
    $length = (int)($_GET['length'] ?? 25);
    $search = $_GET['search']['value'] ?? '';
    $rangeId = (int)($_GET['range_id'] ?? 0);
    $assignedTo = (int)($_GET['assigned_to'] ?? 0);
    
    $where = "1=1";
    $params = [];
    
    if ($role === 'manager') {
        $where .= " AND ((n.assigned_to IS NULL AND n.status='available' AND r.status='active') OR " . managerOwnerSql('n.assigned_to') . " = ?)";
        $params[] = $userId;
        
        if ($rangeId) {
            $where .= " AND n.range_id = ?";
            $params[] = $rangeId;
        }
    } elseif ($role === 'agent') {
        $where .= " AND (n.assigned_to = ? OR n.assigned_to IN (SELECT id FROM users WHERE parent_id = ?))";
        $params[] = $userId;
        $params[] = $userId;
    } else {
        $where .= " AND n.assigned_to = ?";
        $params[] = $userId;
    }
    
    if ($assignedTo) {
        $where .= " AND n.assigned_to = ?";
        $params[] = $assignedTo;
    }
    
    if ($search) {
        $where .= " AND (n.number LIKE ? OR r.range_name LIKE ? OR u.username LIKE ?)";
        $params[] = "%$search%";
        $params[] = "%$search%";
        $params[] = "%$search%";
    }
    
    // Total
    $stmt = $db->query("SELECT COUNT(*) as count FROM sms_numbers n LEFT JOIN sms_ranges r ON n.range_id = r.id LEFT JOIN users u ON n.assigned_to = u.id WHERE $where", $params);
    $recordsTotal = (int)$stmt->fetch()['count'];
    
    // Data
    $stmt = $db->query(
        "SELECT n.*, r.range_name, u.username as assigned_username, u.role as assigned_role
         FROM sms_numbers n 
         LEFT JOIN sms_ranges r ON n.range_id = r.id 
         LEFT JOIN users u ON n.assigned_to = u.id 
         WHERE $where 
         ORDER BY n.number ASC 
         LIMIT $start, $length",
        $params
    );
    $data = $stmt->fetchAll();
    
    $result = [];
    foreach ($data as $row) {
        $status = $row['status'];
        $statusBadge = $status === 'available' ? '<span class="label label-success">Available</span>' :
                      ($status === 'assigned' ? '<span class="label label-info">Assigned</span>' : '<span class="label label-warning">Reserved</span>');
        
        $testBadge = $row['is_test'] ? ' <span class="label label-important">Test</span>' : '';
        
        $result[] = [
            $row['range_name'],
            $row['number'] . $testBadge,
            $row['assigned_username'] ?? '-',
            $statusBadge,
            $row['assigned_at'] ?? '-',
            $role === 'manager' ? 
                '<a href="#" class="btn btn-mini btn-info" onclick="viewNumber(' . $row['id'] . ')"><i class="icon-eye-open"></i></a>' : ''
        ];
    }
    
    jsonResponse([
        'draw' => $draw,
        'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsTotal,
        'data' => $result
    ]);
}

/**
 * Get available numbers for request
 */
function getAvailableNumbers() {
    global $db,$role;
    
    $rangeId = (int)($_GET['range_id'] ?? 0);
    $limit = max(1,min(200,(int)($_GET['limit'] ?? 10)));
    
    if (!$rangeId) {
        jsonResponse(['error' => 'Range ID required'], 400);
    }
    
    $range=$db->query("SELECT * FROM sms_ranges WHERE id=? AND status='active' LIMIT 1",[$rangeId])->fetch();
    if(!$range) jsonResponse(['error'=>'Range unavailable'],404);
    if($role==='agent' && array_key_exists('request_enabled',$range) && (int)$range['request_enabled']!==1) jsonResponse(['error'=>'Admin has disabled Agent requests for this range'],403);
    $stmt = $db->query(
        "SELECT n.*, r.range_name, r.currency, r.payout_1_1, r.payout_7_1, r.payout_7_7, r.payout_30_45
         FROM sms_numbers n 
         JOIN sms_ranges r ON n.range_id = r.id 
         WHERE n.range_id = ? AND n.status = 'available' AND n.assigned_to IS NULL AND n.is_test=0 AND r.status = 'active'
         ORDER BY n.number LIMIT ".$limit,
        [$rangeId]
    );
    
    $numbers = $stmt->fetchAll();
    jsonResponse(['success' => true, 'data' => $numbers]);
}

/**
 * Get my assigned numbers
 */
function getMyNumbers() {
    global $db, $userId;
    
    $stmt = $db->query(
        "SELECT n.*, r.range_name, r.prefix, r.currency, r.payout_1_1, r.payout_7_1, r.payout_7_7, r.payout_30_45
         FROM sms_numbers n 
         JOIN sms_ranges r ON n.range_id = r.id 
         WHERE n.assigned_to = ?
         ORDER BY r.range_name, n.number",
        [$userId]
    );
    
    $numbers = $stmt->fetchAll();
    jsonResponse(['success' => true, 'data' => $numbers]);
}

/**
 * Get my number requests
 */
function getMyRequests() {
    global $db, $userId, $role;
    
    $status = sanitize($_GET['status'] ?? '');
    
    if ($role === 'manager') {
        $where = "a.role='agent' AND a.parent_id=?";
        $params = [$userId];
        if ($status && in_array($status, ['pending','approved','rejected','completed'], true)) { $where .= " AND nr.status=?"; $params[]=$status; }
        $stmt = $db->query(
            "SELECT nr.*,r.range_name,r.prefix,a.username agent_name
             FROM number_requests nr
             JOIN users a ON a.id=nr.user_id
             JOIN sms_ranges r ON nr.range_id=r.id
             WHERE $where ORDER BY nr.created_at DESC",
            $params
        );
    } else {
        $where = "nr.user_id=?";
        $params = [$userId];
        if ($status && in_array($status, ['pending','approved','rejected','completed'], true)) { $where .= " AND nr.status=?"; $params[]=$status; }
        $stmt = $db->query(
            "SELECT nr.*,r.range_name,r.prefix FROM number_requests nr JOIN sms_ranges r ON nr.range_id=r.id WHERE $where ORDER BY nr.created_at DESC",
            $params
        );
    }
    
    $requests = $stmt->fetchAll();
    jsonResponse(['success' => true, 'data' => $requests]);
}

/**
 * Request numbers (agent/client)
 */
function requestNumbers() {
    global $db, $userId, $role;

    // Admin provides one global inventory. Only an Agent may request numbers,
    // and the request is routed to that Agent's parent Manager.
    if ($role !== 'agent') {
        jsonResponse(['error' => 'Only Agents can request numbers'], 403);
    }

    $input = getJsonInput();
    if (empty($input)) $input = $_POST;
    $rangeId = (int)($input['range_id'] ?? 0);
    $quantity = (int)($input['quantity'] ?? 1);
    $payTerm = sanitize($input['pay_term'] ?? '1/1');
    $notes = sanitize($input['notes'] ?? '');
    if (!$rangeId || $quantity < 1 || $quantity > 200) {
        jsonResponse(['error' => 'Range ID and quantity between 1 and 200 required'], 400);
    }
    if (!in_array($payTerm, ['1/1','7/1','7/7','30/45'], true)) {
        jsonResponse(['error' => 'Invalid payment term'], 400);
    }

    $range = $db->query(
        "SELECT r.*,m.id AS request_manager_id
         FROM sms_ranges r
         JOIN users a ON a.id=? AND a.role='agent' AND a.status='active'
         JOIN users m ON m.id=a.parent_id AND m.role='manager' AND m.status='active'
         WHERE r.id=? AND r.status='active' LIMIT 1",
        [$userId,$rangeId]
    )->fetch();
    if (!$range || empty($range['request_manager_id'])) jsonResponse(['error' => 'Range unavailable'], 400);
    if (array_key_exists('request_enabled',$range) && (int)$range['request_enabled']!==1) jsonResponse(['error'=>'Admin has disabled Agent requests for this range'],403);
    $payCol=['1/1'=>'payout_1_1','7/1'=>'payout_7_1','7/7'=>'payout_7_7','30/45'=>'payout_30_45'][$payTerm];
    if($range[$payCol]===null || $range[$payCol]==='') jsonResponse(['error'=>'Selected payment term is not available for this range'],400);
    if(!payTermEnabled($range,$payTerm)) jsonResponse(['error'=>'Admin has turned off this payment term for this range'],403);
    $available=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available' AND is_test=0",[$rangeId])->fetch()['c'];
    if ($quantity>$available) jsonResponse(['error'=>"Only $available number(s) are currently available"],409);
    $pending=(int)$db->query("SELECT COUNT(*) c FROM number_requests WHERE user_id=? AND range_id=? AND status='pending'",[$userId,$rangeId])->fetch()['c'];
    if($pending) jsonResponse(['error'=>'You already have a pending request for this range'],409);

    $db->query(
        "INSERT INTO number_requests (user_id, range_id, quantity, pay_term, notes, status) VALUES (?, ?, ?, ?, ?, 'pending')",
        [$userId,$rangeId,$quantity,$payTerm,$notes]
    );
    $requestId = (int)$db->lastInsertId();
    createNotification((int)$range['request_manager_id'], 'New Number Request', "Agent requested $quantity numbers from global range: ".$range['range_name'], 'info');
    logActivity($userId, 'number_request', "Requested $quantity numbers from range: ".$range['range_name']);
    jsonResponse(['success'=>true,'message'=>'Request submitted successfully','request_id'=>$requestId]);
}

/**
 * Assign numbers to user (manager)
 */
function assignNumbers() {
    global $db, $userId, $role;
    if (!in_array($role, ['manager','agent'], true)) {
        jsonResponse(['error' => 'Only Managers and Agents can assign numbers'], 403);
    }

    $input = getJsonInput();
    if (empty($input)) $input = $_POST;
    $userTo = (int)($input['user_id'] ?? $input['client'] ?? 0);
    $rangeId = (int)($input['range_id'] ?? $input['range'] ?? 0);
    $quantity = max(1, (int)($input['quantity'] ?? $input['qty'] ?? 1));
    $numberIds = $input['number_ids'] ?? [];
    if (!is_array($numberIds)) $numberIds = [$numberIds];
    $numberIds = array_values(array_unique(array_filter(array_map('intval', $numberIds))));
    $payTerm = sanitize($input['pay_term'] ?? $input['payterm'] ?? '1/1');
    $customPayout = max(0, (float)($input['payout'] ?? 0));
    if (!$userTo || (!$rangeId && !$numberIds)) jsonResponse(['error'=>'Target user and range or number IDs required'],400);
    if (!in_array($payTerm, ['1/1','7/1','7/7','30/45'], true)) $payTerm='1/1';

    if ($role === 'manager') {
        $target = $db->query("SELECT id,username FROM users WHERE id=? AND role='agent' AND parent_id=? AND status='active' LIMIT 1", [$userTo,$userId])->fetch();
        if (!$target) jsonResponse(['error'=>'Manager can assign numbers only to an active Agent under this Manager'],403);
    } else {
        $target = $db->query("SELECT id,username FROM users WHERE id=? AND role='client' AND parent_id=? AND status='active' LIMIT 1", [$userTo,$userId])->fetch();
        if (!$target) jsonResponse(['error'=>'Agent can assign numbers only to an active Client under this Agent'],403);
    }

    $payCol=['1/1'=>'payout_1_1','7/1'=>'payout_7_1','7/7'=>'payout_7_7','30/45'=>'payout_30_45'][$payTerm];
    $payEnabledCol=['1/1'=>'payout_1_1_enabled','7/1'=>'payout_7_1_enabled','7/7'=>'payout_7_7_enabled','30/45'=>'payout_30_45_enabled'][$payTerm];
    $payEnabledExpr=dbColumnExists($db,'sms_ranges',$payEnabledCol)?"r.$payEnabledCol":'1';
    $db->beginTransaction();
    try {
        $affectedRanges=[];
        if ($numberIds) {
            $ph=implode(',',array_fill(0,count($numberIds),'?'));
            if ($role === 'manager') {
                $params=$numberIds;
                $rows=$db->query("SELECT n.id,n.range_id,r.$payCol payout,$payEnabledExpr pay_term_enabled FROM sms_numbers n JOIN sms_ranges r ON r.id=n.range_id WHERE n.id IN ($ph) AND r.status='active' AND n.assigned_to IS NULL AND n.status='available' AND n.is_test=0 FOR UPDATE",$params)->fetchAll();
                if (count($rows)!==count($numberIds)) { $db->rollBack(); jsonResponse(['error'=>'One or more selected numbers are no longer available in the global pool'],409); }
                foreach($rows as $row){ if($row['pay_term_enabled']!==null && (int)$row['pay_term_enabled']!==1){ $db->rollBack(); jsonResponse(['error'=>'Admin has turned off this payment term for one of the selected ranges'],403); } }
                $updated=0;
                foreach($rows as $row){
                    $rate=$customPayout>0?$customPayout:(float)($row['payout']??0);
                    $st=$db->query("UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned',pay_term=?,payout_rate=? WHERE id=? AND assigned_to IS NULL AND status='available'",[$userTo,$payTerm,$rate,(int)$row['id']]);
                    $updated += (int)$st->rowCount();
                    $affectedRanges[(int)$row['range_id']]=true;
                }
                if($updated!==count($rows)){ $db->rollBack(); jsonResponse(['error'=>'Some numbers were assigned by another Manager. Refresh and try again.'],409); }
            } else {
                $params=$numberIds; $params[]=$userId;
                $rows=$db->query("SELECT n.id,n.range_id,n.payout_rate FROM sms_numbers n WHERE n.id IN ($ph) AND n.assigned_to=? AND n.status='assigned' AND n.is_test=0",$params)->fetchAll();
                if (count($rows)!==count($numberIds)) { $db->rollBack(); jsonResponse(['error'=>'One or more selected numbers are not assigned to this Agent'],409); }
                foreach($rows as $row){
                    $db->query("UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned' WHERE id=? AND assigned_to=?",[$userTo,(int)$row['id'],$userId]);
                }
            }
        } else {
            if ($quantity > 100000) { $db->rollBack(); jsonResponse(['error'=>'Quantity is too large'],400); }
            if ($role === 'manager') {
                $range=$db->query("SELECT id,$payCol payout,$payEnabledExpr pay_term_enabled FROM sms_ranges WHERE id=? AND status='active' LIMIT 1",[$rangeId])->fetch();
                if(!$range){$db->rollBack();jsonResponse(['error'=>'Global range not found or inactive'],404);}
                if($range['pay_term_enabled']!==null && (int)$range['pay_term_enabled']!==1){$db->rollBack();jsonResponse(['error'=>'Admin has turned off this payment term for this range'],403);}
                $rows=$db->query("SELECT id FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available' AND is_test=0 ORDER BY id ASC LIMIT ".$quantity." FOR UPDATE",[$rangeId])->fetchAll();
                if(count($rows)<$quantity){$db->rollBack();jsonResponse(['error'=>'Not enough available numbers'],400);}
                $rate=$customPayout>0?$customPayout:(float)($range['payout']??0);
                $updated=0;
                foreach($rows as $row){$st=$db->query("UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned',pay_term=?,payout_rate=? WHERE id=? AND assigned_to IS NULL AND status='available'",[$userTo,$payTerm,$rate,(int)$row['id']]);$updated+=(int)$st->rowCount();}
                if($updated!==count($rows)){ $db->rollBack(); jsonResponse(['error'=>'Some numbers were assigned by another Manager. Refresh and try again.'],409); }
                $affectedRanges[$rangeId]=true;
            } else {
                $owned=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to=? AND status='assigned' AND is_test=0",[$rangeId,$userId])->fetch()['c'];
                if($owned<$quantity){$db->rollBack();jsonResponse(['error'=>'Not enough numbers from this range are assigned to this Agent'],400);}
                $rows=$db->query("SELECT id FROM sms_numbers WHERE range_id=? AND assigned_to=? AND status='assigned' AND is_test=0 ORDER BY id ASC LIMIT ".$quantity,[$rangeId,$userId])->fetchAll();
                foreach($rows as $row)$db->query("UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned' WHERE id=? AND assigned_to=?",[$userTo,(int)$row['id'],$userId]);
            }
        }
        foreach(array_keys($affectedRanges) as $rid){
            $available=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available'",[$rid])->fetch()['c'];
            $db->query("UPDATE sms_ranges SET available_numbers=? WHERE id=?",[$available,$rid]);
        }
        $db->commit();
        createNotification($userTo,'Numbers Assigned','You have been assigned numbers','success');
        logActivity($userId,'numbers_assigned','Assigned numbers to user: '.$target['username']);
        jsonResponse(['success'=>true,'message'=>'Numbers assigned successfully']);
    } catch (Throwable $e) {
        if ($db->getConnection()->inTransaction()) $db->rollBack();
        error_log('Number assignment failed: '.$e->getMessage());
        jsonResponse(['error'=>APP_DEBUG?$e->getMessage():'Failed to assign numbers'],500);
    }
}

/**
 * Unassign numbers
 */
function unassignNumbers() {
    global $db, $userId, $role;
    if (!in_array($role,['manager','agent'],true)) jsonResponse(['error'=>'Not allowed'],403);
    $input=getJsonInput(); if(empty($input))$input=$_POST;
    $numberIds=$input['number_ids']??[]; if(!is_array($numberIds))$numberIds=[$numberIds];
    $numberIds=array_values(array_unique(array_filter(array_map('intval',$numberIds))));
    if(!$numberIds)jsonResponse(['error'=>'Number IDs required'],400);
    $ph=implode(',',array_fill(0,count($numberIds),'?'));
    $db->beginTransaction();
    try{
        if($role==='manager'){
            $params=$numberIds; $params[]=$userId;
            $valid=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers n JOIN users a ON a.id=n.assigned_to WHERE n.id IN ($ph) AND a.role='agent' AND a.parent_id=?",$params)->fetch()['c'];
            if($valid!==count($numberIds)){ $db->rollBack(); jsonResponse(['error'=>'Manager can unassign only numbers currently assigned directly to this Manager\'s Agents'],409); }
            $params=$numberIds; $params[]=$userId;
            $db->query("UPDATE sms_numbers n JOIN users a ON a.id=n.assigned_to SET n.assigned_to=NULL,n.assigned_at=NULL,n.status='available' WHERE n.id IN ($ph) AND a.role='agent' AND a.parent_id=?",$params);
        }else{
            $params=$numberIds; $params[]=$userId;
            $valid=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers n JOIN users c ON c.id=n.assigned_to WHERE n.id IN ($ph) AND c.role='client' AND c.parent_id=?",$params)->fetch()['c'];
            if($valid!==count($numberIds)){ $db->rollBack(); jsonResponse(['error'=>'Agent can take back only numbers assigned to this Agent\'s Clients'],409); }
            $params=array_merge([$userId],$numberIds,[$userId]);
            $db->query("UPDATE sms_numbers n JOIN users c ON c.id=n.assigned_to SET n.assigned_to=?,n.assigned_at=UTC_TIMESTAMP(),n.status='assigned' WHERE n.id IN ($ph) AND c.role='client' AND c.parent_id=?",$params);
        }
        $params=$numberIds;
        $ranges=$db->query("SELECT DISTINCT range_id FROM sms_numbers WHERE id IN ($ph)",$params)->fetchAll();
        foreach($ranges as $r){$cnt=(int)$db->query("SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available'",[(int)$r['range_id']])->fetch()['c'];$db->query("UPDATE sms_ranges SET available_numbers=? WHERE id=?",[$cnt,(int)$r['range_id']]);}
        $db->commit(); logActivity($userId,'numbers_unassigned','Unassigned/took back '.count($numberIds).' numbers'); jsonResponse(['success'=>true,'message'=>'Numbers updated successfully']);
    }catch(Throwable $e){if($db->getConnection()->inTransaction())$db->rollBack();jsonResponse(['error'=>APP_DEBUG?$e->getMessage():'Failed to update numbers'],500);}
}

/**
 * Approve number request (manager)
 */
function approveRequest() {
    global $db,$userId,$role;
    if($role!=='manager') jsonResponse(['error'=>'Only Managers can approve Agent requests'],403);

    $input=getJsonInput();
    if(empty($input)) $input=$_POST;
    $requestId=(int)($input['request_id']??0);
    if(!$requestId) jsonResponse(['error'=>'Request ID required'],400);

    $request=$db->query(
        "SELECT nr.*,a.username agent_name
         FROM number_requests nr
         JOIN users a ON a.id=nr.user_id
         WHERE nr.id=? AND nr.status='pending' AND a.role='agent' AND a.parent_id=? LIMIT 1",
        [$requestId,$userId]
    )->fetch();
    if(!$request) jsonResponse(['error'=>'Request not found in this Manager hierarchy'],404);

    $qty=(int)$request['quantity'];
    if($qty<1||$qty>200) jsonResponse(['error'=>'Invalid request quantity (maximum 200)'],400);
    $term=in_array($request['pay_term'],['1/1','7/1','7/7','30/45'],true)?$request['pay_term']:'1/1';
    $col=['1/1'=>'payout_1_1','7/1'=>'payout_7_1','7/7'=>'payout_7_7','30/45'=>'payout_30_45'][$term];

    $db->beginTransaction();
    try {
        $range=$db->query("SELECT * FROM sms_ranges WHERE id=? AND status='active' LIMIT 1 FOR UPDATE",[(int)$request['range_id']])->fetch();
        if(!$range){$db->rollBack();jsonResponse(['error'=>'Global range is inactive or unavailable'],404);}
        if(array_key_exists('request_enabled',$range) && (int)$range['request_enabled']!==1){$db->rollBack();jsonResponse(['error'=>'Admin has disabled requests for this range'],403);}
        if($range[$col]===null || $range[$col]===''){$db->rollBack();jsonResponse(['error'=>'Requested payment term is no longer available'],409);}

        $rows=$db->query(
            "SELECT id FROM sms_numbers
             WHERE range_id=? AND assigned_to IS NULL AND status='available' AND is_test=0
             ORDER BY id ASC LIMIT ".$qty." FOR UPDATE",
            [(int)$request['range_id']]
        )->fetchAll();
        if(count($rows)<$qty){$db->rollBack();jsonResponse(['error'=>'Not enough available Admin-provided numbers'],409);}

        $rate=(float)$range[$col];
        $updated=0;
        foreach($rows as $n){
            $st=$db->query(
                "UPDATE sms_numbers SET assigned_to=?,assigned_at=UTC_TIMESTAMP(),status='assigned',pay_term=?,payout_rate=?
                 WHERE id=? AND assigned_to IS NULL AND status='available'",
                [(int)$request['user_id'],$term,$rate,(int)$n['id']]
            );
            $updated+=(int)$st->rowCount();
        }
        if($updated!==count($rows)){$db->rollBack();jsonResponse(['error'=>'Some requested numbers were taken from the global pool. Refresh and try again.'],409);}

        $available=(int)$db->query(
            "SELECT COUNT(*) c FROM sms_numbers WHERE range_id=? AND assigned_to IS NULL AND status='available' AND is_test=0",
            [(int)$request['range_id']]
        )->fetch()['c'];
        $db->query("UPDATE sms_ranges SET available_numbers=? WHERE id=?",[$available,(int)$request['range_id']]);
        $db->query(
            "UPDATE number_requests SET status='approved',processed_by=?,processed_at=UTC_TIMESTAMP() WHERE id=? AND status='pending'",
            [$userId,$requestId]
        );
        $db->commit();

        createNotification((int)$request['user_id'],'Request Approved','Your number request has been approved and the numbers were assigned to your account.','success');
        logActivity($userId,'request_approved','Approved Agent number request ID: '.$requestId.' ('.$qty.' number(s))');
        jsonResponse(['success'=>true,'message'=>'Request approved and numbers assigned to Agent']);
    } catch(Throwable $e) {
        if($db->getConnection()->inTransaction()) $db->rollBack();
        error_log('Approve number request failed: '.$e->getMessage());
        jsonResponse(['error'=>APP_DEBUG?$e->getMessage():'Failed to process request'],500);
    }
}

/**
 * Reject number request
 */
function rejectRequest() {
    global $db,$userId,$role;
    if($role!=='manager')jsonResponse(['error'=>'Only Managers can reject Agent requests'],403);
    $input=getJsonInput(); if(empty($input))$input=$_POST; $requestId=(int)($input['request_id']??0); $reason=sanitize($input['reason']??''); if(!$requestId)jsonResponse(['error'=>'Request ID required'],400);
    $request=$db->query("SELECT nr.*,a.username agent_name FROM number_requests nr JOIN users a ON a.id=nr.user_id WHERE nr.id=? AND nr.status='pending' AND a.role='agent' AND a.parent_id=? LIMIT 1",[$requestId,$userId])->fetch();
    if(!$request)jsonResponse(['error'=>'Request not found in this Manager hierarchy'],404);
    $db->query("UPDATE number_requests SET status='rejected',notes=CONCAT(COALESCE(notes,''),' | Rejection: ',?),processed_by=?,processed_at=UTC_TIMESTAMP() WHERE id=?",[$reason,$userId,$requestId]);
    createNotification((int)$request['user_id'],'Request Rejected','Your number request has been rejected','error'); logActivity($userId,'request_rejected','Rejected Agent number request ID: '.$requestId); jsonResponse(['success'=>true,'message'=>'Request rejected']);
}
