<?php

require_once __DIR__ . '/../../../api/config.php';

session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// This endpoint returns Bootstrap modal HTML, not JSON.
header('Content-Type: text/html; charset=UTF-8');

if (
    empty($_SESSION['logged_in']) ||
    ($_SESSION['role'] ?? '') !== 'manager'
) {
    http_response_code(403);
    exit('Manager login required');
}

$db = Database::getInstance();
$managerId = (int)$_SESSION['user_id'];

function failMsg($msg)
{
    echo '<div class="alert alert-danger">'
        . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8')
        . '</div>';
    exit;
}


/* =========================
   SAVE AUTO ASSIGNMENT
   ========================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {

    $agentId = (int)($_POST['agent_id'] ?? 0);
    $rangeId = (int)($_POST['range_id'] ?? 0);
    $quantity = (int)($_POST['quantity'] ?? 0);
    $payTerm = trim($_POST['pay_term'] ?? '1/1');

    $allowedTerms = [
        '1/1',
        '7/1',
        '7/7',
        '30/45'
    ];

    if (!$agentId) {
        failMsg('Please select an Agent.');
    }

    if (!$rangeId) {
        failMsg('Invalid SMS Range.');
    }

    if ($quantity < 1 || $quantity > 100000) {
        failMsg('Invalid number quantity.');
    }

    if (!in_array($payTerm, $allowedTerms, true)) {
        failMsg('Invalid payment term.');
    }


    /* Verify agent belongs to this manager */

    $agent = $db->query(
        "SELECT id, username
         FROM users
         WHERE id = ?
           AND role = 'agent'
           AND parent_id = ?
           AND status = 'active'
         LIMIT 1",
        [$agentId, $managerId]
    )->fetch();

    if (!$agent) {
        failMsg('Invalid Agent.');
    }


    /* Verify global Admin-created range is active */

    $range = $db->query(
        "SELECT *
         FROM sms_ranges
         WHERE id = ?
           AND status = 'active'
         LIMIT 1",
        [$rangeId]
    )->fetch();

    if (!$range) {
        failMsg('Invalid SMS Range.');
    }

    if (!payTermEnabled($range, $payTerm)) {
        failMsg('Admin has turned off this payment term for this range.');
    }


    /* Payment rate */

    $paymentColumns = [
        '1/1'   => 'payout_1_1',
        '7/1'   => 'payout_7_1',
        '7/7'   => 'payout_7_7',
        '30/45' => 'payout_30_45'
    ];

    $payoutColumn = $paymentColumns[$payTerm];

    $payoutRate = (float)($range[$payoutColumn] ?? 0);


    /* Find requested amount of available numbers */

    $stmt = $db->query(
        "SELECT id
         FROM sms_numbers
         WHERE range_id = ?
           AND assigned_to IS NULL
           AND status = 'available'
           AND is_test = 0
         ORDER BY id ASC
         LIMIT " . $quantity,
        [$rangeId]
    );

    $numberIds = array_column($stmt->fetchAll(), 'id');

    if (!$numberIds) {
        failMsg('No available numbers found in this range.');
    }

    if (count($numberIds) < $quantity) {
        failMsg(
            'Only ' . count($numberIds) .
            ' available numbers are currently available.'
        );
    }


    /* Assign */

    try {

        $db->beginTransaction();

        $placeholders = implode(
            ',',
            array_fill(0, count($numberIds), '?')
        );

        $params = [
            $agentId,
            $payTerm,
            $payoutRate
        ];

        foreach ($numberIds as $id) {
            $params[] = (int)$id;
        }

        $updateStmt = $db->query(
            "UPDATE sms_numbers
             SET assigned_to = ?,
                 assigned_at = UTC_TIMESTAMP(),
                 status = 'assigned',
                 pay_term = ?,
                 payout_rate = ?
             WHERE id IN ($placeholders)
               AND assigned_to IS NULL
               AND status = 'available'",
            $params
        );

        if ((int)$updateStmt->rowCount() !== count($numberIds)) {
            $db->rollBack();
            failMsg('Some numbers were assigned by another Manager. Refresh and try again.');
        }

        /* Refresh range counts */

        $db->query(
            "UPDATE sms_ranges
             SET available_numbers = (
                 SELECT COUNT(*)
                 FROM sms_numbers
                 WHERE range_id = ?
                   AND assigned_to IS NULL
                   AND status = 'available'
             )
             WHERE id = ?",
            [$rangeId, $rangeId]
        );

        $db->commit();

    } catch (Throwable $e) {

        $db->rollBack();

        failMsg(
            APP_DEBUG
                ? $e->getMessage()
                : 'Assignment failed.'
        );
    }


    $username = htmlspecialchars(
        $agent['username'],
        ENT_QUOTES,
        'UTF-8'
    );

    echo '
    <div style="padding:25px">
        <div class="alert alert-success">
            <strong>Success!</strong><br>
            ' . $quantity . ' numbers assigned to
            <strong>' . $username . '</strong><br>
            Payment: <strong>' .
            htmlspecialchars($payTerm, ENT_QUOTES, 'UTF-8') .
            '</strong>
        </div>

        <button type="button"
                class="btn btn-primary"
                onclick="window.location.href=&quot;/ints/manager/MySMSNumbers.html&quot;;">
            Done
        </button>
    </div>';

    exit;
}


/* =========================
   OPEN ASSIGN MODAL
   ========================= */

$selected = $_POST['cbarr'] ?? [];

if (!is_array($selected)) {
    $selected = [$selected];
}

$selected = array_values(
    array_unique(
        array_filter(
            array_map('intval', $selected)
        )
    )
);

if (!$selected) {
    failMsg('Please select at least one number.');
}


/* Use selected number to identify range */

$firstId = $selected[0];

$p11Expr=dbColumnExists($db,'sms_ranges','payout_1_1_enabled')?'r.payout_1_1_enabled':'1 payout_1_1_enabled';
$p71Expr=dbColumnExists($db,'sms_ranges','payout_7_1_enabled')?'r.payout_7_1_enabled':'1 payout_7_1_enabled';
$p77Expr=dbColumnExists($db,'sms_ranges','payout_7_7_enabled')?'r.payout_7_7_enabled':'1 payout_7_7_enabled';
$p3045Expr=dbColumnExists($db,'sms_ranges','payout_30_45_enabled')?'r.payout_30_45_enabled':'1 payout_30_45_enabled';

$selectedNumber = $db->query(
    "SELECT
        n.id,
        n.range_id,
        r.range_name,
        r.prefix,
        r.payout_1_1,
        r.payout_7_1,
        r.payout_7_7,
        r.payout_30_45,
        $p11Expr,
        $p71Expr,
        $p77Expr,
        $p3045Expr

     FROM sms_numbers n

     INNER JOIN sms_ranges r
        ON r.id = n.range_id

     WHERE n.id = ?
       AND r.status = 'active'
       AND n.assigned_to IS NULL
       AND n.status = 'available'
       AND n.is_test = 0

     LIMIT 1",
    [$firstId]
)->fetch();

if (!$selectedNumber) {
    failMsg('Selected number/range not found.');
}

$rangeId = (int)$selectedNumber['range_id'];


/* Count available numbers */

$available = (int)$db->query(
    "SELECT COUNT(*) AS total
     FROM sms_numbers
     WHERE range_id = ?
       AND assigned_to IS NULL
       AND status = 'available'
       AND is_test = 0",
    [$rangeId]
)->fetch()['total'];


/* Get agents */

$agents = $db->query(
    "SELECT id, username
     FROM users
     WHERE role = 'agent'
       AND parent_id = ?
       AND status = 'active'
     ORDER BY username ASC",
    [$managerId]
)->fetchAll();

?>

<form method="post"
      id="autoAssignNumbers"
      action="/ints/manager/res/assignallsmsnumber.php">

    <input type="hidden" name="save" value="1">

    <div class="modal-header">

        <button type="button"
                class="close"
                data-dismiss="modal">
            ×
        </button>

        <h3>Assign SMS Numbers</h3>

    </div>


    <div class="modal-body">


        <div class="control-group">

            <label>
                <strong>Selected Range</strong>
            </label>

            <div class="alert alert-info">

                <?php
                echo htmlspecialchars(
                    $selectedNumber['range_name'],
                    ENT_QUOTES,
                    'UTF-8'
                );
                ?>

                <br>

                Available Numbers:
                <strong><?php echo $available; ?></strong>

            </div>

        </div>


        <input type="hidden"
               name="range_id"
               value="<?php echo $rangeId; ?>">


        <!-- SELECT AGENT -->

        <div class="control-group">

            <label>
                <strong>Select Agent</strong>
            </label>

            <select name="agent_id"
                    class="input-xlarge"
                    style="width:100%;"
                    required>

                <option value="">
                    Select Agent
                </option>

                <?php foreach ($agents as $agent): ?>

                    <option value="<?php echo (int)$agent['id']; ?>">

                        <?php
                        echo htmlspecialchars(
                            $agent['username'],
                            ENT_QUOTES,
                            'UTF-8'
                        );
                        ?>

                    </option>

                <?php endforeach; ?>

            </select>

        </div>


        <!-- QUANTITY -->

        <div class="control-group"
             style="margin-top:18px;">

            <label>
                <strong>Select Number Quantity</strong>
            </label>

            <input type="number"
                   name="quantity"
                   min="1"
                   max="<?php echo max(1, $available); ?>"
                   value="1"
                   class="input-xlarge"
                   style="width:100%;"
                   required>

            <small>
                Maximum available:
                <?php echo $available; ?>
            </small>

        </div>


        <!-- PAYMENT -->

        <div class="control-group"
             style="margin-top:18px;">

            <label>
                <strong>Select Payment</strong>
            </label>

            <select name="pay_term"
                    class="input-xlarge"
                    style="width:100%;"
                    required>

                <?php foreach (activePayTerms($selectedNumber) as $term => $rate): ?>
                    <option value="<?php echo htmlspecialchars($term, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($term, ENT_QUOTES, 'UTF-8'); ?> —
                        <?php echo htmlspecialchars($rate, ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>

            </select>

        </div>


    </div>


    <div class="modal-footer">

        <button type="button"
                class="btn"
                data-dismiss="modal">

            Cancel

        </button>

        <button type="submit"
                name="save"
                value="1"
                class="btn btn-primary">

            Assign Numbers

        </button>

    </div>

</form>
