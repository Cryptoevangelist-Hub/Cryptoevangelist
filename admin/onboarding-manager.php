<?php
// 1. ERROR REPORTING & ENVIRONMENT
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

// 2. DATABASE & ACCESS CONTROL
require_once '../db.php';
require_once 'includes/security.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

// ============================================================
// 3. AUTO-MIGRATION & SCHEMA SHIELD
// ============================================================
// Ensure onboarding_goals table exists
$conn->query("CREATE TABLE IF NOT EXISTS onboarding_goals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    sort_order INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// If onboarding_goals is empty, auto-migrate from system_settings
$goals_count = (int)($conn->query("SELECT COUNT(*) FROM onboarding_goals")->fetch_row()[0] ?? 0);
if ($goals_count === 0) {
    $legacy_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'available_user_goals'");
    if ($legacy_res && $legacy_res->num_rows > 0) {
        $legacy_goals = json_decode($legacy_res->fetch_assoc()['setting_value'] ?? '[]', true);
        if (is_array($legacy_goals)) {
            $pos = 1;
            foreach ($legacy_goals as $lg) {
                $lg_clean = $conn->real_escape_string(trim($lg));
                if (!empty($lg_clean)) {
                    $conn->query("INSERT INTO onboarding_goals (name, is_active, sort_order) VALUES ('$lg_clean', 1, $pos)");
                    $pos++;
                }
            }
        }
    }
}

// Ensure onboarding_interests has is_active and sort_order columns
$col_check = $conn->query("SHOW COLUMNS FROM onboarding_interests LIKE 'is_active'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE onboarding_interests ADD COLUMN is_active TINYINT(1) DEFAULT 1");
}
$col_check2 = $conn->query("SHOW COLUMNS FROM onboarding_interests LIKE 'sort_order'");
if ($col_check2 && $col_check2->num_rows == 0) {
    $conn->query("ALTER TABLE onboarding_interests ADD COLUMN sort_order INT DEFAULT 0");
}

// ============================================================
// 4. AJAX HANDLERS (Reordering & Instant Status Toggles)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $action = $_POST['ajax_action'];

    // A. Reorder Rules
    if ($action === 'save_rules_order') {
        $items = json_decode($_POST['order_data'] ?? '[]', true);
        if (is_array($items)) {
            foreach ($items as $item) {
                $id = (int)($item['id'] ?? 0);
                $pos = (int)($item['pos'] ?? 0);
                if ($id > 0) {
                    $conn->query("UPDATE onboarding_interests SET sort_order = $pos WHERE id = $id");
                }
            }
            echo json_encode(['status' => 'success']);
            exit;
        }
    }

    // B. Reorder Goals
    if ($action === 'save_goals_order') {
        $items = json_decode($_POST['order_data'] ?? '[]', true);
        if (is_array($items)) {
            foreach ($items as $item) {
                $id = (int)($item['id'] ?? 0);
                $pos = (int)($item['pos'] ?? 0);
                if ($id > 0) {
                    $conn->query("UPDATE onboarding_goals SET sort_order = $pos WHERE id = $id");
                }
            }
            echo json_encode(['status' => 'success']);
            exit;
        }
    }

    // C. Toggle Rule Status (Active / Inactive)
    if ($action === 'toggle_rule_status') {
        $id = (int)($_POST['rule_id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        if ($id > 0) {
            $conn->query("UPDATE onboarding_interests SET is_active = $status WHERE id = $id");
            echo json_encode(['status' => 'success', 'new_status' => $status]);
            exit;
        }
    }

    // D. Toggle Goal Status (Active / Inactive)
    if ($action === 'toggle_goal_status') {
        $id = (int)($_POST['goal_id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);
        if ($id > 0) {
            $conn->query("UPDATE onboarding_goals SET is_active = $status WHERE id = $id");
            // Sync legacy system_settings backup
            sync_legacy_goals($conn);
            echo json_encode(['status' => 'success', 'new_status' => $status]);
            exit;
        }
    }

    echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
    exit;
}

// Helper to keep legacy system_settings synced with active goals
function sync_legacy_goals($conn) {
    $active_goals = [];
    $res = $conn->query("SELECT name FROM onboarding_goals WHERE is_active = 1 ORDER BY sort_order ASC");
    if ($res) {
        while ($r = $res->fetch_assoc()) $active_goals[] = $r['name'];
        $json = $conn->real_escape_string(json_encode(array_values($active_goals)));
        $conn->query("UPDATE system_settings SET setting_value = '$json' WHERE setting_key = 'available_user_goals'");
    }
}

// ============================================================
// 5. POST ACTION HANDLERS (Create, Edit, Delete)
// ============================================================
$message = "";
$msg_type = "info";

// 1. ADD NEW GOAL
if (isset($_POST['add_goal'])) {
    $goal_name = trim($_POST['goal_name'] ?? '');
    if (!empty($goal_name)) {
        $safe_name = $conn->real_escape_string($goal_name);
        // Validation: Prevent duplicate goal names
        $check = $conn->query("SELECT id FROM onboarding_goals WHERE name = '$safe_name'");
        if ($check && $check->num_rows > 0) {
            $message = "A goal with this name already exists.";
            $msg_type = "warning";
        } else {
            $max_order = (int)($conn->query("SELECT MAX(sort_order) FROM onboarding_goals")->fetch_row()[0] ?? 0);
            $next_pos = $max_order + 1;
            $conn->query("INSERT INTO onboarding_goals (name, is_active, sort_order) VALUES ('$safe_name', 1, $next_pos)");
            sync_legacy_goals($conn);
            header("Location: onboarding-manager.php?msg=goal_added"); exit;
        }
    }
}

// 2. EDIT GOAL
if (isset($_POST['edit_goal'])) {
    $goal_id = (int)($_POST['goal_id'] ?? 0);
    $new_name = trim($_POST['edit_goal_name'] ?? '');
    $is_active = isset($_POST['is_active']) ? 1 : 0;

    if ($goal_id > 0 && !empty($new_name)) {
        $safe_name = $conn->real_escape_string($new_name);
        
        // Fetch old name to update matching rules
        $old_goal = $conn->query("SELECT name FROM onboarding_goals WHERE id = $goal_id")->fetch_assoc()['name'] ?? '';
        
        // Check duplicate
        $dup_check = $conn->query("SELECT id FROM onboarding_goals WHERE name = '$safe_name' AND id != $goal_id");
        if ($dup_check && $dup_check->num_rows > 0) {
            $message = "Another goal is already using this name.";
            $msg_type = "warning";
        } else {
            $conn->query("UPDATE onboarding_goals SET name = '$safe_name', is_active = $is_active WHERE id = $goal_id");
            
            // Cascade update to mapped interests so rules stay linked
            if (!empty($old_goal) && $old_goal !== $safe_name) {
                $old_safe = $conn->real_escape_string($old_goal);
                $conn->query("UPDATE onboarding_interests SET goal_name = '$safe_name' WHERE goal_name = '$old_safe'");
            }
            sync_legacy_goals($conn);
            header("Location: onboarding-manager.php?msg=goal_updated"); exit;
        }
    }
}

// 3. DELETE GOAL
if (isset($_GET['delete_goal'])) {
    $goal_id = (int)$_GET['delete_goal'];
    $g_res = $conn->query("SELECT name FROM onboarding_goals WHERE id = $goal_id");
    if ($g_res && $g_res->num_rows > 0) {
        $g_name = $conn->real_escape_string($g_res->fetch_assoc()['name']);
        $conn->query("DELETE FROM onboarding_goals WHERE id = $goal_id");
        // Option: delete or leave orphan rules (we delete to prevent ghost records)
        $conn->query("DELETE FROM onboarding_interests WHERE goal_name = '$g_name'");
        sync_legacy_goals($conn);
        header("Location: onboarding-manager.php?msg=goal_deleted"); exit;
    }
}

// 4. ADD NEW RULE (With Strict Duplicate & Path Validation)
if (isset($_POST['add_rule'])) {
    $goal_name = $conn->real_escape_string($_POST['goal_name'] ?? '');
    $interest_name = $conn->real_escape_string(trim($_POST['interest_name'] ?? ''));
    $path_id = (int)($_POST['path_id'] ?? 0);

    if (!empty($goal_name) && !empty($interest_name) && $path_id > 0) {
        
        // Validation 1: Ensure learning path is published (is_active = 1)
        $path_valid = $conn->query("SELECT id FROM learning_paths WHERE id = $path_id AND is_active = 1");
        if (!$path_valid || $path_valid->num_rows == 0) {
            $message = "Invalid roadmap: Only active/published learning paths can be assigned.";
            $msg_type = "danger";
        } else {
            // Validation 2: Prevent duplicate interest under the same goal
            $dup_rule = $conn->query("SELECT id FROM onboarding_interests WHERE goal_name = '$goal_name' AND interest_name = '$interest_name'");
            if ($dup_rule && $dup_rule->num_rows > 0) {
                $message = "This interest already exists under the selected goal. Edit the existing rule instead.";
                $msg_type = "warning";
            } else {
                $max_order = (int)($conn->query("SELECT MAX(sort_order) FROM onboarding_interests WHERE goal_name = '$goal_name'")->fetch_row()[0] ?? 0);
                $next_order = $max_order + 1;
                $conn->query("INSERT INTO onboarding_interests (goal_name, interest_name, learning_path_id, sort_order, is_active) 
                              VALUES ('$goal_name', '$interest_name', $path_id, $next_order, 1)");
                header("Location: onboarding-manager.php?selected_goal=" . urlencode($goal_name) . "&msg=rule_added"); exit;
            }
        }
    }
}

// 5. EDIT RULE (Without Deleting & Recreating)
if (isset($_POST['update_rule'])) {
    $rule_id = (int)($_POST['edit_rule_id'] ?? 0);
    $goal_name = $conn->real_escape_string($_POST['edit_goal_name'] ?? '');
    $interest_name = $conn->real_escape_string(trim($_POST['edit_interest_name'] ?? ''));
    $path_id = (int)($_POST['edit_path_id'] ?? 0);
    $is_active = isset($_POST['edit_is_active']) ? 1 : 0;

    if ($rule_id > 0 && !empty($goal_name) && !empty($interest_name) && $path_id > 0) {
        // Validation 1: Verify path active
        $path_valid = $conn->query("SELECT id FROM learning_paths WHERE id = $path_id AND is_active = 1");
        if (!$path_valid || $path_valid->num_rows == 0) {
            $message = "Cannot assign: The selected learning path is not active or does not exist.";
            $msg_type = "danger";
        } else {
            // Validation 2: Duplicate check excluding current ID
            $dup = $conn->query("SELECT id FROM onboarding_interests WHERE goal_name = '$goal_name' AND interest_name = '$interest_name' AND id != $rule_id");
            if ($dup && $dup->num_rows > 0) {
                $message = "Another rule is already using this interest name under this goal.";
                $msg_type = "warning";
            } else {
                $conn->query("UPDATE onboarding_interests SET 
                    goal_name = '$goal_name', 
                    interest_name = '$interest_name', 
                    learning_path_id = $path_id, 
                    is_active = $is_active 
                    WHERE id = $rule_id");
                header("Location: onboarding-manager.php?selected_goal=" . urlencode($goal_name) . "&msg=rule_updated"); exit;
            }
        }
    }
}

// 6. DELETE RULE
if (isset($_GET['delete_rule'])) {
    $rid = (int)$_GET['delete_rule'];
    $redirect_goal = $_GET['current_goal'] ?? '';
    $conn->query("DELETE FROM onboarding_interests WHERE id = $rid");
    $target = "onboarding-manager.php?msg=rule_deleted" . (!empty($redirect_goal) ? "&selected_goal=" . urlencode($redirect_goal) : "");
    header("Location: $target"); exit;
}

// 7. Flash Toast Messages
if (isset($_GET['msg'])) {
    $m = $_GET['msg'];
    if ($m === 'goal_added')   { $message = "New goal created successfully."; $msg_type = "success"; }
    if ($m === 'goal_updated') { $message = "Goal updated successfully."; $msg_type = "success"; }
    if ($m === 'goal_deleted') { $message = "Goal and its mapped rules removed."; $msg_type = "info"; }
    if ($m === 'rule_added')   { $message = "New matchmaker rule created and mapped to sequence."; $msg_type = "success"; }
    if ($m === 'rule_updated') { $message = "Rule updated successfully without resetting student progress."; $msg_type = "success"; }
    if ($m === 'rule_deleted') { $message = "Matchmaker rule permanently deleted."; $msg_type = "warning"; }
}

// ============================================================
// 6. DATA GATHERING & ACTIVE FILTER CONTEXT
// ============================================================
$selected_goal = $_GET['selected_goal'] ?? 'all';
$search_query  = trim($_GET['search'] ?? '');
$filter_status = $_GET['status_filter'] ?? 'all';
$filter_path   = (int)($_GET['path_filter'] ?? 0);

// Fetch Goals from database
$goals_res = $conn->query("SELECT * FROM onboarding_goals ORDER BY sort_order ASC, id ASC");
$all_goals = [];
while ($g = $goals_res->fetch_assoc()) $all_goals[] = $g;

// Fetch Published Learning Paths for dropdowns
$active_paths = $conn->query("SELECT id, title, level, estimated_duration FROM learning_paths WHERE is_active = 1 ORDER BY title ASC");
$paths_catalog = [];
while ($p = $active_paths->fetch_assoc()) $paths_catalog[] = $p;

// Rule counts per goal
$goal_rule_counts = [];
$active_interest_counts = [];
$gc_res = $conn->query("
    SELECT goal_name, 
           COUNT(*) as total_rules, 
           SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_rules 
    FROM onboarding_interests 
    GROUP BY goal_name
");
if ($gc_res) {
    while ($gc = $gc_res->fetch_assoc()) {
        $goal_rule_counts[$gc['goal_name']] = (int)$gc['total_rules'];
        $active_interest_counts[$gc['goal_name']] = (int)$gc['active_rules'];
    }
}

// Build Rules Query based on filters
$where_clauses = ["1=1"];

if ($selected_goal !== 'all' && !empty($selected_goal)) {
    $where_clauses[] = "oi.goal_name = '" . $conn->real_escape_string($selected_goal) . "'";
}
if (!empty($search_query)) {
    $sq = $conn->real_escape_string($search_query);
    $where_clauses[] = "(oi.interest_name LIKE '%$sq%' OR oi.goal_name LIKE '%$sq%' OR lp.title LIKE '%$sq%')";
}
if ($filter_status === 'active') {
    $where_clauses[] = "oi.is_active = 1";
} elseif ($filter_status === 'disabled') {
    $where_clauses[] = "oi.is_active = 0";
}
if ($filter_path > 0) {
    $where_clauses[] = "oi.learning_path_id = $filter_path";
}

$where_sql = implode(' AND ', $where_clauses);
$rules_sql = "
    SELECT oi.*, lp.title as path_name, lp.is_active as path_live, lp.level as path_level 
    FROM onboarding_interests oi 
    LEFT JOIN learning_paths lp ON oi.learning_path_id = lp.id 
    WHERE $where_sql 
    ORDER BY oi.sort_order ASC, oi.id ASC
";
$rules_res = $conn->query($rules_sql);
$filtered_rules = [];
if ($rules_res) {
    while ($r = $rules_res->fetch_assoc()) $filtered_rules[] = $r;
}

// Fetch preview items for the currently selected goal
$preview_interests = [];
if ($selected_goal !== 'all' && !empty($selected_goal)) {
    $p_goal = $conn->real_escape_string($selected_goal);
    $p_res = $conn->query("
        SELECT oi.*, lp.title as path_name, lp.is_active as path_live 
        FROM onboarding_interests oi 
        JOIN learning_paths lp ON oi.learning_path_id = lp.id 
        WHERE oi.goal_name = '$p_goal' AND oi.is_active = 1 AND lp.is_active = 1 
        ORDER BY oi.sort_order ASC
    ");
    if ($p_res) {
        while ($pr = $p_res->fetch_assoc()) $preview_interests[] = $pr;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Onboarding Matchmaker Console — Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- SortableJS for Drag-and-Drop Reordering -->
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.14.0/Sortable.min.js"></script>

    <style>
        /* ============================================================
           ONBOARDING MANAGER — scoped styles (prefix: om-)
           Self-contained: does not rely on Tailwind arbitrary values.
        ============================================================ */
        body { background-color: #f4f6fa; font-family: 'Inter', -apple-system, sans-serif; color: #0f172a; }

        .om-page {
            --om-surface: #ffffff;
            --om-surface-2: #f8fafc;
            --om-border: #e4e8ef;
            --om-text: #0f172a;
            --om-muted: #64748b;
            --om-faint: #94a3b8;
            --om-accent: #4f46e5;
            --om-accent-soft: #eef2ff;
            --om-ok: #10b981;
            --om-danger: #ef4444;
            --om-radius: 14px;
            font-family: 'Inter', -apple-system, sans-serif;
            color: var(--om-text);
            width: 100%;
            max-width: 1320px;
            margin: 0 auto;
            padding: 24px 24px 40px;
            box-sizing: border-box;
        }
        .om-page *, .om-page *::before, .om-page *::after { box-sizing: border-box; }
        .om-page ion-icon { flex-shrink: 0; }

        /* ---------- Page header ---------- */
        .om-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
        .om-head h1 { font-size: 24px; line-height: 1.2; font-weight: 800; letter-spacing: -0.02em; margin: 0; display: flex; align-items: center; gap: 10px; color: var(--om-text); }
        .om-head h1 ion-icon { color: var(--om-accent); font-size: 26px; }
        .om-head p { margin: 6px 0 0; font-size: 13px; color: var(--om-muted); max-width: 560px; line-height: 1.5; }
        .om-head-actions { display: flex; align-items: center; gap: 10px; }

        .om-saved {
            opacity: 0; transition: opacity .3s;
            font-size: 12px; font-weight: 600; color: #047857;
            background: #d1fae5; border: 1px solid #a7f3d0;
            padding: 6px 12px; border-radius: 999px;
        }

        /* ---------- Buttons & inputs ---------- */
        .om-btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            height: 38px; padding: 0 16px; border-radius: 10px; border: 1px solid transparent;
            font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none;
            transition: background .15s, border-color .15s, color .15s; white-space: nowrap;
        }
        .om-btn--primary { background: var(--om-accent); color: #fff; }
        .om-btn--primary:hover { background: #4338ca; color: #fff; }
        .om-btn--ghost { background: var(--om-surface); color: var(--om-text); border-color: var(--om-border); }
        .om-btn--ghost:hover { border-color: var(--om-accent); color: var(--om-accent); }
        .om-btn--text { background: transparent; color: var(--om-muted); }
        .om-btn--text:hover { background: var(--om-surface-2); color: var(--om-text); }

        .om-field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
        .om-field > label { font-size: 12px; font-weight: 600; color: var(--om-muted); }
        .om-input, .om-select {
            width: 100%; height: 38px; padding: 0 12px;
            border: 1px solid var(--om-border); border-radius: 10px;
            background: var(--om-surface); color: var(--om-text);
            font-size: 13px; font-weight: 500; outline: none; font-family: inherit;
            transition: border-color .15s, box-shadow .15s;
        }
        .om-select { padding-right: 28px; text-overflow: ellipsis; }
        .om-input::placeholder { color: var(--om-faint); }
        .om-input:focus, .om-select:focus { border-color: var(--om-accent); box-shadow: 0 0 0 3px rgba(79,70,229,.15); }

        /* ---------- Alert ---------- */
        .om-alert {
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            padding: 12px 16px; margin-bottom: 20px; border-radius: 12px; border: 1px solid;
            font-size: 13px; font-weight: 600;
        }
        .om-alert > div { display: flex; align-items: center; gap: 8px; }
        .om-alert a { font-size: 12px; font-weight: 700; color: inherit; text-decoration: underline; white-space: nowrap; }
        .om-alert--success { background: #ecfdf5; border-color: #a7f3d0; color: #047857; }
        .om-alert--warning { background: #fffbeb; border-color: #fde68a; color: #b45309; }
        .om-alert--info    { background: #eff6ff; border-color: #bfdbfe; color: #1d4ed8; }
        .om-alert--danger  { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }

        /* ---------- Layout ---------- */
        .om-layout { display: grid; grid-template-columns: 330px minmax(0, 1fr); gap: 24px; align-items: start; }
        .om-side {
            position: sticky; top: 96px; align-self: start;
            max-height: calc(100vh - 116px); overflow-y: auto;
            display: flex; flex-direction: column; gap: 16px;
            scrollbar-width: thin; padding-right: 2px;
        }
        .om-main { display: flex; flex-direction: column; gap: 20px; min-width: 0; }

        .om-card { background: var(--om-surface); border: 1px solid var(--om-border); border-radius: var(--om-radius); box-shadow: 0 1px 2px rgba(15,23,42,.04); }
        .om-card-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 14px 18px; border-bottom: 1px solid var(--om-border); }
        .om-card-title { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 14px; font-weight: 700; color: var(--om-text); }
        .om-card-title ion-icon { color: var(--om-accent); font-size: 17px; }
        .om-card-body { padding: 18px; }
        .om-count { font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 999px; background: var(--om-accent-soft); color: var(--om-accent); white-space: nowrap; }
        .om-count--muted { background: var(--om-surface-2); color: var(--om-muted); border: 1px solid var(--om-border); }

        /* ---------- Goals ---------- */
        .om-add-goal { display: flex; gap: 8px; margin-bottom: 14px; }
        .om-add-goal .om-input { flex: 1; min-width: 0; }
        .om-hint { font-size: 12px; color: var(--om-muted); margin: 14px 2px 8px; }

        .goal-nav-item {
            display: flex; align-items: center; gap: 8px;
            padding: 10px 10px 10px 6px; border-radius: 12px;
            border: 1.5px solid transparent; background: var(--om-surface-2);
            transition: background .15s, border-color .15s; text-decoration: none; color: inherit;
        }
        .goal-nav-item:hover { background: var(--om-surface); border-color: var(--om-border); }
        .goal-nav-item.is-selected { background: var(--om-accent-soft); border-color: var(--om-accent); }
        .goal-nav-item.is-selected .goal-nav-title { color: var(--om-accent); }
        .goal-nav-item--all { padding-left: 12px; justify-content: space-between; }
        .om-all-label { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; min-width: 0; }
        .om-all-label ion-icon { color: var(--om-faint); font-size: 16px; }
        .goal-nav-item.is-selected .om-all-label { color: var(--om-accent); }

        #sortable-goals { display: flex; flex-direction: column; gap: 6px; }
        .goal-link { flex: 1; min-width: 0; text-decoration: none; color: inherit; }
        .goal-nav-title {
            font-size: 13px; font-weight: 600; line-height: 1.35; color: var(--om-text);
            display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; word-break: break-word;
        }
        .goal-nav-title.is-off { text-decoration: line-through; opacity: .5; }
        .goal-meta { font-size: 11px; color: var(--om-muted); margin-top: 2px; display: flex; gap: 6px; }
        .goal-meta .is-empty { color: #d97706; font-weight: 600; }
        .goal-tools { display: flex; align-items: center; gap: 2px; flex-shrink: 0; }
        .om-icon-btn {
            width: 28px; height: 28px; border-radius: 8px; border: 0; background: transparent;
            display: inline-flex; align-items: center; justify-content: center;
            color: var(--om-faint); cursor: pointer; font-size: 16px; text-decoration: none; transition: background .15s, color .15s;
        }
        .om-icon-btn:hover { background: var(--om-surface); color: var(--om-accent); }
        .om-icon-btn--danger:hover { background: #fef2f2; color: var(--om-danger); }
        .goal-tools .toggle-switch { margin-right: 4px; }

        /* ---------- Toggle ---------- */
        .toggle-switch { position: relative; display: inline-block; width: 36px; height: 20px; flex-shrink: 0; }
        .toggle-switch input { opacity: 0; width: 0; height: 0; position: absolute; }
        .toggle-slider { position: absolute; cursor: pointer; inset: 0; background-color: #cbd5e1; transition: .25s; border-radius: 20px; }
        .toggle-slider:before { position: absolute; content: ""; height: 14px; width: 14px; left: 3px; bottom: 3px; background-color: #fff; transition: .25s; border-radius: 50%; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        input:checked + .toggle-slider { background-color: var(--om-ok, #10b981); }
        input:checked + .toggle-slider:before { transform: translateX(16px); }

        /* ---------- Drag ---------- */
        .drag-handle, .drag-handle-goal {
            cursor: grab; color: var(--om-faint); display: inline-flex; align-items: center; justify-content: center;
            width: 22px; height: 28px; border-radius: 6px; transition: color .15s, background .15s; flex-shrink: 0;
        }
        .drag-handle:hover, .drag-handle-goal:hover { color: var(--om-accent); background: var(--om-accent-soft); }
        .drag-handle:active, .drag-handle-goal:active { cursor: grabbing; }
        .drag-handle ion-icon, .drag-handle-goal ion-icon { font-size: 18px; }
        .sortable-ghost { opacity: .35; background: var(--om-accent-soft) !important; outline: 2px dashed var(--om-accent); outline-offset: -2px; }

        .order-pill {
            display: inline-flex; align-items: center; justify-content: center;
            min-width: 24px; height: 24px; padding: 0 6px; border-radius: 999px;
            background: var(--om-surface-2); border: 1px solid var(--om-border); color: var(--om-muted);
            font-size: 11px; font-weight: 700;
        }

        /* ---------- Builder ---------- */
        .om-builder { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; align-items: end; }
        .om-builder-foot { grid-column: 1 / -1; display: flex; justify-content: flex-end; }

        /* ---------- Toolbar ---------- */
        .om-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 14px 18px; border-bottom: 1px solid var(--om-border); background: var(--om-surface-2); border-radius: var(--om-radius) var(--om-radius) 0 0; }
        .om-search { position: relative; flex: 1 1 220px; min-width: 180px; }
        .om-search ion-icon { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: var(--om-faint); font-size: 16px; pointer-events: none; }
        .om-search .om-input { padding-left: 36px; }
        .om-toolbar .om-select { width: auto; flex: 0 1 190px; min-width: 130px; }
        .om-reset { font-size: 12px; font-weight: 600; color: var(--om-accent); text-decoration: none; white-space: nowrap; padding: 0 4px; }
        .om-reset:hover { text-decoration: underline; }
        .om-sub-head { padding: 16px 18px 12px; display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap; }
        .om-sub-head h3 { margin: 0; font-size: 16px; font-weight: 700; color: var(--om-text); display: flex; align-items: center; gap: 10px; }
        .om-sub-head p { margin: 0; font-size: 12px; color: var(--om-muted); }
        .om-sub-head p strong { color: var(--om-accent); font-weight: 600; }

        /* ---------- Rules table (CSS grid — never overflows) ---------- */
        .om-row {
            display: grid;
            grid-template-columns: 70px minmax(0, 1.5fr) minmax(0, 1fr) 56px 96px;
            align-items: center; column-gap: 14px; padding: 12px 18px;
        }
        .om-thead { background: var(--om-surface-2); border-top: 1px solid var(--om-border); border-bottom: 1px solid var(--om-border); font-size: 12px; font-weight: 600; color: var(--om-muted); padding-top: 10px; padding-bottom: 10px; }
        .om-thead .c { text-align: center; }
        .om-thead .r { text-align: right; }
        #sortable-rules > .rule-row { border-bottom: 1px solid var(--om-border); background: var(--om-surface); transition: background .15s; }
        #sortable-rules > .rule-row:last-child { border-bottom: 0; }
        #sortable-rules > .rule-row:hover { background: var(--om-surface-2); }
        .rule-row.is-off { opacity: .6; }
        .om-order { display: flex; align-items: center; gap: 6px; }
        .om-rule-main { min-width: 0; }
        .om-rule-title { font-size: 14px; font-weight: 600; color: var(--om-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .om-rule-sub { display: flex; align-items: center; gap: 6px; margin-top: 4px; min-width: 0; }
        .om-chip { display: inline-block; max-width: 100%; font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 6px; background: var(--om-surface-2); border: 1px solid var(--om-border); color: var(--om-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .om-hidden-tag { font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 6px; background: #fffbeb; color: #b45309; border: 1px solid #fde68a; white-space: nowrap; }
        .om-path { display: flex; align-items: center; gap: 8px; min-width: 0; font-size: 13px; font-weight: 600; }
        .om-path span.name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--om-accent); }
        .om-path.is-dead span.name { color: var(--om-danger); text-decoration: line-through; }
        .status-dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; flex-shrink: 0; }
        .status-dot.is-live { background: #22c55e; }
        .status-dot.is-dead { background: #f87171; }
        .om-toggle-cell { display: flex; justify-content: center; }
        .om-actions { display: flex; align-items: center; justify-content: flex-end; gap: 6px; }
        .om-edit-btn { display: inline-flex; align-items: center; gap: 4px; height: 30px; padding: 0 10px; border-radius: 8px; border: 1px solid var(--om-border); background: var(--om-surface); color: var(--om-text); font-size: 12px; font-weight: 600; cursor: pointer; transition: all .15s; }
        .om-edit-btn:hover { background: var(--om-accent); border-color: var(--om-accent); color: #fff; }
        .om-actions .om-icon-btn { width: 30px; height: 30px; border: 1px solid var(--om-border); }
        .om-empty { padding: 56px 20px; text-align: center; color: var(--om-muted); font-size: 13px; }

        /* ---------- Student preview ---------- */
        .om-preview { background: #0f172a; border: 1px solid #1e293b; border-radius: var(--om-radius); color: #fff; padding: 18px; }
        .om-preview-head { display: flex; justify-content: space-between; align-items: center; padding-bottom: 12px; margin-bottom: 12px; border-bottom: 1px solid #1e293b; font-size: 12px; }
        .om-preview-head b { color: #5eead4; display: flex; align-items: center; gap: 6px; font-weight: 600; }
        .om-preview-head span { color: #64748b; }
        .om-preview p { font-size: 12px; line-height: 1.6; color: #94a3b8; margin: 0 0 12px; }
        .om-preview p strong { color: #fff; }
        .preview-opt-card { background: #1e293b; border: 1px solid #334155; border-radius: 10px; padding: 11px 13px; display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
        .preview-opt-card:last-child { margin-bottom: 0; }
        .preview-opt-card .t { font-size: 13px; font-weight: 600; color: #fff; }
        .preview-opt-card .s { font-size: 11px; color: #5eead4; margin-top: 2px; display: flex; align-items: center; gap: 4px; }
        .preview-opt-card .radio { width: 16px; height: 16px; border-radius: 50%; border: 1px solid rgba(45,212,191,.5); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .preview-opt-card .radio i { width: 8px; height: 8px; border-radius: 50%; background: #2dd4bf; display: block; }
        .om-preview-empty { padding: 18px; text-align: center; font-size: 12px; color: #fbbf24; background: rgba(245,158,11,.1); border: 1px solid rgba(245,158,11,.25); border-radius: 10px; }

        /* ---------- Modals ---------- */
        .om-modal.uk-modal-dialog { width: min(480px, calc(100vw - 32px)); border-radius: 16px; overflow: hidden; background: var(--om-surface, #fff); padding: 0; box-shadow: 0 24px 60px rgba(15,23,42,.25); }
        .om-modal-head { padding: 18px 22px; border-bottom: 1px solid #e4e8ef; display: flex; align-items: center; gap: 8px; }
        .om-modal-head h3 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; display: flex; align-items: center; gap: 8px; }
        .om-modal-head h3 ion-icon { color: #4f46e5; }
        .om-modal .uk-modal-close-default { top: 14px; right: 14px; color: #64748b; }
        .om-modal-body { padding: 20px 22px 22px; display: flex; flex-direction: column; gap: 16px; }
        .om-modal .om-field > label { font-size: 12px; font-weight: 600; color: #64748b; }
        .om-switch-row { display: flex; align-items: center; justify-content: space-between; padding: 12px 14px; background: #f8fafc; border: 1px solid #e4e8ef; border-radius: 12px; font-size: 13px; font-weight: 600; color: #0f172a; }
        .om-modal-foot { display: flex; justify-content: flex-end; gap: 8px; padding-top: 4px; }

        /* ---------- Responsive ---------- */
        @media (max-width: 1100px) {
            .om-layout { grid-template-columns: 290px minmax(0, 1fr); gap: 18px; }
            .om-row { grid-template-columns: 62px minmax(0, 1.4fr) minmax(0, 1fr) 50px 90px; column-gap: 10px; padding-left: 14px; padding-right: 14px; }
        }
        @media (max-width: 900px) {
            .om-layout { grid-template-columns: minmax(0, 1fr); }
            .om-side { position: static; max-height: none; overflow: visible; }
        }
        @media (max-width: 640px) {
            .om-page { padding: 16px 12px 32px; }
            .om-thead { display: none; }
            .om-row {
                grid-template-columns: 62px minmax(0, 1fr) auto;
                grid-template-areas: "order main actions" "order path toggle";
                row-gap: 8px;
            }
            .om-row .om-order { grid-area: order; }
            .om-row .om-rule-main { grid-area: main; }
            .om-row .om-path { grid-area: path; }
            .om-row .om-toggle-cell { grid-area: toggle; justify-content: flex-end; }
            .om-row .om-actions { grid-area: actions; }
        }

        /* ---------- Night mode ---------- */
        html.night-mode body { background-color: #080c16 !important; color: #f1f5f9 !important; }
        html.night-mode .om-page {
            --om-surface: #0f1523; --om-surface-2: #131b2e; --om-border: #1e283d;
            --om-text: #f1f5f9; --om-muted: #94a3b8; --om-faint: #64748b;
            --om-accent: #818cf8; --om-accent-soft: #1b2347;
        }
        html.night-mode .om-btn--primary { background: #4f46e5; color: #fff; }
        html.night-mode .om-input, html.night-mode .om-select { background: #080c16; color: #fff; border-color: #27354f; }
        html.night-mode .om-alert--success { background: #052e22; border-color: #065f46; color: #6ee7b7; }
        html.night-mode .om-alert--warning { background: #35260a; border-color: #78350f; color: #fcd34d; }
        html.night-mode .om-alert--info { background: #0c1f45; border-color: #1e3a8a; color: #93c5fd; }
        html.night-mode .om-alert--danger { background: #3a0f12; border-color: #7f1d1d; color: #fca5a5; }
        html.night-mode .om-modal.uk-modal-dialog { background: #0f1523; }
        html.night-mode .om-modal-head { border-color: #1e283d; }
        html.night-mode .om-modal-head h3 { color: #f1f5f9; }
        html.night-mode .om-switch-row { background: #131b2e; border-color: #1e283d; color: #f1f5f9; }
        html.night-mode .om-modal .om-field > label { color: #94a3b8; }
        html.night-mode .om-modal .om-input, html.night-mode .om-modal .om-select { background: #080c16; color: #fff; border-color: #27354f; }
    </style>
</head>

<body>
<div id="wrapper" class="is-verticle admin-panel">
    <?php include 'includes/header.php'; ?>

    <div class="main_content">
        <div class="om-page">

            <!-- ── PAGE HEADER ────────────────────────────────────────── -->
            <div class="om-head">
                <div>
                    <h1>
                        <ion-icon name="git-network"></ion-icon>
                        Onboarding Matchmaker Console
                    </h1>
                    <p>Control the exact sequence of goals, specializations, and roadmap assignments learners experience.</p>
                </div>

                <div class="om-head-actions">
                    <span id="ajax-toast" class="om-saved">✓ Saved</span>
                    <a href="manage-paths.php" class="om-btn om-btn--ghost">
                        <ion-icon name="map-outline"></ion-icon> Learning paths
                    </a>
                </div>
            </div>

            <!-- FLASH MESSAGE -->
            <?php if (!empty($message)): ?>
                <div class="om-alert om-alert--<?php echo htmlspecialchars($msg_type); ?>">
                    <div>
                        <ion-icon name="<?php echo ($msg_type === 'success') ? 'checkmark-circle' : 'information-circle'; ?>" style="font-size:18px"></ion-icon>
                        <span><?php echo htmlspecialchars($message); ?></span>
                    </div>
                    <a href="onboarding-manager.php<?php echo ($selected_goal !== 'all' ? '?selected_goal='.urlencode($selected_goal) : ''); ?>">Dismiss</a>
                </div>
            <?php endif; ?>

            <!-- ── MAIN LAYOUT ────────────────────────────────────────── -->
            <div class="om-layout">

                <!-- ═════════ LEFT: GOALS ═════════ -->
                <aside class="om-side">

                    <div class="om-card">
                        <div class="om-card-head">
                            <h3 class="om-card-title"><ion-icon name="flag"></ion-icon> Master goals</h3>
                            <span class="om-count om-count--muted"><?php echo count($all_goals); ?> total</span>
                        </div>

                        <div class="om-card-body">
                            <!-- Add Goal Form -->
                            <form method="POST" class="om-add-goal">
                                <input type="text" name="goal_name" placeholder="New goal title..." class="om-input" required>
                                <button type="submit" name="add_goal" class="om-btn om-btn--primary">+ Add</button>
                            </form>

                            <!-- All Goals -->
                            <a href="onboarding-manager.php?selected_goal=all"
                               class="goal-nav-item goal-nav-item--all <?php echo ($selected_goal === 'all') ? 'is-selected' : ''; ?>">
                                <span class="om-all-label">
                                    <ion-icon name="grid-outline"></ion-icon> All goals (overview)
                                </span>
                                <span class="om-count om-count--muted"><?php echo array_sum($goal_rule_counts); ?> rules</span>
                            </a>

                            <p class="om-hint">Select a goal to filter its rules. Drag to reorder.</p>

                            <!-- Sortable Goals List -->
                            <div id="sortable-goals">
                                <?php foreach ($all_goals as $g): 
                                    $g_id = $g['id'];
                                    $g_name = $g['name'];
                                    $is_active = (int)$g['is_active'];
                                    $rule_count = $goal_rule_counts[$g_name] ?? 0;
                                    $active_rule_count = $active_interest_counts[$g_name] ?? 0;
                                    $is_current = ($selected_goal === $g_name);
                                ?>
                                <div class="goal-row" data-goal-id="<?php echo $g_id; ?>">
                                    <div class="goal-nav-item <?php echo $is_current ? 'is-selected' : ''; ?>">

                                        <div class="drag-handle-goal" title="Drag to reorder">
                                            <ion-icon name="reorder-two"></ion-icon>
                                        </div>

                                        <a href="onboarding-manager.php?selected_goal=<?php echo urlencode($g_name); ?>" class="goal-link" title="<?php echo htmlspecialchars($g_name); ?>">
                                            <div class="goal-nav-title <?php echo !$is_active ? 'is-off' : ''; ?>">
                                                <?php echo htmlspecialchars($g_name); ?>
                                            </div>
                                            <div class="goal-meta">
                                                <span><?php echo $active_rule_count; ?> active</span>
                                                <?php if ($is_active && $active_rule_count === 0): ?>
                                                    <span class="is-empty" title="No active paths mapped!">• Empty</span>
                                                <?php endif; ?>
                                            </div>
                                        </a>

                                        <div class="goal-tools">
                                            <label class="toggle-switch" title="<?php echo $is_active ? 'Active on onboarding' : 'Disabled (Hidden)'; ?>">
                                                <input type="checkbox" onchange="toggleGoalActive(<?php echo $g_id; ?>, this.checked)" <?php echo $is_active ? 'checked' : ''; ?>>
                                                <span class="toggle-slider"></span>
                                            </label>

                                            <button type="button" onclick="openEditGoalModal(<?php echo $g_id; ?>, '<?php echo htmlspecialchars(addslashes($g_name)); ?>', <?php echo $is_active; ?>)" class="om-icon-btn" title="Edit name">
                                                <ion-icon name="create-outline"></ion-icon>
                                            </button>

                                            <a href="?delete_goal=<?php echo $g_id; ?>" 
                                               onclick="return confirm('Remove goal \'<?php echo htmlspecialchars(addslashes($g_name)); ?>\'? All linked matchmaker rules will also be deleted.')"
                                               class="om-icon-btn om-icon-btn--danger" title="Delete goal">
                                                <ion-icon name="trash-outline"></ion-icon>
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <!-- ── LIVE STUDENT PREVIEW ── -->
                    <?php if ($selected_goal !== 'all' && !empty($selected_goal)): ?>
                    <div class="om-preview">
                        <div class="om-preview-head">
                            <b><ion-icon name="eye"></ion-icon> Student view</b>
                            <span>Step 2 of onboarding</span>
                        </div>

                        <p>When a student selects <strong>"<?php echo htmlspecialchars($selected_goal); ?>"</strong>, these are the active specializations they will see:</p>

                        <?php if (!empty($preview_interests)): foreach ($preview_interests as $pi): ?>
                        <div class="preview-opt-card">
                            <div>
                                <div class="t"><?php echo htmlspecialchars($pi['interest_name']); ?></div>
                                <div class="s"><ion-icon name="map-outline"></ion-icon> <?php echo htmlspecialchars($pi['path_name']); ?></div>
                            </div>
                            <div class="radio"><i></i></div>
                        </div>
                        <?php endforeach; else: ?>
                        <div class="om-preview-empty">
                            ⚠️ No active rules mapped for this goal. Students will be shown a generic fallback.
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                </aside>

                <!-- ═════════ RIGHT: BUILDER + RULES ═════════ -->
                <main class="om-main">

                    <!-- NEW RULE BUILDER -->
                    <section class="om-card">
                        <div class="om-card-head">
                            <h3 class="om-card-title"><ion-icon name="sparkles"></ion-icon> Map a new interest to a learning path</h3>
                            <span class="om-count om-count--muted">Step 2 builder</span>
                        </div>

                        <form method="POST" class="om-card-body">
                            <div class="om-builder">
                                <div class="om-field">
                                    <label>1. Goal</label>
                                    <select name="goal_name" class="om-select" required>
                                        <?php foreach ($all_goals as $g): ?>
                                            <option value="<?php echo htmlspecialchars($g['name']); ?>" <?php echo ($selected_goal === $g['name']) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($g['name']); ?> <?php echo !$g['is_active'] ? '(Disabled)' : ''; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="om-field">
                                    <label>2. Special interest name</label>
                                    <input type="text" name="interest_name" placeholder="e.g. Virtual Assistant" class="om-input" required>
                                </div>

                                <div class="om-field">
                                    <label>3. Resulting roadmap</label>
                                    <select name="path_id" class="om-select" required>
                                        <option value="">— Assign published path —</option>
                                        <?php foreach ($paths_catalog as $p): ?>
                                            <option value="<?php echo $p['id']; ?>">
                                                <?php echo htmlspecialchars($p['title']); ?> (<?php echo $p['level']; ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="om-builder-foot">
                                    <button type="submit" name="add_rule" class="om-btn om-btn--primary">
                                        <ion-icon name="checkmark-done"></ion-icon> Save &amp; map interest rule
                                    </button>
                                </div>
                            </div>
                        </form>
                    </section>

                    <!-- RULES REPOSITORY -->
                    <section class="om-card">

                        <div class="om-sub-head">
                            <h3>
                                Active matchmaker sequence
                                <span class="om-count"><?php echo count($filtered_rules); ?> shown</span>
                            </h3>
                            <p>
                                <?php echo ($selected_goal === 'all') ? 'Showing rules across all goals.' : 'Filtered for: <strong>' . htmlspecialchars($selected_goal) . '</strong>'; ?>
                            </p>
                        </div>

                        <!-- TOOLBAR: search + filters on one line -->
                        <div class="om-toolbar">
                            <div class="om-search">
                                <ion-icon name="search-outline"></ion-icon>
                                <input type="text" id="live-rule-search" onkeyup="filterTableSearch()" placeholder="Search interests or paths..." class="om-input">
                            </div>

                            <select id="status-filter-select" onchange="applyFilters()" class="om-select">
                                <option value="all" <?php echo ($filter_status==='all')?'selected':''; ?>>All status</option>
                                <option value="active" <?php echo ($filter_status==='active')?'selected':''; ?>>Active only</option>
                                <option value="disabled" <?php echo ($filter_status==='disabled')?'selected':''; ?>>Disabled only</option>
                            </select>

                            <select id="path-filter-select" onchange="applyFilters()" class="om-select">
                                <option value="0">All roadmaps</option>
                                <?php foreach ($paths_catalog as $p): ?>
                                    <option value="<?php echo $p['id']; ?>" <?php echo ($filter_path === (int)$p['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($p['title']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <a href="onboarding-manager.php?selected_goal=<?php echo urlencode($selected_goal); ?>" class="om-reset">Reset filters</a>
                        </div>

                        <!-- TABLE HEADER -->
                        <div class="om-row om-thead">
                            <div class="c">Order</div>
                            <div>Interest &amp; goal</div>
                            <div>Roadmap</div>
                            <div class="c">Active</div>
                            <div class="r">Actions</div>
                        </div>

                        <!-- TABLE ROWS -->
                        <div id="sortable-rules">
                            <?php if (!empty($filtered_rules)): foreach ($filtered_rules as $idx => $r): 
                                $is_live = ($r['path_live'] == 1);
                                $is_rule_active = (int)$r['is_active'];
                            ?>
                            <div class="om-row rule-row <?php echo !$is_rule_active ? 'is-off' : ''; ?>"
                                 data-rule-id="<?php echo $r['id']; ?>"
                                 data-interest-name="<?php echo strtolower(htmlspecialchars($r['interest_name'])); ?>"
                                 data-path-name="<?php echo strtolower(htmlspecialchars($r['path_name'] ?? '')); ?>"
                                 data-status="<?php echo $is_rule_active ? 'active' : 'disabled'; ?>">

                                <!-- Drag & order -->
                                <div class="om-order">
                                    <div class="drag-handle" title="Drag to reorder sequence">
                                        <ion-icon name="reorder-two-outline"></ion-icon>
                                    </div>
                                    <span class="order-badge order-pill"><?php echo ($idx + 1); ?></span>
                                </div>

                                <!-- Interest + parent goal -->
                                <div class="om-rule-main">
                                    <div class="om-rule-title" title="<?php echo htmlspecialchars($r['interest_name']); ?>">
                                        <?php echo htmlspecialchars($r['interest_name']); ?>
                                    </div>
                                    <div class="om-rule-sub">
                                        <span class="om-chip" title="<?php echo htmlspecialchars($r['goal_name']); ?>"><?php echo htmlspecialchars($r['goal_name']); ?></span>
                                        <?php if (!$is_rule_active): ?>
                                            <span class="om-hidden-tag">Hidden</span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Roadmap -->
                                <div class="om-path <?php echo $is_live ? '' : 'is-dead'; ?>">
                                    <span class="status-dot <?php echo $is_live ? 'is-live' : 'is-dead'; ?>" title="<?php echo $is_live ? 'Path Active' : 'Path Draft / Missing'; ?>"></span>
                                    <span class="name" title="<?php echo htmlspecialchars($r['path_name'] ?: 'Path Missing'); ?>">
                                        <?php echo htmlspecialchars($r['path_name'] ?: 'Path Missing'); ?>
                                    </span>
                                </div>

                                <!-- Status toggle -->
                                <div class="om-toggle-cell">
                                    <label class="toggle-switch" title="<?php echo $is_rule_active ? 'Active on student onboarding' : 'Disabled (Hidden)'; ?>">
                                        <input type="checkbox" onchange="toggleRuleActive(<?php echo $r['id']; ?>, this.checked)" <?php echo $is_rule_active ? 'checked' : ''; ?>>
                                        <span class="toggle-slider"></span>
                                    </label>
                                </div>

                                <!-- Actions -->
                                <div class="om-actions">
                                    <button type="button" 
                                            onclick="openEditRuleModal(<?php echo $r['id']; ?>, '<?php echo htmlspecialchars(addslashes($r['goal_name'])); ?>', '<?php echo htmlspecialchars(addslashes($r['interest_name'])); ?>', <?php echo $r['learning_path_id']; ?>, <?php echo $is_rule_active; ?>)" 
                                            class="om-edit-btn" title="Edit rule">
                                        <ion-icon name="create-outline"></ion-icon> Edit
                                    </button>

                                    <a href="?delete_rule=<?php echo $r['id']; ?>&current_goal=<?php echo urlencode($selected_goal); ?>" 
                                       onclick="return confirm('Permanently delete this interest rule? (Existing enrolled students will not be affected).')" 
                                       class="om-icon-btn om-icon-btn--danger" title="Delete rule">
                                        <ion-icon name="trash-outline"></ion-icon>
                                    </a>
                                </div>
                            </div>
                            <?php endforeach; else: ?>
                                <div class="om-empty">No matchmaker rules found matching the selected filters.</div>
                            <?php endif; ?>
                        </div>

                    </section>

                </main>
            </div>

        </div>
        <?php include 'includes/footer_content.php'; ?>
    </div>
    <?php include 'includes/sidebar.php'; ?>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     MODAL 1: EDIT MATCHMAKER RULE
════════════════════════════════════════════════════════════════ -->
<div id="modal-edit-rule" uk-modal="bg-close: false">
    <div class="uk-modal-dialog om-modal">
        <div class="om-modal-head">
            <h3><ion-icon name="create-outline"></ion-icon> Edit matchmaker rule</h3>
            <button class="uk-modal-close-default" type="button" uk-close></button>
        </div>

        <form method="POST" class="om-modal-body">
            <input type="hidden" name="edit_rule_id" id="edit_rule_id">

            <div class="om-field">
                <label>Parent goal</label>
                <select name="edit_goal_name" id="edit_goal_name" class="om-select" required>
                    <?php foreach ($all_goals as $g): ?>
                        <option value="<?php echo htmlspecialchars($g['name']); ?>"><?php echo htmlspecialchars($g['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="om-field">
                <label>Special interest name</label>
                <input type="text" name="edit_interest_name" id="edit_interest_name" class="om-input" required>
            </div>

            <div class="om-field">
                <label>Assigned roadmap (published only)</label>
                <select name="edit_path_id" id="edit_path_id" class="om-select" required>
                    <?php foreach ($paths_catalog as $p): ?>
                        <option value="<?php echo $p['id']; ?>">
                            <?php echo htmlspecialchars($p['title']); ?> (<?php echo $p['level']; ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="om-switch-row">
                <span>Rule active on onboarding</span>
                <label class="toggle-switch">
                    <input type="checkbox" name="edit_is_active" id="edit_is_active" value="1">
                    <span class="toggle-slider"></span>
                </label>
            </div>

            <div class="om-modal-foot">
                <button type="button" class="om-btn om-btn--text uk-modal-close">Cancel</button>
                <button type="submit" name="update_rule" class="om-btn om-btn--primary">Save changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     MODAL 2: EDIT GOAL
════════════════════════════════════════════════════════════════ -->
<div id="modal-edit-goal" uk-modal="bg-close: false">
    <div class="uk-modal-dialog om-modal">
        <div class="om-modal-head">
            <h3><ion-icon name="create-outline"></ion-icon> Edit goal</h3>
            <button class="uk-modal-close-default" type="button" uk-close></button>
        </div>

        <form method="POST" class="om-modal-body">
            <input type="hidden" name="goal_id" id="edit_modal_goal_id">

            <div class="om-field">
                <label>Goal title</label>
                <input type="text" name="edit_goal_name" id="edit_modal_goal_name" class="om-input" required>
            </div>

            <div class="om-switch-row">
                <span>Active (visible in onboarding)</span>
                <label class="toggle-switch">
                    <input type="checkbox" name="is_active" id="edit_modal_goal_active" value="1">
                    <span class="toggle-slider"></span>
                </label>
            </div>

            <div class="om-modal-foot">
                <button type="button" class="om-btn om-btn--text uk-modal-close">Cancel</button>
                <button type="submit" name="edit_goal" class="om-btn om-btn--primary">Update goal</button>
            </div>
        </form>
    </div>
</div>

<?php include 'includes/footer.php'; ?>

<!-- ═══════════════════════════════════════════════════════════════
     INTERACTIVE ENGINES (SortableJS + AJAX Controls) — unchanged
════════════════════════════════════════════════════════════════ -->
<script>
// 1. Open Edit Rule Modal
function openEditRuleModal(id, goal, interest, pathId, isActive) {
    document.getElementById('edit_rule_id').value = id;
    document.getElementById('edit_goal_name').value = goal;
    document.getElementById('edit_interest_name').value = interest;
    document.getElementById('edit_path_id').value = pathId;
    document.getElementById('edit_is_active').checked = (isActive == 1);
    UIkit.modal('#modal-edit-rule').show();
}

// 2. Open Edit Goal Modal
function openEditGoalModal(id, name, isActive) {
    document.getElementById('edit_modal_goal_id').value = id;
    document.getElementById('edit_modal_goal_name').value = name;
    document.getElementById('edit_modal_goal_active').checked = (isActive == 1);
    UIkit.modal('#modal-edit-goal').show();
}

// 3. Quick Filter Trigger
function applyFilters() {
    const status = document.getElementById('status-filter-select').value;
    const pathId = document.getElementById('path-filter-select').value;
    const goal = "<?php echo urlencode($selected_goal); ?>";
    window.location.href = `onboarding-manager.php?selected_goal=${goal}&status_filter=${status}&path_filter=${pathId}`;
}

// 4. Live Table Search (Instant as you type)
function filterTableSearch() {
    const input = document.getElementById('live-rule-search').value.toLowerCase();
    const rows = document.querySelectorAll('#sortable-rules .rule-row');
    rows.forEach(r => {
        const intName = r.getAttribute('data-interest-name');
        const pathName = r.getAttribute('data-path-name');
        if (intName.includes(input) || pathName.includes(input)) {
            r.style.display = 'grid';
        } else {
            r.style.display = 'none';
        }
    });
}

// 5. Instant Toggle Rule Status via AJAX
function toggleRuleActive(ruleId, isChecked) {
    const formData = new FormData();
    formData.append('ajax_action', 'toggle_rule_status');
    formData.append('rule_id', ruleId);
    formData.append('status', isChecked ? 1 : 0);

    fetch('onboarding-manager.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            flashToast();
        }
    });
}

// 6. Instant Toggle Goal Status via AJAX
function toggleGoalActive(goalId, isChecked) {
    const formData = new FormData();
    formData.append('ajax_action', 'toggle_goal_status');
    formData.append('goal_id', goalId);
    formData.append('status', isChecked ? 1 : 0);

    fetch('onboarding-manager.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            flashToast();
        }
    });
}

function flashToast() {
    const toast = document.getElementById('ajax-toast');
    toast.style.opacity = '1';
    setTimeout(() => { toast.style.opacity = '0'; }, 2000);
}

// 7. Drag-and-Drop Sortable Initializers
document.addEventListener('DOMContentLoaded', function () {
    
    // Sortable Rules
    const rulesList = document.getElementById('sortable-rules');
    if (rulesList && rulesList.querySelectorAll('.rule-row').length > 0) {
        Sortable.create(rulesList, {
            handle: '.drag-handle',
            animation: 180,
            ghostClass: 'sortable-ghost',
            onEnd: function () {
                // Update numbers
                document.querySelectorAll('#sortable-rules .order-badge').forEach((badge, idx) => {
                    badge.textContent = idx + 1;
                });

                const order = [];
                document.querySelectorAll('#sortable-rules .rule-row').forEach((row, idx) => {
                    order.push({ id: row.getAttribute('data-rule-id'), pos: idx + 1 });
                });

                const formData = new FormData();
                formData.append('ajax_action', 'save_rules_order');
                formData.append('order_data', JSON.stringify(order));

                fetch('onboarding-manager.php', { method: 'POST', body: formData })
                .then(r => r.json())
                .then(data => { if (data.status === 'success') flashToast(); });
            }
        });
    }

    // Sortable Goals (Left column)
    const goalsList = document.getElementById('sortable-goals');
    if (goalsList && goalsList.querySelectorAll('.goal-row').length > 0) {
        Sortable.create(goalsList, {
            handle: '.drag-handle-goal',
            animation: 180,
            ghostClass: 'sortable-ghost',
            onEnd: function () {
                const order = [];
                document.querySelectorAll('#sortable-goals .goal-row').forEach((row, idx) => {
                    order.push({ id: row.getAttribute('data-goal-id'), pos: idx + 1 });
                });

                const formData = new FormData();
                formData.append('ajax_action', 'save_goals_order');
                formData.append('order_data', JSON.stringify(order));

                fetch('onboarding-manager.php', { method: 'POST', body: formData })
                .then(r => r.json())
                .then(data => { if (data.status === 'success') flashToast(); });
            }
        });
    }
});
</script>
</body>
</html>