<?php
require_once __DIR__ . '/../../../api/config.php';
session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function rtx_country_list(){
    return ['Afghanistan','Aland Islands','Albania','Algeria','American Samoa','Andorra','Angola','Anguilla','Antarctica','Antigua and Barbuda','Argentina','Armenia','Aruba','Australia','Austria','Azerbaijan','Bahamas','Bahrain','Bangladesh','Barbados','Belarus','Belgium','Belize','Benin','Bermuda','Bhutan','Bolivia','Bonaire, Sint Eustatius and Saba','Bosnia and Herzegovina','Botswana','Bouvet Island','Brazil','British Indian Ocean Territory','Brunei','Bulgaria','Burkina Faso','Burundi','Cambodia','Cameroon','Canada','Cape Verde','Cayman Islands','Central African Republic','Chad','Chile','China','Christmas Island','Cocos (Keeling) Islands','Colombia','Comoros','Congo','Cook Islands','Costa Rica',"Cote d'ivoire (Ivory Coast)",'Croatia','Cuba','Curacao','Cyprus','Czech Republic','Democratic Republic of the Congo','Denmark','Djibouti','Dominica','Dominican Republic','Ecuador','Egypt','El Salvador','Equatorial Guinea','Eritrea','Estonia','Ethiopia','Falkland Islands (Malvinas)','Faroe Islands','Fiji','Finland','France','French Guiana','French Polynesia','French Southern Territories','Gabon','Gambia','Georgia','Germany','Ghana','Gibraltar','Greece','Greenland','Grenada','Guadaloupe','Guam','Guatemala','Guernsey','Guinea','Guinea-Bissau','Guyana','Haiti','Heard Island and McDonald Islands','Honduras','Hong Kong','Hungary','Iceland','India','Indonesia','Iran','Iraq','Ireland','Isle of Man','Israel','Italy','Jamaica','Japan','Jersey','Jordan','Kazakhstan','Kenya','Kiribati','Kosovo','Kuwait','Kyrgyzstan','Laos','Latvia','Lebanon','Lesotho','Liberia','Libya','Liechtenstein','Lithuania','Luxembourg','Macao','Macedonia','Madagascar','Malawi','Malaysia','Maldives','Mali','Malta','Marshall Islands','Martinique','Mauritania','Mauritius','Mayotte','Mexico','Micronesia','Moldava','Monaco','Mongolia','Montenegro','Montserrat','Morocco','Mozambique','Myanmar (Burma)','Namibia','Nauru','Nepal','Netherlands','New Caledonia','New Zealand','Nicaragua','Niger','Nigeria','Niue','Norfolk Island','North Korea','Northern Mariana Islands','Norway','Oman','Pakistan','Palau','Palestine','Panama','Papua New Guinea','Paraguay','Peru','Phillipines','Pitcairn','Poland','Portugal','Puerto Rico','Qatar','Reunion','Romania','Russia','Rwanda','Saint Barthelemy','Saint Helena','Saint Kitts and Nevis','Saint Lucia','Saint Martin','Saint Pierre and Miquelon','Saint Vincent and the Grenadines','Samoa','San Marino','Sao Tome and Principe','Saudi Arabia','Senegal','Serbia','Seychelles','Sierra Leone','Singapore','Sint Maarten','Slovakia','Slovenia','Solomon Islands','Somalia','South Africa','South Georgia and the South Sandwich Islands','South Korea','South Sudan','Spain','Sri Lanka','Sudan','Suriname','Svalbard and Jan Mayen','Swaziland','Sweden','Switzerland','Syria','Taiwan','Tajikistan','Tanzania','Thailand','Timor-Leste (East Timor)','Togo','Tokelau','Tonga','Trinidad and Tobago','Tunisia','Turkey','Turkmenistan','Turks and Caicos Islands','Tuvalu','Uganda','Ukraine','United Arab Emirates','United Kingdom','United States','United States Minor Outlying Islands','Uruguay','Uzbekistan','Vanuatu','Vatican City','Venezuela','Vietnam','Virgin Islands, British','Virgin Islands, US','Wallis and Futuna','Western Sahara','Yemen','Zambia','Zimbabwe'];
}

if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== 'manager') {
    http_response_code(403);
    exit('<div class="alert alert-danger">Manager login required.</div>');
}

$db = Database::getInstance();
$uid = (int)$_SESSION['user_id'];
$id = (int)($_POST['id'] ?? 0);

$agent = $db->query(
    "SELECT u.*, p.full_name, p.phone, p.address, p.company, p.skype_id, p.country
     FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id
     WHERE u.id = ? AND u.parent_id = ? AND u.role = 'agent' LIMIT 1",
    [$id, $uid]
)->fetch();

if (!$agent) {
    http_response_code(404);
    exit('<div class="alert alert-danger">Agent not found.</div>');
}

if (isset($_POST['save'])) {
    $username = trim($_POST['username'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_]{6,15}$/', $username)) {
        exit('<div class="alert alert-danger">Username must be 6-15 letters, numbers or underscore.</div>');
    }
    if ($username !== $agent['username'] && $db->query('SELECT id FROM users WHERE username=? AND id<>? LIMIT 1', [$username, $id])->fetch()) {
        exit('<div class="alert alert-danger">Username already exists.</div>');
    }
    $email = trim($_POST['email'] ?? '');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        exit('<div class="alert alert-danger">Invalid email address.</div>');
    }
    $status = $_POST['status'] ?? 'active';
    if (!in_array($status, ['active', 'inactive', 'suspended'], true)) $status = 'active';

    $db->query('UPDATE users SET username=?,email=?,status=? WHERE id=? AND parent_id=?', [$username, $email ?: null, $status, $id, $uid]);
    $profileData = [trim($_POST['full_name'] ?? ''), trim($_POST['phone'] ?? ''), trim($_POST['company'] ?? ''), trim($_POST['address'] ?? ''), trim($_POST['skype'] ?? ''), trim($_POST['country'] ?? '')];
    $profileExists = $db->query('SELECT id FROM user_profiles WHERE user_id=? LIMIT 1', [$id])->fetch();
    if ($profileExists) {
        $db->query(
            'UPDATE user_profiles SET full_name=?,phone=?,company=?,address=?,skype_id=?,country=? WHERE user_id=?',
            array_merge($profileData, [$id])
        );
    } else {
        $db->query(
            'INSERT INTO user_profiles (user_id, full_name, phone, company, address, skype_id, country) VALUES (?,?,?,?,?,?,?)',
            array_merge([$id], $profileData)
        );
    }

    $pw = (string)($_POST['password'] ?? '');
    if ($pw !== '') {
        if (strlen($pw) < 6) exit('<div class="alert alert-danger">Password must be at least 6 characters.</div>');
        $db->query('UPDATE users SET password=? WHERE id=?', [generateHash($pw), $id]);
    }

    logActivity($uid, 'user_updated', 'Updated agent: ' . $username);
    echo '<div class="agent-updated-success" style="display:none">Agent updated successfully</div>';
    exit;
}

echo '<div class="modal-header"><button type="button" class="close" data-dismiss="modal">&times;</button><h3>Edit Agent</h3></div>';
echo '<form method="post" action="res/editagent.php"><div class="modal-body"><input type="hidden" name="id" value="' . (int)$id . '"><input type="hidden" name="save" value="1">';
echo '<p><label><strong>Username</strong></label><input class="input-xlarge" style="width:95%" type="text" name="username" value="' . h($agent['username']) . '" required pattern="^[A-Za-z0-9_]{6,15}$" /></p>';

$fields = [
    ['full_name', 'Name', $agent['full_name']],
    ['email', 'Email', $agent['email']],
    ['skype', 'Skype ID', $agent['skype_id']],
    ['phone', 'Contact No.', $agent['phone']],
    ['company', 'Company', $agent['company']],
];
foreach ($fields as [$n, $l, $v]) {
    echo '<p><label><strong>' . h($l) . '</strong></label><input class="input-xlarge" style="width:95%" type="text" name="' . h($n) . '" value="' . h($v) . '" /></p>';
}
echo '<p><label><strong>Address</strong></label><textarea class="input-xlarge" style="width:95%" name="address">' . h($agent['address']) . '</textarea></p>';

echo '<p><label><strong>Country</strong></label><select name="country" style="width:100%">';
echo '<option value="">Select Country</option>';
foreach (rtx_country_list() as $c) {
    echo '<option value="' . h($c) . '"' . ($agent['country'] === $c ? ' selected' : '') . '>' . h($c) . '</option>';
}
echo '</select></p>';

echo '<p><label><strong>Status</strong></label><select name="status" style="width:100%">';
foreach (['active', 'inactive', 'suspended'] as $s) {
    echo '<option value="' . $s . '"' . ($agent['status'] === $s ? ' selected' : '') . '>' . ucfirst($s) . '</option>';
}
echo '</select></p>';

echo '<p><label><strong>New Password</strong> <small>(leave blank to keep current)</small></label><input class="input-xlarge" style="width:95%" type="password" name="password" pattern=".{6,}" title="Minimum 6 characters" /></p>';
echo '</div><div class="modal-footer"><button type="button" class="btn" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div></form>';
