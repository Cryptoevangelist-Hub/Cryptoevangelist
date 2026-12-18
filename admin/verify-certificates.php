<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// CSRF token (used for revoke action)
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];
$is_admin = (isset($_SESSION['role']) && $_SESSION['role'] === 'Admin');

$message = "";
$search_result = null;
$search_status = ""; // 'valid' or 'invalid'

// 2. Handle Verification Search
if (isset($_GET['verify_code'])) {
    $code = trim($_GET['verify_code']);
    if (!empty($code)) {
        $stmt = $conn->prepare("SELECT c.*, u.username, u.first_name, u.last_name, u.email, co.title
                                FROM certificates c
                                JOIN users u ON c.user_id = u.id
                                JOIN courses co ON c.course_id = co.id
                                WHERE c.certificate_code = ?");
        $stmt->bind_param("s", $code);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($res->num_rows > 0) {
            $search_result = $res->fetch_assoc();
            $search_status = "valid";
        } else {
            $search_status = "invalid";
        }
    }
}

// 3. Handle Revoke/Delete (POST + CSRF, Admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['revoke_id'])) {
    if (!$is_admin) {
        die("Access Denied: Only Admins can revoke certificates.");
    }
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        die("Invalid request token.");
    }

    $rev_id = intval($_POST['revoke_id']);
    $del = $conn->prepare("DELETE FROM certificates WHERE id = ?");
    $del->bind_param("i", $rev_id);
    $del->execute();

    $message = '<div class="alert alert-danger"><ion-icon name="trash-outline"></ion-icon><span>Certificate revoked and removed successfully.</span></div>';
}

// 4. Fetch Registry List (All Certificates)
// 4a. Date filter (preset ranges or custom from/to)
$range = $_GET['range'] ?? 'all';
$allowed_ranges = ['all', 'today', 'week', 'month', 'last30', 'year', 'custom'];
if (!in_array($range, $allowed_ranges, true)) $range = 'all';

$from_date = null;
$to_date   = null;
$today     = date('Y-m-d');

switch ($range) {
    case 'today':
        $from_date = $to_date = $today;
        break;
    case 'week': // Monday → Sunday of the current week
        $from_date = date('Y-m-d', strtotime('monday this week'));
        $to_date   = date('Y-m-d', strtotime('sunday this week'));
        break;
    case 'month':
        $from_date = date('Y-m-01');
        $to_date   = date('Y-m-t');
        break;
    case 'last30':
        $from_date = date('Y-m-d', strtotime('-29 days'));
        $to_date   = $today;
        break;
    case 'year':
        $from_date = date('Y-01-01');
        $to_date   = date('Y-12-31');
        break;
    case 'custom':
        $f = $_GET['from'] ?? '';
        $t = $_GET['to'] ?? '';
        $fd = DateTime::createFromFormat('Y-m-d', $f);
        $td = DateTime::createFromFormat('Y-m-d', $t);
        if ($fd && $fd->format('Y-m-d') === $f) $from_date = $f;
        if ($td && $td->format('Y-m-d') === $t) $to_date = $t;
        if ($from_date && $to_date && $from_date > $to_date) {
            [$from_date, $to_date] = [$to_date, $from_date];
        }
        if (!$from_date && !$to_date) $range = 'all';
        break;
}

$where = [];
$types = '';
$params = [];
if ($from_date) {
    $where[] = "c.issued_at >= ?";
    $types .= 's';
    $params[] = $from_date . ' 00:00:00';
}
if ($to_date) {
    $where[] = "c.issued_at < ?";
    $types .= 's';
    $params[] = date('Y-m-d', strtotime($to_date . ' +1 day')) . ' 00:00:00';
}
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$preset_labels = [
    'all'    => 'All time',
    'today'  => 'Today',
    'week'   => 'This week',
    'month'  => 'This month',
    'last30' => 'Last 30 days',
    'year'   => 'This year',
];

$period_text = '';
if ($from_date && $to_date) {
    $period_text = ($from_date === $to_date)
        ? date("M j, Y", strtotime($from_date))
        : date("M j, Y", strtotime($from_date)) . ' – ' . date("M j, Y", strtotime($to_date));
} elseif ($from_date) {
    $period_text = 'From ' . date("M j, Y", strtotime($from_date));
} elseif ($to_date) {
    $period_text = 'Up to ' . date("M j, Y", strtotime($to_date));
}

// 4b. Count + pagination
$limit = 10;
$cnt = $conn->prepare("SELECT COUNT(*) AS total FROM certificates c $where_sql");
if ($params) $cnt->bind_param($types, ...$params);
$cnt->execute();
$total_certs = (int)$cnt->get_result()->fetch_assoc()['total'];
$total_pages = max(1, (int)ceil($total_certs / $limit));

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$page = max(1, min($page, $total_pages));
$offset = ($page - 1) * $limit;

$list = $conn->prepare("SELECT c.*, u.username, u.avatar, co.title
                        FROM certificates c
                        JOIN users u ON c.user_id = u.id
                        JOIN courses co ON c.course_id = co.id
                        $where_sql
                        ORDER BY c.issued_at DESC
                        LIMIT ? OFFSET ?");
$list_types = $types . 'ii';
$list_params = array_merge($params, [$limit, $offset]);
$list->bind_param($list_types, ...$list_params);
$list->execute();
$result = $list->get_result();

$showing_from = $total_certs > 0 ? $offset + 1 : 0;
$showing_to   = min($offset + $limit, $total_certs);

// Pagination helper: builds [1, '...', 4, 5, 6, '...', 20]
function build_pages($current, $total, $window = 1) {
    $pages = [];
    $last = 0;
    for ($i = 1; $i <= $total; $i++) {
        if ($i == 1 || $i == $total || ($i >= $current - $window && $i <= $current + $window)) {
            if ($last && $i - $last > 1) $pages[] = '...';
            $pages[] = $i;
            $last = $i;
        }
    }
    return $pages;
}
function page_url($p) {
    $params = $_GET;
    $params['page'] = $p;
    return '?' . http_build_query($params);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Certificate Verification - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">

    <style>
        :root {
            --c-primary: #2563eb;
            --c-primary-dark: #1d4ed8;
            --c-surface: #ffffff;
            --c-surface-alt: #f8fafc;
            --c-border: #e5e7eb;
            --c-text: #111827;
            --c-muted: #6b7280;
        }

        .cert-page { color: var(--c-text); }
        .cert-code { font-family: 'Courier New', monospace; letter-spacing: 1px; font-weight: 700; }

        /* Page header */
        .page-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 24px; }
        .page-head h3 { font-size: 1.6rem; font-weight: 800; margin: 0; letter-spacing: -0.01em; }
        .page-head p { color: var(--c-muted); font-size: .9rem; margin-top: 2px; }

        /* Cards */
        .card-x { background: var(--c-surface); border: 1px solid var(--c-border); border-radius: 16px; box-shadow: 0 1px 2px rgba(16,24,40,.04), 0 4px 16px rgba(16,24,40,.04); }

        /* Verify hero */
        .verify-card { padding: 28px; margin-bottom: 28px; position: relative; overflow: hidden; }
        .verify-card::before { content: ""; position: absolute; inset: 0 0 auto 0; height: 4px; background: linear-gradient(90deg, #2563eb, #7c3aed, #06b6d4); }
        .verify-title { display: flex; align-items: center; gap: 12px; margin-bottom: 4px; }
        .verify-title .ico { width: 42px; height: 42px; border-radius: 12px; display: grid; place-items: center; background: #eff6ff; color: var(--c-primary); font-size: 22px; }
        .verify-title h4 { font-size: 1.15rem; font-weight: 700; margin: 0; }
        .verify-sub { color: var(--c-muted); font-size: .875rem; margin: 0 0 18px 54px; }

        .verify-form { display: flex; gap: 10px; flex-wrap: wrap; }
        .verify-input-wrap { position: relative; flex: 1 1 280px; }
        .verify-input-wrap ion-icon { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #9ca3af; font-size: 20px; pointer-events: none; }
        .verify-input { width: 100%; height: 52px; padding: 0 16px 0 44px !important; border: 1.5px solid var(--c-border) !important; border-radius: 12px !important; font-size: 1rem; background: var(--c-surface-alt) !important; transition: all .15s; box-shadow: none !important; }
        .verify-input:focus { outline: none; border-color: var(--c-primary) !important; background: #fff !important; box-shadow: 0 0 0 4px rgba(37,99,235,.12) !important; }
        .btn-verify { height: 52px; padding: 0 28px; border-radius: 12px; background: var(--c-primary); color: #fff; font-weight: 700; letter-spacing: .03em; display: inline-flex; align-items: center; gap: 8px; transition: all .15s; border: 0; cursor: pointer; }
        .btn-verify:hover { background: var(--c-primary-dark); transform: translateY(-1px); box-shadow: 0 6px 16px rgba(37,99,235,.3); }

        /* Results */
        .result { margin-top: 22px; border-radius: 14px; padding: 22px; display: flex; gap: 16px; align-items: flex-start; animation: pop .3s ease; }
        .result.valid { background: #f0fdf4; border: 1px solid #bbf7d0; }
        .result.invalid { background: #fef2f2; border: 1px solid #fecaca; align-items: center; }
        .result .badge-ico { flex: none; width: 48px; height: 48px; border-radius: 50%; display: grid; place-items: center; color: #fff; font-size: 28px; }
        .result.valid .badge-ico { background: #22c55e; box-shadow: 0 0 0 6px rgba(34,197,94,.15); }
        .result.invalid .badge-ico { background: #ef4444; box-shadow: 0 0 0 6px rgba(239,68,68,.15); }
        .result h3 { font-weight: 800; font-size: 1.15rem; margin: 0; }
        .result.valid h3 { color: #15803d; } .result.invalid h3 { color: #b91c1c; }
        .result .lead { margin-top: 2px; font-size: .9rem; }
        .result.valid .lead { color: #16a34a; } .result.invalid .lead { color: #dc2626; }
        .detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px 32px; margin-top: 16px; }
        .detail-grid .lbl { display: block; font-size: .7rem; text-transform: uppercase; letter-spacing: .08em; color: var(--c-muted); font-weight: 600; margin-bottom: 2px; }
        .detail-grid .val { font-size: .95rem; font-weight: 600; color: #1f2937; }
        .link-view { display: inline-flex; align-items: center; gap: 6px; margin-top: 16px; color: var(--c-primary); font-weight: 600; }
        .link-view:hover { text-decoration: underline; }
        @keyframes pop { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }

        /* Alerts */
        .alert { display: flex; align-items: center; gap: 10px; padding: 14px 18px; border-radius: 12px; margin-bottom: 20px; font-weight: 500; }
        .alert ion-icon { font-size: 20px; }
        .alert-danger { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; }

        /* Registry */
        .registry-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; }
        .registry-head h4 { font-size: 1.15rem; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 10px; }
        .count-pill { background: #eff6ff; color: var(--c-primary); font-size: .78rem; font-weight: 700; padding: 3px 10px; border-radius: 999px; }

        .table-wrap { overflow-x: auto; }
        table.registry { width: 100%; border-collapse: separate; border-spacing: 0; text-align: left; }
        table.registry thead th { background: var(--c-surface-alt); color: var(--c-muted); font-size: .72rem; text-transform: uppercase; letter-spacing: .08em; font-weight: 700; padding: 14px 20px; border-bottom: 1px solid var(--c-border); white-space: nowrap; }
        table.registry tbody td { padding: 14px 20px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
        table.registry tbody tr:last-child td { border-bottom: 0; }
        table.registry tbody tr { transition: background .12s; }
        table.registry tbody tr:hover { background: #f8fafc; }

        .user-cell { display: flex; align-items: center; gap: 12px; }
        .user-cell img { width: 38px; height: 38px; border-radius: 50%; object-fit: cover; border: 2px solid #fff; box-shadow: 0 0 0 1px var(--c-border); }
        .user-cell span { font-weight: 600; }
        .course-cell { color: #4b5563; font-size: .9rem; max-width: 280px; }
        .code-chip { display: inline-flex; align-items: center; gap: 8px; background: #eff6ff; color: #1d4ed8; padding: 5px 10px; border-radius: 8px; font-family: 'Courier New', monospace; font-size: .82rem; font-weight: 700; letter-spacing: .5px; }
        .code-chip button { background: none; border: 0; padding: 0; color: #60a5fa; cursor: pointer; display: grid; place-items: center; font-size: 15px; }
        .code-chip button:hover { color: #1d4ed8; }
        .date-cell { color: var(--c-muted); font-size: .875rem; white-space: nowrap; }

        .act { display: inline-flex; align-items: center; gap: 5px; padding: 7px 12px; border-radius: 8px; font-size: .78rem; font-weight: 600; transition: all .15s; border: 0; cursor: pointer; }
        .act-view { background: #f1f5f9; color: #475569; }
        .act-view:hover { background: #e2e8f0; }
        .act-revoke { background: #fef2f2; color: #dc2626; }
        .act-revoke:hover { background: #fee2e2; }

        .empty { padding: 56px 20px; text-align: center; color: var(--c-muted); }
        .empty ion-icon { font-size: 44px; color: #cbd5e1; }
        .empty p { margin-top: 8px; font-weight: 500; }

        /* Pagination */
        .pager-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; padding: 16px 20px; border-top: 1px solid var(--c-border); background: var(--c-surface-alt); }
        .pager-info { font-size: .85rem; color: var(--c-muted); }
        .pager-info strong { color: var(--c-text); font-weight: 700; }
        .pager { display: flex; align-items: center; gap: 6px; list-style: none; margin: 0; padding: 0; }
        .pager a, .pager span.dots, .pager span.disabled { min-width: 38px; height: 38px; padding: 0 12px; display: inline-flex; align-items: center; justify-content: center; gap: 4px; border-radius: 10px; font-size: .875rem; font-weight: 600; color: #4b5563; background: #fff; border: 1px solid var(--c-border); transition: all .15s; }
        .pager a:hover { border-color: var(--c-primary); color: var(--c-primary); background: #eff6ff; }
        .pager a.active { background: var(--c-primary); border-color: var(--c-primary); color: #fff; box-shadow: 0 4px 10px rgba(37,99,235,.3); pointer-events: none; }
        .pager span.dots { border-color: transparent; background: transparent; min-width: 24px; padding: 0; color: #9ca3af; }
        .pager span.disabled { color: #cbd5e1; background: #f8fafc; cursor: not-allowed; }

        /* Date filter */
        .filter-bar { padding: 18px 22px; margin-bottom: 24px; }
        .filter-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; }
        .filter-label { display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: .95rem; }
        .filter-label ion-icon { font-size: 20px; color: var(--c-primary); }
        .seg { display: inline-flex; flex-wrap: wrap; gap: 4px; padding: 4px; background: #f1f5f9; border-radius: 12px; }
        .seg-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 9px; font-size: .85rem; font-weight: 600; color: #475569; background: transparent; border: 0; cursor: pointer; transition: all .15s; white-space: nowrap; }
        .seg-btn:hover { color: var(--c-primary); background: rgba(255,255,255,.7); }
        .seg-btn.active { background: #fff; color: var(--c-primary); box-shadow: 0 1px 3px rgba(16,24,40,.12); }

        .custom-panel { display: none; align-items: flex-end; flex-wrap: wrap; gap: 14px; margin-top: 16px; padding-top: 16px; border-top: 1px dashed var(--c-border); }
        .custom-panel.open { display: flex; animation: pop .25s ease; }
        .custom-panel .field { display: flex; flex-direction: column; gap: 5px; }
        .custom-panel label { font-size: .7rem; text-transform: uppercase; letter-spacing: .08em; color: var(--c-muted); font-weight: 700; }
        .custom-panel input[type=date] { height: 42px; padding: 0 12px; border: 1.5px solid var(--c-border); border-radius: 10px; background: var(--c-surface-alt); font-size: .9rem; min-width: 170px; transition: all .15s; }
        .custom-panel input[type=date]:focus { outline: none; border-color: var(--c-primary); background: #fff; box-shadow: 0 0 0 4px rgba(37,99,235,.12); }
        .btn-apply { height: 42px; padding: 0 20px; border-radius: 10px; background: var(--c-primary); color: #fff; font-weight: 700; font-size: .875rem; display: inline-flex; align-items: center; gap: 6px; border: 0; cursor: pointer; transition: all .15s; }
        .btn-apply:hover { background: var(--c-primary-dark); transform: translateY(-1px); box-shadow: 0 6px 14px rgba(37,99,235,.28); }

        .active-filter { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-top: 16px; padding: 10px 14px; background: #eff6ff; border: 1px solid #dbeafe; border-radius: 10px; font-size: .85rem; color: #1e40af; }
        .active-filter ion-icon { vertical-align: -2px; margin-right: 4px; }
        .active-filter .sep { margin: 0 6px; opacity: .5; }
        .clear-filter { display: inline-flex; align-items: center; gap: 4px; font-weight: 600; color: #dc2626; }
        .clear-filter:hover { text-decoration: underline; }

        @media (max-width: 640px) {
            .seg { width: 100%; }
            .seg-btn { flex: 1 1 auto; justify-content: center; }
            .custom-panel .field, .custom-panel input[type=date], .btn-apply { width: 100%; }
        }

        /* Toast */
        #toast { position: fixed; bottom: 24px; left: 50%; transform: translate(-50%, 20px); background: #111827; color: #fff; padding: 10px 18px; border-radius: 10px; font-size: .85rem; font-weight: 500; opacity: 0; pointer-events: none; transition: all .25s; z-index: 9999; }
        #toast.show { opacity: 1; transform: translate(-50%, 0); }

        @media (max-width: 640px) {
            .verify-sub { margin-left: 0; }
            .pager-bar { justify-content: center; }
            .pager .hide-sm { display: none; }
        }

        /* Night mode */
        html.night-mode body, html.night-mode .card-x { background-color: #1f2937 !important; color: #f3f4f6 !important; border-color: #374151 !important; }
        html.night-mode .cert-page { color: #f3f4f6; }
        html.night-mode table.registry thead th, html.night-mode .pager-bar { background: #111827 !important; border-color: #374151 !important; }
        html.night-mode table.registry tbody td { border-color: #374151; }
        html.night-mode table.registry tbody tr:hover { background: #111827; }
        html.night-mode .verify-input { background-color: #111827 !important; color: #fff !important; border-color: #374151 !important; }
        html.night-mode .pager a, html.night-mode .pager span.disabled { background: #1f2937; border-color: #374151; color: #d1d5db; }
        html.night-mode .pager a.active { background: var(--c-primary); color: #fff; }
        html.night-mode .code-chip { background: #1e3a8a; color: #bfdbfe; }
        html.night-mode .act-view { background: #374151; color: #e5e7eb; }
        html.night-mode .detail-grid .val, html.night-mode .pager-info strong { color: #f3f4f6; }
        html.night-mode .result.valid { background: #052e16; border-color: #166534; }
        html.night-mode .result.invalid { background: #450a0a; border-color: #991b1b; }
        html.night-mode .course-cell { color: #d1d5db; }
        html.night-mode .seg { background: #111827; }
        html.night-mode .seg-btn { color: #9ca3af; }
        html.night-mode .seg-btn.active { background: #374151; color: #93c5fd; }
        html.night-mode .custom-panel input[type=date] { background: #111827; color: #fff; border-color: #374151; color-scheme: dark; }
        html.night-mode .active-filter { background: #1e3a8a; border-color: #1d4ed8; color: #bfdbfe; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container cert-page">

                <div class="page-head">
                    <div>
                        <h3>Certificate Verification Center</h3>
                        <p>Validate certificate IDs and manage every certificate issued on the platform.</p>
                    </div>
                </div>

                <!-- DATE FILTER -->
                <div class="card-x filter-bar">
                    <div class="filter-top">
                        <div class="filter-label"><ion-icon name="calendar-outline"></ion-icon> Date range</div>
                        <div class="seg" role="tablist">
                            <?php foreach ($preset_labels as $key => $label): ?>
                                <a href="?range=<?php echo $key; ?>" class="seg-btn <?php echo ($range === $key) ? 'active' : ''; ?>"><?php echo $label; ?></a>
                            <?php endforeach; ?>
                            <button type="button" id="customToggle" class="seg-btn <?php echo ($range === 'custom') ? 'active' : ''; ?>">
                                <ion-icon name="options-outline"></ion-icon> Custom
                            </button>
                        </div>
                    </div>

                    <form method="GET" id="customPanel" class="custom-panel <?php echo ($range === 'custom') ? 'open' : ''; ?>">
                        <input type="hidden" name="range" value="custom">
                        <div class="field">
                            <label for="f_from">From</label>
                            <input type="date" id="f_from" name="from" value="<?php echo $range === 'custom' ? htmlspecialchars((string)$from_date) : ''; ?>" max="<?php echo $today; ?>">
                        </div>
                        <div class="field">
                            <label for="f_to">To</label>
                            <input type="date" id="f_to" name="to" value="<?php echo $range === 'custom' ? htmlspecialchars((string)$to_date) : ''; ?>" max="<?php echo $today; ?>">
                        </div>
                        <button type="submit" class="btn-apply"><ion-icon name="funnel-outline"></ion-icon> Apply</button>
                    </form>

                    <?php if ($range !== 'all'): ?>
                        <div class="active-filter">
                            <div>
                                <ion-icon name="funnel"></ion-icon>
                                <strong><?php echo $range === 'custom' ? 'Custom range' : $preset_labels[$range]; ?></strong>
                                <?php if ($period_text): ?><span class="sep">•</span> <?php echo $period_text; ?><?php endif; ?>
                                <span class="sep">•</span> <strong><?php echo number_format($total_certs); ?></strong> certificate<?php echo $total_certs == 1 ? '' : 's'; ?>
                            </div>
                            <a href="?" class="clear-filter"><ion-icon name="close-circle-outline"></ion-icon> Clear filter</a>
                        </div>
                    <?php endif; ?>
                </div>

                <?php echo $message; ?>

                <!-- VERIFICATION BOX -->
                <div class="card-x verify-card">
                    <div class="verify-title">
                        <div class="ico"><ion-icon name="shield-checkmark-outline"></ion-icon></div>
                        <h4>Verify a Certificate ID</h4>
                    </div>
                    <p class="verify-sub">Enter the unique code printed on the certificate to confirm its authenticity.</p>

                    <form action="" method="GET" class="verify-form">
                        <div class="verify-input-wrap">
                            <ion-icon name="search-outline"></ion-icon>
                            <input type="text" name="verify_code" class="verify-input" placeholder="e.g. CEH-2025-XXXX" value="<?php echo isset($_GET['verify_code']) ? htmlspecialchars($_GET['verify_code']) : ''; ?>" required autocomplete="off">
                        </div>
                        <button type="submit" class="btn-verify"><ion-icon name="checkmark-done-outline"></ion-icon> VERIFY</button>
                    </form>

                    <!-- RESULT DISPLAY -->
                    <?php if ($search_status == 'valid'): ?>
                        <div class="result valid">
                            <div class="badge-ico"><ion-icon name="checkmark"></ion-icon></div>
                            <div style="flex:1">
                                <h3>Valid Certificate Found</h3>
                                <p class="lead">This certificate is authentic and registered in our database.</p>

                                <div class="detail-grid">
                                    <div><span class="lbl">Student</span><span class="val"><?php echo htmlspecialchars($search_result['first_name'] . ' ' . $search_result['last_name']); ?> <span style="color:#6b7280;font-weight:500">(@<?php echo htmlspecialchars($search_result['username']); ?>)</span></span></div>
                                    <div><span class="lbl">Course</span><span class="val"><?php echo htmlspecialchars($search_result['title']); ?></span></div>
                                    <div><span class="lbl">Issued Date</span><span class="val"><?php echo date("F j, Y", strtotime($search_result['issued_at'])); ?></span></div>
                                    <div><span class="lbl">Certificate ID</span><span class="val cert-code"><?php echo htmlspecialchars($search_result['certificate_code']); ?></span></div>
                                </div>

                                <a href="../certificate-view.php?code=<?php echo urlencode($search_result['certificate_code']); ?>" target="_blank" class="link-view">
                                    View Original Document <ion-icon name="arrow-forward-outline"></ion-icon>
                                </a>
                            </div>
                        </div>
                    <?php elseif ($search_status == 'invalid'): ?>
                        <div class="result invalid">
                            <div class="badge-ico"><ion-icon name="close"></ion-icon></div>
                            <div>
                                <h3>Invalid Certificate</h3>
                                <p class="lead">No record found for ID: <strong><?php echo htmlspecialchars($_GET['verify_code']); ?></strong></p>
                                <p style="font-size:.82rem;color:#6b7280;margin-top:2px">Please check the code and try again.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- REGISTRY TABLE -->
                <div>
                    <div class="registry-head">
                        <h4>Issued Certificates Registry <span class="count-pill"><?php echo number_format($total_certs); ?></span></h4>
                    </div>

                    <div class="card-x" style="overflow:hidden">
                        <div class="table-wrap">
                            <table class="registry">
                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Course</th>
                                        <th>Code</th>
                                        <th>Date</th>
                                        <th style="text-align:right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($result->num_rows > 0): ?>
                                        <?php while ($row = $result->fetch_assoc()):
                                            $avatar = !empty($row['avatar']) ? $row['avatar'] : '../assets/images/avatars/placeholder.png';
                                            if (strpos($avatar, '../') === false) $avatar = "../" . $avatar;
                                        ?>
                                        <tr>
                                            <td>
                                                <div class="user-cell">
                                                    <img src="<?php echo htmlspecialchars($avatar); ?>" alt="">
                                                    <span><?php echo htmlspecialchars($row['username']); ?></span>
                                                </div>
                                            </td>
                                            <td class="course-cell"><?php echo htmlspecialchars($row['title']); ?></td>
                                            <td>
                                                <span class="code-chip">
                                                    <?php echo htmlspecialchars($row['certificate_code']); ?>
                                                    <button type="button" title="Copy code" onclick="copyCode('<?php echo htmlspecialchars($row['certificate_code'], ENT_QUOTES); ?>')"><ion-icon name="copy-outline"></ion-icon></button>
                                                </span>
                                            </td>
                                            <td class="date-cell"><?php echo date("M d, Y", strtotime($row['issued_at'])); ?></td>
                                            <td style="text-align:right; white-space:nowrap">
                                                <a href="../certificate-view.php?code=<?php echo urlencode($row['certificate_code']); ?>" target="_blank" class="act act-view">
                                                    <ion-icon name="eye-outline"></ion-icon> View
                                                </a>
                                                <?php if ($is_admin): ?>
                                                <form method="POST" style="display:inline" onsubmit="return confirm('Revoke this certificate? This cannot be undone.');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                                    <input type="hidden" name="revoke_id" value="<?php echo (int)$row['id']; ?>">
                                                    <button type="submit" class="act act-revoke"><ion-icon name="ban-outline"></ion-icon> Revoke</button>
                                                </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr><td colspan="5">
                                            <div class="empty">
                                                <ion-icon name="ribbon-outline"></ion-icon>
                                                <p><?php echo ($range !== 'all') ? 'No certificates were issued in this period.' : 'No certificates issued yet.'; ?></p>
                                            </div>
                                        </td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        <?php if ($total_certs > 0): ?>
                        <div class="pager-bar">
                            <div class="pager-info">
                                Showing <strong><?php echo $showing_from; ?>–<?php echo $showing_to; ?></strong>
                                of <strong><?php echo number_format($total_certs); ?></strong> certificates
                            </div>

                            <?php if ($total_pages > 1): ?>
                            <ul class="pager" role="navigation" aria-label="Pagination">
                                <li>
                                    <?php if ($page > 1): ?>
                                        <a href="<?php echo page_url($page - 1); ?>" aria-label="Previous page"><ion-icon name="chevron-back-outline"></ion-icon><span class="hide-sm">Prev</span></a>
                                    <?php else: ?>
                                        <span class="disabled"><ion-icon name="chevron-back-outline"></ion-icon><span class="hide-sm">Prev</span></span>
                                    <?php endif; ?>
                                </li>

                                <?php foreach (build_pages($page, $total_pages) as $p): ?>
                                    <li>
                                    <?php if ($p === '...'): ?>
                                        <span class="dots">…</span>
                                    <?php else: ?>
                                        <a href="<?php echo page_url($p); ?>" class="<?php echo ($p == $page) ? 'active' : ''; ?>" <?php echo ($p == $page) ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
                                    <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>

                                <li>
                                    <?php if ($page < $total_pages): ?>
                                        <a href="<?php echo page_url($page + 1); ?>" aria-label="Next page"><span class="hide-sm">Next</span><ion-icon name="chevron-forward-outline"></ion-icon></a>
                                    <?php else: ?>
                                        <span class="disabled"><span class="hide-sm">Next</span><ion-icon name="chevron-forward-outline"></ion-icon></span>
                                    <?php endif; ?>
                                </li>
                            </ul>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>

            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>

    <div id="toast">Certificate code copied</div>

    <script>
        (function () {
            var toggle = document.getElementById('customToggle');
            var panel  = document.getElementById('customPanel');
            var from   = document.getElementById('f_from');
            var to     = document.getElementById('f_to');
            if (toggle && panel) {
                toggle.addEventListener('click', function () {
                    panel.classList.toggle('open');
                    if (panel.classList.contains('open') && from) from.focus();
                });
            }
            // Keep the range valid: "To" can't be before "From"
            if (from && to) {
                from.addEventListener('change', function () { to.min = from.value; });
                to.addEventListener('change', function () { from.max = to.value || from.max; });
                if (from.value) to.min = from.value;
            }
        })();
    </script>

    <?php include 'includes/footer.php'; ?>

    <script>
        function copyCode(code) {
            var done = function () {
                var t = document.getElementById('toast');
                t.classList.add('show');
                setTimeout(function () { t.classList.remove('show'); }, 1600);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).then(done);
            } else {
                var i = document.createElement('input');
                i.value = code; document.body.appendChild(i); i.select();
                document.execCommand('copy'); document.body.removeChild(i); done();
            }
        }
    </script>

</body>
</html>