<?php
require_once __DIR__ . '/../../../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'agent') {
    http_response_code(403);
    exit('<div class="alert alert-danger">Agent login required.</div>');
}

$db  = Database::getInstance();
$uid = (int)($_SESSION['user_id'] ?? 0);
$id  = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    http_response_code(400);
    exit('<div class="alert alert-danger">Invalid client.</div>');
}

try {
    $client = $db->query(
        "SELECT u.*, p.full_name, p.phone, p.address, p.company, p.skype_id, p.country
         FROM users u
         LEFT JOIN user_profiles p ON p.user_id = u.id
         WHERE u.id = ? AND u.parent_id = ? AND u.role = 'client'
         LIMIT 1",
        [$id, $uid]
    )->fetch();

    if (!$client) {
        http_response_code(404);
        exit('<div class="alert alert-danger">Client not found.</div>');
    }

    if (isset($_POST['save'])) {
        $username = trim((string)($_POST['username'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_]{6,15}$/', $username)) {
            exit('<div class="alert alert-danger">Username must be 6-15 letters, numbers or underscore.</div>');
        }

        if ($username !== $client['username']) {
            $exists = $db->query('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1', [$username, $id])->fetch();
            if ($exists) exit('<div class="alert alert-danger">Username already exists.</div>');
        }

        $email = trim((string)($_POST['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            exit('<div class="alert alert-danger">Invalid email address.</div>');
        }

        $status = (string)($_POST['status'] ?? 'active');
        if (!in_array($status, ['active','inactive','suspended'], true)) $status = 'active';

        $db->beginTransaction();
        try {
            // Keep the existing hierarchy intact: this Agent may only edit own Clients.
            $st = $db->query(
                "UPDATE users SET username=?, email=?, status=? WHERE id=? AND parent_id=? AND role='client'",
                [$username, $email !== '' ? $email : null, $status, $id, $uid]
            );
            if ((int)$st->rowCount() < 1 && $username !== $client['username']) {
                throw new RuntimeException('Client could not be updated.');
            }

            $profile = [
                'full_name' => trim((string)($_POST['full_name'] ?? '')),
                'phone'     => trim((string)($_POST['phone'] ?? '')),
                'company'   => trim((string)($_POST['company'] ?? '')),
                'address'   => trim((string)($_POST['address'] ?? '')),
                'skype_id'  => trim((string)($_POST['skype'] ?? '')),
                'country'   => trim((string)($_POST['country'] ?? '')),
            ];

            // Upsert profile so editing also works for older clients that do not yet
            // have a user_profiles row.
            $profileExists = $db->query('SELECT id FROM user_profiles WHERE user_id=? LIMIT 1', [$id])->fetch();
            if ($profileExists) {
                $db->query(
                    'UPDATE user_profiles SET full_name=?, phone=?, company=?, address=?, skype_id=?, country=? WHERE user_id=?',
                    [$profile['full_name'],$profile['phone'],$profile['company'],$profile['address'],$profile['skype_id'],$profile['country'],$id]
                );
            } else {
                $db->query(
                    'INSERT INTO user_profiles (user_id, full_name, phone, company, address, skype_id, country) VALUES (?,?,?,?,?,?,?)',
                    [$id,$profile['full_name'],$profile['phone'],$profile['company'],$profile['address'],$profile['skype_id'],$profile['country']]
                );
            }

            $pw = (string)($_POST['password'] ?? '');
            if ($pw !== '') {
                if (strlen($pw) < 6) throw new RuntimeException('Password must be at least 6 characters.');
                $db->query('UPDATE users SET password=? WHERE id=? AND parent_id=? AND role=\'client\'', [generateHash($pw), $id, $uid]);
            }

            if (function_exists('logActivity')) {
                logActivity($uid, 'user_updated', 'Updated client: ' . $username);
            }

            $db->commit();
            echo '<div class="client-updated-success" style="display:none">Client updated successfully</div>';
            exit;
        } catch (Throwable $inner) {
            if ($db->getConnection()->inTransaction()) $db->rollBack();
            error_log('RTX Agent Client Edit: ' . $inner->getMessage());
            exit('<div class="alert alert-danger">Client update failed: '.e($inner->getMessage()).'</div>');
        }
    }

    // GET/normal POST: render the editor for this exact client.
    echo '<div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h3>Edit Client</h3></div>';
    echo '<form method="post" action="res/editclient.php" id="agentEditClientForm"><div class="modal-body">';
    echo '<input type="hidden" name="id" value="'.(int)$id.'"><input type="hidden" name="save" value="1">';
    echo '<p><label><strong>Username</strong></label><input class="input-xlarge" style="width:95%" type="text" name="username" value="'.e($client['username']).'" required pattern="^[A-Za-z0-9_]{6,15}$"></p>';
    foreach ([
        ['full_name','Name',$client['full_name'] ?? ''],
        ['email','Email',$client['email'] ?? ''],
        ['skype','Skype ID',$client['skype_id'] ?? ''],
        ['phone','Contact No.',$client['phone'] ?? ''],
        ['company','Company Name',$client['company'] ?? ''],
    ] as $f) {
        echo '<p><label><strong>'.e($f[1]).'</strong></label><input class="input-xlarge" style="width:95%" type="text" name="'.e($f[0]).'" value="'.e($f[2]).'"></p>';
    }
    echo '<p><label><strong>Address</strong></label><textarea class="input-xlarge" style="width:95%" name="address">'.e($client['address'] ?? '').'</textarea></p>';
    echo '<p><label><strong>Country</strong></label><select name="country" style="width:100%"><option value="">Select Country</option>';
    $countries = function_exists('rtx_country_list') ? rtx_country_list() : ['Afghanistan','Austria','Bangladesh','Burundi','Canada','China','France','Germany','India','Indonesia','Italy','Japan','Malaysia','Nepal','Nigeria','Pakistan','Philippines','Qatar','Russia','Saudi Arabia','Singapore','South Africa','South Korea','Spain','Sri Lanka','Sweden','Switzerland','Thailand','Turkey','Ukraine','United Arab Emirates','United Kingdom','United States','Vietnam'];
    foreach ($countries as $c) echo '<option value="'.e($c).'"'.(($client['country'] ?? '') === $c ? ' selected' : '').'>'.e($c).'</option>';
    echo '</select></p>';
    echo '<p><label><strong>Status</strong></label><select name="status" style="width:100%">';
    foreach (['active','inactive','suspended'] as $s) echo '<option value="'.$s.'"'.(($client['status'] ?? '') === $s ? ' selected' : '').'>'.ucfirst($s).'</option>';
    echo '</select></p>';
    echo '<p><label><strong>New Password</strong> <small>(leave blank to keep current)</small></label><input class="input-xlarge" style="width:95%" type="password" name="password" pattern=".{6,}" title="Minimum 6 characters" autocomplete="new-password"></p>';
    echo '</div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Save</button></div></form>';
} catch (Throwable $e) {
    error_log('RTX Agent Client Edit: '.$e->getMessage());
    http_response_code(500);
    exit('<div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h3>Edit Client</h3></div><div class="modal-body"><div class="alert alert-danger">Unable to process this client. Please try again.</div></div>');
}
