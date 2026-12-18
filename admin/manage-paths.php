<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

$message = "";

// ---------------------------------------------------------
// 1. HANDLE GLOBAL ENROLLMENT SETTING (The Toggle)
// ---------------------------------------------------------
if (isset($_POST['update_enrollment_rules'])) {
    $allow_multi = isset($_POST['allow_multiple_paths']) ? '1' : '0';
    
    $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('allow_multiple_paths', ?) ON DUPLICATE KEY UPDATE setting_value = ?");
    $stmt->bind_param("ss", $allow_multi, $allow_multi);
    
    if ($stmt->execute()) {
        $message = "success";
    }
}

// ---------------------------------------------------------
// 2. HANDLE PATH DELETION
// ---------------------------------------------------------
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    
    $conn->query("DELETE FROM learning_path_courses WHERE learning_path_id = $del_id");
    $conn->query("DELETE FROM user_learning_paths WHERE path_id = $del_id");
    $conn->query("DELETE FROM learning_paths WHERE id = $del_id");
    
    $message = "deleted";
}

// ---------------------------------------------------------
// 3. FETCH DATA
// ---------------------------------------------------------
$setting_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'allow_multiple_paths'");
$allow_multiple_paths = ($setting_res && $setting_res->num_rows > 0) ? $setting_res->fetch_assoc()['setting_value'] : '0';

$paths_sql = "SELECT lp.*, 
              (SELECT COUNT(*) FROM learning_path_courses WHERE learning_path_id = lp.id) as course_count,
              (SELECT COUNT(*) FROM user_learning_paths WHERE path_id = lp.id) as student_count,
              (SELECT GROUP_CONCAT(DISTINCT interest_name SEPARATOR ', ') FROM onboarding_interests WHERE learning_path_id = lp.id AND is_active = 1) as mapped_interests,
              (SELECT goal_name FROM onboarding_interests WHERE learning_path_id = lp.id LIMIT 1) as mapped_goal
              FROM learning_paths lp 
              ORDER BY lp.created_at DESC";
$paths_res = $conn->query($paths_sql);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Manage Roadmaps — Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">

    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: #f7f8fa;
            color: #0f1117;
        }

        /* ── Page Shell ── */
        .rm-page {
            max-width: 1280px;
            margin: 0 auto;
            padding: 40px 32px 80px;
        }

        /* ── Toast Notifications ── */
        .rm-toast {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 20px;
            border-radius: 12px;
            font-size: 14px;
            font-weight: 500;
            margin-bottom: 28px;
            border: 1px solid;
        }
        .rm-toast.success { background: #f0fdf4; border-color: #bbf7d0; color: #15803d; }
        .rm-toast.deleted { background: #fef2f2; border-color: #fecaca; color: #dc2626; }
        .rm-toast-icon { width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 11px; flex-shrink: 0; }
        .rm-toast.success .rm-toast-icon { background: #22c55e; color: #fff; }
        .rm-toast.deleted .rm-toast-icon { background: #ef4444; color: #fff; }

        /* ── Page Header ── */
        .rm-header {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 36px;
            flex-wrap: wrap;
        }
        .rm-header-eyebrow {
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #6b7280;
            margin-bottom: 6px;
        }
        .rm-header-title {
            font-size: 28px;
            font-weight: 700;
            color: #0f1117;
            letter-spacing: -0.5px;
            line-height: 1.2;
        }
        .rm-header-subtitle {
            font-size: 14px;
            color: #6b7280;
            margin-top: 4px;
            font-weight: 400;
        }
        .rm-btn-primary {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #111827;
            color: #fff;
            font-size: 14px;
            font-weight: 600;
            padding: 11px 20px;
            border-radius: 10px;
            text-decoration: none;
            transition: background 0.15s, transform 0.1s;
            white-space: nowrap;
            border: none;
            cursor: pointer;
        }
        .rm-btn-primary:hover { background: #1f2937; transform: translateY(-1px); color: #fff; }
        .rm-btn-primary svg { width: 16px; height: 16px; }

        /* ── Divider ── */
        .rm-divider {
            height: 1px;
            background: #e5e7eb;
            margin: 0 0 32px;
        }

        /* ── Enrollment Rules Panel ── */
        .rm-enrollment-panel {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            padding: 28px 32px;
            margin-bottom: 40px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 24px;
            flex-wrap: wrap;
        }
        .rm-enrollment-left {
            display: flex;
            align-items: flex-start;
            gap: 18px;
            flex: 1;
            min-width: 240px;
        }
        .rm-enrollment-icon {
            width: 44px;
            height: 44px;
            background: #f3f4f6;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .rm-enrollment-icon svg { width: 20px; height: 20px; color: #374151; }
        .rm-enrollment-title {
            font-size: 15px;
            font-weight: 600;
            color: #111827;
            margin-bottom: 5px;
        }
        .rm-enrollment-desc {
            font-size: 13px;
            color: #6b7280;
            line-height: 1.6;
            max-width: 480px;
        }
        .rm-enrollment-desc strong { color: #111827; font-weight: 600; }

        /* Toggle Control */
        .rm-toggle-control {
            display: flex;
            align-items: center;
            gap: 16px;
            background: #f9fafb;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            padding: 14px 20px;
            flex-shrink: 0;
        }
        .rm-toggle-labels { text-align: right; }
        .rm-toggle-mode-label {
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.07em;
            text-transform: uppercase;
            color: #9ca3af;
            line-height: 1;
            margin-bottom: 3px;
        }
        .rm-toggle-status {
            font-size: 13px;
            font-weight: 700;
            line-height: 1;
        }
        .rm-toggle-status.active { color: #16a34a; }
        .rm-toggle-status.strict { color: #111827; }

        /* The Toggle Switch */
        .toggle-wrap { position: relative; display: inline-flex; align-items: center; }
        .toggle-wrap input[type="checkbox"] { opacity: 0; width: 0; height: 0; position: absolute; }
        .toggle-track {
            position: relative;
            width: 48px;
            height: 26px;
            background: #d1d5db;
            border-radius: 13px;
            cursor: pointer;
            transition: background 0.2s;
        }
        .toggle-track::after {
            content: '';
            position: absolute;
            top: 3px;
            left: 3px;
            width: 20px;
            height: 20px;
            background: #fff;
            border-radius: 50%;
            transition: transform 0.2s;
            box-shadow: 0 1px 3px rgba(0,0,0,0.15);
        }
        input:checked ~ .toggle-track { background: #22c55e; }
        input:checked ~ .toggle-track::after { transform: translateX(22px); }

        /* ── Section Header ── */
        .rm-section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 20px;
        }
        .rm-section-title {
            font-size: 16px;
            font-weight: 600;
            color: #111827;
        }
        .rm-section-count {
            font-size: 12px;
            font-weight: 600;
            color: #6b7280;
            background: #f3f4f6;
            border-radius: 20px;
            padding: 3px 10px;
        }

        /* ── Path Cards Grid ── */
        .rm-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
            gap: 20px;
        }

        /* ── Individual Path Card ── */
        .rm-card {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            padding: 24px;
            display: flex;
            flex-direction: column;
            gap: 0;
            transition: box-shadow 0.2s, border-color 0.2s, transform 0.2s;
            position: relative;
            overflow: hidden;
        }
        .rm-card:hover {
            box-shadow: 0 8px 24px rgba(0,0,0,0.06);
            border-color: #d1d5db;
            transform: translateY(-2px);
        }

        /* Card top accent stripe */
        .rm-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 3px;
            background: #e5e7eb;
            border-radius: 16px 16px 0 0;
            transition: background 0.2s;
        }
        .rm-card.active::before { background: linear-gradient(90deg, #3b82f6, #6366f1); }
        .rm-card.draft::before { background: #e5e7eb; }

        /* Card header row */
        .rm-card-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 16px;
            margin-top: 8px;
        }
        .rm-card-thumb {
            width: 48px;
            height: 48px;
            border-radius: 10px;
            border: 1px solid #f3f4f6;
            background: #f9fafb;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .rm-card-thumb img { width: 100%; height: 100%; object-fit: cover; }
        .rm-card-thumb svg { width: 22px; height: 22px; color: #9ca3af; }

        .rm-status-badge {
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            padding: 4px 9px;
            border-radius: 6px;
            line-height: 1;
        }
        .rm-status-badge.active { background: #dcfce7; color: #15803d; }
        .rm-status-badge.draft { background: #f3f4f6; color: #6b7280; }

        /* Card body */
        .rm-card-title {
            font-size: 16px;
            font-weight: 600;
            color: #111827;
            line-height: 1.3;
            margin-bottom: 4px;
        }
        .rm-card-goal {
            font-size: 12px;
            font-weight: 500;
            color: #3b82f6;
            margin-bottom: 10px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .rm-card-desc {
            font-size: 13px;
            color: #6b7280;
            line-height: 1.55;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            margin-bottom: 20px;
        }

        /* Stats row */
        .rm-stats-row {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 0;
            border: 1px solid #f3f4f6;
            border-radius: 10px;
            overflow: hidden;
            margin-bottom: 18px;
        }
        .rm-stat {
            padding: 12px 10px;
            text-align: center;
            background: #fafafa;
            border-right: 1px solid #f3f4f6;
        }
        .rm-stat:last-child { border-right: none; }
        .rm-stat-label {
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #9ca3af;
            margin-bottom: 5px;
        }
        .rm-stat-value {
            font-size: 17px;
            font-weight: 700;
            color: #111827;
            letter-spacing: -0.3px;
            line-height: 1;
        }
        .rm-stat-icon {
            display: inline-block;
            margin-right: 2px;
            font-size: 13px;
        }
        .rm-stat-unit {
            font-size: 11px;
            font-weight: 500;
            color: #9ca3af;
        }

        /* Progress bar (for completion rate) */
        .rm-progress-bar {
            width: 100%;
            height: 3px;
            background: #f3f4f6;
            border-radius: 2px;
            margin-top: 5px;
            overflow: hidden;
        }
        .rm-progress-fill {
            height: 100%;
            border-radius: 2px;
            background: #f59e0b;
            transition: width 0.4s;
        }

        /* Card actions */
        .rm-card-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .rm-btn-edit {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            background: #f9fafb;
            color: #374151;
            font-size: 13px;
            font-weight: 600;
            padding: 10px 16px;
            border-radius: 8px;
            text-decoration: none;
            border: 1px solid #e5e7eb;
            transition: background 0.15s, color 0.15s, border-color 0.15s;
        }
        .rm-btn-edit:hover {
            background: #eff6ff;
            color: #2563eb;
            border-color: #bfdbfe;
        }
        .rm-btn-edit svg { width: 14px; height: 14px; }
        .rm-btn-delete {
            width: 38px;
            height: 38px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #fef2f2;
            color: #ef4444;
            border-radius: 8px;
            border: 1px solid #fecaca;
            text-decoration: none;
            transition: background 0.15s, color 0.15s;
            flex-shrink: 0;
        }
        .rm-btn-delete:hover { background: #ef4444; color: #fff; border-color: #ef4444; }
        .rm-btn-delete svg { width: 15px; height: 15px; }

        /* ── Empty State ── */
        .rm-empty {
            grid-column: 1 / -1;
            background: #fff;
            border: 1.5px dashed #e5e7eb;
            border-radius: 16px;
            padding: 72px 32px;
            text-align: center;
        }
        .rm-empty-icon {
            width: 64px;
            height: 64px;
            background: #f3f4f6;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px;
        }
        .rm-empty-icon svg { width: 28px; height: 28px; color: #9ca3af; }
        .rm-empty-title {
            font-size: 18px;
            font-weight: 600;
            color: #111827;
            margin-bottom: 8px;
        }
        .rm-empty-desc {
            font-size: 14px;
            color: #6b7280;
            max-width: 360px;
            margin: 0 auto 24px;
            line-height: 1.6;
        }

        /* ── Night Mode ── */
        html.night-mode body { background: #0c0d10 !important; color: #f3f4f6 !important; }
        html.night-mode .main_content { background: #0c0d10 !important; }
        html.night-mode .rm-header-title,
        html.night-mode .rm-card-title,
        html.night-mode .rm-enrollment-title,
        html.night-mode .rm-section-title,
        html.night-mode .rm-empty-title,
        html.night-mode .rm-stat-value { color: #f3f4f6 !important; }
        html.night-mode .rm-enrollment-panel,
        html.night-mode .rm-card,
        html.night-mode .rm-empty { background: #13151a !important; border-color: #1e2028 !important; }
        html.night-mode .rm-card:hover { border-color: #2a2d38 !important; box-shadow: 0 8px 24px rgba(0,0,0,0.3) !important; }
        html.night-mode .rm-toggle-control { background: #1a1c22 !important; border-color: #1e2028 !important; }
        html.night-mode .rm-stats-row { border-color: #1e2028 !important; }
        html.night-mode .rm-stat { background: #1a1c22 !important; border-color: #1e2028 !important; }
        html.night-mode .rm-btn-edit { background: #1a1c22 !important; color: #d1d5db !important; border-color: #1e2028 !important; }
        html.night-mode .rm-btn-edit:hover { background: #1e2a3a !important; color: #60a5fa !important; border-color: #1d4ed8 !important; }
        html.night-mode .rm-btn-delete { background: rgba(239,68,68,0.1) !important; border-color: rgba(239,68,68,0.2) !important; }
        html.night-mode .rm-enrollment-icon { background: #1e2028 !important; }
        html.night-mode .rm-enrollment-icon svg,
        html.night-mode .rm-btn-edit svg { color: #9ca3af; }
        html.night-mode .rm-divider { background: #1e2028 !important; }
        html.night-mode .rm-section-count { background: #1e2028 !important; color: #9ca3af !important; }
        html.night-mode .rm-progress-bar { background: #1e2028 !important; }
        html.night-mode .rm-card::before { opacity: 0.7; }
        html.night-mode .rm-empty { border-color: #1e2028 !important; }
        html.night-mode .rm-empty-icon { background: #1e2028 !important; }
        html.night-mode .toggle-status.strict { color: #f3f4f6 !important; }
        html.night-mode .rm-toggle-mode-label { color: #6b7280 !important; }
        html.night-mode .rm-card-desc,
        html.night-mode .rm-stat-label,
        html.night-mode .rm-enrollment-desc,
        html.night-mode .rm-header-subtitle,
        html.night-mode .rm-header-eyebrow,
        html.night-mode .rm-stat-unit,
        html.night-mode .rm-empty-desc { color: #6b7280 !important; }

        /* Responsive */
        @media (max-width: 640px) {
            .rm-page { padding: 24px 16px 60px; }
            .rm-header-title { font-size: 22px; }
            .rm-enrollment-panel { padding: 22px 20px; }
            .rm-grid { grid-template-columns: 1fr; }
        }
    </style>

    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
</head>

<body>
<div id="wrapper" class="is-verticle admin-panel">

    <?php include 'includes/header.php'; ?>

    <div class="main_content">
        <div class="rm-page">

            <?php if ($message === 'success'): ?>
            <div class="rm-toast success">
                <div class="rm-toast-icon">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 8l3.5 3.5L13 5"/></svg>
                </div>
                Enrollment rules updated successfully.
            </div>
            <?php elseif ($message === 'deleted'): ?>
            <div class="rm-toast deleted">
                <div class="rm-toast-icon">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                </div>
                Roadmap deleted permanently.
            </div>
            <?php endif; ?>

            <!-- Page Header -->
            <div class="rm-header">
                <div>
                    <div class="rm-header-eyebrow">Admin Panel</div>
                    <h1 class="rm-header-title">Manage Roadmaps</h1>
                    <p class="rm-header-subtitle">Configure enrollment rules and manage all learning paths.</p>
                </div>
                <a href="edit-path.php" class="rm-btn-primary">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M8 2v12M2 8h12"/></svg>
                    Create roadmap
                </a>
            </div>

            <div class="rm-divider"></div>

            <!-- Enrollment Rules Panel -->
            <div class="rm-enrollment-panel">
                <div class="rm-enrollment-left">
                    <div class="rm-enrollment-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                            <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2z"/>
                            <path d="M12 6v6l4 2"/>
                        </svg>
                    </div>
                    <div>
                        <div class="rm-enrollment-title">Global enrollment rules</div>
                        <p class="rm-enrollment-desc">
                            When <strong>strict mode</strong> is on, students can only follow one active path at a time —
                            switching paths automatically pauses the previous one. Turn it off to allow multi-path enrollment.
                        </p>
                    </div>
                </div>

                <form method="POST">
                    <input type="hidden" name="update_enrollment_rules" value="1">
                    <div class="rm-toggle-control">
                        <div class="rm-toggle-labels">
                            <div class="rm-toggle-mode-label">Multi-path</div>
                            <div class="rm-toggle-status <?php echo ($allow_multiple_paths == '1') ? 'active' : 'strict'; ?>">
                                <?php echo ($allow_multiple_paths == '1') ? 'Allowed' : 'Strict mode'; ?>
                            </div>
                        </div>
                        <label class="toggle-wrap" title="Toggle multi-path enrollment">
                            <input type="checkbox" name="allow_multiple_paths" value="1"
                                onchange="this.form.submit()"
                                <?php echo ($allow_multiple_paths == '1') ? 'checked' : ''; ?>>
                            <span class="toggle-track"></span>
                        </label>
                    </div>
                </form>
            </div>

            <!-- Section title -->
            <div class="rm-section-header">
                <div class="rm-section-title">All roadmaps</div>
                <?php if ($paths_res): ?>
                <span class="rm-section-count"><?php echo $paths_res->num_rows; ?> total</span>
                <?php endif; ?>
            </div>

            <!-- Paths Grid -->
            <div class="rm-grid">

                <?php
                if ($paths_res && $paths_res->num_rows > 0):
                    while ($path = $paths_res->fetch_assoc()):
                        $is_active = ($path['is_active'] == 1);
                        $status_class = $is_active ? 'active' : 'draft';
                        $status_txt   = $is_active ? 'Active' : 'Draft';
                        $thumbnail    = !empty($path['thumbnail']) ? "../" . $path['thumbnail'] : null;

                        // Smart completion rate
                        $pid           = $path['id'];
                        $student_count = $path['student_count'];
                        $completed_students = 0;

                        $req_course_count = $conn->query("SELECT COUNT(*) FROM learning_path_courses WHERE learning_path_id = $pid AND (is_required = 1 OR is_required IS NULL)")->fetch_row()[0];

                        if ($student_count > 0 && $req_course_count > 0) {
                            $comp_sql = "SELECT c.user_id 
                                         FROM certificates c
                                         JOIN user_learning_paths ulp ON c.user_id = ulp.user_id
                                         JOIN learning_path_courses lpc ON c.course_id = lpc.course_id
                                         WHERE ulp.path_id = $pid AND lpc.learning_path_id = $pid AND (lpc.is_required = 1 OR lpc.is_required IS NULL)
                                         GROUP BY c.user_id 
                                         HAVING COUNT(DISTINCT c.course_id) >= $req_course_count";
                            $comp_res = $conn->query($comp_sql);
                            $completed_students = $comp_res ? $comp_res->num_rows : 0;
                        }

                        $completion_rate = ($student_count > 0) ? round(($completed_students / $student_count) * 100) : 0;
                ?>
                <div class="rm-card <?php echo $status_class; ?>">

                    <!-- Card header -->
                    <div class="rm-card-header">
                        <div class="rm-card-thumb">
                            <?php if ($thumbnail): ?>
                                <img src="<?php echo htmlspecialchars($thumbnail); ?>" alt="">
                            <?php else: ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                                    <path d="M9 20H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v5"/>
                                    <path d="M16 19l2 2 4-4"/>
                                </svg>
                            <?php endif; ?>
                        </div>
                        <span class="rm-status-badge <?php echo $status_class; ?>"><?php echo $status_txt; ?></span>
                    </div>

                    <!-- Title + desc -->
                    <div class="rm-card-title"><?php echo htmlspecialchars($path['title']); ?></div>
                    <div class="rm-card-goal">
                        <?php 
                            if (!empty($path['mapped_interests'])) {
                                echo '<span title="Mapped Specialization">' . htmlspecialchars($path['mapped_interests']) . '</span>';
                            } elseif (!empty($path['mapped_goal'])) {
                                echo htmlspecialchars($path['mapped_goal']);
                            } elseif (!empty($path['goal_type'])) {
                                echo htmlspecialchars($path['goal_type']);
                            } else {
                                echo '<span style="color:#9ca3af;font-style:italic;">No mapped interest</span>';
                            }
                        ?>
                    </div>
                    <p class="rm-card-desc"><?php echo htmlspecialchars($path['description']); ?></p>

                    <!-- Stats -->
                    <div class="rm-stats-row">
                        <div class="rm-stat">
                            <div class="rm-stat-label">Courses</div>
                            <div class="rm-stat-value"><?php echo $path['course_count']; ?></div>
                        </div>
                        <div class="rm-stat">
                            <div class="rm-stat-label">Learners</div>
                            <div class="rm-stat-value"><?php echo number_format($student_count); ?></div>
                        </div>
                        <div class="rm-stat">
                            <div class="rm-stat-label">Completion</div>
                            <div class="rm-stat-value">
                                <?php echo $completion_rate; ?><span class="rm-stat-unit">%</span>
                            </div>
                            <div class="rm-progress-bar">
                                <div class="rm-progress-fill" style="width: <?php echo $completion_rate; ?>%"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Actions -->
                    <div class="rm-card-actions">
                        <a href="edit-path.php?id=<?php echo $path['id']; ?>" class="rm-btn-edit">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M11 2l3 3-9 9H2v-3L11 2z"/>
                            </svg>
                            Edit roadmap
                        </a>
                        <a href="?delete_id=<?php echo $path['id']; ?>"
                           onclick="return confirm('Permanently delete this roadmap and remove all enrolled students?')"
                           class="rm-btn-delete"
                           title="Delete roadmap">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M2 4h12M5 4V2h6v2M6 7v5M10 7v5M3 4l1 9a1 1 0 001 1h6a1 1 0 001-1l1-9"/>
                            </svg>
                        </a>
                    </div>

                </div>
                <?php
                    endwhile;
                else:
                ?>
                <!-- Empty state -->
                <div class="rm-empty">
                    <div class="rm-empty-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                            <path d="M9 20H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v5"/>
                            <path d="M16 19l2 2 4-4"/>
                        </svg>
                    </div>
                    <div class="rm-empty-title">No roadmaps yet</div>
                    <p class="rm-empty-desc">Build structured learning paths for your students. Each roadmap groups courses toward a clear goal.</p>
                    <a href="edit-path.php" class="rm-btn-primary" style="display: inline-flex;">
                        <svg style="width:16px;height:16px" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M8 2v12M2 8h12"/></svg>
                        Create first roadmap
                    </a>
                </div>
                <?php endif; ?>

            </div>
        </div>

        <?php include 'includes/footer_content.php'; ?>
    </div>

    <?php include 'includes/sidebar.php'; ?>
</div>

<?php include 'includes/footer.php'; ?>
<script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>