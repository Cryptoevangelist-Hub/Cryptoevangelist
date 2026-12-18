<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

$path_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$message = "";

// --- DYNAMIC GOALS ENGINE ---
$goals_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'available_user_goals'");
if ($goals_res && $goals_res->num_rows > 0) {
    $available_goals = json_decode($goals_res->fetch_assoc()['setting_value'], true);
    if (!is_array($available_goals)) $available_goals = [];
} else {
    $available_goals = ["Get my first tech / remote job", "Learn Data Analytics", "Learn AI & Automation", "Learn Web3 / Crypto", "Become a Digital Creator", "Start Freelancing"];
    $conn->query("INSERT INTO system_settings (setting_key, setting_value) VALUES ('available_user_goals', '".$conn->real_escape_string(json_encode($available_goals))."')");
}

// Handle Add Goal
if (isset($_POST['add_goal'])) {
    $new_goal = trim($_POST['new_goal_name']);
    if (!empty($new_goal) && !in_array($new_goal, $available_goals)) {
        $available_goals[] = $new_goal;
        $conn->query("UPDATE system_settings SET setting_value = '".$conn->real_escape_string(json_encode($available_goals))."' WHERE setting_key = 'available_user_goals'");
        $message = "goal_added";
    }
}

// --- DYNAMIC SKILLS ENGINE (Phase 1) ---
$skills_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'available_path_skills'");
if ($skills_res && $skills_res->num_rows > 0) {
    $available_skills = json_decode($skills_res->fetch_assoc()['setting_value'], true);
    if (!is_array($available_skills)) $available_skills = [];
} else {
    $available_skills = ["Job Ready Skills", "Technical Skills", "Soft Skills", "Problem Solving", "Communication"];
    $conn->query("INSERT INTO system_settings (setting_key, setting_value) VALUES ('available_path_skills', '".$conn->real_escape_string(json_encode($available_skills))."')");
}

// Handle Add Skill
if (isset($_POST['add_skill'])) {
    $new_skill = trim($_POST['new_skill_name']);
    if (!empty($new_skill) && !in_array($new_skill, $available_skills)) {
        $available_skills[] = $new_skill;
        $conn->query("UPDATE system_settings SET setting_value = '".$conn->real_escape_string(json_encode($available_skills))."' WHERE setting_key = 'available_path_skills'");
        $message = "<div class='bg-green-100 text-green-700 p-4 mb-4 rounded-xl font-bold border border-green-200'>New skill added successfully!</div>";
    }
}

// Handle Delete Skill
if (isset($_POST['delete_skill'])) {
    $del_skill = $_POST['delete_skill_name'];
    if (($key = array_search($del_skill, $available_skills)) !== false) {
        unset($available_skills[$key]);
        $available_skills = array_values($available_skills);
        $conn->query("UPDATE system_settings SET setting_value = '".$conn->real_escape_string(json_encode($available_skills))."' WHERE setting_key = 'available_path_skills'");
        $message = "<div class='bg-blue-100 text-blue-700 p-4 mb-4 rounded-xl font-bold border border-blue-200'>Skill removed from options.</div>";
    }
}


// Handle Add New Interest-to-Path Mapping
if (isset($_POST['add_onboarding_rule'])) {
    $g_name = $conn->real_escape_string($_POST['goal_name']);
    $i_name = $conn->real_escape_string($_POST['interest_name']);
    $p_target = intval($_POST['target_path_id']);
    
    $conn->query("INSERT INTO onboarding_interests (goal_name, interest_name, learning_path_id) 
                  VALUES ('$g_name', '$i_name', $p_target)");
    $message = ['type' => 'success', 'text' => 'New Onboarding Rule Created!'];
}

// Handle Delete Rule
if (isset($_GET['delete_rule'])) {
    $rid = intval($_GET['delete_rule']);
    $conn->query("DELETE FROM onboarding_interests WHERE id = $rid");
    header("Location: edit-path.php?id=$path_id&msg=rule_deleted"); exit;
}

// Fetch all defined Goals (Distinctly from the rules table)
$goals_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'available_user_goals'");
$available_goals = json_decode($goals_res->fetch_assoc()['setting_value'], true) ?? [];

// Fetch all rules for the management table
$onboarding_rules = $conn->query("
    SELECT oi.*, lp.title as path_name 
    FROM onboarding_interests oi 
    LEFT JOIN learning_paths lp ON oi.learning_path_id = lp.id 
    ORDER BY oi.goal_name ASC, oi.sort_order ASC
");

// Fetch Only ACTIVE/PUBLISHED paths for the mapping dropdown
$active_paths_list = $conn->query("SELECT id, title FROM learning_paths WHERE is_active = 1 ORDER BY title ASC");

// Fetch which Onboarding Rules point to this specific path
$mapped_interests = [];
if ($path_id > 0) {
    $mapped_interests = $conn->query("SELECT goal_name, interest_name FROM onboarding_interests WHERE learning_path_id = $path_id");
}

// Handle Delete Interest
if (isset($_POST['delete_interest'])) {
    $del_interest = $_POST['delete_interest_name'];
    if (($key = array_search($del_interest, $available_interests)) !== false) {
        unset($available_interests[$key]);
        $available_interests = array_values($available_interests);
        $conn->query("UPDATE system_settings SET setting_value = '".$conn->real_escape_string(json_encode($available_interests))."' WHERE setting_key = 'available_interest_areas'");
        $message = "<div class='bg-blue-100 text-blue-700 p-4 mb-4 rounded-xl font-bold border border-blue-200'>Interest area removed.</div>";
    }
}

// Handle Delete Goal
if (isset($_POST['delete_goal'])) {
    $del_goal = $_POST['delete_goal_name'];
    if (($key = array_search($del_goal, $available_goals)) !== false) {
        unset($available_goals[$key]);
        $available_goals = array_values($available_goals);
        $conn->query("UPDATE system_settings SET setting_value = '".$conn->real_escape_string(json_encode($available_goals))."' WHERE setting_key = 'available_user_goals'");
        $message = "goal_removed";
    }
}

// 1. UPDATE PATH METADATA
if (isset($_POST['save_meta'])) {
    $title       = $conn->real_escape_string($_POST['title']);
    $lvl         = $conn->real_escape_string($_POST['level']);
    $dur         = $conn->real_escape_string($_POST['duration']);
    $desc        = $conn->real_escape_string($_POST['description']);
    $is_active   = isset($_POST['is_active']) ? intval($_POST['is_active']) : 0;
    $talent_pool = $conn->real_escape_string($_POST['talent_pool_url'] ?? '');
    $slug        = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));
    $skills_json = $conn->real_escape_string(json_encode($_POST['skills_gained'] ?? []));

    $thumbnail_query = "";
    if (isset($_FILES['thumbnail']) && $_FILES['thumbnail']['error'] == 0) {
        $target_dir = "../assets/images/paths/";
        if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
        $ext     = strtolower(pathinfo($_FILES['thumbnail']['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'svg'];
        if (in_array($ext, $allowed)) {
            $filename = "path_" . time() . "." . $ext;
            if (move_uploaded_file($_FILES['thumbnail']['tmp_name'], $target_dir . $filename)) {
                $db_path        = "assets/images/paths/" . $filename;
                $thumbnail_query = ", thumbnail='$db_path'";
            }
        }
    }
	
	if ($path_id > 0) {
    $conn->query("UPDATE learning_paths SET title='$title', slug='$slug', level='$lvl', estimated_duration='$dur', description='$desc', is_active=$is_active, talent_pool_url='$talent_pool', skills_gained='$skills_json' $thumbnail_query WHERE id=$path_id");
    header("Location: edit-path.php?id=$path_id&msg=saved"); exit;
	} else {
    $thumb_val = isset($db_path) ? "'$db_path'" : "NULL";
    $conn->query("INSERT INTO learning_paths (title, slug, level, estimated_duration, description, is_active, talent_pool_url, skills_gained, thumbnail) VALUES ('$title', '$slug', '$lvl', '$dur', '$desc', $is_active, '$talent_pool', '$skills_json', $thumb_val)");
    $path_id = $conn->insert_id;
    header("Location: edit-path.php?id=$path_id&msg=created"); exit;
}
}

// 2. ADD COURSE TO PATH
if (isset($_POST['add_course'])) {
    $cid      = intval($_POST['course_id']);
    $stage    = $conn->real_escape_string($_POST['stage_name']);
    $is_req   = isset($_POST['is_required']) ? 1 : 0;
    $order_res  = $conn->query("SELECT MAX(order_number) FROM learning_path_courses WHERE learning_path_id = $path_id");
    $next_order = ($order_res->fetch_row()[0] ?? 0) + 1;
    $conn->query("INSERT INTO learning_path_courses (learning_path_id, course_id, stage_title, order_number, is_required) VALUES ($path_id, $cid, '$stage', $next_order, $is_req)");
    header("Location: edit-path.php?id=$path_id&msg=course_added"); exit;
}

// 3. REMOVE COURSE
if (isset($_GET['remove_course'])) {
    $rid = intval($_GET['remove_course']);
    $conn->query("DELETE FROM learning_path_courses WHERE id = $rid");
    header("Location: edit-path.php?id=$path_id&msg=course_removed"); exit;
}

// Notification messages
if (isset($_GET['msg'])) {
    $msgs = [
        'saved'          => ['type' => 'success', 'text' => 'Roadmap settings saved successfully.'],
        'created'        => ['type' => 'success', 'text' => 'Roadmap created! Now add courses below.'],
        'course_added'   => ['type' => 'info',    'text' => 'Course added to the sequence.'],
        'course_removed' => ['type' => 'warning', 'text' => 'Course removed from sequence.'],
    ];
    $message = $msgs[$_GET['msg']] ?? null;
}
if ($message === 'goal_added') $message = ['type' => 'success', 'text' => 'New goal added successfully.'];
if ($message === 'goal_removed') $message = ['type' => 'info', 'text' => 'Goal removed from options.'];

$path             = ($path_id > 0) ? $conn->query("SELECT * FROM learning_paths WHERE id = $path_id")->fetch_assoc() : null;
$mapped_rules = [];
if ($path_id > 0) {
    $mapped_rules = $conn->query("SELECT goal_name, interest_name FROM onboarding_interests WHERE learning_path_id = $path_id");
}
$assigned_courses = $conn->query("SELECT lpc.*, c.title, c.thumbnail FROM learning_path_courses lpc JOIN courses c ON lpc.course_id = c.id WHERE lpc.learning_path_id = $path_id ORDER BY lpc.order_number ASC");
$all_courses      = $conn->query("SELECT id, title FROM courses WHERE status = 'Active' ORDER BY title ASC");

// Safely decode existing skills
$current_skills = [];
if (isset($path['skills_gained']) && !empty($path['skills_gained'])) {
    $current_skills = json_decode($path['skills_gained'], true);
    if (!is_array($current_skills)) $current_skills = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title><?php echo ($path_id > 0) ? 'Edit' : 'Create'; ?> Roadmap — Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:ital,opsz,wght@0,14..32,300;0,14..32,400;0,14..32,500;0,14..32,600;0,14..32,700;0,14..32,800;0,14..32,900;1,14..32,400&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.14.0/Sortable.min.js"></script>

    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --bg:          #F0F2F7;
            --surface:     #FFFFFF;
            --surface-2:   #F7F8FC;
            --border:      #E4E7EF;
            --border-soft: #EEF0F6;
            --text-1:      #0D0F1A;
            --text-2:      #4A5168;
            --text-3:      #9199B0;
            --accent:      #4F6EF7;
            --accent-soft: #EEF2FF;
            --accent-mid:  #C7D2FE;
            --green:       #22C97A;
            --green-soft:  #EDFBF3;
            --green-mid:   #A7F3D0;
            --purple:      #8B5CF6;
            --purple-soft: #F5F3FF;
            --purple-mid:  #DDD6FE;
            --red:         #F04E4E;
            --red-soft:    #FEF2F2;
            --amber:       #F59E0B;
            --amber-soft:  #FFFBEB;
            --radius-sm:   8px;
            --radius:      12px;
            --radius-lg:   18px;
            --radius-xl:   24px;
            --shadow-sm:   0 1px 3px rgba(13,15,26,0.06), 0 1px 2px rgba(13,15,26,0.04);
            --shadow:      0 4px 16px rgba(13,15,26,0.07), 0 1px 4px rgba(13,15,26,0.04);
            --shadow-lg:   0 12px 40px rgba(13,15,26,0.10), 0 4px 12px rgba(13,15,26,0.06);
        }

        html.night-mode {
            --bg:          #0A0C12;
            --surface:     #111420;
            --surface-2:   #161925;
            --border:      #1E2235;
            --border-soft: #191C2C;
            --text-1:      #F0F2FF;
            --text-2:      #8B91B0;
            --text-3:      #4A5070;
            --accent-soft: #1A2050;
            --accent-mid:  #2A3580;
            --green-soft:  #0A2018;
            --green-mid:   #0D4028;
            --purple-soft: #170F30;
            --purple-mid:  #2D1F60;
            --red-soft:    #200A0A;
            --amber-soft:  #201500;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg);
            color: var(--text-1);
            -webkit-font-smoothing: antialiased;
        }

        /* ── Page Shell ── */
        .ep-page {
            max-width: 1380px;
            margin: 0 auto;
            padding: 32px 28px 100px;
        }

        /* ─────────────────────────────────────────
           TOAST
        ───────────────────────────────────────── */
        .ep-toast {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 14px 20px;
            border-radius: var(--radius);
            font-size: 13.5px;
            font-weight: 500;
            margin-bottom: 28px;
            border: 1px solid;
            animation: slideDown 0.3s cubic-bezier(0.16,1,0.3,1);
        }
        @keyframes slideDown {
            from { opacity: 0; transform: translateY(-10px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .ep-toast.success { background: var(--green-soft); border-color: var(--green-mid); color: #0d7a48; }
        .ep-toast.info    { background: var(--accent-soft); border-color: var(--accent-mid); color: #1d40b0; }
        .ep-toast.warning { background: var(--amber-soft); border-color: #fde68a; color: #92400e; }
        .ep-toast-icon {
            width: 32px; height: 32px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
            font-size: 15px;
        }
        .ep-toast.success .ep-toast-icon { background: var(--green-mid); color: #0d7a48; }
        .ep-toast.info    .ep-toast-icon { background: var(--accent-mid); color: #1d40b0; }
        .ep-toast.warning .ep-toast-icon { background: #fde68a; color: #92400e; }
        .ep-toast-content { flex: 1; }
        .ep-toast-label { font-size: 10px; font-weight: 800; letter-spacing: 0.1em; text-transform: uppercase; opacity: 0.6; margin-bottom: 1px; }

        /* ─────────────────────────────────────────
           PAGE HEADER
        ───────────────────────────────────────── */
        .ep-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 28px;
            gap: 16px;
        }
        .ep-header-left {
            display: flex;
            align-items: center;
            gap: 16px;
        }
        .ep-back-btn {
            width: 40px; height: 40px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            display: flex; align-items: center; justify-content: center;
            text-decoration: none;
            color: var(--text-2);
            flex-shrink: 0;
            transition: all 0.15s;
            box-shadow: var(--shadow-sm);
        }
        .ep-back-btn:hover {
            background: var(--surface-2);
            border-color: var(--accent);
            color: var(--accent);
            transform: translateX(-2px);
        }
        .ep-back-btn svg { width: 16px; height: 16px; }

        .ep-header-eyebrow {
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: var(--accent);
            margin-bottom: 3px;
        }
        .ep-header-title {
            font-size: 22px;
            font-weight: 800;
            color: var(--text-1);
            letter-spacing: -0.5px;
            line-height: 1.2;
        }
        .ep-header-sub {
            font-size: 12.5px;
            color: var(--text-3);
            margin-top: 2px;
        }

        /* Path ID badge */
        .ep-path-id-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 11px;
            font-weight: 700;
            color: var(--text-3);
            background: var(--surface-2);
            border: 1px solid var(--border);
            border-radius: 6px;
            padding: 2px 8px;
            margin-top: 4px;
        }

        /* Header Actions */
        .ep-header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .ep-header-btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 9px 16px;
            border-radius: var(--radius);
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            border: 1px solid;
            transition: all 0.15s;
            cursor: pointer;
            font-family: inherit;
            white-space: nowrap;
        }
        .ep-header-btn svg { width: 14px; height: 14px; }
        .ep-header-btn.purple {
            background: var(--purple-soft);
            color: var(--purple);
            border-color: var(--purple-mid);
        }
        .ep-header-btn.purple:hover { background: var(--purple-mid); color: var(--purple); }
        .ep-header-btn.green {
            background: var(--green-soft);
            color: #0d7a48;
            border-color: var(--green-mid);
        }
        .ep-header-btn.green:hover { background: var(--green-mid); color: #0d7a48; }

        /* ─────────────────────────────────────────
           LAYOUT
        ───────────────────────────────────────── */
        .ep-layout {
            display: grid;
            grid-template-columns: 400px 1fr;
            gap: 22px;
            align-items: start;
        }
        @media (max-width: 1024px) { .ep-layout { grid-template-columns: 1fr; } }

        /* ─────────────────────────────────────────
           CARDS
        ───────────────────────────────────────── */
        .ep-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-xl);
            overflow: hidden;
            box-shadow: var(--shadow);
        }
        .ep-card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 18px 24px;
            border-bottom: 1px solid var(--border-soft);
            background: var(--surface);
        }
        .ep-card-header-left {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .ep-card-icon {
            width: 32px; height: 32px;
            border-radius: var(--radius-sm);
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
        }
        .ep-card-icon svg { width: 15px; height: 15px; }
        .ep-card-icon.blue { background: var(--accent-soft); color: var(--accent); }
        .ep-card-icon.green { background: var(--green-soft); color: var(--green); }
        .ep-card-title { font-size: 14px; font-weight: 700; color: var(--text-1); }
        .ep-card-subtitle { font-size: 11.5px; color: var(--text-3); margin-top: 1px; }
        .ep-card-body { padding: 24px; }

        /* ─────────────────────────────────────────
           THUMBNAIL HERO
        ───────────────────────────────────────── */
        .thumb-hero {
            width: 100%;
            height: 130px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-radius: var(--radius-lg);
            overflow: hidden;
            position: relative;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.2s;
        }
        .thumb-hero:hover .thumb-overlay { opacity: 1; }
        .thumb-hero img {
            width: 100%; height: 100%;
            object-fit: cover;
            position: absolute; inset: 0;
        }
        .thumb-overlay {
            position: absolute; inset: 0;
            background: rgba(0,0,0,0.5);
            display: flex; align-items: center; justify-content: center;
            opacity: 0;
            transition: opacity 0.2s;
            border-radius: var(--radius-lg);
        }
        .thumb-overlay-content {
            display: flex; flex-direction: column; align-items: center; gap: 6px;
            color: #fff;
        }
        .thumb-overlay-content svg { width: 22px; height: 22px; }
        .thumb-overlay-content span { font-size: 12px; font-weight: 700; letter-spacing: 0.03em; }
        .thumb-placeholder-icon { color: rgba(255,255,255,0.6); }
        .thumb-placeholder-icon svg { width: 40px; height: 40px; }
        .thumb-upload-trigger {
            position: absolute; inset: 0;
            opacity: 0;
            cursor: pointer;
            width: 100%;
        }

        /* ─────────────────────────────────────────
           FIELDS
        ───────────────────────────────────────── */
        .field { margin-bottom: 18px; }
        .field:last-child { margin-bottom: 0; }

        .field-label {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 10.5px;
            font-weight: 800;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            color: var(--text-3);
            margin-bottom: 7px;
        }
        .field-label svg { width: 11px; height: 11px; opacity: 0.7; }
        .field-label.accent { color: var(--accent); }
        .field-label.green  { color: var(--green); }
        .field-label.purple { color: var(--purple); }

        /* Inputs */
        input[type="text"],
        input[type="url"],
        select,
        textarea {
            width: 100%;
            background: var(--surface-2);
            border: 1.5px solid var(--border);
            border-radius: var(--radius);
            padding: 10px 14px;
            font-size: 13.5px;
            font-family: inherit;
            color: var(--text-1);
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s, background 0.15s;
            appearance: none;
            -webkit-appearance: none;
        }
        input[type="text"]:focus,
        input[type="url"]:focus,
        select:focus,
        textarea:focus {
            background: var(--surface);
            border-color: var(--accent);
            box-shadow: 0 0 0 3.5px rgba(79,110,247,0.12);
        }
        input[type="text"]::placeholder,
        input[type="url"]::placeholder,
        textarea::placeholder { color: var(--text-3); }
        textarea { resize: vertical; line-height: 1.7; min-height: 100px; }
        select {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%239199B0' stroke-width='2.5'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 13px center;
            padding-right: 38px;
            cursor: pointer;
        }

        /* Field helper text */
        .field-helper {
            font-size: 11px;
            color: var(--text-3);
            margin-top: 6px;
            line-height: 1.5;
            display: flex;
            align-items: flex-start;
            gap: 5px;
        }
        .field-helper svg { width: 11px; height: 11px; flex-shrink: 0; margin-top: 1px; }

        /* Two-col grid */
        .field-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }

        /* ─────────────────────────────────────────
           GOAL / MANAGE LINK ROW
        ───────────────────────────────────────── */
        .label-action-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 7px;
        }
        .ep-manage-link {
            font-size: 11px;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.15s;
            padding: 3px 8px;
            border-radius: 6px;
        }
        .ep-manage-link svg { width: 11px; height: 11px; }
        .ep-manage-link.blue { color: var(--accent); background: var(--accent-soft); }
        .ep-manage-link.blue:hover { background: var(--accent-mid); }
        .ep-manage-link.green { color: #0d7a48; background: var(--green-soft); }
        .ep-manage-link.green:hover { background: var(--green-mid); }

        /* ─────────────────────────────────────────
           STATUS TOGGLE
        ───────────────────────────────────────── */
        .status-toggle-wrap {
            display: flex;
            align-items: center;
            gap: 10px;
            background: var(--surface-2);
            border: 1.5px solid var(--border);
            border-radius: 10px;
            padding: 7px 12px;
            transition: border-color 0.2s;
        }
        .status-toggle-wrap.is-active { border-color: var(--green-mid); background: var(--green-soft); }

        .toggle-switch {
            position: relative;
            width: 38px; height: 21px;
            flex-shrink: 0;
        }
        .toggle-switch input { opacity: 0; width: 0; height: 0; position: absolute; }
        .toggle-track {
            position: absolute; inset: 0;
            background: var(--border);
            border-radius: 11px;
            cursor: pointer;
            transition: background 0.2s;
        }
        .toggle-track::after {
            content: '';
            position: absolute;
            top: 3px; left: 3px;
            width: 15px; height: 15px;
            background: #fff;
            border-radius: 50%;
            transition: transform 0.22s cubic-bezier(0.34,1.56,0.64,1);
            box-shadow: 0 1px 3px rgba(0,0,0,0.2);
        }
        input:checked ~ .toggle-track { background: var(--green); }
        input:checked ~ .toggle-track::after { transform: translateX(17px); }

        #status-label {
            font-size: 11.5px;
            font-weight: 800;
            color: var(--text-3);
            text-transform: uppercase;
            letter-spacing: 0.08em;
            transition: color 0.2s;
        }
        #status-label.on { color: #0d7a48; }

        /* ─────────────────────────────────────────
           SKILLS GRID
        ───────────────────────────────────────── */
        .skills-grid-wrap {
            background: var(--surface-2);
            border: 1.5px solid var(--border);
            border-radius: var(--radius);
            padding: 14px;
            max-height: 180px;
            overflow-y: auto;
            scrollbar-width: thin;
            scrollbar-color: var(--border) transparent;
        }
        .skills-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
        }
        .skill-check-label {
            display: flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            padding: 7px 10px;
            border-radius: var(--radius-sm);
            border: 1.5px solid transparent;
            transition: all 0.15s;
            background: var(--surface);
        }
        .skill-check-label:hover { border-color: var(--green-mid); background: var(--green-soft); }
        .skill-check-label input[type="checkbox"] {
            width: 15px; height: 15px;
            accent-color: var(--green);
            border: none; padding: 0; background: none;
            box-shadow: none; border-radius: 4px;
            flex-shrink: 0;
        }
        .skill-check-text {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-2);
            line-height: 1.3;
        }
        .skill-legacy-tag {
            font-size: 9px;
            font-weight: 700;
            color: var(--text-3);
            background: var(--surface-2);
            border-radius: 4px;
            padding: 1px 4px;
            border: 1px solid var(--border);
            margin-left: auto;
        }

        /* ─────────────────────────────────────────
           SAVE BUTTON
        ───────────────────────────────────────── */
        .ep-save-btn {
            width: 100%;
            background: linear-gradient(135deg, #4F6EF7 0%, #3B56D9 100%);
            color: #fff;
            border: none;
            border-radius: var(--radius);
            padding: 13px 20px;
            font-size: 14px;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            transition: all 0.15s;
            margin-top: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            letter-spacing: 0.01em;
            box-shadow: 0 4px 14px rgba(79,110,247,0.3);
        }
        .ep-save-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(79,110,247,0.35);
        }
        .ep-save-btn:active { transform: translateY(0); }
        .ep-save-btn svg { width: 15px; height: 15px; }

        /* ─────────────────────────────────────────
           DIVIDER
        ───────────────────────────────────────── */
        .ep-divider {
            border: none;
            border-top: 1px solid var(--border-soft);
            margin: 22px 0;
        }

        /* ─────────────────────────────────────────
           SECTION SEPARATOR (inside card)
        ───────────────────────────────────────── */
        .ep-section-label {
            font-size: 9.5px;
            font-weight: 900;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--text-3);
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 22px 0 14px;
        }
        .ep-section-label::before,
        .ep-section-label::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--border-soft);
        }

        /* ─────────────────────────────────────────
           RIGHT PANEL — SEQUENCER
        ───────────────────────────────────────── */

        /* Locked state */
        .seq-locked {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 80px 40px;
            background: var(--surface);
            border: 1.5px dashed var(--border);
            border-radius: var(--radius-xl);
        }
        .seq-locked-icon {
            width: 64px; height: 64px;
            background: var(--surface-2);
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            margin: 0 auto 18px;
            border: 1px solid var(--border);
        }
        .seq-locked-icon svg { width: 26px; height: 26px; color: var(--text-3); }
        .seq-locked-title { font-size: 18px; font-weight: 800; color: var(--text-2); margin-bottom: 8px; }
        .seq-locked-desc  { font-size: 13px; color: var(--text-3); max-width: 300px; line-height: 1.6; }

        /* Add course box */
        .add-course-box {
            background: var(--accent-soft);
            border: 1.5px solid var(--accent-mid);
            border-radius: var(--radius-lg);
            padding: 20px;
            margin-bottom: 24px;
        }
        .add-course-box-header {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 16px;
        }
        .add-course-box-header-icon {
            width: 26px; height: 26px;
            background: var(--accent);
            border-radius: var(--radius-sm);
            display: flex; align-items: center; justify-content: center;
        }
        .add-course-box-header-icon svg { width: 13px; height: 13px; color: #fff; }
        .add-course-box-title { font-size: 13px; font-weight: 700; color: var(--accent); }

        .add-course-grid {
            display: grid;
            grid-template-columns: 1fr 1fr auto;
            gap: 12px;
            align-items: end;
        }
        @media (max-width: 640px) { .add-course-grid { grid-template-columns: 1fr; } }
        .add-course-grid .field { margin-bottom: 0; }
        .add-course-grid select,
        .add-course-grid input[type="text"] {
            background: var(--surface);
            border-color: var(--accent-mid);
        }
        .add-course-grid select:focus,
        .add-course-grid input[type="text"]:focus {
            border-color: var(--accent);
        }

        .add-course-actions {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .req-check-label {
            display: flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            font-size: 11.5px;
            font-weight: 700;
            color: var(--accent);
            white-space: nowrap;
        }
        .req-check-label input[type="checkbox"] {
            width: 14px; height: 14px;
            accent-color: var(--accent);
            border: none; padding: 0; background: none;
            box-shadow: none; border-radius: 3px;
        }
        .ep-add-btn {
            background: var(--accent);
            color: #fff;
            border: none;
            border-radius: var(--radius);
            padding: 10px 18px;
            font-size: 13px;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .ep-add-btn:hover { background: #3B56D9; transform: translateY(-1px); }
        .ep-add-btn svg { width: 13px; height: 13px; }

        /* Sequence counter */
        .seq-count-pill {
            font-size: 11px;
            font-weight: 700;
            color: var(--text-3);
            background: var(--surface-2);
            border-radius: 20px;
            padding: 4px 12px;
            border: 1px solid var(--border);
        }

        /* ─────────────────────────────────────────
           COURSE ROWS (Timeline style)
        ───────────────────────────────────────── */
        #sortable-list {
            display: flex;
            flex-direction: column;
            gap: 0;
            position: relative;
        }

        /* Vertical connector line */
        #sortable-list::before {
            content: '';
            position: absolute;
            left: 20px;
            top: 24px;
            bottom: 24px;
            width: 2px;
            background: linear-gradient(to bottom, var(--accent-mid), transparent);
            pointer-events: none;
            z-index: 0;
        }

        .course-row-wrap {
            display: flex;
            align-items: flex-start;
            gap: 0;
            position: relative;
            z-index: 1;
            padding: 0 0 12px;
        }
        .course-row-wrap:last-child { padding-bottom: 0; }

        /* Step node */
        .course-step-node {
            width: 42px;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding-top: 14px;
        }
        .step-circle {
            width: 22px; height: 22px;
            border-radius: 50%;
            background: var(--surface);
            border: 2px solid var(--accent);
            display: flex; align-items: center; justify-content: center;
            font-size: 9px;
            font-weight: 900;
            color: var(--accent);
            transition: all 0.15s;
            flex-shrink: 0;
        }
        .course-row:hover .step-circle {
            background: var(--accent);
            color: #fff;
        }

        /* Course card */
        .course-row {
            flex: 1;
            display: flex;
            align-items: center;
            gap: 12px;
            background: var(--surface);
            border: 1.5px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 12px 14px;
            transition: all 0.15s;
            cursor: default;
        }
        .course-row:hover {
            border-color: var(--accent-mid);
            box-shadow: 0 4px 16px rgba(79,110,247,0.08);
            transform: translateX(2px);
        }
        .sortable-ghost .course-row {
            opacity: 0;
        }
        .sortable-ghost .step-circle { opacity: 0; }

        .drag-handle {
            cursor: grab;
            color: var(--border);
            flex-shrink: 0;
            display: flex;
            align-items: center;
            padding: 4px;
            border-radius: 6px;
            transition: all 0.15s;
        }
        .drag-handle:active { cursor: grabbing; }
        .course-row:hover .drag-handle {
            color: var(--text-3);
            background: var(--surface-2);
        }
        .drag-handle svg { width: 14px; height: 14px; }

        .course-thumb {
            width: 50px; height: 36px;
            border-radius: var(--radius-sm);
            object-fit: cover;
            border: 1px solid var(--border-soft);
            flex-shrink: 0;
        }
        @media (max-width: 580px) { .course-thumb { display: none; } }

        .course-info { flex: 1; min-width: 0; }
        .course-stage-label {
            font-size: 9.5px;
            font-weight: 800;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            color: var(--accent);
            margin-bottom: 2px;
        }
        .course-title {
            font-size: 13.5px;
            font-weight: 700;
            color: var(--text-1);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .course-row-right {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
        }
        .req-badge {
            font-size: 9.5px;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            padding: 3px 8px;
            border-radius: 5px;
        }
        .req-badge.required { background: var(--red-soft); color: var(--red); border: 1px solid #fecaca; }
        .req-badge.optional { background: var(--surface-2); color: var(--text-3); border: 1px solid var(--border); }

        .ep-remove-btn {
            width: 30px; height: 30px;
            display: flex; align-items: center; justify-content: center;
            background: var(--red-soft);
            color: var(--red);
            border-radius: var(--radius-sm);
            text-decoration: none;
            border: 1px solid #fecaca;
            flex-shrink: 0;
            transition: all 0.15s;
        }
        .ep-remove-btn:hover { background: var(--red); color: #fff; border-color: var(--red); }
        .ep-remove-btn svg { width: 13px; height: 13px; }

        /* Empty state */
        .seq-empty {
            text-align: center;
            padding: 56px 24px;
            border: 1.5px dashed var(--border);
            border-radius: var(--radius-lg);
            background: var(--surface-2);
        }
        .seq-empty-icon {
            width: 56px; height: 56px;
            background: var(--surface);
            border-radius: var(--radius);
            display: flex; align-items: center; justify-content: center;
            margin: 0 auto 14px;
            border: 1px solid var(--border);
        }
        .seq-empty-icon svg { width: 24px; height: 24px; color: var(--text-3); }
        .seq-empty-title { font-size: 15px; font-weight: 700; color: var(--text-2); margin-bottom: 4px; }
        .seq-empty-sub   { font-size: 13px; color: var(--text-3); }

        /* ─────────────────────────────────────────
           MODALS
        ───────────────────────────────────────── */
        .ep-modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(10,12,18,0.6);
            backdrop-filter: blur(4px);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .ep-modal-overlay.open { display: flex; animation: fadeIn 0.2s ease; }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        .ep-modal {
            background: var(--surface);
            border-radius: var(--radius-xl);
            width: 100%;
            max-width: 500px;
            box-shadow: var(--shadow-lg);
            border: 1px solid var(--border);
            animation: modalUp 0.25s cubic-bezier(0.16,1,0.3,1);
            overflow: hidden;
        }
        @keyframes modalUp {
            from { opacity: 0; transform: translateY(20px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        .ep-modal-head {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 20px 24px;
            border-bottom: 1px solid var(--border-soft);
        }
        .ep-modal-head-icon {
            width: 36px; height: 36px;
            border-radius: var(--radius);
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
        }
        .ep-modal-head-icon svg { width: 17px; height: 17px; }
        .ep-modal-head-icon.blue { background: var(--accent-soft); color: var(--accent); }
        .ep-modal-head-icon.green { background: var(--green-soft); color: var(--green); }
        .ep-modal-head-icon.purple { background: var(--purple-soft); color: var(--purple); }
        .ep-modal-head-title { font-size: 15.5px; font-weight: 800; color: var(--text-1); }
        .ep-modal-head-sub { font-size: 12px; color: var(--text-3); margin-top: 1px; }
        .ep-modal-close {
            margin-left: auto;
            width: 30px; height: 30px;
            background: var(--surface-2);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            color: var(--text-3);
            transition: all 0.15s;
        }
        .ep-modal-close:hover { background: var(--red-soft); border-color: #fecaca; color: var(--red); }
        .ep-modal-close svg { width: 12px; height: 12px; }
        .ep-modal-body { padding: 24px; }

        /* Modal add row */
        .ep-modal-add-row {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            padding-bottom: 20px;
            border-bottom: 1px solid var(--border-soft);
        }
        .ep-modal-add-row input { flex: 1; }
        .ep-modal-add-btn {
            background: var(--accent);
            color: #fff;
            border: none;
            border-radius: var(--radius);
            padding: 10px 18px;
            font-size: 13px;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s;
        }
        .ep-modal-add-btn:hover { background: #3B56D9; }
        .ep-modal-add-btn.green { background: var(--green); }
        .ep-modal-add-btn.green:hover { background: #1aab67; }
        .ep-modal-add-btn.purple { background: var(--purple); }
        .ep-modal-add-btn.purple:hover { background: #7c3aed; }

        /* Item list in modals */
        .ep-item-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
            max-height: 280px;
            overflow-y: auto;
            scrollbar-width: thin;
            scrollbar-color: var(--border) transparent;
        }
        .ep-item-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--surface-2);
            border: 1.5px solid var(--border-soft);
            border-radius: var(--radius);
            padding: 10px 14px;
            transition: border-color 0.15s;
        }
        .ep-item-row:hover { border-color: var(--border); }
        .ep-item-text {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-1);
        }
        .ep-item-del {
            background: none;
            border: none;
            cursor: pointer;
            color: var(--border);
            padding: 5px;
            border-radius: 6px;
            transition: all 0.15s;
            display: flex;
            align-items: center;
        }
        .ep-item-del:hover { color: var(--red); background: var(--red-soft); }
        .ep-item-del svg { width: 14px; height: 14px; }
        .ep-item-list-empty {
            text-align: center;
            font-size: 12px;
            color: var(--text-3);
            padding: 20px;
            font-style: italic;
        }

        /* ─────────────────────────────────────────
           NIGHT MODE extras
        ───────────────────────────────────────── */
        html.night-mode body { background: var(--bg); color: var(--text-1); }
        html.night-mode .main_content { background: var(--bg) !important; }

        /* ─────────────────────────────────────────
           RESPONSIVE
        ───────────────────────────────────────── */
        @media (max-width: 640px) {
            .ep-page { padding: 16px 14px 60px; }
            .ep-header { flex-wrap: wrap; }
            .ep-header-title { font-size: 19px; }
            .ep-header-actions { flex-wrap: wrap; }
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
        <div class="ep-page">

            <!-- Toast -->
            <?php if (is_array($message) && !empty($message)):
                $icons = [
                    'success' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 8l3.5 3.5L13 5"/></svg>',
                    'info'    => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="8" cy="8" r="6"/><path d="M8 5v3l2 2"/></svg>',
                    'warning' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M8 2l6.5 11H1.5L8 2z"/><path d="M8 7v3M8 11.5v.5"/></svg>',
                ];
                $labels = ['success' => 'Success', 'info' => 'Info', 'warning' => 'Notice'];
            ?>
            <div class="ep-toast <?php echo $message['type']; ?>">
                <div class="ep-toast-icon"><?php echo $icons[$message['type']] ?? ''; ?></div>
                <div class="ep-toast-content">
                    <div class="ep-toast-label"><?php echo $labels[$message['type']] ?? $message['type']; ?></div>
                    <?php echo htmlspecialchars($message['text']); ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Page Header -->
            <div class="ep-header">
                <div class="ep-header-left">
                    <a href="manage-paths.php" class="ep-back-btn" title="Back to roadmaps">
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10 3L5 8l5 5"/></svg>
                    </a>
                    <div>
                        <div class="ep-header-eyebrow">
                            <?php echo ($path_id > 0) ? 'Editing Roadmap' : 'New Roadmap'; ?>
                        </div>
                        <h1 class="ep-header-title">
                            <?php echo ($path_id > 0)
                                ? htmlspecialchars($path['title'] ?? 'Untitled')
                                : 'Create a learning path'; ?>
                        </h1>
                        <?php if ($path_id > 0): ?>
                        <div style="display:flex; align-items:center; gap:8px; margin-top:4px;">
                            <span class="ep-path-id-badge">
                                <svg width="9" height="9" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M2 4h12M2 8h8M2 12h5"/></svg>
                                ID: <?php echo $path_id; ?>
                            </span>
                            <?php if ($path['is_active']): ?>
                            <span class="ep-path-id-badge" style="color:#0d7a48; border-color:var(--green-mid); background:var(--green-soft);">
                                <svg width="9" height="9" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="8" cy="8" r="6" fill="currentColor" stroke="none" opacity="0.2"/><path d="M5 8l2 2 4-4"/></svg>
                                Live
                            </span>
                            <?php else: ?>
                            <span class="ep-path-id-badge" style="color:var(--amber); border-color:#fde68a; background:var(--amber-soft);">
                                <svg width="9" height="9" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 2l.5.5M8 6v2M8 10v.5"/><circle cx="8" cy="8" r="6" stroke="currentColor" stroke-width="1.5"/></svg>
                                Draft
                            </span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="ep-header-actions">
                    <button class="ep-header-btn green" onclick="document.getElementById('modal-manage-skills').classList.add('open'); return false;">
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 2v12M2 8h12"/><circle cx="8" cy="8" r="6"/></svg>
                        Manage Skills
                    </button>
                    <button class="ep-header-btn purple" onclick="document.getElementById('modal-manage-interests').classList.add('open'); return false;">
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 2l1.5 3.5L13 6l-2.5 2.5.5 3.5L8 10.5l-3 1.5.5-3.5L3 6l3.5-.5L8 2z"/></svg>
                        Manage Interests
                    </button>
                </div>
            </div>

            <!-- ── MAIN LAYOUT ── -->
            <div class="ep-layout">
			
			<!-- ── NEW: ONBOARDING MATCHMAKER (GOAL -> INTEREST -> PATH) ── -->
<div class="ep-card mb-8">
    <div class="ep-card-header">
        <div class="ep-card-header-left">
            <div class="ep-card-icon purple">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 2l1.5 3.5L13 6l-2.5 2.5.5 3.5L8 10.5l-3 1.5.5-3.5L3 6l3.5-.5L8 2z"/></svg>
            </div>
            <div>
                <div class="ep-card-title">Onboarding Matchmaker</div>
                <div class="ep-card-subtitle">Map Goals and Interests to specific Roadmaps</div>
            </div>
        </div>
    </div>
    
    <div class="ep-card-body">
        <!-- Add New Rule Form -->
        <form method="POST" class="bg-gray-50 p-6 rounded-2xl border border-gray-200 mb-8">
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
                <div>
                    <label class="field-label">1. Choose Goal</label>
                    <select name="goal_name" required>
                        <?php foreach($available_goals as $g): ?>
                            <option value="<?php echo htmlspecialchars($g); ?>"><?php echo htmlspecialchars($g); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="field-label">2. Interest Title</label>
                    <input type="text" name="interest_name" placeholder="e.g. Content Creator" required>
                </div>
                <div>
                    <label class="field-label">3. Target Path</label>
                    <select name="target_path_id" required>
                        <option value="">— Select Path —</option>
                        <?php while($ap = $active_paths_list->fetch_assoc()): ?>
                            <option value="<?php echo $ap['id']; ?>"><?php echo htmlspecialchars($ap['title']); ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <button type="submit" name="add_onboarding_rule" class="ep-add-btn purple">
                    Add Rule
                </button>
            </div>
        </form>

        <!-- Current Rules Table -->
        <div class="ep-item-list">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="text-[10px] font-black uppercase text-gray-400 border-b">
                        <th class="pb-3">User Goal</th>
                        <th class="pb-3">Student Interest</th>
                        <th class="pb-3">Assigned Roadmap</th>
                        <th class="pb-3 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php while($rule = $onboarding_rules->fetch_assoc()): ?>
                    <tr>
                        <td class="py-3 font-medium text-gray-500"><?php echo $rule['goal_name']; ?></td>
                        <td class="py-3 font-bold text-gray-900"><?php echo $rule['interest_name']; ?></td>
                        <td class="py-3">
                            <span class="text-blue-600 font-bold bg-blue-50 px-2 py-1 rounded-md text-[10px] uppercase">
                                <?php echo $rule['path_name'] ?: 'Path Deleted'; ?>
                            </span>
                        </td>
                        <td class="py-3 text-right">
                            <a href="?id=<?php echo $path_id; ?>&delete_rule=<?php echo $rule['id']; ?>" class="text-red-400 hover:text-red-600"><ion-icon name="trash-outline"></ion-icon></a>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

                <!-- ── LEFT: PATH IDENTITY ── -->
                <div>
                    <form method="POST" enctype="multipart/form-data">
                        <div class="ep-card">
                            <div class="ep-card-header">
                                <div class="ep-card-header-left">
                                    <div class="ep-card-icon blue">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 2h4v4H2zM10 2h4v4h-4zM2 10h4v4H2zM10 10h4v4h-4z"/></svg>
                                    </div>
                                    <div>
                                        <div class="ep-card-title">Path Identity</div>
                                        <div class="ep-card-subtitle">Core details &amp; configuration</div>
                                    </div>
                                </div>
                                <!-- Active toggle -->
                                <div class="status-toggle-wrap" id="status-toggle-wrap">
                                    <label class="toggle-switch">
                                        <input type="checkbox" name="is_active" value="1" id="active-checkbox"
                                            <?php echo (!isset($path) || $path['is_active'] == 1) ? 'checked' : ''; ?>>
                                        <span class="toggle-track"></span>
                                    </label>
                                    <span id="status-label" class="<?php echo (!isset($path) || $path['is_active'] == 1) ? 'on' : ''; ?>">
                                        <?php echo (!isset($path) || $path['is_active'] == 1) ? 'Active' : 'Draft'; ?>
                                    </span>
                                </div>
                            </div>

                            <div class="ep-card-body">

                                <!-- Thumbnail Hero -->
                                <div class="field">
                                    <label class="field-label">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="1" width="14" height="14" rx="2"/><path d="M1 11l4-4 3 3 3-3 4 4"/></svg>
                                        Cover image
                                    </label>
                                    <div class="thumb-hero" id="thumb-hero-preview">
                                        <?php if (!empty($path['thumbnail'])): ?>
                                            <img src="../<?php echo htmlspecialchars($path['thumbnail']); ?>" alt="" id="thumb-preview-img">
                                        <?php else: ?>
                                            <div class="thumb-placeholder-icon">
                                                <svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.5">
                                                    <rect x="4" y="4" width="32" height="32" rx="4"/>
                                                    <path d="M4 27l9-9 7 7 5-5 11 11"/>
                                                    <circle cx="14" cy="14" r="4"/>
                                                </svg>
                                            </div>
                                        <?php endif; ?>
                                        <div class="thumb-overlay">
                                            <div class="thumb-overlay-content">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v12"/></svg>
                                                <span>Upload image</span>
                                            </div>
                                        </div>
                                        <input type="file" name="thumbnail" accept="image/*" class="thumb-upload-trigger" id="thumb-file-input">
                                    </div>
                                </div>

                                <div class="ep-section-label">Basic Info</div>

                                <!-- Title -->
                                <div class="field">
                                    <label class="field-label">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 4h12M2 8h8M2 12h5"/></svg>
                                        Path title
                                    </label>
                                    <input type="text" name="title" value="<?php echo htmlspecialchars($path['title'] ?? ''); ?>"
                                        placeholder="e.g. Data Analytics Masterclass" required>
                                </div>

                                <!-- Active Onboarding Links -->
<div class="field">
    <label class="field-label accent">
        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="6"/><path d="M8 2v12M2 8h12"/></svg>
        Matchmaker Status
    </label>
    <div class="bg-gray-50 p-4 rounded-xl border border-gray-100">
        <?php if($path_id > 0 && $mapped_rules && $mapped_rules->num_rows > 0): ?>
            <p class="text-[10px] font-bold text-gray-400 uppercase mb-3">Linked to these interests:</p>
            <ul class="space-y-2">
                <?php while($mr = $mapped_rules->fetch_assoc()): ?>
                    <li class="text-[11px] font-medium text-gray-600 flex items-center gap-2">
                        <span class="text-blue-600 font-bold bg-blue-50 px-1.5 py-0.5 rounded"><?php echo $mr['goal_name']; ?></span> 
                        <ion-icon name="arrow-forward-outline"></ion-icon> 
                        <span class="text-gray-900 font-bold"><?php echo $mr['interest_name']; ?></span>
                    </li>
                <?php endwhile; ?>
            </ul>
        <?php else: ?>
            <div class="text-center py-2">
                <p class="text-[10px] text-red-400 font-bold italic uppercase">Orphan Path Detected</p>
                <p class="text-[10px] text-gray-400 leading-tight mt-1">This path is not linked to any onboarding goal yet.</p>
            </div>
        <?php endif; ?>
        
        <a href="onboarding-manager.php" class="ep-manage-link blue mt-4 w-full justify-center">
            <ion-icon name="git-network-outline"></ion-icon> Open Matchmaker
        </a>
    </div>
</div>

<div class="field">
    <label class="field-label accent">
        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="6"/><path d="M8 2v12M2 8h12"/></svg>
        Active Onboarding Links
    </label>
    <div class="bg-gray-50 p-4 rounded-xl border border-gray-100">
        <?php if($mapped_interests && $mapped_interests->num_rows > 0): ?>
            <ul class="space-y-2">
                <?php while($mi = $mapped_interests->fetch_assoc()): ?>
                    <li class="text-[11px] font-medium text-gray-600">
                        <span class="text-blue-600 font-bold"><?php echo $mi['goal_name']; ?></span> 
                        &rarr; <?php echo $mi['interest_name']; ?>
                    </li>
                <?php endwhile; ?>
            </ul>
        <?php else: ?>
            <p class="text-[10px] text-gray-400 italic">This path isn't linked to any onboarding interest yet.</p>
        <?php endif; ?>
        <a href="onboarding-manager.php" class="ep-manage-link blue mt-3 w-full justify-center">
            Go to Matchmaker
        </a>
    </div>
</div>

                                <!-- Difficulty + Duration -->
                                <div class="field-grid-2">
                                    <div class="field">
                                        <label class="field-label">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 12l4-8 4 6 3-4 3 6"/></svg>
                                            Difficulty
                                        </label>
                                        <select name="level">
                                            <option value="Beginner"     <?php echo (($path['level']??'')=='Beginner')     ? 'selected' : ''; ?>>Beginner</option>
                                            <option value="Intermediate" <?php echo (($path['level']??'')=='Intermediate') ? 'selected' : ''; ?>>Intermediate</option>
                                            <option value="Advanced"     <?php echo (($path['level']??'')=='Advanced')     ? 'selected' : ''; ?>>Advanced</option>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label class="field-label">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="6"/><path d="M8 4v4l2.5 2.5"/></svg>
                                            Est. duration
                                        </label>
                                        <input type="text" name="duration"
                                               value="<?php echo htmlspecialchars($path['estimated_duration'] ?? '6-8 Hours'); ?>"
                                               placeholder="e.g. 2 Weeks">
                                    </div>
                                </div>

                                <div class="ep-section-label">Skills &amp; Description</div>

                                <!-- Skills Tagging -->
                                <div class="field">
                                    <div class="label-action-row">
                                        <label class="field-label green" style="margin-bottom:0">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 8l4 4 8-8"/></svg>
                                            Skills you'll gain
                                        </label>
                                        <a href="#" class="ep-manage-link green"
                                           onclick="document.getElementById('modal-manage-skills').classList.add('open'); return false;">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M8 2v12M2 8h12"/></svg>
                                            Add skills
                                        </a>
                                    </div>
                                    <div class="skills-grid-wrap">
                                        <?php if (empty($available_skills) && empty($current_skills)): ?>
                                            <p class="ep-item-list-empty">No skills yet. Add skills using the button above.</p>
                                        <?php else: ?>
                                        <div class="skills-grid">
                                            <?php
                                            // Legacy failsafe: show skills no longer in master list
                                            foreach ($current_skills as $cs) {
                                                if (!in_array($cs, $available_skills)) {
                                                    echo '<label class="skill-check-label">';
                                                    echo '<input type="checkbox" name="skills_gained[]" value="'.htmlspecialchars($cs).'" checked>';
                                                    echo '<span class="skill-check-text">'.htmlspecialchars($cs).'</span>';
                                                    echo '<span class="skill-legacy-tag">Legacy</span>';
                                                    echo '</label>';
                                                }
                                            }
                                            foreach ($available_skills as $sk):
                                                $checked = in_array($sk, $current_skills) ? 'checked' : '';
                                            ?>
                                            <label class="skill-check-label">
                                                <input type="checkbox" name="skills_gained[]" value="<?php echo htmlspecialchars($sk); ?>" <?php echo $checked; ?>>
                                                <span class="skill-check-text"><?php echo htmlspecialchars($sk); ?></span>
                                            </label>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Description -->
                                <div class="field">
                                    <label class="field-label">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 4h12M2 7h10M2 10h8M2 13h5"/></svg>
                                        Description
                                    </label>
                                    <textarea name="description" rows="4"
                                              placeholder="What will students achieve by the end of this path?"><?php echo htmlspecialchars($path['description'] ?? ''); ?></textarea>
                                </div>

                                <div class="ep-section-label">Advanced</div>

                                <!-- Talent Pool -->
                                <div class="field">
                                    <label class="field-label accent">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 2l12 12M8 2h6v6"/></svg>
                                        Talent pool link
                                    </label>
                                    <input type="url" name="talent_pool_url"
                                           value="<?php echo htmlspecialchars($path['talent_pool_url'] ?? ''); ?>"
                                           placeholder="https://forms.gle/... or /career.php">
                                    <p class="field-helper">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="6"/><path d="M8 7v4M8 5v.5"/></svg>
                                        Shown to students after 100% completion of this roadmap.
                                    </p>
                                </div>

                                <button type="submit" name="save_meta" class="ep-save-btn">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M13 2H5L2 5v9a1 1 0 001 1h10a1 1 0 001-1V3a1 1 0 00-1-1z"/>
                                        <path d="M5 2v4h6V2M5 12h6"/>
                                    </svg>
                                    Save path identity
                                </button>

                            </div>
                        </div>
                    </form>
                </div>

                <!-- ── RIGHT: SEQUENCER ── -->
                <div>
                    <?php if ($path_id > 0): ?>

                    <div class="ep-card">
                        <div class="ep-card-header">
                            <div class="ep-card-header-left">
                                <div class="ep-card-icon green">
                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 2h8a1 1 0 011 1v10a1 1 0 01-1 1H4a1 1 0 01-1-1V3a1 1 0 011-1z"/><path d="M5 6h6M5 9h4"/></svg>
                                </div>
                                <div>
                                    <div class="ep-card-title">Course Sequence</div>
                                    <div class="ep-card-subtitle">Drag to reorder stages</div>
                                </div>
                            </div>
                            <span class="seq-count-pill">
                                <?php echo $assigned_courses->num_rows; ?> course<?php echo $assigned_courses->num_rows !== 1 ? 's' : ''; ?>
                            </span>
                        </div>
                        <div class="ep-card-body">

                            <!-- Add Course Form -->
                            <div class="add-course-box">
                                <div class="add-course-box-header">
                                    <div class="add-course-box-header-icon">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M8 2v12M2 8h12"/></svg>
                                    </div>
                                    <span class="add-course-box-title">Append course to roadmap</span>
                                </div>
                                <form method="POST">
                                    <div class="add-course-grid">
                                        <div class="field">
                                            <label class="field-label accent" style="margin-bottom:6px">Course</label>
                                            <select name="course_id" required>
                                                <option value="">Choose course…</option>
                                                <?php
                                                $all_courses->data_seek(0);
                                                while ($c = $all_courses->fetch_assoc()):
                                                ?>
                                                <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['title']); ?></option>
                                                <?php endwhile; ?>
                                            </select>
                                        </div>
                                        <div class="field">
                                            <label class="field-label accent" style="margin-bottom:6px">Stage title</label>
                                            <input type="text" name="stage_name" placeholder="e.g. Stage 1: Foundation" required>
                                        </div>
                                        <div class="add-course-actions">
                                            <label class="req-check-label">
                                                <input type="checkbox" name="is_required" value="1" checked>
                                                Required
                                            </label>
                                            <button type="submit" name="add_course" class="ep-add-btn">
                                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M8 2v12M2 8h12"/></svg>
                                                Add
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            </div>

                            <!-- Sortable Course List -->
                            <div id="sortable-list">
                                <?php if ($assigned_courses && $assigned_courses->num_rows > 0): ?>
                                    <?php $step = 0; while ($item = $assigned_courses->fetch_assoc()):
                                        $step++;
                                        $is_req = isset($item['is_required']) ? $item['is_required'] : 1;
                                    ?>
                                    <div class="course-row-wrap" data-id="<?php echo $item['id']; ?>">
                                        <div class="course-step-node">
                                            <div class="step-circle order-num-circle"><?php echo $step; ?></div>
                                        </div>
                                        <div class="course-row">
                                            <div class="drag-handle" title="Drag to reorder">
                                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8">
                                                    <circle cx="5.5" cy="4" r="1"/><circle cx="10.5" cy="4" r="1"/>
                                                    <circle cx="5.5" cy="8" r="1"/><circle cx="10.5" cy="8" r="1"/>
                                                    <circle cx="5.5" cy="12" r="1"/><circle cx="10.5" cy="12" r="1"/>
                                                </svg>
                                            </div>

                                            <?php if (!empty($item['thumbnail'])): ?>
                                            <img class="course-thumb"
                                                 src="../<?php echo str_replace('../', '', htmlspecialchars($item['thumbnail'])); ?>"
                                                 alt="">
                                            <?php endif; ?>

                                            <div class="course-info">
                                                <div class="course-stage-label"><?php echo htmlspecialchars($item['stage_title']); ?></div>
                                                <div class="course-title"><?php echo htmlspecialchars($item['title']); ?></div>
                                            </div>

                                            <div class="course-row-right">
                                                <span class="req-badge <?php echo $is_req ? 'required' : 'optional'; ?>">
                                                    <?php echo $is_req ? 'Required' : 'Optional'; ?>
                                                </span>
                                                <a href="?id=<?php echo $path_id; ?>&remove_course=<?php echo $item['id']; ?>"
                                                   onclick="return confirm('Remove this course from the sequence?')"
                                                   class="ep-remove-btn" title="Remove course">
                                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M2 4h12M5 4V2h6v2M6 7v5M10 7v5M3 4l1 9a1 1 0 001 1h6a1 1 0 001-1l1-9"/>
                                                    </svg>
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <div class="seq-empty">
                                        <div class="seq-empty-icon">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                                                <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                                            </svg>
                                        </div>
                                        <div class="seq-empty-title">No courses yet</div>
                                        <p class="seq-empty-sub">Use the form above to add the first course to this roadmap.</p>
                                    </div>
                                <?php endif; ?>
                            </div>

                        </div>
                    </div>

                    <?php else: ?>

                    <!-- Locked State -->
                    <div class="seq-locked">
                        <div class="seq-locked-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                                <path d="M12 17a1 1 0 100-2 1 1 0 000 2z"/>
                                <path d="M17 9V7A5 5 0 007 7v2"/>
                                <rect x="3" y="9" width="18" height="13" rx="2"/>
                            </svg>
                        </div>
                        <div class="seq-locked-title">Sequencer locked</div>
                        <p class="seq-locked-desc">Fill out the path identity on the left and save to unlock course sequencing.</p>
                    </div>

                    <?php endif; ?>
                </div>

            </div><!-- /.ep-layout -->
        </div><!-- /.ep-page -->

        <?php include 'includes/footer_content.php'; ?>
    </div>

    <?php include 'includes/sidebar.php'; ?>
</div>

<!-- ── MANAGE GOALS MODAL ── -->
<div id="goals-modal" class="ep-modal-overlay" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="ep-modal">
        <div class="ep-modal-head">
            <div class="ep-modal-head-icon blue">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><circle cx="8" cy="8" r="6"/><circle cx="8" cy="8" r="2"/><path d="M8 2v2M8 12v2M2 8h2M12 8h2"/></svg>
            </div>
            <div>
                <div class="ep-modal-head-title">User Goals</div>
                <div class="ep-modal-head-sub">Manage available learning goals</div>
            </div>
            <button class="ep-modal-close" onclick="document.getElementById('goals-modal').classList.remove('open')">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 4l8 8M12 4l-8 8"/></svg>
            </button>
        </div>
        <div class="ep-modal-body">
            <form method="POST" class="ep-modal-add-row">
                <input type="text" name="new_goal_name" placeholder="e.g. Become a UI/UX Designer" required>
                <button type="submit" name="add_goal" class="ep-modal-add-btn">Add goal</button>
            </form>
            <div class="ep-item-list">
                <?php if (!empty($available_goals)): foreach ($available_goals as $g): ?>
                <div class="ep-item-row">
                    <span class="ep-item-text"><?php echo htmlspecialchars($g); ?></span>
                    <form method="POST" onsubmit="return confirm('Remove this goal?')">
                        <input type="hidden" name="delete_goal_name" value="<?php echo htmlspecialchars($g); ?>">
                        <button type="submit" name="delete_goal" class="ep-item-del" title="Remove goal">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M2 4h12M5 4V2h6v2M6 7v5M10 7v5M3 4l1 9a1 1 0 001 1h6a1 1 0 001-1l1-9"/>
                            </svg>
                        </button>
                    </form>
                </div>
                <?php endforeach; else: ?>
                <p class="ep-item-list-empty">No goals yet. Add one above.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── MANAGE SKILLS MODAL ── -->
<div id="modal-manage-skills" class="ep-modal-overlay" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="ep-modal">
        <div class="ep-modal-head">
            <div class="ep-modal-head-icon green">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 8l4 4 8-8"/></svg>
            </div>
            <div>
                <div class="ep-modal-head-title">Path Skills</div>
                <div class="ep-modal-head-sub">Add or remove skills from the catalog</div>
            </div>
            <button class="ep-modal-close" onclick="document.getElementById('modal-manage-skills').classList.remove('open')">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 4l8 8M12 4l-8 8"/></svg>
            </button>
        </div>
        <div class="ep-modal-body">
            <form method="POST" class="ep-modal-add-row">
                <input type="text" name="new_skill_name" placeholder="e.g. Data Visualization" required>
                <button type="submit" name="add_skill" class="ep-modal-add-btn green">Add skill</button>
            </form>
            <div class="ep-item-list">
                <?php if (!empty($available_skills)): foreach ($available_skills as $sk): ?>
                <div class="ep-item-row">
                    <span class="ep-item-text"><?php echo htmlspecialchars($sk); ?></span>
                    <form method="POST" class="m-0"
                          onsubmit="return confirm('Remove this skill? Existing paths using it will keep it as legacy text.');">
                        <input type="hidden" name="delete_skill_name" value="<?php echo htmlspecialchars($sk); ?>">
                        <button type="submit" name="delete_skill" class="ep-item-del" title="Remove">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M2 4h12M5 4V2h6v2M6 7v5M10 7v5M3 4l1 9a1 1 0 001 1h6a1 1 0 001-1l1-9"/>
                            </svg>
                        </button>
                    </form>
                </div>
                <?php endforeach; else: ?>
                <p class="ep-item-list-empty">No skills found. Add one above.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── MANAGE INTERESTS MODAL ── -->
<div id="modal-manage-interests" class="ep-modal-overlay" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="ep-modal">
        <div class="ep-modal-head">
            <div class="ep-modal-head-icon purple">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 2l1.5 3.5L13 6l-2.5 2.5.5 3.5L8 10.5l-3 1.5.5-3.5L3 6l3.5-.5L8 2z"/></svg>
            </div>
            <div>
                <div class="ep-modal-head-title">Interest Areas</div>
                <div class="ep-modal-head-sub">Shown during student onboarding</div>
            </div>
            <button class="ep-modal-close" onclick="document.getElementById('modal-manage-interests').classList.remove('open')">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 4l8 8M12 4l-8 8"/></svg>
            </button>
        </div>
        <div class="ep-modal-body">
            <form method="POST" class="ep-modal-add-row">
                <input type="text" name="new_interest_name" placeholder="e.g. UI/UX Design" required>
                <button type="submit" name="add_interest" class="ep-modal-add-btn purple">Add interest</button>
            </form>
            <div class="ep-item-list">
                <?php if (!empty($available_interests)): foreach ($available_interests as $int): ?>
                <div class="ep-item-row">
                    <span class="ep-item-text"><?php echo htmlspecialchars($int); ?></span>
                    <form method="POST" class="m-0"
                          onsubmit="return confirm('Are you sure you want to remove this interest area?');">
                        <input type="hidden" name="delete_interest_name" value="<?php echo htmlspecialchars($int); ?>">
                        <button type="submit" name="delete_interest" class="ep-item-del" title="Remove">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M2 4h12M5 4V2h6v2M6 7v5M10 7v5M3 4l1 9a1 1 0 001 1h6a1 1 0 001-1l1-9"/>
                            </svg>
                        </button>
                    </form>
                </div>
                <?php endforeach; else: ?>
                <p class="ep-item-list-empty">No interest areas yet. Add one above.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
<script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>

<script>
    // ── Active / Draft toggle ──
    const activeCheckbox  = document.getElementById('active-checkbox');
    const statusLabel     = document.getElementById('status-label');
    const statusWrap      = document.getElementById('status-toggle-wrap');

    function syncToggle() {
        if (activeCheckbox.checked) {
            statusLabel.textContent = 'Active';
            statusLabel.classList.add('on');
            statusWrap.classList.add('is-active');
        } else {
            statusLabel.textContent = 'Draft';
            statusLabel.classList.remove('on');
            statusWrap.classList.remove('is-active');
        }
    }
    if (activeCheckbox) { syncToggle(); activeCheckbox.addEventListener('change', syncToggle); }

    // ── Thumbnail preview ──
    const thumbInput = document.getElementById('thumb-file-input');
    const thumbHero  = document.getElementById('thumb-hero-preview');
    if (thumbInput) {
        thumbInput.addEventListener('change', function () {
            const file = this.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function (e) {
                // Remove placeholder icon if present
                const placeholder = thumbHero.querySelector('.thumb-placeholder-icon');
                if (placeholder) placeholder.remove();
                // Create or update preview img
                let img = thumbHero.querySelector('#thumb-preview-img');
                if (!img) {
                    img = document.createElement('img');
                    img.id = 'thumb-preview-img';
                    thumbHero.insertBefore(img, thumbHero.firstChild);
                }
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        });
    }

    // ── Drag & Drop Sequencer ──
    const sortableEl = document.getElementById('sortable-list');
    if (sortableEl && sortableEl.querySelectorAll('.course-row-wrap').length > 0) {
        Sortable.create(sortableEl, {
            animation: 200,
            handle: '.drag-handle',
            ghostClass: 'sortable-ghost',
            onEnd: function () {
                // Update visual step numbers in circles
                sortableEl.querySelectorAll('.order-num-circle').forEach((el, i) => {
                    el.textContent = i + 1;
                });

                // Persist new order via AJAX
                const order = [];
                sortableEl.querySelectorAll('.course-row-wrap').forEach((row, i) => {
                    const id = row.getAttribute('data-id');
                    if (id) order.push({ id, pos: i + 1 });
                });

                if (order.length > 0) {
                    fetch('ajax_update_path_order.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(order)
                    })
                    .then(r => r.json())
                    .then(data => {
                        if (data.status === 'success' && typeof UIkit !== 'undefined') {
                            UIkit.notification({ message: '✓ Order saved', status: 'success', pos: 'bottom-right', timeout: 2000 });
                        }
                    })
                    .catch(err => console.error('Order save failed:', err));
                }
            }
        });
    }
</script>
</body>
</html>