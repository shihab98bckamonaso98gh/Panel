<?php
/**
 * RTX SMS - Direct action response UI
 * Keeps AJAX/API responses as JSON, while direct browser visits/submissions
 * get a normal panel-style success/error page instead of a raw JSON page.
 */
function rtx_is_ajax_request(): bool {
    // A real browser navigation/form submission must receive the panel page,
    // even if the browser happens to advertise application/json in Accept.
    $fetchDest = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')));
    if ($fetchDest === 'document') {
        return false;
    }

    $xhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    return $xhr || strpos($accept, 'application/json') !== false;
}

function rtx_action_page(bool $success, string $message, string $title = 'Action Result', string $section = 'Clients', string $backUrl = '/ints/agent/Clients.html'): void {
    $message = trim($message) !== '' ? trim($message) : ($success ? 'Operation completed successfully.' : 'Operation failed.');
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
    $safeSection = htmlspecialchars($section, ENT_QUOTES, 'UTF-8');
    $safeBack = htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8');
    $heading = $success ? 'Well Done!' : 'Something went wrong!';
    $alertClass = $success ? 'success' : 'error';
    $buttonClass = $success ? 'btn-success' : 'btn-danger';
    $icon = $success ? '✓' : '!';
    http_response_code($success ? 200 : 400);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1.0">';
    echo '<title>RTX SMS | '.$safeTitle.'</title>';
    echo '<link href="/ints/assets/css/bootstrap.css" rel="stylesheet">';
    echo '<link href="/ints/assets/css/styles.css" rel="stylesheet">';
    echo '<link href="/ints/assets/css/theme-dark.css" rel="stylesheet">';
    echo '<style>
      html,body{margin:0;padding:0;background:#f7f7f7;color:#333;font-family:Arial,Helvetica,sans-serif;min-height:100%;}
      .rtx-top{height:74px;background:linear-gradient(#303030,#111);border-bottom:1px solid #050505;box-shadow:0 2px 5px rgba(0,0,0,.25);}
      .rtx-brand{max-width:1180px;margin:0 auto;padding:15px 22px;box-sizing:border-box;}
      .rtx-brand img{height:42px;width:auto;display:block;}
      .rtx-wrap{max-width:1180px;margin:32px auto;padding:0 22px;box-sizing:border-box;}
      .rtx-breadcrumb{background:linear-gradient(#f7f7f7,#e5e5e5);border:1px solid #d2d2d2;border-radius:5px;padding:12px 20px;color:#2185b6;font-size:16px;box-shadow:inset 0 1px 0 #fff;}
      .rtx-breadcrumb span{color:#777;margin:0 8px;}
      .rtx-card{margin-top:34px;background:#fff;border:1px solid #d8d8d8;border-radius:6px;box-shadow:0 1px 2px rgba(0,0,0,.08);overflow:hidden;}
      .rtx-alert{margin:0;padding:18px 24px;font-size:20px;border-bottom:1px solid rgba(0,0,0,.06);font-weight:600;}
      .rtx-alert.success{background:#dff0d8;color:#3c763d;}
      .rtx-alert.error{background:#f2dede;color:#a94442;}
      .rtx-icon{display:inline-flex;width:28px;height:28px;border-radius:50%;align-items:center;justify-content:center;margin-right:9px;background:rgba(255,255,255,.55);font-weight:900;}
      .rtx-body{padding:30px 24px 34px;font-size:17px;line-height:1.55;}
      .rtx-body p{margin:0 0 24px;}
      .rtx-actions{text-align:center;padding-top:4px;}
      .rtx-actions .btn{min-width:170px;font-size:16px;padding:10px 20px;}
      @media(max-width:600px){.rtx-top{height:64px}.rtx-brand{padding:13px 16px}.rtx-brand img{height:36px}.rtx-wrap{margin:18px auto;padding:0 12px}.rtx-breadcrumb{font-size:14px;padding:10px 12px}.rtx-card{margin-top:20px}.rtx-alert{font-size:17px;padding:15px}.rtx-body{padding:22px 16px 26px;font-size:15px}}
    </style></head><body>';
    echo '<div class="rtx-top"><div class="rtx-brand"><img src="/ints/assets/img/brand/rtx-sms-logo.png" alt="RTX SMS" onerror="this.style.display=\'none\'"></div></div>';
    echo '<div class="rtx-wrap">';
    echo '<div class="rtx-breadcrumb"><a href="/ints/agent/Clients.html">Home</a><span>»</span><a href="'.$safeBack.'">Users Master</a><span>»</span>'.$safeSection.'</div>';
    echo '<div class="rtx-card"><div class="rtx-alert '.$alertClass.'"><span class="rtx-icon">'.$icon.'</span>'.$heading.' <span style="font-weight:400">'.($success ? $safeMessage : $safeTitle).'</span></div>';
    echo '<div class="rtx-body"><p>'.$safeMessage.'</p><div class="rtx-actions"><a class="btn '.$buttonClass.'" href="'.$safeBack.'">Back to '.$safeSection.'</a></div></div></div></div></body></html>';
    exit;
}
