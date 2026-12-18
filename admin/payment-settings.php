<?php
session_start();
require_once '../db.php';
require_once 'includes/payment_logic.php';

/* ---------- helpers ---------- */
function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function mask_secret($v) { $v = (string)$v; return $v === '' ? '' : '••••••••' . substr($v, -4); }
function safe_id($v) { return preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$v); }
function tone_from_badge($class) {
    $c = strtolower((string)$class);
    if (strpos($c, 'green') !== false) return 'ok';
    if (strpos($c, 'red') !== false) return 'bad';
    if (preg_match('/yellow|amber|orange/', $c)) return 'warn';
    return 'neutral';
}
function flash($type, $text) { $_SESSION['ps_flash'] = ['type' => $type, 'text' => $text]; }
function back() { header("Location: " . strtok($_SERVER['REQUEST_URI'], '?')); exit; }

/* ---------- 1. SECURITY (admin only) ---------- */
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}
$user_id = (int)$_SESSION['user_id'];
$u_stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$role_res = $u_stmt->get_result()->fetch_assoc();
$u_stmt->close();

if (!$role_res || $role_res['role'] !== 'Admin') {
    http_response_code(403);
    die("Access Denied: Super Admin permissions required.");
}

if (empty($_SESSION['ps_csrf'])) {
    $_SESSION['ps_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['ps_csrf'];

/* ---------- 2. HANDLE POSTS ---------- */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        flash('bad', 'Your session expired. Please try again.');
        back();
    }

    $current = get_payment_system_settings($conn);

    // A. Environment & currency
    if (isset($_POST['save_environment'])) {
        $allowed = ['NGN', 'USD', 'EUR', 'GBP'];
        $env = isset($_POST['test_mode']) ? 'test' : 'live';
        $curr = strtoupper(trim($_POST['default_currency'] ?? 'NGN'));
        if (!in_array($curr, $allowed, true)) $curr = 'NGN';
        $entity = trim($_POST['merchant_entity_name'] ?? '');
        if ($entity === '') $entity = 'Ezyswap Solutions Limited';
        $entity = mb_substr($entity, 0, 120);
        $symbol = get_currency_symbol_for($curr);

        set_payment_system_setting($conn, 'payment_environment', $env);
        set_payment_system_setting($conn, 'currency', $curr);
        set_payment_system_setting($conn, 'currency_symbol', $symbol);
        set_payment_system_setting($conn, 'merchant_entity_name', $entity);

        $missing = ($env === 'live') ? empty($current['bachs_live_secret']) : empty($current['bachs_sandbox_secret']);
        if ($missing) {
            flash('warn', 'Saved. Mode is ' . strtoupper($env) . ', but the Bachs ' . $env . ' secret key is missing.');
        } else {
            flash('ok', 'Environment saved. Mode is ' . strtoupper($env) . '.');
        }
        back();
    }

    // B. Tax (VAT) & Processing Fee Settings
    if (isset($_POST['save_tax_fee_settings'])) {
        $vat_enabled = isset($_POST['vat_enabled']) ? '1' : '0';
        $vat_rate    = strval(max(0.00, floatval($_POST['vat_rate'] ?? 7.5)));
        $vat_mode    = in_array($_POST['vat_mode'] ?? '', ['exclusive', 'inclusive']) ? $_POST['vat_mode'] : 'exclusive';
        $pass_fees   = isset($_POST['pass_processing_fees']) ? '1' : '0';

        set_payment_system_setting($conn, 'vat_enabled', $vat_enabled);
        set_payment_system_setting($conn, 'vat_rate', $vat_rate);
        set_payment_system_setting($conn, 'vat_mode', $vat_mode);
        set_payment_system_setting($conn, 'pass_processing_fees', $pass_fees);

        flash('ok', 'Tax and processing fee settings saved successfully.');
        back();
    }

    // C. Toggle method
    if (isset($_POST['toggle_method'])) {
        $method_key = trim($_POST['method_key'] ?? '');
        $new_state = ((int)($_POST['is_enabled'] ?? 0) === 1) ? 1 : 0;

        $up = $conn->prepare("UPDATE payment_methods SET is_enabled = ? WHERE method_key = ?");
        $up->bind_param("is", $new_state, $method_key);
        $up->execute();
        $changed = $up->affected_rows;
        $up->close();

        flash($changed >= 0 ? 'ok' : 'bad', $new_state ? 'Payment method enabled.' : 'Payment method disabled.');
        back();
    }

    // D. Configure Method Fees
    if (isset($_POST['save_method_fees'])) {
        $m_key   = trim($_POST['method_key'] ?? '');
        $percent = max(0.00, floatval($_POST['fee_percent'] ?? 0));
        $fixed   = max(0.00, floatval($_POST['fee_fixed'] ?? 0));
        $cap     = max(0.00, floatval($_POST['fee_cap'] ?? 0));
        $fee_vat = max(0.00, floatval($_POST['fee_vat_percent'] ?? 0));

        $stmt = $conn->prepare("UPDATE payment_methods SET fee_percent = ?, fee_fixed = ?, fee_cap = ?, fee_vat_percent = ? WHERE method_key = ?");
        $stmt->bind_param("dddds", $percent, $fixed, $cap, $fee_vat, $m_key);
        $stmt->execute();
        $stmt->close();

        flash('ok', 'Payment method processing fee rates updated.');
        back();
    }

    // E. Bachs credentials
    if (isset($_POST['save_bachs_credentials'])) {
        $fields = [
            'bachs_sandbox_secret' => 'sk_sandbox_',
            'bachs_live_secret'    => 'sk_live_',
            'bachs_webhook_secret' => 'whsec_',
        ];
        foreach ($fields as $name => $prefix) {
            $val = trim($_POST[$name] ?? '');
            if ($val === '') continue; // keep existing
            set_payment_system_setting($conn, $name, $val);
        }
        flash('ok', 'Bachs gateway credentials and webhook secret saved.');
        back();
    }

    // F. Crypto method configuration
    if (isset($_POST['save_crypto_method'])) {
        $m_key = trim($_POST['method_key'] ?? '');
        $wallet = mb_substr(trim($_POST['wallet_address'] ?? ''), 0, 255);
        $network = mb_substr(trim($_POST['wallet_network'] ?? ''), 0, 50);
        $note = mb_substr(trim($_POST['custom_note'] ?? ''), 0, 1000);

        $stmt = $conn->prepare("UPDATE payment_methods SET wallet_address = ?, wallet_network = ?, custom_note = ? WHERE method_key = ?");
        $stmt->bind_param("ssss", $wallet, $network, $note, $m_key);
        $stmt->execute();
        $stmt->close();

        flash('ok', 'Crypto method configuration updated.');
        back();
    }

    // G. PayPal method configuration
    if (isset($_POST['save_paypal_method'])) {
        $email_or_id = mb_substr(trim($_POST['paypal_account'] ?? ''), 0, 255);
        $note = mb_substr(trim($_POST['custom_note'] ?? ''), 0, 1000);

        $stmt = $conn->prepare("UPDATE payment_methods SET wallet_address = ?, custom_note = ? WHERE method_key = 'paypal'");
        $stmt->bind_param("ss", $email_or_id, $note);
        $stmt->execute();
        $stmt->close();

        flash('ok', 'PayPal payment configuration updated.');
        back();
    }
}

/* ---------- 3. FETCH DATA ---------- */
$message = $_SESSION['ps_flash'] ?? null;
unset($_SESSION['ps_flash']);

$settings = get_payment_system_settings($conn);
$current_env = ($settings['payment_environment'] ?? 'test') === 'live' ? 'live' : 'test';
$current_currency = $settings['currency'] ?? 'NGN';
$merchant_entity = $settings['merchant_entity_name'] ?? 'Ezyswap Solutions Limited';

// VAT & Fee Settings
$vat_enabled = ($settings['vat_enabled'] ?? '0') === '1';
$vat_rate    = floatval($settings['vat_rate'] ?? 7.5);
$vat_mode    = $settings['vat_mode'] ?? 'exclusive';
$pass_fees   = ($settings['pass_processing_fees'] ?? '1') === '1';

$methods = [];
$active_count = 0;
$methods_res = $conn->query("SELECT * FROM payment_methods ORDER BY display_order ASC");
if ($methods_res) {
    while ($m = $methods_res->fetch_assoc()) {
        $m['evaluation'] = evaluate_method_readiness($m, $settings);
        if ((int)$m['is_enabled'] === 1) $active_count++;
        $methods[] = $m;
    }
}

$keys_ready = ($current_env === 'live')
    ? !empty($settings['bachs_live_secret'])
    : !empty($settings['bachs_sandbox_secret']);
$webhook_ready = !empty($settings['bachs_webhook_secret']);

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
$webhook_url = ($https ? 'https' : 'http') . '://' . $host . '/bachs_webhook.php';

$currencies = ['NGN' => 'Nigerian Naira (₦)', 'USD' => 'US Dollar ($)', 'EUR' => 'Euro (€)', 'GBP' => 'British Pound (£)'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Payment Settings - CEH Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>

    <style>
        .ps { --bg:#f6f7f9; --card:#fff; --ink:#0f172a; --muted:#64748b; --line:#e6e8ec; --soft:#f1f3f6;
              --brand:#4f46e5; --brand-ink:#fff; --ok:#059669; --ok-bg:#ecfdf5; --warn:#b45309; --warn-bg:#fffbeb;
              --bad:#b91c1c; --bad-bg:#fef2f2; --info-bg:#eef2ff;
              font-family:'Inter',system-ui,-apple-system,Segoe UI,sans-serif; color:var(--ink); }
        html.night-mode .ps { --bg:#0b1020; --card:#131a2e; --ink:#e8ecf5; --muted:#94a3b8; --line:#24304b; --soft:#0f1629;
              --brand:#818cf8; --brand-ink:#0b1020; --ok:#34d399; --ok-bg:#0d2a22; --warn:#fbbf24; --warn-bg:#2b2410;
              --bad:#f87171; --bad-bg:#2d1518; --info-bg:#1a2142; }
        html.night-mode body { background:#0b1020 !important; }
        .ps *, .ps *::before, .ps *::after { box-sizing:border-box; }
        .ps-wrap { max-width:880px; margin:0 auto; padding:0 16px; }
        .ps h1,.ps h2,.ps h3,.ps p { margin:0; }
        .ps-head { display:flex; flex-wrap:wrap; gap:16px; justify-content:space-between; align-items:flex-end; margin-bottom:24px; }
        .ps-head h1 { font-size:1.65rem; font-weight:700; letter-spacing:-.02em; }
        .ps-head p { color:var(--muted); font-size:.9rem; margin-top:4px; }

        .ps-status { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:12px; margin-bottom:24px; }
        .ps-stat { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:14px 16px; display:flex; gap:12px; align-items:center; }
        .ps-dot { width:10px; height:10px; border-radius:50%; flex:none; background:var(--muted); }
        .ps-dot.ok { background:var(--ok); box-shadow:0 0 0 4px var(--ok-bg); }
        .ps-dot.warn { background:var(--warn); box-shadow:0 0 0 4px var(--warn-bg); }
        .ps-stat b { display:block; font-size:.85rem; font-weight:600; }
        .ps-stat span { font-size:.78rem; color:var(--muted); }

        .ps-card { background:var(--card); border:1px solid var(--line); border-radius:16px; margin-bottom:24px; }
        .ps-card-h { padding:20px 24px; border-bottom:1px solid var(--line); display:flex; justify-content:space-between; align-items:center; gap:12px; }
        .ps-card-h h2 { font-size:1rem; font-weight:600; }
        .ps-card-h p { font-size:.82rem; color:var(--muted); margin-top:2px; }
        .ps-card-b { padding:24px; }
        .ps-card-f { padding:16px 24px; border-top:1px solid var(--line); display:flex; justify-content:flex-end; }

        .ps-row { display:flex; justify-content:space-between; align-items:center; gap:16px; padding:16px; background:var(--soft); border-radius:12px; margin-bottom:20px; }
        .ps-row b { font-size:.9rem; font-weight:600; display:block; }
        .ps-row span { font-size:.8rem; color:var(--muted); }
        .ps code { font-size:.78rem; background:var(--line); padding:1px 6px; border-radius:6px; }
        .ps-grid { display:grid; grid-template-columns:1fr 1fr; gap:20px; }
        @media (max-width:640px){ .ps-grid { grid-template-columns:1fr; } .ps-card-h,.ps-card-b { padding:18px; } }

        .ps label.f { display:block; font-size:.82rem; font-weight:600; margin-bottom:6px; }
        .ps .hint { font-size:.76rem; color:var(--muted); margin-top:6px; }
        .ps input[type=text], .ps input[type=number], .ps input[type=password], .ps select, .ps textarea {
            width:100%; height:auto; padding:10px 12px; font:inherit; font-size:.88rem; color:var(--ink);
            background:var(--card); border:1px solid var(--line); border-radius:10px; outline:none; box-shadow:none; transition:border-color .15s, box-shadow .15s; }
        .ps textarea { resize:vertical; }
        .ps input:focus, .ps select:focus, .ps textarea:focus { border-color:var(--brand); box-shadow:0 0 0 3px color-mix(in srgb, var(--brand) 20%, transparent); }
        .ps .mono { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:.8rem !important; }

        .ps-btn { display:inline-flex; align-items:center; gap:6px; font:inherit; font-size:.84rem; font-weight:600; padding:9px 16px; border-radius:10px; border:1px solid var(--line); background:var(--card); color:var(--ink); cursor:pointer; transition:background .15s, transform .05s; }
        .ps-btn:hover { background:var(--soft); }
        .ps-btn:active { transform:translateY(1px); }
        .ps-btn.primary { background:var(--brand); border-color:var(--brand); color:var(--brand-ink); }
        .ps-btn.primary:hover { filter:brightness(1.08); }

        .ps-pill { display:inline-flex; align-items:center; gap:6px; font-size:.72rem; font-weight:600; padding:3px 10px; border-radius:999px; white-space:nowrap; background:var(--soft); color:var(--muted); }
        .ps-pill.ok { background:var(--ok-bg); color:var(--ok); }
        .ps-pill.warn { background:var(--warn-bg); color:var(--warn); }
        .ps-pill.bad { background:var(--bad-bg); color:var(--bad); }

        .ps-toggle { position:relative; display:inline-block; width:44px; height:26px; flex:none; }
        .ps-toggle input { position:absolute; inset:0; opacity:0; width:100%; height:100%; margin:0; cursor:pointer; z-index:2; }
        .ps-toggle i { position:absolute; inset:0; border-radius:999px; background:#cbd5e1; transition:background .2s; }
        html.night-mode .ps-toggle i { background:#334155; }
        .ps-toggle i::after { content:""; position:absolute; top:3px; left:3px; width:20px; height:20px; border-radius:50%; background:#fff; transition:transform .2s; box-shadow:0 1px 3px rgba(0,0,0,.25); }
        .ps-toggle input:checked + i { background:var(--ok); }
        .ps-toggle input:checked + i::after { transform:translateX(18px); }

        .ps-switch { position:relative; width:44px; height:26px; border-radius:999px; border:0; padding:0; cursor:pointer; background:#cbd5e1; transition:background .2s; flex:none; }
        html.night-mode .ps-switch { background:#334155; }
        .ps-switch::after { content:""; position:absolute; top:3px; left:3px; width:20px; height:20px; border-radius:50%; background:#fff; transition:transform .2s; box-shadow:0 1px 3px rgba(0,0,0,.25); }
        .ps-switch.on { background:var(--ok); }
        .ps-switch.on::after { transform:translateX(18px); }

        .ps-method { display:flex; justify-content:space-between; align-items:center; gap:16px; padding:18px 20px; border-bottom:1px solid var(--line); }
        .ps-method:last-child { border-bottom:0; }
        .ps-method.off .ps-info { opacity:.65; }
        .ps-ico { width:42px; height:42px; border-radius:12px; background:var(--soft); display:grid; place-items:center; font-size:1.3rem; flex:none; }
        .ps-left { display:flex; gap:14px; align-items:flex-start; min-width:0; }
        .ps-title { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
        .ps-title h3 { font-size:.92rem; font-weight:600; }
        .ps-sub { font-size:.8rem; color:var(--muted); margin-top:2px; }
        .ps-meta { font-size:.74rem; color:var(--muted); margin-top:6px; }
        .ps-act { display:flex; gap:12px; align-items:center; flex:none; }

        .ps-alert { padding:12px 16px; border-radius:12px; font-size:.86rem; margin-bottom:20px; border:1px solid transparent; }
        .ps-alert.ok { background:var(--ok-bg); color:var(--ok); border-color:color-mix(in srgb,var(--ok) 30%,transparent); }
        .ps-alert.warn { background:var(--warn-bg); color:var(--warn); border-color:color-mix(in srgb,var(--warn) 30%,transparent); }
        .ps-alert.bad { background:var(--bad-bg); color:var(--bad); border-color:color-mix(in srgb,var(--bad) 30%,transparent); }

        .ps-modal.uk-modal-dialog { border-radius:18px; padding:0; max-width:520px; width:calc(100% - 24px); background:var(--card, #fff); color:var(--ink); }
        .ps-modal .mh { padding:20px 24px; border-bottom:1px solid var(--line); display:flex; justify-content:space-between; gap:12px; }
        .ps-modal .mb { padding:20px 24px; display:grid; gap:16px; max-height:65vh; overflow:auto; }
        .ps-modal .mf { padding:16px 24px; border-top:1px solid var(--line); display:flex; justify-content:flex-end; gap:8px; }
        .ps-modal h3 { font-size:1rem; font-weight:600; margin:0; }
        .ps-modal .sub { font-size:.8rem; color:var(--muted); margin-top:2px; }
        .ps-box { border:1px solid var(--line); border-radius:12px; padding:14px; background:var(--soft); display:grid; gap:12px; }
        .ps-box > b { font-size:.8rem; font-weight:600; }
        .ps-copy { display:flex; gap:8px; }
        .ps-copy input { flex:1; }
        .ps-x { background:none; border:0; font-size:1.4rem; color:var(--muted); cursor:pointer; line-height:1; }
    </style>
</head>

<body style="background:#f6f7f9">
<div id="wrapper" class="is-verticle admin-panel">
    <?php include 'includes/header.php'; ?>

    <div class="main_content ps" style="background:var(--bg); padding:32px 0">
        <div class="ps-wrap">

            <div class="ps-head">
                <div>
                    <h1>Payment settings</h1>
                    <p>Control checkout mode, currency, tax collection, payment fees and Bachs integrations.</p>
                </div>
                <button type="button" class="ps-btn primary" uk-toggle="target: #modal-bachs-keys">
                    <ion-icon name="key-outline"></ion-icon> Bachs API keys
                </button>
            </div>

            <?php if ($message): ?>
                <div class="ps-alert <?php echo h($message['type']); ?>" role="status"><?php echo h($message['text']); ?></div>
            <?php endif; ?>

            <!-- Health overview -->
            <div class="ps-status">
                <div class="ps-stat">
                    <span class="ps-dot <?php echo $current_env === 'live' ? 'ok' : 'warn'; ?>"></span>
                    <div><b><?php echo $current_env === 'live' ? 'Live mode' : 'Test mode'; ?></b>
                    <span><?php echo $current_env === 'live' ? 'Real payments are on' : 'No real money moves'; ?></span></div>
                </div>
                <div class="ps-stat">
                    <span class="ps-dot <?php echo $keys_ready ? 'ok' : 'warn'; ?>"></span>
                    <div><b><?php echo $keys_ready ? 'API keys set' : 'API keys missing'; ?></b>
                    <span>For <?php echo h($current_env); ?> environment</span></div>
                </div>
                <div class="ps-stat">
                    <span class="ps-dot <?php echo $vat_enabled ? 'ok' : 'warn'; ?>"></span>
                    <div><b><?php echo $vat_enabled ? 'Product VAT on (' . $vat_rate . '%)' : 'VAT disabled'; ?></b>
                    <span><?php echo $vat_enabled ? ucfirst($vat_mode) . ' pricing' : 'Accountant approval pending'; ?></span></div>
                </div>
                <div class="ps-stat">
                    <span class="ps-dot <?php echo $pass_fees ? 'ok' : 'warn'; ?>"></span>
                    <div><b><?php echo $pass_fees ? 'Fee pass-through on' : 'Fees absorbed'; ?></b>
                    <span>Customer fee policy</span></div>
                </div>
            </div>

            <!-- 1. ENVIRONMENT CARD -->
            <form method="POST" action="" class="ps-card" id="env-form" data-current="<?php echo h($current_env); ?>">
                <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                <div class="ps-card-h">
                    <div>
                        <h2>Environment & Store Currency</h2>
                        <p>Configure test/live execution modes and default currency symbols.</p>
                    </div>
                    <span class="ps-pill <?php echo $current_env === 'test' ? 'warn' : 'ok'; ?>">
                        <?php echo $current_env === 'test' ? 'Test mode' : 'Live mode'; ?>
                    </span>
                </div>
                <div class="ps-card-b">
                    <div class="ps-row">
                        <div>
                            <b>Test mode (sandbox)</b>
                            <span>Payments go through <code>sandbox-api.bachs.io</code>. Turn off to accept real payments.</span>
                        </div>
                        <label class="ps-toggle" title="Toggle test mode">
                            <input type="checkbox" name="test_mode" id="test_mode" value="1" <?php echo $current_env === 'test' ? 'checked' : ''; ?> aria-label="Test mode">
                            <i></i>
                        </label>
                    </div>

                    <div class="ps-grid">
                        <div>
                            <label class="f" for="default_currency">Default store currency</label>
                            <select name="default_currency" id="default_currency">
                                <?php foreach ($currencies as $code => $label): ?>
                                    <option value="<?php echo $code; ?>" <?php echo $current_currency === $code ? 'selected' : ''; ?>><?php echo $code . ' - ' . h($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="hint">Updates all prices across catalog, checkout, and admin dynamically.</p>
                        </div>
                        <div>
                            <label class="f" for="merchant_entity_name">Merchant entity name</label>
                            <input type="text" name="merchant_entity_name" id="merchant_entity_name" maxlength="120" value="<?php echo h($merchant_entity); ?>" placeholder="Ezyswap Solutions Limited">
                            <p class="hint">Reflected on invoices and EzySwap settlement reports.</p>
                        </div>
                    </div>
                </div>
                <div class="ps-card-f">
                    <button type="submit" name="save_environment" value="1" class="ps-btn primary">Save environment</button>
                </div>
            </form>

            <!-- 2. TAX (VAT) & PROCESSING FEE SETTINGS (From Advisory Brief) -->
            <form method="POST" action="" class="ps-card">
                <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                <div class="ps-card-h">
                    <div>
                        <h2>Tax (VAT) & Processing Fee Settings</h2>
                        <p>Configure automated VAT compliance and payment gateway pass-through fees.</p>
                    </div>
                    <span class="ps-pill <?php echo $vat_enabled ? 'ok' : 'warn'; ?>">
                        <?php echo $vat_enabled ? 'VAT Active' : 'VAT Inactive'; ?>
                    </span>
                </div>
                <div class="ps-card-b">
                    
                    <!-- VAT Collection Toggle -->
                    <div class="ps-row">
                        <div>
                            <b>Enable product VAT collection</b>
                            <span>Only activate when confirmed by the accountant. Product tax classifications will apply.</span>
                        </div>
                        <label class="ps-toggle" title="Enable VAT collection">
                            <input type="checkbox" name="vat_enabled" value="1" <?php echo $vat_enabled ? 'checked' : ''; ?> aria-label="Enable VAT">
                            <i></i>
                        </label>
                    </div>

                    <div class="ps-grid mb-6">
                        <div>
                            <label class="f" for="vat_rate">Standard VAT rate (%)</label>
                            <input type="number" step="0.1" name="vat_rate" id="vat_rate" value="<?php echo h($vat_rate); ?>" placeholder="7.5">
                            <p class="hint">Current standard rate in Nigeria is 7.5%.</p>
                        </div>
                        <div>
                            <label class="f" for="vat_mode">Price display mode</label>
                            <select name="vat_mode" id="vat_mode">
                                <option value="exclusive" <?php echo $vat_mode === 'exclusive' ? 'selected' : ''; ?>>VAT exclusive: add applicable VAT at checkout</option>
                                <option value="inclusive" <?php echo $vat_mode === 'inclusive' ? 'selected' : ''; ?>>VAT inclusive: calculate VAT within displayed price</option>
                            </select>
                            <p class="hint">Exclusive adds 7.5% on top; inclusive extracts 7.5% from the price.</p>
                        </div>
                    </div>

                    <hr style="border:0; border-top:1px solid var(--line); margin:20px 0;">

                    <!-- Pass Processing Fees Toggle -->
                    <div class="ps-row" style="margin-bottom:0">
                        <div>
                            <b>Pass permitted processing fees to customers</b>
                            <span>Calculate gateway charges dynamically at checkout according to the selected payment method.</span>
                        </div>
                        <label class="ps-toggle" title="Pass processing fees">
                            <input type="checkbox" name="pass_processing_fees" value="1" <?php echo $pass_fees ? 'checked' : ''; ?> aria-label="Pass processing fees">
                            <i></i>
                        </label>
                    </div>

                </div>
                <div class="ps-card-f">
                    <button type="submit" name="save_tax_fee_settings" value="1" class="ps-btn primary">Save Tax & Fee Settings</button>
                </div>
            </form>

            <!-- 3. PAYMENT METHODS & METHOD-SPECIFIC FEE RULES -->
            <div class="ps-card">
                <div class="ps-card-h">
                    <div>
                        <h2>Payment methods & Gateway Fees</h2>
                        <p>Configure fee percentages, caps, and receiving addresses per payment method.</p>
                    </div>
                    <span class="ps-pill"><?php echo $active_count; ?> of <?php echo count($methods); ?> on</span>
                </div>

                <?php foreach ($methods as $m):
                    $eval = $m['evaluation'];
                    $isCrypto = in_array($m['method_key'], ['usdt', 'btc'], true);
                    $isPaypal = ($m['method_key'] === 'paypal');
                    $enabled = ((int)$m['is_enabled'] === 1);
                    $mid = safe_id($m['method_key']);
                    $tone = tone_from_badge($eval['badge_class'] ?? '');
                ?>
                <div class="ps-method <?php echo $enabled ? '' : 'off'; ?>">
                    <div class="ps-left ps-info">
                        <div class="ps-ico"><ion-icon name="<?php echo h($m['icon_name'] ?: 'card-outline'); ?>"></ion-icon></div>
                        <div>
                            <div class="ps-title">
                                <h3><?php echo h($m['title']); ?></h3>
                                <span class="ps-pill <?php echo $tone; ?>"><?php echo h($eval['badge_text'] ?? ''); ?></span>
                            </div>
                            <p class="ps-sub"><?php echo h($m['subtitle']); ?></p>
                            <p class="ps-meta">
                                Fee rule: <strong><?php echo floatval($m['fee_percent']); ?>% + <?php echo get_currency_symbol_for($current_currency) . number_format($m['fee_fixed'], 2); ?></strong>
                                <?php if (floatval($m['fee_cap']) > 0): ?> (Cap: <?php echo get_currency_symbol_for($current_currency) . number_format($m['fee_cap'], 2); ?>)<?php endif; ?>
                            </p>
                        </div>
                    </div>

                    <div class="ps-act">
                        <!-- Configure Fees & Method Details -->
                        <button type="button" class="ps-btn" uk-toggle="target: #modal-fee-<?php echo $mid; ?>">
                            <ion-icon name="pricetag-outline"></ion-icon> Fees
                        </button>
                        
                        <?php if ($isCrypto || $isPaypal): ?>
                            <button type="button" class="ps-btn" uk-toggle="target: #modal-<?php echo $mid; ?>">
                                <ion-icon name="settings-outline"></ion-icon> Setup
                            </button>
                        <?php endif; ?>
                        
                        <form method="POST" action="" style="margin:0">
                            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                            <input type="hidden" name="toggle_method" value="1">
                            <input type="hidden" name="method_key" value="<?php echo h($m['method_key']); ?>">
                            <input type="hidden" name="is_enabled" value="<?php echo $enabled ? '0' : '1'; ?>">
                            <button type="submit" class="ps-switch <?php echo $enabled ? 'on' : ''; ?>" role="switch" aria-checked="<?php echo $enabled ? 'true' : 'false'; ?>" aria-label="<?php echo ($enabled ? 'Disable ' : 'Enable ') . h($m['title']); ?>"></button>
                        </form>
                    </div>
                </div>

                <!-- MODAL FOR PAYMENT METHOD PROCESSING FEE RULES -->
                <div id="modal-fee-<?php echo $mid; ?>" uk-modal>
                    <div class="uk-modal-dialog ps-modal ps">
                        <form method="POST" action="">
                            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                            <input type="hidden" name="save_method_fees" value="1">
                            <input type="hidden" name="method_key" value="<?php echo h($m['method_key']); ?>">
                            <div class="mh">
                                <div><h3><?php echo h($m['title']); ?>: Gateway Fee Calculation</h3><p class="sub">Charges applied when customers check out with this method.</p></div>
                                <button type="button" class="ps-x uk-modal-close" aria-label="Close">&times;</button>
                            </div>
                            <div class="mb">
                                <div class="ps-grid">
                                    <div>
                                        <label class="f" for="fee_pct_<?php echo $mid; ?>">Percentage fee (%)</label>
                                        <input type="number" step="0.01" id="fee_pct_<?php echo $mid; ?>" name="fee_percent" value="<?php echo h($m['fee_percent']); ?>" placeholder="e.g. 1.5">
                                    </div>
                                    <div>
                                        <label class="f" for="fee_fix_<?php echo $mid; ?>">Fixed charge (<?php echo get_currency_symbol_for($current_currency); ?>)</label>
                                        <input type="number" step="0.01" id="fee_fix_<?php echo $mid; ?>" name="fee_fixed" value="<?php echo h($m['fee_fixed']); ?>" placeholder="e.g. 100">
                                    </div>
                                </div>
                                <div class="ps-grid">
                                    <div>
                                        <label class="f" for="fee_cap_<?php echo $mid; ?>">Maximum fee cap (0 = No cap)</label>
                                        <input type="number" step="0.01" id="fee_cap_<?php echo $mid; ?>" name="fee_cap" value="<?php echo h($m['fee_cap']); ?>" placeholder="e.g. 2000">
                                    </div>
                                    <div>
                                        <label class="f" for="fee_vat_<?php echo $mid; ?>">VAT on processing fee (%)</label>
                                        <input type="number" step="0.01" id="fee_vat_<?php echo $mid; ?>" name="fee_vat_percent" value="<?php echo h($m['fee_vat_percent']); ?>" placeholder="0.00">
                                    </div>
                                </div>
                                <p class="hint">Formula: <code>(Subtotal * Percentage) + Fixed</code> up to the Maximum Cap, plus VAT on the fee if specified.</p>
                            </div>
                            <div class="mf">
                                <button type="button" class="ps-btn uk-modal-close">Cancel</button>
                                <button type="submit" class="ps-btn primary">Save fee rule</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- MODAL FOR CRYPTO (USDT / BTC) -->
                <?php if ($isCrypto): ?>
                <div id="modal-<?php echo $mid; ?>" uk-modal>
                    <div class="uk-modal-dialog ps-modal ps">
                        <form method="POST" action="">
                            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                            <input type="hidden" name="save_crypto_method" value="1">
                            <input type="hidden" name="method_key" value="<?php echo h($m['method_key']); ?>">
                            <div class="mh">
                                <div><h3>Configure <?php echo h($m['title']); ?></h3><p class="sub">Where customers send funds, and network instructions.</p></div>
                                <button type="button" class="ps-x uk-modal-close" aria-label="Close">&times;</button>
                            </div>
                            <div class="mb">
                                <div>
                                    <label class="f" for="net-<?php echo $mid; ?>">Network / Blockchain</label>
                                    <input type="text" id="net-<?php echo $mid; ?>" name="wallet_network" maxlength="50" value="<?php echo h($m['wallet_network'] ?? 'TRC20'); ?>" placeholder="TRC20, ERC20 or Bitcoin">
                                </div>
                                <div>
                                    <label class="f" for="wal-<?php echo $mid; ?>">Receiving wallet address</label>
                                    <input type="text" class="mono" id="wal-<?php echo $mid; ?>" name="wallet_address" maxlength="255" value="<?php echo h($m['wallet_address'] ?? ''); ?>" placeholder="Paste destination wallet address" autocomplete="off" spellcheck="false">
                                </div>
                                <div>
                                    <label class="f" for="note-<?php echo $mid; ?>">Customer instructions</label>
                                    <textarea id="note-<?php echo $mid; ?>" name="custom_note" rows="3" maxlength="1000" placeholder="Shown to customers at checkout"><?php echo h($m['custom_note'] ?? ''); ?></textarea>
                                </div>
                            </div>
                            <div class="mf">
                                <button type="button" class="ps-btn uk-modal-close">Cancel</button>
                                <button type="submit" class="ps-btn primary">Save changes</button>
                            </div>
                        </form>
                    </div>
                </div>
                <?php endif; ?>

                <!-- MODAL FOR PAYPAL -->
                <?php if ($isPaypal): ?>
                <div id="modal-paypal" uk-modal>
                    <div class="uk-modal-dialog ps-modal ps">
                        <form method="POST" action="">
                            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                            <input type="hidden" name="save_paypal_method" value="1">
                            <div class="mh">
                                <div><h3>Configure PayPal</h3><p class="sub">Set up your business PayPal account destination.</p></div>
                                <button type="button" class="ps-x uk-modal-close" aria-label="Close">&times;</button>
                            </div>
                            <div class="mb">
                                <div>
                                    <label class="f" for="paypal_account">PayPal Business Email or Merchant ID</label>
                                    <input type="text" id="paypal_account" name="paypal_account" maxlength="255" value="<?php echo h($m['wallet_address'] ?? ''); ?>" placeholder="billing@yourdomain.com" autocomplete="off">
                                </div>
                                <div>
                                    <label class="f" for="paypal_note">Customer instructions</label>
                                    <textarea id="paypal_note" name="custom_note" rows="3" maxlength="1000" placeholder="Instructions shown during checkout"><?php echo h($m['custom_note'] ?? ''); ?></textarea>
                                </div>
                            </div>
                            <div class="mf">
                                <button type="button" class="ps-btn uk-modal-close">Cancel</button>
                                <button type="submit" class="ps-btn primary">Save changes</button>
                            </div>
                        </form>
                    </div>
                </div>
                <?php endif; ?>

                <?php endforeach; ?>
            </div>
        </div>
        <?php include 'includes/footer_content.php'; ?>
    </div>

    <?php include 'includes/sidebar.php'; ?>
</div>

<!-- Bachs credentials modal -->
<div id="modal-bachs-keys" uk-modal>
    <div class="uk-modal-dialog ps-modal ps">
        <form method="POST" action="" autocomplete="off">
            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
            <input type="hidden" name="save_bachs_credentials" value="1">
            <div class="mh">
                <div><h3>Bachs API and webhook</h3><p class="sub">Connect your Ezyswap Solutions Limited Bachs gateway account.</p></div>
                <button type="button" class="ps-x uk-modal-close" aria-label="Close">&times;</button>
            </div>
            <div class="mb">
                <div class="ps-box" style="background:var(--info-bg)">
                    <b>Webhook URL</b>
                    <div class="ps-copy">
                        <input type="text" class="mono" id="webhook-url" value="<?php echo h($webhook_url); ?>" readonly>
                        <button type="button" class="ps-btn" id="copy-webhook">Copy</button>
                    </div>
                    <p class="hint" style="margin:0">Add it in Bachs Dashboard &gt; Developers &gt; Webhooks.</p>
                </div>

                <div class="ps-box">
                    <b>Sandbox secret key</b>
                    <div>
                        <input type="password" class="mono" id="b-ss" name="bachs_sandbox_secret" placeholder="<?php echo !empty($settings['bachs_sandbox_secret']) ? h(mask_secret($settings['bachs_sandbox_secret'])) : 'sk_sandbox_...'; ?>" autocomplete="new-password">
                        <?php if (!empty($settings['bachs_sandbox_secret'])): ?><p class="hint">Saved. Leave blank to keep it.</p><?php endif; ?>
                    </div>
                </div>

                <div class="ps-box">
                    <b>Live secret key</b>
                    <div>
                        <input type="password" class="mono" id="b-ls" name="bachs_live_secret" placeholder="<?php echo !empty($settings['bachs_live_secret']) ? h(mask_secret($settings['bachs_live_secret'])) : 'sk_live_...'; ?>" autocomplete="new-password">
                        <?php if (!empty($settings['bachs_live_secret'])): ?><p class="hint">Saved. Leave blank to keep it.</p><?php endif; ?>
                    </div>
                </div>

                <div>
                    <label class="f" for="b-wh">Webhook signing secret</label>
                    <input type="password" class="mono" id="b-wh" name="bachs_webhook_secret" placeholder="<?php echo $webhook_ready ? h(mask_secret($settings['bachs_webhook_secret'])) : 'whsec_...'; ?>" autocomplete="new-password">
                    <?php if ($webhook_ready): ?><p class="hint">Saved. Leave blank to keep it.</p><?php endif; ?>
                </div>
            </div>
            <div class="mf">
                <button type="button" class="ps-btn uk-modal-close">Cancel</button>
                <button type="submit" class="ps-btn primary">Save keys</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('env-form');
    if (form) {
        form.addEventListener('submit', function (e) {
            var box = document.getElementById('test_mode');
            if (form.dataset.current === 'test' && !box.checked) {
                if (!confirm('Switch to LIVE mode? Customers will be charged real money.')) e.preventDefault();
            }
        });
    }
    var btn = document.getElementById('copy-webhook');
    if (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById('webhook-url');
            var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 1500); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(input.value).then(done);
            } else { input.select(); document.execCommand('copy'); done(); }
        });
    }
})();
</script>

<?php include 'includes/footer.php'; ?>
</body>
</html>