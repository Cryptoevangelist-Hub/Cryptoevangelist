<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

$message = "";
$edit_template = null;
$view = isset($_GET['view']) ? $_GET['view'] : 'list';

// Handle Save (Phase 6 — supports both email and whatsapp channels)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_template'])) {
    $name        = $conn->real_escape_string($_POST['name']);
    $subject     = $conn->real_escape_string($_POST['subject'] ?? 'WhatsApp Message');
    $type        = $conn->real_escape_string($_POST['type']);
    $channel     = $conn->real_escape_string($_POST['channel'] ?? 'email');
    $body_html   = $conn->real_escape_string($_POST['body_html']);
    $design_json = $conn->real_escape_string($_POST['design_json'] ?? '');
    $tid         = intval($_POST['template_id'] ?? 0);

    if ($tid > 0) {
        $sql = "UPDATE email_templates SET name='$name', subject='$subject', body_html='$body_html', design_json='$design_json', type='$type', channel='$channel' WHERE id=$tid";
    } else {
        $sql = "INSERT INTO email_templates (name, subject, body_html, design_json, type, channel) VALUES ('$name', '$subject', '$body_html', '$design_json', '$type', '$channel')";
    }

    if ($conn->query($sql)) {
        // Safe Redirect to clear POST data and return to list view
        header("Location: email-templates?msg=saved");
        exit;
    } else {
        // Logs the exact database error so we can debug if it fails
        error_log("Template Save Error: " . $conn->error);
        header("Location: email-templates?msg=error");
        exit;
    }
}

// Handle Delete
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM email_templates WHERE id = $del_id");
    header("Location: email-templates?msg=deleted");
    exit;
}

// Catch the message from the redirect
if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
}

// Load a template for editing — route to correct editor based on channel
if (isset($_GET['edit_id'])) {
    $eid = intval($_GET['edit_id']);
    $res = $conn->query("SELECT * FROM email_templates WHERE id=$eid LIMIT 1");
    if ($res && $res->num_rows > 0) {
        $edit_template = $res->fetch_assoc();
        // WhatsApp templates use the WA editor (standalone page), email uses Unlayer
        $view = (isset($edit_template['channel']) && $edit_template['channel'] === 'whatsapp') ? 'wa_editor' : 'editor';
    }
}

// New email template
if (isset($_GET['new']) && $_GET['new'] === 'email') {
    $view = 'editor';
    $edit_template = null;
}
// New WhatsApp template
if (isset($_GET['new']) && $_GET['new'] === 'whatsapp') {
    $view = 'wa_editor';
    $edit_template = null;
}

// --- PHASE 1: FILTERING & PAGINATION ENGINE ---
$search_q = isset($_GET['q']) ? trim($_GET['q']) : '';
$filter_channel = isset($_GET['channel']) ? $_GET['channel'] : 'all';
$filter_type = isset($_GET['type']) ? $_GET['type'] : 'all';

$where_sql = "1=1";

if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where_sql .= " AND (name LIKE '%$safe_q%' OR subject LIKE '%$safe_q%')";
}
if ($filter_channel !== 'all') {
    $safe_chan = $conn->real_escape_string($filter_channel);
    $where_sql .= " AND channel = '$safe_chan'";
}
if ($filter_type !== 'all') {
    $safe_type = $conn->real_escape_string($filter_type);
    $where_sql .= " AND type = '$safe_type'";
}

// Pagination Logic (Max 12 per page)
$limit = 10; 
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($page - 1) * $limit;

// Count total templates matching the filter
$count_res = $conn->query("SELECT COUNT(*) as total FROM email_templates WHERE $where_sql");
$total_templates = $count_res->fetch_assoc()['total'];
$total_pages = ceil($total_templates / $limit);

// Fetch only the 12 templates needed for this specific page
$templates = $conn->query("SELECT * FROM email_templates WHERE $where_sql ORDER BY id DESC LIMIT $offset, $limit");
// ----------------------------------------------
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Email Templates – Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

    <?php if ($view === 'editor'): ?>
    <!-- Unlayer loaded ONCE, only on email editor page, no defer -->
    <script src="https://editor.unlayer.com/embed.js"></script>
    <?php endif; ?>

    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; margin: 0; background: #f8fafc; }

        /* ── LIST VIEW ───────────────────────────────────────── */
        .page-wrap   { max-width: 1400px; margin: 0 auto; padding: 2rem 1.5rem; }
        .page-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; margin-bottom: 2rem; flex-wrap: wrap; }
        .page-title  { font-size: 1.75rem; font-weight: 900; color: #0f172a; letter-spacing: -.03em; margin: 0; }
        .page-sub    { font-size: .8125rem; color: #64748b; margin: .25rem 0 0; }

        .btn-primary { display: inline-flex; align-items: center; gap: .5rem; background: #2563eb; color: #fff; font-size: .875rem; font-weight: 700; padding: .7rem 1.4rem; border-radius: .75rem; border: none; cursor: pointer; text-decoration: none; box-shadow: 0 4px 14px rgba(37,99,235,.3); transition: background .18s, transform .15s; }
        .btn-primary:hover { background: #1d4ed8; transform: translateY(-1px); }
        .btn-ghost   { display: inline-flex; align-items: center; gap: .5rem; background: #f1f5f9; color: #374151; font-size: .8125rem; font-weight: 700; padding: .55rem 1rem; border-radius: .625rem; border: 1px solid #e2e8f0; cursor: pointer; text-decoration: none; transition: background .15s; }
        .btn-ghost:hover { background: #e0e7ef; }
        .btn-ghost-green { display: inline-flex; align-items: center; gap: .5rem; background: #f0fdf4; color: #166534; font-size: .8125rem; font-weight: 700; padding: .55rem 1rem; border-radius: .625rem; border: 1px solid #bbf7d0; cursor: pointer; text-decoration: none; transition: background .15s; }
        .btn-ghost-green:hover { background: #dcfce7; }
        .btn-danger  { display: inline-flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; background: #fff0f0; color: #ef4444; border: 1px solid #fecaca; border-radius: .5rem; text-decoration: none; transition: background .15s, color .15s; font-size: .875rem; }
        .btn-danger:hover { background: #ef4444; color: #fff; }

        /* Create dropdown */
        .create-dropdown { position: relative; display: inline-block; }
        .create-menu     { display: none; position: absolute; right: 0; top: calc(100% + 8px); background: #fff; border: 1px solid #e2e8f0; border-radius: .875rem; box-shadow: 0 10px 40px rgba(0,0,0,.12); min-width: 210px; padding: .375rem; z-index: 100; }
        .create-menu.open { display: block; }
        .create-menu a   { display: flex; align-items: center; gap: .625rem; padding: .625rem .875rem; border-radius: .625rem; font-size: .875rem; font-weight: 700; color: #374151; text-decoration: none; transition: background .15s, color .15s; }
        .create-menu a:hover.email-opt { background: #eff6ff; color: #1d4ed8; }
        .create-menu a:hover.wa-opt    { background: #f0fdf4; color: #166534; }
        .create-menu a ion-icon        { font-size: 1.1rem; }

        .grid-cards  { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 1.25rem; }

        .card        { background: #fff; border: 1px solid #f1f5f9; border-radius: 1rem; padding: 1.25rem; display: flex; flex-direction: column; transition: box-shadow .2s, transform .2s; }
        .card:hover  { box-shadow: 0 8px 30px rgba(0,0,0,.07); transform: translateY(-3px); }

        /* Card top row — type badge + channel pill side by side */
        .card-top    { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: .85rem; gap: .5rem; }

        .badge       { display: inline-flex; align-items: center; font-size: .625rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; padding: .2rem .55rem; border-radius: .4rem; }
        .badge-mkt   { background: #f3e8ff; color: #7c3aed; }
        .badge-auto  { background: #dbeafe; color: #1d4ed8; }
        .badge-txn   { background: #d1fae5; color: #065f46; }
        .badge-gen   { background: #f1f5f9; color: #64748b; }

        .channel-pill       { display: inline-flex; align-items: center; gap: .25rem; font-size: .625rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; padding: .2rem .55rem; border-radius: .4rem; }
        .channel-pill.email { background: #eff6ff; color: #1d4ed8; }
        .channel-pill.wa    { background: #f0fdf4; color: #166534; }

        .card-title  { font-size: .9375rem; font-weight: 700; color: #0f172a; margin: 0 0 .25rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .card-sub    { font-size: .75rem; color: #94a3b8; margin: 0 0 1rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .card-footer { margin-top: auto; padding-top: .875rem; border-top: 1px solid #f1f5f9; display: flex; gap: .5rem; align-items: center; }

        .empty-state { text-align: center; padding: 5rem 2rem; border: 2px dashed #e2e8f0; border-radius: 1rem; background: #fff; }
        .empty-icon  { width: 3.5rem; height: 3.5rem; background: #eff6ff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; margin: 0 auto 1rem; }

        .toast       { padding: .875rem 1.25rem; border-radius: .75rem; font-size: .875rem; font-weight: 600; margin-bottom: 1.5rem; display: flex; align-items: center; gap: .625rem; }
        .toast-ok    { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
        .toast-del   { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; }
        .toast-err   { background: #fff1f2; border: 1px solid #fecdd3; color: #9f1239; }

        /* ── EMAIL EDITOR VIEW ───────────────────────────────── */
        .editor-layout   { display: flex; flex-direction: column; height: calc(100vh - 60px); overflow: hidden; }
        .editor-topbar   { background: #fff; border-bottom: 1px solid #e2e8f0; padding: .75rem 1.25rem; display: flex; align-items: center; gap: 1rem; flex-wrap: wrap; z-index: 10; flex-shrink: 0; }
        .editor-back     { display: inline-flex; align-items: center; gap: .375rem; font-size: .8125rem; font-weight: 700; color: #64748b; text-decoration: none; padding: .5rem .75rem; border-radius: .5rem; border: 1px solid #e2e8f0; transition: background .15s; flex-shrink: 0; }
        .editor-back:hover { background: #f8fafc; color: #1e293b; }
        .editor-fields   { display: flex; gap: .75rem; flex: 1; flex-wrap: wrap; }
        .editor-field    { display: flex; flex-direction: column; gap: .25rem; flex: 1; min-width: 160px; }
        .editor-label    { font-size: .625rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: #94a3b8; }
        .editor-input    { border: 1px solid #e2e8f0; border-radius: .625rem; padding: .5rem .875rem; font-size: .8125rem; font-family: 'Inter', sans-serif; outline: none; transition: border-color .15s, box-shadow .15s; background: #f8fafc; color: #0f172a; }
        .editor-input:focus { border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,.12); background: #fff; }
        .editor-save     { display: inline-flex; align-items: center; gap: .5rem; background: #2563eb; color: #fff; font-size: .875rem; font-weight: 800; padding: .65rem 1.5rem; border-radius: .75rem; border: none; cursor: pointer; box-shadow: 0 4px 12px rgba(37,99,235,.3); transition: background .15s; flex-shrink: 0; white-space: nowrap; }
        .editor-save:hover { background: #1d4ed8; }
        #unlayer-canvas  { flex: 1; width: 100%; border: none; min-height: 0; }

        /* ── WHATSAPP EDITOR VIEW ────────────────────────────── */
        .wa-editor-wrap  { max-width: 680px; margin: 0 auto; padding: 2rem 1.5rem; }
        .wa-editor-card  { background: #fff; border: 1px solid #e2e8f0; border-radius: 1.25rem; padding: 2rem; }
        .wa-editor-title { font-size: 1.25rem; font-weight: 900; color: #0f172a; display: flex; align-items: center; gap: .625rem; margin: 0 0 1.5rem; }
        .wa-editor-title ion-icon { color: #16a34a; font-size: 1.5rem; }
        .wa-field        { margin-bottom: 1.25rem; }
        .wa-label        { font-size: .625rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: #94a3b8; display: flex; justify-content: space-between; align-items: center; margin-bottom: .375rem; }
        .wa-label-tag    { font-size: .75rem; font-weight: 700; color: #2563eb; text-transform: none; letter-spacing: 0; cursor: pointer; }
        .wa-label-tag:hover { text-decoration: underline; }
        .wa-input        { width: 100%; border: 1px solid #e2e8f0; border-radius: .75rem; padding: .625rem 1rem; font-size: .875rem; font-family: 'Inter', sans-serif; outline: none; background: #f8fafc; color: #0f172a; transition: border-color .15s, box-shadow .15s; }
        .wa-input:focus  { border-color: #16a34a; box-shadow: 0 0 0 3px rgba(22,163,74,.1); background: #fff; }
        .wa-textarea     { width: 100%; border: 1px solid #e2e8f0; border-radius: .75rem; padding: .75rem 1rem; font-size: .875rem; font-family: 'Inter', sans-serif; outline: none; background: #f8fafc; color: #0f172a; resize: vertical; min-height: 160px; transition: border-color .15s, box-shadow .15s; }
        .wa-textarea:focus { border-color: #16a34a; box-shadow: 0 0 0 3px rgba(22,163,74,.1); background: #fff; }
        .wa-hint         { font-size: .75rem; color: #64748b; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .5rem; padding: .5rem .75rem; margin-bottom: .625rem; }
        .wa-hint strong  { color: #374151; }
        .wa-grid         { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .wa-footer       { display: flex; justify-content: flex-end; gap: .75rem; padding-top: 1.25rem; border-top: 1px solid #f1f5f9; margin-top: .5rem; }
        .wa-save-btn     { display: inline-flex; align-items: center; gap: .5rem; background: #16a34a; color: #fff; font-size: .875rem; font-weight: 800; padding: .7rem 1.75rem; border-radius: .75rem; border: none; cursor: pointer; box-shadow: 0 4px 12px rgba(22,163,74,.3); transition: background .15s; }
        .wa-save-btn:hover { background: #15803d; }

        /* Shared saving overlay */
        .editor-saving-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.35); z-index: 9999; align-items: center; justify-content: center; }
        .editor-saving-overlay.active { display: flex; }
        .editor-saving-box  { background: #fff; border-radius: 1rem; padding: 2rem 2.5rem; text-align: center; }
        .editor-saving-box p { font-size: .9375rem; font-weight: 700; color: #0f172a; margin: .75rem 0 0; }
        .spinner { width: 2.5rem; height: 2.5rem; border: 3px solid #e2e8f0; border-top-color: #2563eb; border-radius: 50%; animation: spin .7s linear infinite; margin: 0 auto; }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* ── NIGHT MODE ──────────────────────────────────────── */
        html.night-mode body { background: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .card,
        html.night-mode .editor-topbar,
        html.night-mode .wa-editor-card { background: #111318 !important; border-color: #1f2937 !important; }
        html.night-mode .card-title,
        html.night-mode .wa-editor-title { color: #f3f4f6 !important; }
        html.night-mode .card-sub,
        html.night-mode .editor-label,
        html.night-mode .wa-label { color: #6b7280 !important; }
        html.night-mode .card-footer { border-color: #1f2937 !important; }
        html.night-mode .editor-input,
        html.night-mode .wa-input,
        html.night-mode .wa-textarea { background: #1a1f2e !important; border-color: #374151 !important; color: #f3f4f6 !important; }
        html.night-mode .editor-back { background: #1a1f2e !important; border-color: #374151 !important; color: #9ca3af !important; }
        html.night-mode .btn-ghost { background: #1a1f2e !important; border-color: #374151 !important; color: #9ca3af !important; }
        html.night-mode .btn-ghost-green { background: #052e16 !important; border-color: #166534 !important; color: #4ade80 !important; }
        html.night-mode .empty-state { background: #111318 !important; border-color: #1f2937 !important; }
        html.night-mode .page-title { color: #f3f4f6 !important; }
        html.night-mode .create-menu { background: #111318 !important; border-color: #1f2937 !important; }
        html.night-mode .create-menu a { color: #d1d5db !important; }
        html.night-mode .wa-hint { background: #1a1f2e !important; border-color: #374151 !important; color: #9ca3af !important; }
        html.night-mode .wa-footer { border-color: #1f2937 !important; }
		
		/* ── FILTER BAR (Phase 2) ───────────────────────────── */
        .filter-bar { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; background: #fff; padding: 1rem; border-radius: 1rem; border: 1px solid #f1f5f9; margin-bottom: 2rem; transition: 0.3s; }
        .filter-input-wrap { position: relative; flex: 1; min-width: 250px; }
        .filter-input-wrap ion-icon { position: absolute; left: 14px; top: 10px; font-size: 1.2rem; color: #94a3b8; }
        .filter-input { width: 100%; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 0.6rem 1rem 0.6rem 2.8rem; font-family: 'Inter', sans-serif; font-size: 0.875rem; outline: none; transition: 0.2s; background: #f8fafc; color: #0f172a; }
        .filter-select { width: 100%; min-width: 160px; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 0.6rem 1rem; font-family: 'Inter', sans-serif; font-size: 0.875rem; outline: none; cursor: pointer; transition: 0.2s; background: #f8fafc; color: #0f172a; }
        .filter-input:focus, .filter-select:focus { border-color: #2563eb; background: #fff; box-shadow: 0 0 0 3px rgba(37,99,235,.1); }

        /* Filter Night Mode */
        html.night-mode .filter-bar { background: #111318 !important; border-color: #1f2937 !important; }
        html.night-mode .filter-input, html.night-mode .filter-select { background: #0f1115 !important; border-color: #374151 !important; color: #f3f4f6 !important; }
		
		/* ── PAGINATION (Phase 3) ───────────────────────────── */
        .pagination { display: flex; align-items: center; justify-content: center; gap: 0.5rem; margin-top: 3rem; }
        .page-link { display: inline-flex; align-items: center; justify-content: center; min-width: 2.25rem; height: 2.25rem; padding: 0 0.5rem; border-radius: 0.5rem; font-size: 0.875rem; font-weight: 700; color: #475569; background: #fff; border: 1px solid #e2e8f0; text-decoration: none; transition: 0.2s; }
        .page-link:hover { background: #f8fafc; border-color: #cbd5e1; color: #0f172a; }
        .page-link.active { background: #2563eb; color: #fff; border-color: #2563eb; box-shadow: 0 4px 10px rgba(37,99,235,0.2); pointer-events: none; }
        
        /* Night Mode Pagination */
        html.night-mode .pagination .page-link { background: #111318; border-color: #1f2937; color: #9ca3af; }
        html.night-mode .pagination .page-link:hover { background: #1f2937; border-color: #374151; color: #f3f4f6; }
        html.night-mode .pagination .page-link.active { background: #2563eb; border-color: #2563eb; color: #ffffff; }
    </style>
    <script>if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }</script>
</head>
<body>
<div id="wrapper" class="is-verticle admin-panel">

<?php include 'includes/header.php'; ?>

<div class="main_content">

<?php if ($view === 'list'): ?>
<!-- ════════════════════════════════════════════════════════
     LIST VIEW
════════════════════════════════════════════════════════ -->
<div class="page-wrap">

    <div class="page-header">
        <div>
            <h1 class="page-title">Email &amp; WhatsApp Templates</h1>
            <p class="page-sub">Design drag-and-drop emails and WhatsApp messages for automations and campaigns.</p>
        </div>

        <!-- Channel-aware create dropdown -->
        <div class="create-dropdown" id="createDropdown">
            <button class="btn-primary" type="button" onclick="toggleCreateMenu()">
                <ion-icon name="add-circle-outline"></ion-icon> Create Template <ion-icon name="chevron-down-outline"></ion-icon>
            </button>
            <div class="create-menu" id="createMenu">
                <a href="?new=email" class="email-opt">
                    <ion-icon name="mail" style="color:#2563eb"></ion-icon> Email (Drag &amp; Drop)
                </a>
                <a href="?new=whatsapp" class="wa-opt">
                    <ion-icon name="logo-whatsapp" style="color:#16a34a"></ion-icon> WhatsApp Message
                </a>
            </div>
        </div>
    </div>

    <?php if ($message === 'saved'): ?>
        <div class="toast toast-ok"><ion-icon name="checkmark-circle"></ion-icon> Template saved successfully.</div>
    <?php elseif ($message === 'deleted'): ?>
        <div class="toast toast-del"><ion-icon name="trash-outline"></ion-icon> Template deleted permanently.</div>
    <?php elseif ($message === 'error'): ?>
        <div class="toast toast-err"><ion-icon name="warning-outline"></ion-icon> Something went wrong. Please try again.</div>
    <?php endif; ?>

    <!-- PHASE 2: SEARCH & FILTER BAR -->
    <form method="GET" class="filter-bar">
        <div class="filter-input-wrap">
            <ion-icon name="search-outline"></ion-icon>
            <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" placeholder="Search templates by name or subject..." class="filter-input">
        </div>
        
        <div>
            <!-- Auto-submits when changed! -->
            <select name="channel" onchange="this.form.submit()" class="filter-select">
                <option value="all">All Channels</option>
                <option value="email" <?php echo $filter_channel == 'email' ? 'selected' : ''; ?>>Email Templates</option>
                <option value="whatsapp" <?php echo $filter_channel == 'whatsapp' ? 'selected' : ''; ?>>WhatsApp Messages</option>
            </select>
        </div>

        <div>
            <!-- Auto-submits when changed! -->
            <select name="type" onchange="this.form.submit()" class="filter-select">
                <option value="all">All Categories</option>
                <option value="Marketing" <?php echo $filter_type == 'Marketing' ? 'selected' : ''; ?>>Marketing</option>
                <option value="Automation" <?php echo $filter_type == 'Automation' ? 'selected' : ''; ?>>Automation</option>
                <option value="Transactional" <?php echo $filter_type == 'Transactional' ? 'selected' : ''; ?>>Transactional</option>
            </select>
        </div>

        <div>
            <button type="submit" class="btn-ghost">Search</button>
        </div>
    </form>
    <!-- ---------------------------- -->

    <?php if ($templates && $templates->num_rows > 0): ?>
    <div class="grid-cards">
        <?php while ($t = $templates->fetch_assoc()):
            $badge_class = 'badge-gen';
            if ($t['type'] === 'Marketing')     $badge_class = 'badge-mkt';
            if ($t['type'] === 'Automation')    $badge_class = 'badge-auto';
            if ($t['type'] === 'Transactional') $badge_class = 'badge-txn';
            $is_wa = (isset($t['channel']) && $t['channel'] === 'whatsapp');
            $edit_href = $is_wa ? '?edit_id=' . $t['id'] : '?edit_id=' . $t['id'];
        ?>
        <div class="card">
            <!-- Top row: type badge + channel pill -->
            <div class="card-top">
                <span class="badge <?php echo $badge_class; ?>"><?php echo htmlspecialchars($t['type']); ?></span>
                <?php if ($is_wa): ?>
                    <span class="channel-pill wa"><ion-icon name="logo-whatsapp"></ion-icon> WhatsApp</span>
                <?php else: ?>
                    <span class="channel-pill email"><ion-icon name="mail"></ion-icon> Email</span>
                <?php endif; ?>
            </div>

            <p class="card-title"><?php echo htmlspecialchars($t['name']); ?></p>
            <p class="card-sub"><?php echo $is_wa ? 'WhatsApp message' : 'Subj: ' . htmlspecialchars($t['subject']); ?></p>

            <div class="card-footer">
                <a href="<?php echo $edit_href; ?>" class="<?php echo $is_wa ? 'btn-ghost-green' : 'btn-ghost'; ?>" style="flex:1">
                    <ion-icon name="pencil-outline"></ion-icon> <?php echo $is_wa ? 'Edit Message' : 'Edit Design'; ?>
                </a>
                <a href="?delete_id=<?php echo $t['id']; ?>"
                   onclick="return confirm('Delete \'<?php echo htmlspecialchars(addslashes($t['name'])); ?>\'? This cannot be undone.')"
                   class="btn-danger">
                    <ion-icon name="trash-outline"></ion-icon>
                </a>
            </div>
        </div>
        <?php endwhile; ?>
    </div>

    <!-- PHASE 3: CONTEXT-AWARE PAGINATION -->
    <?php if ($total_pages > 1): 
        // Build the base query string to seamlessly carry over search & filters to the next page
        $base_qs = http_build_query([
            'q' => $search_q,
            'channel' => $filter_channel,
            'type' => $filter_type
        ]);
    ?>
    <div class="pagination">
        <!-- Previous Button -->
        <?php if ($page > 1): ?>
            <a href="?<?php echo $base_qs; ?>&page=<?php echo $page - 1; ?>" class="page-link" title="Previous Page">
                <ion-icon name="chevron-back-outline"></ion-icon>
            </a>
        <?php endif; ?>

        <!-- Page Numbers (Smart Ellipsis Logic so it doesn't stretch off screen) -->
        <?php 
        $start_p = max(1, $page - 2);
        $end_p = min($total_pages, $page + 2);
        
        if ($start_p > 1) echo '<span class="text-gray-400 font-bold px-2">...</span>';
        
        for ($i = $start_p; $i <= $end_p; $i++): ?>
            <a href="?<?php echo $base_qs; ?>&page=<?php echo $i; ?>" class="page-link <?php echo ($i == $page) ? 'active' : ''; ?>">
                <?php echo $i; ?>
            </a>
        <?php endfor; ?>

        <?php if ($end_p < $total_pages) echo '<span class="text-gray-400 font-bold px-2">...</span>'; ?>

        <!-- Next Button -->
        <?php if ($page < $total_pages): ?>
            <a href="?<?php echo $base_qs; ?>&page=<?php echo $page + 1; ?>" class="page-link" title="Next Page">
                <ion-icon name="chevron-forward-outline"></ion-icon>
            </a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <!-- ----------------------------------- -->

    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><ion-icon name="mail-unread" style="color:#3b82f6"></ion-icon></div>
        <h3 style="font-size:1.0625rem;font-weight:800;color:#0f172a;margin:0 0 .375rem">No templates yet</h3>
        <p style="font-size:.8125rem;color:#94a3b8;margin:0 0 1.25rem">Create your first email or WhatsApp template.</p>
        <a href="?new=email" class="btn-primary">
            <ion-icon name="add-circle-outline"></ion-icon> Create Template
        </a>
    </div>
    <?php endif; ?>

</div>

<?php include 'includes/footer_content.php'; ?>

<script>
    // Close dropdown when clicking outside
    function toggleCreateMenu() {
        document.getElementById('createMenu').classList.toggle('open');
    }
    document.addEventListener('click', function(e) {
        var dd = document.getElementById('createDropdown');
        if (dd && !dd.contains(e.target)) {
            document.getElementById('createMenu').classList.remove('open');
        }
    });
</script>

<?php elseif ($view === 'editor'): ?>
<!-- ════════════════════════════════════════════════════════
     EMAIL EDITOR VIEW (Unlayer standalone)
════════════════════════════════════════════════════════ -->
<div class="editor-layout">

    <form id="templateForm" method="POST" action="" class="editor-topbar">
        <input type="hidden" name="save_template" value="1">
        <input type="hidden" name="channel"      value="email">
        <input type="hidden" name="template_id"  id="form_tid"         value="<?php echo $edit_template ? intval($edit_template['id']) : 0; ?>">
        <input type="hidden" name="body_html"    id="form_body_html">
        <input type="hidden" name="design_json"  id="form_design_json">

        <a href="email-templates.php" class="editor-back">
            <ion-icon name="arrow-back-outline"></ion-icon> Templates
        </a>

        <div class="editor-fields">
            <div class="editor-field">
                <label class="editor-label" for="form_name">Internal Name</label>
                <input type="text" id="form_name" name="name" class="editor-input"
                       placeholder="e.g. Welcome Sequence – Day 2"
                       value="<?php echo $edit_template ? htmlspecialchars($edit_template['name']) : ''; ?>" required>
            </div>
            <div class="editor-field">
                <label class="editor-label" for="form_subject">Subject Line</label>
                <input type="text" id="form_subject" name="subject" class="editor-input"
                       placeholder="e.g. Hi {first_name}, your report is here"
                       value="<?php echo $edit_template ? htmlspecialchars($edit_template['subject']) : ''; ?>" required>
            </div>
            <div class="editor-field" style="max-width:200px">
                <label class="editor-label" for="form_type">Category</label>
                <select id="form_type" name="type" class="editor-input">
                    <?php
                    $types = ['Marketing' => 'Marketing / Newsletter', 'Automation' => 'Automation', 'Transactional' => 'Transactional'];
                    foreach ($types as $val => $label):
                        $sel = ($edit_template && $edit_template['type'] === $val) ? 'selected' : '';
                    ?>
                    <option value="<?php echo $val; ?>" <?php echo $sel; ?>><?php echo $label; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <button type="button" onclick="saveEmailDesign()" class="editor-save">
            <ion-icon name="save-outline"></ion-icon> Save Design
        </button>
    </form>

    <!-- Unlayer renders directly here — visible in DOM, no modal/setTimeout needed -->
    <div id="unlayer-canvas"></div>

</div>

<!-- Saving overlay -->
<div class="editor-saving-overlay" id="savingOverlay">
    <div class="editor-saving-box">
        <div class="spinner"></div>
        <p>Saving template…</p>
    </div>
</div>

<script>
    unlayer.init({
        id: 'unlayer-canvas',
        displayMode: 'email',
        appearance: {
            theme: document.documentElement.classList.contains('night-mode') ? 'dark' : 'light'
        }
    });

    <?php if ($edit_template && !empty($edit_template['design_json'])): ?>
    unlayer.addEventListener('editor:ready', function () {
        try {
            var design = <?php echo $edit_template['design_json']; ?>;
            unlayer.loadDesign(design);
        } catch (e) {
            console.warn('Could not load saved design:', e);
        }
    });
    <?php endif; ?>

    function saveEmailDesign() {
        var name    = document.getElementById('form_name').value.trim();
        var subject = document.getElementById('form_subject').value.trim();
        if (!name || !subject) {
            alert('Please fill in the Internal Name and Subject Line before saving.');
            return;
        }
        document.getElementById('savingOverlay').classList.add('active');
        unlayer.exportHtml(function (data) {
            document.getElementById('form_body_html').value   = data.html;
            document.getElementById('form_design_json').value = JSON.stringify(data.design);
            document.getElementById('templateForm').submit();
        });
    }
</script>

<?php elseif ($view === 'wa_editor'): ?>
<!-- ════════════════════════════════════════════════════════
     WHATSAPP EDITOR VIEW (standalone plain-text editor)
════════════════════════════════════════════════════════ -->
<div class="wa-editor-wrap">

    <a href="email-templates.php" class="editor-back" style="display:inline-flex;margin-bottom:1.25rem">
        <ion-icon name="arrow-back-outline"></ion-icon> Templates
    </a>

    <div class="wa-editor-card">
        <h2 class="wa-editor-title">
            <ion-icon name="logo-whatsapp"></ion-icon>
            <?php echo $edit_template ? 'Edit WhatsApp Template' : 'New WhatsApp Template'; ?>
        </h2>

        <form id="waForm" method="POST" action="">
            <input type="hidden" name="save_template" value="1">
            <input type="hidden" name="channel"       value="whatsapp">
            <input type="hidden" name="subject"       value="WhatsApp Message">
            <input type="hidden" name="design_json"   value="">
            <input type="hidden" name="template_id"   value="<?php echo $edit_template ? intval($edit_template['id']) : 0; ?>">

            <div class="wa-grid">
                <div class="wa-field">
                    <label class="wa-label" for="wa_name">Internal Name</label>
                    <input type="text" id="wa_name" name="name" class="wa-input"
                           placeholder="e.g. Day 2 Follow-up"
                           value="<?php echo $edit_template ? htmlspecialchars($edit_template['name']) : ''; ?>" required>
                </div>
                <div class="wa-field">
                    <label class="wa-label" for="wa_type">Category</label>
                    <select id="wa_type" name="type" class="wa-input">
                        <?php
                        $types = ['Marketing' => 'Marketing / Broadcast', 'Automation' => 'Automation', 'Transactional' => 'Transactional'];
                        foreach ($types as $val => $label):
                            $sel = ($edit_template && $edit_template['type'] === $val) ? 'selected' : '';
                        ?>
                        <option value="<?php echo $val; ?>" <?php echo $sel; ?>><?php echo $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="wa-field">
                <label class="wa-label" for="wa_body">
                    Message Content
                    <span class="wa-label-tag" onclick="insertWaTag('{first_name}')">+ Insert {first_name}</span>
                </label>
                <div class="wa-hint">
                    <strong>WhatsApp Formatting:</strong> &nbsp;*Bold* &nbsp;|&nbsp; _Italic_ &nbsp;|&nbsp; ~Strikethrough~
                </div>
                <textarea id="wa_body" name="body_html" class="wa-textarea"
                          placeholder="Hi {first_name} 👋 ..." required><?php echo $edit_template ? htmlspecialchars($edit_template['body_html']) : ''; ?></textarea>
            </div>

            <div class="wa-footer">
                <a href="email-templates.php" class="editor-back">Cancel</a>
                <button type="submit" class="wa-save-btn">
                    <ion-icon name="save-outline"></ion-icon> Save Template
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    function insertWaTag(tag) {
        var textarea   = document.getElementById('wa_body');
        var startPos   = textarea.selectionStart;
        var endPos     = textarea.selectionEnd;
        textarea.value = textarea.value.substring(0, startPos) + tag + textarea.value.substring(endPos);
        textarea.focus();
        textarea.selectionStart = startPos + tag.length;
        textarea.selectionEnd   = startPos + tag.length;
    }
</script>

<?php endif; ?>

</div><!-- /.main_content -->

<?php include 'includes/sidebar.php'; ?>
</div><!-- /#wrapper -->

<?php include 'includes/footer.php'; ?>
<script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>