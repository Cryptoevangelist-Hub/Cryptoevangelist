<?php
session_start();
require_once 'db.php';
require_once 'includes/recommendation_helper.php';

// ============================================================
// HELPER FUNCTION — declare BEFORE first use
// ============================================================
function get_count($conn, $sql) {
    $res = $conn->query($sql);
    return ($res) ? (int)$res->fetch_row()[0] : 0;
}

// ============================================================
// 1. SECURITY & ONBOARDING GATEKEEPER
// ============================================================
if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }
$user_id = (int)$_SESSION['user_id'];

$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$user_data = $u_stmt->get_result()->fetch_assoc();

if (!$user_data || $user_data['onboarding_completed'] == 0) {
    header("Location: onboarding.php"); exit;
}

// ============================================================
// 2. MULTI-PATH & DIPLOMA LOGIC
// ============================================================
$path_id          = 0;
$path_info        = null;
$active_paths_count = 0;

$path_query = "SELECT lp.*, ulp.last_accessed 
               FROM user_learning_paths ulp 
               JOIN learning_paths lp ON ulp.path_id = lp.id 
               WHERE ulp.user_id = $user_id AND ulp.status = 'Active' 
               ORDER BY ulp.last_accessed DESC LIMIT 1";
$path_res = $conn->query($path_query);

if ($path_res && $path_res->num_rows > 0) {
    $path_info  = $path_res->fetch_assoc();
    $path_id    = (int)$path_info['id'];
    $active_paths_count = get_count($conn, "SELECT COUNT(*) FROM user_learning_paths WHERE user_id = $user_id AND status = 'Active'");
} else {
    $path_id = (int)($user_data['assigned_learning_path_id'] ?? 0);
    if ($path_id > 0) {
        $path_info = $conn->query("SELECT * FROM learning_paths WHERE id = $path_id")->fetch_assoc();
    }
}

// ============================================================
// 3. PATH PROGRESS CALCULATION
// ============================================================
$path_courses       = [];
$path_percent       = 0;
$completed_count    = 0;
$total_path_courses = 0;
$current_course     = null;
$next_unlock        = null;
$is_mastered        = false;

if ($path_id > 0 && $path_info) {
    $c_res = $conn->query("SELECT lpc.*, c.title, c.thumbnail, c.short_description 
                           FROM learning_path_courses lpc 
                           JOIN courses c ON lpc.course_id = c.id 
                           WHERE lpc.learning_path_id = $path_id 
                           ORDER BY lpc.order_number ASC");
    while ($row = $c_res->fetch_assoc()) {
        $cid = (int)$row['course_id'];
        $row['total_lessons']     = get_count($conn, "SELECT COUNT(id) FROM lessons WHERE course_id = $cid");
        $row['completed_lessons'] = get_count($conn, "SELECT COUNT(DISTINCT lesson_id) FROM course_progress WHERE user_id = $user_id AND course_id = $cid AND completed_at IS NOT NULL");
        $is_done                  = ($conn->query("SELECT id FROM certificates WHERE user_id = $user_id AND course_id = $cid")->num_rows > 0);
        $row['is_completed']      = $is_done;

        if ($is_done) {
            $completed_count++;
        } elseif ($current_course === null) {
            $current_course = $row;
        } elseif ($next_unlock === null) {
            $next_unlock = $row;
        }
        $path_courses[] = $row;
    }
    $total_path_courses = count($path_courses);
    $path_percent = ($total_path_courses > 0) ? round(($completed_count / $total_path_courses) * 100) : 0;
    if ($path_percent >= 100 && $total_path_courses > 0) $is_mastered = true;
}

// ============================================================
// 4. CELEBRATION TRIGGER
// ============================================================
$show_celebration = false;
if ($is_mastered && !isset($_SESSION['celebration_shown'][$path_id])) {
    $show_celebration = true;
    $_SESSION['celebration_shown'][$path_id] = true;
}

// 3. FETCH RECENT ACHIEVEMENT (The Timestamp Battle Engine)
$last_cert = $conn->query("SELECT c.*, co.title FROM certificates c JOIN courses co ON c.course_id = co.id WHERE c.user_id = $user_id ORDER BY c.issued_at DESC LIMIT 1")->fetch_assoc();

$show_roadmap_diploma = false;
$roadmap_issue_date = null;

if ($is_mastered) {
    // Find the exact date they earned the Master Diploma (Date of the last required certificate in the path)
    $rd_res = $conn->query("SELECT MAX(issued_at) FROM certificates WHERE user_id = $user_id AND course_id IN (SELECT course_id FROM learning_path_courses WHERE learning_path_id = $path_id)");
    $roadmap_issue_date = ($rd_res && $rd_res->num_rows > 0) ? $rd_res->fetch_row()[0] : date('Y-m-d H:i:s');
    
    // THE BATTLE: Is the Roadmap Diploma newer than (or equal to) their overall last certificate?
    if (!$last_cert || strtotime($roadmap_issue_date) >= strtotime($last_cert['issued_at'])) {
        $show_roadmap_diploma = true;
    }
}

if ($show_roadmap_diploma) {
    // 🏆 Roadmap Mastered Variables
    $achievement_title = "Professional Diploma";
    $achievement_desc = "Mastery of " . $path_info['title'];
    $achievement_date = "Completed on " . date('M d, Y', strtotime($roadmap_issue_date));
    
    $master_code = base64_encode($user_id . '-' . $path_id);
    $achievement_link = "master-certificate.php?code=" . $master_code; 
    
    $achievement_cta = "Download Diploma";
    $achievement_icon = "trophy";
} else {
    // 📖 Standalone / Latest Course Variables
    $achievement_title = $last_cert ? "Course Completed!" : "No Achievements Yet";
    $achievement_desc = $last_cert ? $last_cert['title'] : "Finish your first course to earn a certificate.";
    $achievement_date = $last_cert ? "Completed on " . date('M d, Y', strtotime($last_cert['issued_at'])) : "Start learning today";
    $achievement_link = $last_cert ? "certificate-view.php?code=" . $last_cert['certificate_code'] : "courses.php";
    $achievement_cta = $last_cert ? "View Certificate" : "Explore Courses";
    $achievement_icon = $last_cert ? "checkmark-circle" : "ribbon-outline";
}

// ============================================================
// 6. JOB OPPORTUNITY COUNTS
// ============================================================
$count_full_time   = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE job_type = 'Full-time' AND status = 'Active'");
$count_entry       = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE experience_level = 'Entry Level' AND status = 'Active'");
$count_internships = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE job_type = 'Internship' AND status = 'Active'");
$count_remote      = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE location_type = 'Remote' AND status = 'Active'");
$count_nigeria     = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE location_country LIKE '%Nigeria%' AND status = 'Active'");

// ============================================================
// 7. BLOG POSTS
// ============================================================
$blogs = $conn->query("SELECT id, slug, title, image, created_at FROM articles ORDER BY created_at DESC LIMIT 3");

// ============================================================
// 8. SMART RECOMMENDATION ENGINE (Unified Helper)
// ============================================================
// Auto-detects student's latest completion, skips already completed/enrolled items,
// and returns 2 personalized recommendations (or popular fallbacks).
$smart_recommendations = get_smart_recommendations($conn, $user_id, 0, 2);

// ============================================================
// 9. KPI STATS
// ============================================================
$active_enrollments = get_count($conn, "SELECT COUNT(*) FROM enrollments WHERE user_id = $user_id");
$purchases_count    = get_count($conn, "SELECT COUNT(*) FROM orders WHERE user_id = $user_id AND payment_status = 'Paid' AND delivery_status = 'Delivered'");
$wishlist_count     = get_count($conn, "SELECT COUNT(*) FROM wishlist WHERE user_id = $user_id");
$job_saves          = get_count($conn, "SELECT COUNT(*) FROM job_bookmarks WHERE user_id = $user_id");
$cert_count         = get_count($conn, "SELECT COUNT(*) FROM certificates WHERE user_id = $user_id");
$forum_posts        = get_count($conn, "SELECT (SELECT COUNT(*) FROM forum_threads WHERE user_id = $user_id) + (SELECT COUNT(*) FROM forum_replies WHERE user_id = $user_id)");

// Readiness gauge CSS degrees
$gauge_deg = round(($path_percent / 100) * 360);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Dashboard – Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">

    <style>
        /* ── ROOT TOKENS ───────────────────────────────────────── */
        :root {
            --bg:           #f0f4ff;
            --surface:      #ffffff;
            --surface-2:    #f8faff;
            --border:       #e8edf8;
            --border-2:     #d8e2f5;
            --text-1:       #0d1b3e;
            --text-2:       #4a5578;
            --text-3:       #8a93b2;
            --accent:       #2352e8;
            --accent-h:     #1a3fc4;
            --accent-glow:  rgba(35,82,232,0.18);
            --green:        #12b76a;
            --green-bg:     #ecfdf5;
            --green-border: #a7f3d0;
            --yellow:       #f59e0b;
            --yellow-bg:    #fffbeb;
            --purple:       #7c3aed;
            --purple-bg:    #f5f3ff;
            --red:          #ef4444;
            --red-bg:       #fef2f2;
            --radius-sm:    10px;
            --radius-md:    16px;
            --radius-lg:    22px;
            --shadow-sm:    0 1px 3px rgba(13,27,62,0.06),0 1px 2px rgba(13,27,62,0.04);
            --shadow-md:    0 4px 12px rgba(13,27,62,0.08),0 2px 4px rgba(13,27,62,0.04);
            --shadow-lg:    0 12px 32px rgba(13,27,62,0.10),0 4px 8px rgba(13,27,62,0.06);
            --shadow-accent:0 8px 24px rgba(35,82,232,0.22);
        }
        html.night-mode {
            --bg:           #080c18;
            --surface:      #0f1525;
            --surface-2:    #141928;
            --border:       #1e2840;
            --border-2:     #28375a;
            --text-1:       #e8eef8;
            --text-2:       #8898c0;
            --text-3:       #4a5a80;
            --accent:       #4d78ff;
            --accent-h:     #6b90ff;
            --accent-glow:  rgba(77,120,255,0.25);
            --green:        #34d399;
            --green-bg:     rgba(52,211,153,0.08);
            --green-border: rgba(52,211,153,0.2);
            --yellow:       #fbbf24;
            --yellow-bg:    rgba(251,191,36,0.08);
            --purple:       #a78bfa;
            --purple-bg:    rgba(167,139,250,0.08);
            --red:          #f87171;
            --red-bg:       rgba(248,113,113,0.08);
            --shadow-sm:    0 1px 3px rgba(0,0,0,0.3);
            --shadow-md:    0 4px 12px rgba(0,0,0,0.4);
            --shadow-lg:    0 12px 32px rgba(0,0,0,0.5);
            --shadow-accent:0 8px 24px rgba(77,120,255,0.3);
        }

        /* ── BASE ───────────────────────────────────────────────── */
        *, *::before, *::after { box-sizing: border-box; }
        body {
            background: var(--bg);
            font-family: 'Inter', sans-serif;
            color: var(--text-1);
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
        }

        /* ── CARD ───────────────────────────────────────────────── */
        .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-sm);
            transition: box-shadow 0.2s ease, border-color 0.2s ease, transform 0.2s ease;
        }
        .card:hover { box-shadow: var(--shadow-md); border-color: var(--border-2); }
        .card-link:hover { transform: translateY(-2px); }

        /* ── DASHBOARD WRAPPER ─────────────────────────────────── */
        .dash-wrap { max-width: 1320px; margin: 0 auto; padding: 32px 24px; }
        @media (max-width: 768px) { .dash-wrap { padding: 20px 16px; } }

        /* ── GREETING ──────────────────────────────────────────── */
        .greeting-name { color: var(--accent); }
        .greeting-sub  { color: var(--text-3); font-size: 0.875rem; margin-top: 2px; }

        /* ── BUTTONS ───────────────────────────────────────────── */
        .btn-primary {
            display: inline-flex; align-items: center; gap: 8px;
            background: var(--accent); color: #fff;
            padding: 11px 22px; border-radius: var(--radius-sm);
            font-weight: 700; font-size: 0.85rem; border: none;
            box-shadow: var(--shadow-accent);
            transition: background 0.18s, transform 0.15s, box-shadow 0.18s;
            text-decoration: none; cursor: pointer; white-space: nowrap;
        }
        .btn-primary:hover { background: var(--accent-h); transform: translateY(-1px); box-shadow: 0 12px 28px var(--accent-glow); color: #fff; }
        .btn-ghost {
            display: inline-flex; align-items: center; gap: 8px;
            background: var(--surface); color: var(--text-2);
            padding: 11px 20px; border-radius: var(--radius-sm);
            font-weight: 600; font-size: 0.85rem;
            border: 1px solid var(--border-2);
            transition: background 0.18s, border-color 0.18s, color 0.18s;
            text-decoration: none; white-space: nowrap;
        }
        .btn-ghost:hover { background: var(--surface-2); border-color: var(--accent); color: var(--accent); }

        /* ── SECTION HEADER ────────────────────────────────────── */
        .section-hd { display: flex; justify-content: space-between; align-items: center; margin-bottom: 18px; }
        .section-title { font-size: 0.875rem; font-weight: 700; color: var(--text-1); }
        .section-link  { font-size: 0.75rem; font-weight: 700; color: var(--accent); text-decoration: none; }
        .section-link:hover { text-decoration: underline; }

        /* ── KPI CARDS ─────────────────────────────────────────── */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 14px;
            margin-bottom: 32px;
        }
        @media (min-width: 640px) { .kpi-grid { grid-template-columns: repeat(3, 1fr); } }
        @media (min-width: 1024px) { .kpi-grid { grid-template-columns: repeat(7, 1fr); } }

        .kpi-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            padding: 18px 16px;
            box-shadow: var(--shadow-sm);
            transition: all 0.2s ease;
            position: relative; overflow: hidden;
        }
        .kpi-card::before {
            content: ''; position: absolute; top: 0; left: 0; right: 0;
            height: 3px; border-radius: var(--radius-md) var(--radius-md) 0 0;
            background: var(--kpi-color, var(--accent));
            opacity: 0; transition: opacity 0.2s;
        }
        .kpi-card:hover::before { opacity: 1; }
        .kpi-card:hover { box-shadow: var(--shadow-md); transform: translateY(-2px); }
        .kpi-icon {
            width: 38px; height: 38px; border-radius: 10px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.1rem; margin-bottom: 14px;
            background: var(--kpi-bg, #eff6ff);
            color: var(--kpi-color, var(--accent));
        }
        .kpi-value { font-size: 1.65rem; font-weight: 900; color: var(--text-1); line-height: 1; }
        .kpi-label { font-size: 0.725rem; font-weight: 700; color: var(--text-1); margin-top: 6px; }
        .kpi-sub   { font-size: 0.65rem; color: var(--text-3); font-weight: 500; margin-top: 2px; }

        /* ── MAIN GRID ─────────────────────────────────────────── */
        .main-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 24px;
            margin-bottom: 32px;
        }
        @media (min-width: 1024px) {
            .main-grid { grid-template-columns: 5fr 4fr 4fr; }
        }

        /* ── CONTINUE LEARNING ─────────────────────────────────── */
        .course-thumb {
            width: 52px; height: 52px; border-radius: 14px;
            background: linear-gradient(135deg, var(--accent), var(--purple));
            display: flex; align-items: center; justify-content: center;
            color: #fff; font-size: 1.4rem; flex-shrink: 0;
        }
        .progress-bar-track {
            height: 6px; background: var(--border);
            border-radius: 99px; overflow: hidden; margin: 10px 0 6px;
        }
        .progress-bar-fill { height: 100%; border-radius: 99px; background: var(--accent); }
        .progress-bar-fill.green { background: var(--green); }
        .lesson-meta { font-size: 0.7rem; color: var(--text-3); font-weight: 500; }

        .up-next-row {
            display: flex; align-items: center; gap: 12px;
            padding: 14px;
            background: var(--surface-2);
            border-radius: var(--radius-sm);
            border: 1px solid var(--border);
        }
        .up-next-icon {
            width: 38px; height: 38px; border-radius: 10px;
            background: #dbeafe; color: #2563eb;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.1rem; flex-shrink: 0;
        }
        html.night-mode .up-next-icon { background: rgba(37,99,235,0.15); color: #60a5fa; }
        .lock-badge {
            display: flex; align-items: center; gap: 3px;
            font-size: 0.65rem; font-weight: 700; color: var(--text-3);
            background: var(--surface); border: 1px solid var(--border);
            padding: 3px 8px; border-radius: 20px; white-space: nowrap;
        }

        /* ── LEARNING PATH ─────────────────────────────────────── */
        .path-step {
            display: flex; align-items: center; gap: 10px;
            padding: 9px 0;
            border-bottom: 1px solid var(--border);
        }
        .path-step:last-child { border-bottom: none; }
        .step-num {
            width: 24px; height: 24px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 0.65rem; font-weight: 800; flex-shrink: 0;
        }
        .step-done   { background: var(--green); color: #fff; }
        .step-active { background: #dbeafe; color: var(--accent); }
        .step-locked { background: var(--border); color: var(--text-3); }
        html.night-mode .step-active { background: rgba(37,99,235,0.2); color: #60a5fa; }
        .step-text   { font-size: 0.75rem; font-weight: 700; flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .step-status { font-size: 0.65rem; font-weight: 700; white-space: nowrap; display: flex; align-items: center; gap: 3px; }
        .status-done   { color: var(--green); }
        .status-active { color: var(--accent); }
        .status-locked { color: var(--text-3); }

        /* Circular gauge */
        .gauge-wrap {
            position: relative; width: 148px; height: 148px;
            border-radius: 50%;
            background: conic-gradient(var(--accent) <?php echo $gauge_deg; ?>deg, var(--border) 0deg);
            display: flex; align-items: center; justify-content: center;
            margin: 0 auto;
            box-shadow: 0 0 0 4px var(--surface), var(--shadow-sm);
        }
        .gauge-inner {
            position: relative; z-index: 1;
            width: 118px; height: 118px; border-radius: 50%;
            background: var(--surface);
            display: flex; flex-direction: column; align-items: center; justify-content: center;
        }
        .gauge-val  { font-size: 1.9rem; font-weight: 900; color: var(--text-1); line-height: 1; }
        .gauge-unit { font-size: 0.7rem; color: var(--text-3); font-weight: 600; }

        /* ── ACHIEVEMENT ───────────────────────────────────────── */
        .achievement-box {
            border-radius: var(--radius-md);
            padding: 22px;
            background: var(--green-bg);
            border: 1px solid var(--green-border);
            text-align: center;
            display: flex; flex-direction: column; align-items: center;
        }
        .ach-icon {
            width: 56px; height: 56px; border-radius: 50%;
            background: #d1fae5; color: var(--green);
            display: flex; align-items: center; justify-content: center;
            font-size: 1.6rem; margin-bottom: 14px;
            box-shadow: 0 0 0 6px var(--green-bg);
        }
        html.night-mode .ach-icon { background: rgba(52,211,153,0.15); }

        /* ── BOTTOM ROW ────────────────────────────────────────── */
        .bottom-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 24px;
        }
        @media (min-width: 1024px) {
            .bottom-grid { grid-template-columns: 1fr 1fr 1fr; }
        }

        /* ── REC CARDS ─────────────────────────────────────────── */
        .rec-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .rec-card {
            background: var(--surface); border: 1px solid var(--border);
            border-radius: var(--radius-md); padding: 16px 12px;
            text-align: center; text-decoration: none;
            transition: all 0.2s; display: flex; flex-direction: column; align-items: center;
        }
        .rec-card:hover { border-color: var(--accent); box-shadow: var(--shadow-md); transform: translateY(-2px); }
        .rec-thumb {
            width: 48px; height: 48px; border-radius: 50%;
            overflow: hidden; position: relative; margin: 0 auto 10px;
            box-shadow: var(--shadow-sm);
        }
        .rec-thumb img { width: 100%; height: 100%; object-fit: cover; }
        .rec-overlay {
            position: absolute; inset: 0;
            background: rgba(124,58,237,0.55);
            display: flex; align-items: center; justify-content: center;
            color: #fff; font-size: 1rem;
        }
        .rec-cat   { font-size: 0.6rem; font-weight: 800; color: var(--text-3); text-transform: uppercase; letter-spacing: 0.08em; margin-bottom: 4px; }
        .rec-title { font-size: 0.72rem; font-weight: 700; color: var(--text-1); line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .rec-level { font-size: 0.6rem; font-weight: 700; color: var(--green); margin-top: auto; padding-top: 8px; }

        /* ── BLOG POSTS ────────────────────────────────────────── */
        .blog-row {
            display: flex; align-items: center; gap: 14px;
            padding: 12px; border-radius: var(--radius-sm);
            text-decoration: none;
            border: 1px solid transparent;
            transition: all 0.18s;
        }
        .blog-row:hover { background: var(--surface-2); border-color: var(--border); }
        .blog-row:hover .blog-title { color: var(--accent); }
        .blog-img { width: 60px; height: 44px; border-radius: 8px; object-fit: cover; flex-shrink: 0; box-shadow: var(--shadow-sm); }
        .blog-title { font-size: 0.78rem; font-weight: 700; color: var(--text-1); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; transition: color 0.18s; }
        .blog-meta  { font-size: 0.65rem; color: var(--text-3); font-weight: 500; margin-top: 3px; }

        /* ── OPPORTUNITIES ─────────────────────────────────────── */
        .opp-row {
            display: flex; align-items: center; justify-content: space-between;
            padding: 13px 16px;
            border-radius: var(--radius-sm);
            text-decoration: none;
            border: 1px solid var(--border);
            background: var(--surface);
            transition: all 0.18s;
            gap: 12px;
        }
        .opp-row + .opp-row { margin-top: 8px; }
        .opp-row:hover { border-color: var(--accent); background: #f0f4ff; }
        html.night-mode .opp-row:hover { background: rgba(77,120,255,0.08); border-color: var(--accent); }
        .opp-left  { display: flex; align-items: center; gap: 12px; }
        .opp-icon  { font-size: 1.1rem; color: var(--text-3); transition: color 0.18s; flex-shrink: 0; }
        .opp-row:hover .opp-icon { color: var(--accent); }
        .opp-label { font-size: 0.825rem; font-weight: 600; color: var(--text-2); }
        .opp-badge {
            font-size: 0.65rem; font-weight: 800;
            color: var(--text-2); background: var(--surface-2);
            border: 1px solid var(--border-2);
            padding: 3px 10px; border-radius: 99px;
            min-width: 36px; text-align: center;
        }

        /* ── PATH HEADER INFO ──────────────────────────────────── */
        .path-header {
            display: flex; align-items: flex-start; gap: 14px;
            padding: 16px; background: var(--surface-2);
            border-radius: var(--radius-sm); border: 1px solid var(--border);
            margin-bottom: 16px;
        }
        .path-icon {
            width: 48px; height: 48px; border-radius: 12px;
            background: linear-gradient(135deg, var(--accent), var(--purple));
            display: flex; align-items: center; justify-content: center;
            color: #fff; font-size: 1.3rem; flex-shrink: 0;
        }

        /* ── BADGE PILL ────────────────────────────────────────── */
        .badge { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 99px; font-size: 0.65rem; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; }
        .badge-green  { background: var(--green-bg); color: var(--green); border: 1px solid var(--green-border); }
        .badge-accent { background: #eff6ff; color: var(--accent); border: 1px solid #bfdbfe; }
        html.night-mode .badge-accent { background: rgba(77,120,255,0.12); border-color: rgba(77,120,255,0.3); }

        /* ── ANIMATE IN ────────────────────────────────────────── */
        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(16px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .anim-in { animation: fadeUp 0.45s cubic-bezier(0.22,1,0.36,1) both; }
        .delay-1 { animation-delay: 0.05s; }
        .delay-2 { animation-delay: 0.10s; }
        .delay-3 { animation-delay: 0.15s; }
        @media (prefers-reduced-motion: reduce) { .anim-in { animation: none; } }
    </style>

    <script>
        if (localStorage.getItem('gmtNightMode')) document.documentElement.classList.add('night-mode');
    </script>
</head>
<body>

<div id="wrapper" class="is-verticle">
    <?php include 'includes/header.php'; ?>

    <div class="main_content">
        <div class="dash-wrap">

            <!-- ══ GREETING ══════════════════════════════════════════ -->
            <div class="anim-in" style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:16px;margin-bottom:32px;">
                <div>
                    <h1 style="font-size:clamp(1.4rem,3vw,2rem);font-weight:900;line-height:1.15;color:var(--text-1);">
                        <?php echo (date('H') < 12 ? 'Good Morning' : (date('H') < 17 ? 'Good Afternoon' : 'Good Evening')); ?>,
                        <span class="greeting-name"><?php echo htmlspecialchars($user_data['first_name'] ?: $user_data['username']); ?></span> 👋
                    </h1>
                    <p class="greeting-sub">Welcome back to your personalized learning space.</p>
                </div>
                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                    <a href="courses.php" class="btn-primary">
                        <ion-icon name="add-circle-outline"></ion-icon> Start New Course
                    </a>
                    <a href="profile.php" class="btn-ghost">
                        <ion-icon name="person-outline"></ion-icon> View Profile
                    </a>
                </div>
            </div>

            <!-- 🌟 OLD STUDENT INVITE BANNER 
            <?php if ($path_id === 0): ?>
            <div class="anim-in mb-8 p-6 rounded-2xl border border-teal-500/30 bg-gradient-to-r from-blue-900/40 via-[#111827] to-teal-900/30 flex flex-col md:flex-row items-center justify-between gap-6 shadow-xl">
                <div class="flex items-center gap-4 text-center md:text-left">
                    <div class="w-14 h-14 rounded-2xl bg-teal-500/10 text-teal-400 flex items-center justify-center text-3xl flex-shrink-0">
                        <ion-icon name="compass-outline"></ion-icon>
                    </div>
                    <div>
                        <span class="inline-block px-2.5 py-0.5 rounded text-[10px] font-black uppercase tracking-widest bg-teal-500/20 text-teal-300 mb-1">New Feature Available</span>
                        <h3 class="text-lg font-black text-white">Upgrade to a Personalized Career Roadmap</h3>
                        <p class="text-xs text-gray-400 mt-0.5 max-w-xl">
                            Choose your career goal and get a structured, step-by-step path. All courses you've previously completed will be credited to your roadmap automatically!
                        </p>
                    </div>
                </div>
                <a href="path-setup.php" class="btn-primary whitespace-nowrap bg-teal-500 hover:bg-teal-400 text-black font-extrabold px-6 py-3 rounded-xl transition shadow-lg shadow-teal-500/20">
                    Choose My Goal &rarr;
                </a>
            </div>
            <?php endif; ?>

            <!-- ══ KPI GRID ══════════════════════════════════════════ -->
            <div class="kpi-grid anim-in delay-1">
                <?php
                // Added a 7th item to each array for the target URL
                $kpis = [
                    ['Active Courses',   $active_enrollments, 'play',           '#2563eb', '#eff6ff', 'Keep learning',    'my-courses.php'],
                    ['Completed',        $completed_count,    'checkmark-done', '#16a34a', '#dcfce7', 'Great progress!',  'my-courses.php'],
                    ['My Purchases',     $purchases_count,    'bag-handle',     '#4f46e5', '#eef2ff', 'Digital locker',   'my-purchases'],
                    ['Certificates',     $cert_count,         'ribbon',         '#d97706', '#fef3c7', 'View all certs',   'my-certificates.php'],
                    ['Wishlist',         $wishlist_count,     'heart',          '#dc2626', '#fef2f2', 'Saved for later',  'my-wishlist.php'],
                    ['Saved Jobs',       $job_saves,          'briefcase',      '#0d9488', '#f0fdfa', 'Explore jobs',     'my-jobs.php'],
                    ['Forum Posts',      $forum_posts,        'chatbubbles',    '#7c3aed', '#f5f3ff', 'Join discussions', 'forum.php'],
                ];
                foreach ($kpis as $k): ?>
                
                <!-- Changed from <div> to <a> and added the href -->
                <a href="<?php echo $k[6]; ?>" class="kpi-card block hover:-translate-y-1 transition-transform duration-300" style="--kpi-color:<?php echo $k[3]; ?>;--kpi-bg:<?php echo $k[4]; ?>;">
                    <div class="kpi-icon"><ion-icon name="<?php echo $k[2]; ?>"></ion-icon></div>
                    <div class="kpi-value"><?php echo $k[1]; ?></div>
                    <div class="kpi-label"><?php echo $k[0]; ?></div>
                    <div class="kpi-sub"><?php echo $k[5]; ?></div>
                </a>
                
                <?php endforeach; ?>
            </div>

            <!-- ══ MAIN 3-COLUMN GRID ════════════════════════════════ -->
            <div class="main-grid anim-in delay-2">

                <!-- ── COL 1: CONTINUE LEARNING ─────────────────── -->
                <div class="card" style="display:flex;flex-direction:column;overflow:hidden;">

                    <!-- Current Course -->
                    <div style="padding:24px;flex:1;border-bottom:1px solid var(--border);">
                        <div class="section-hd" style="margin-bottom:20px;">
                            <span class="section-title">Continue Learning</span>
                            <a href="my-courses.php" class="section-link">View all →</a>
                        </div>

                        <?php if ($current_course):
                            $curr_prog = ($current_course['total_lessons'] > 0) ? round(($current_course['completed_lessons'] / $current_course['total_lessons']) * 100) : 0;
                        ?>
                        <div style="display:flex;align-items:flex-start;gap:14px;">
                            <div class="course-thumb">
                                <ion-icon name="document-text"></ion-icon>
                            </div>
                            <div style="flex:1;min-width:0;">
                                <h4 style="font-size:0.875rem;font-weight:700;line-height:1.4;margin-bottom:12px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">
                                    <?php echo htmlspecialchars($current_course['title']); ?>
                                </h4>
                                <div class="progress-bar-track">
                                    <div class="progress-bar-fill" style="width:<?php echo $curr_prog; ?>%;"></div>
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
                                    <span class="lesson-meta">Lesson <?php echo $current_course['completed_lessons'] + 1; ?> of <?php echo $current_course['total_lessons']; ?></span>
                                    <span style="font-size:0.7rem;font-weight:800;color:var(--accent);"><?php echo $curr_prog; ?>%</span>
                                </div>
                                <a href="course-watch.php?id=<?php echo (int)$current_course['course_id']; ?>&path_id=<?php echo $path_id; ?>" class="btn-primary" style="padding:9px 18px;font-size:0.78rem;">
                                    <ion-icon name="play"></ion-icon> Continue Lesson
                                </a>
                            </div>
                        </div>
                        <?php else: ?>
                        <div style="padding:24px 0;text-align:center;">
                            <div style="width:52px;height:52px;border-radius:50%;background:var(--surface-2);color:var(--text-3);display:flex;align-items:center;justify-content:center;font-size:1.5rem;margin:0 auto 12px;">
                                <ion-icon name="checkmark-done"></ion-icon>
                            </div>
                            <p style="font-size:0.8rem;font-weight:700;color:var(--text-3);">You're all caught up!</p>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Up Next -->
                    <div style="padding:20px 24px;background:var(--surface-2);">
                        <div style="font-size:0.65rem;font-weight:800;color:var(--text-3);text-transform:uppercase;letter-spacing:0.1em;margin-bottom:12px;">Up Next</div>
                        <?php if ($next_unlock): ?>
                        <div class="up-next-row">
                            <div class="up-next-icon"><ion-icon name="lock-closed"></ion-icon></div>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:0.775rem;font-weight:700;color:var(--text-1);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo htmlspecialchars($next_unlock['title']); ?></div>
                                <div style="font-size:0.65rem;color:var(--text-3);margin-top:2px;">Unlocks after completing current course</div>
                            </div>
                            <div class="lock-badge"><ion-icon name="lock-closed"></ion-icon> Locked</div>
                        </div>
                        <?php else:
                            $rec_course = $conn->query("SELECT id, title FROM courses WHERE status = 'Active' ORDER BY RAND() LIMIT 1")->fetch_assoc();
                            if ($rec_course): ?>
                        <div class="up-next-row">
                            <div class="up-next-icon" style="background:#dbeafe;color:var(--accent);"><ion-icon name="play-circle"></ion-icon></div>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:0.775rem;font-weight:700;color:var(--text-1);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo htmlspecialchars($rec_course['title']); ?></div>
                                <div style="font-size:0.65rem;color:var(--text-3);margin-top:2px;">Recommended for you</div>
                            </div>
                            <a href="course-details.php?id=<?php echo (int)$rec_course['id']; ?>" class="badge badge-accent">View</a>
                        </div>
                        <?php endif; endif; ?>
                    </div>
                </div>

                <!-- ── COL 2: MY LEARNING PATH ───────────────────── -->
                <div class="card" style="padding:24px;display:flex;flex-direction:column;">
                    <div class="section-hd">
                        <span class="section-title" style="display:flex;align-items:center;gap:8px;">
                            <ion-icon name="color-wand" style="color:var(--accent);font-size:1rem;"></ion-icon>
                            My Learning Path
                            <span class="badge badge-green"><?php echo $active_paths_count > 1 ? 'Active' : 'New'; ?></span>
                        </span>
                        <a href="my-path.php" class="section-link"><?php echo $active_paths_count > 1 ? 'All paths →' : 'Full path →'; ?></a>
                    </div>

                    <?php if ($path_id > 0 && $path_info): ?>
                    <!-- Path header -->
                    <div class="path-header">
                        <div class="path-icon"><ion-icon name="map-outline"></ion-icon></div>
                        <div>
                            <div style="font-size:0.825rem;font-weight:700;color:var(--text-1);line-height:1.3;margin-bottom:4px;"><?php echo htmlspecialchars($path_info['title']); ?></div>
                            <div style="font-size:0.7rem;color:var(--green);font-weight:700;"><?php echo htmlspecialchars($path_info['level'] ?? ''); ?> Level</div>
                            <div style="font-size:0.65rem;color:var(--text-3);margin-top:2px;"><?php echo $total_path_courses; ?> Courses · <?php echo htmlspecialchars($path_info['estimated_duration'] ?? ''); ?></div>
                        </div>
                    </div>

                    <!-- Progress bar -->
                    <div style="margin-bottom:16px;">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                            <span style="font-size:0.7rem;font-weight:700;color:var(--text-3);">Overall progress</span>
                            <span style="font-size:0.7rem;font-weight:800;color:var(--green);"><?php echo $path_percent; ?>%</span>
                        </div>
                        <div class="progress-bar-track"><div class="progress-bar-fill green" style="width:<?php echo $path_percent; ?>%;"></div></div>
                    </div>

                    <!-- Steps -->
                    <div style="flex:1;overflow-y:auto;max-height:220px;">
                        <?php foreach ($path_courses as $index => $step):
                            $is_curr = ($current_course && $current_course['course_id'] == $step['course_id']);
                            if ($step['is_completed']) {
                                $nClass = 'step-done'; $tStyle = ''; $sClass = 'status-done'; $sTxt = 'Done ✓';
                            } elseif ($is_curr) {
                                $nClass = 'step-active'; $tStyle = ''; $sClass = 'status-active'; $sTxt = 'In Progress';
                            } else {
                                $nClass = 'step-locked'; $tStyle = 'color:var(--text-3);'; $sClass = 'status-locked'; $sTxt = 'Locked';
                            }
                        ?>
                        <div class="path-step">
                            <div class="step-num <?php echo $nClass; ?>"><?php echo $index + 1; ?></div>
                            <div class="step-text" style="<?php echo $tStyle; ?>"><?php echo htmlspecialchars($step['title']); ?></div>
                            <div class="step-status <?php echo $sClass; ?>"><?php echo $sTxt; ?></div>
                        </div>
                        <?php endforeach; ?>

                        <!-- Talent Pool final step -->
                        <div class="path-step">
                            <div class="step-num <?php echo $is_mastered ? 'step-done' : 'step-locked'; ?>">
                                <ion-icon name="rocket" style="font-size:0.7rem;"></ion-icon>
                            </div>
                            <div class="step-text" style="<?php echo $is_mastered ? '' : 'color:var(--text-3);'; ?>">Join Talent Pool</div>
                            <div class="step-status <?php echo $is_mastered ? 'status-done' : 'status-locked'; ?>"><?php echo $is_mastered ? 'Unlocked' : 'Locked'; ?></div>
                        </div>
                    </div>

                    <a href="my-path.php" class="btn-ghost" style="width:100%;justify-content:center;margin-top:16px;">
                        Continue Learning Path →
                    </a>

                    <?php else: ?>
                    <div style="flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:40px 16px;text-align:center;">
                        <div style="font-size:2.5rem;margin-bottom:12px;">🗺️</div>
                        <h4 style="font-size:0.9rem;font-weight:700;color:var(--text-1);margin-bottom:8px;">No Active Roadmap</h4>
                        <p style="font-size:0.78rem;color:var(--text-3);margin-bottom:20px;">Choose a career goal to get a structured roadmap.</p>
                        <a href="all-paths.php" class="btn-primary">Pick a Roadmap</a>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- ── COL 3: ACHIEVEMENT + READINESS ───────────── -->
                <div style="display:flex;flex-direction:column;gap:20px;">

                   <!-- Achievement -->
                    <div class="card" style="padding:22px;">
                        <div class="section-hd">
                            <span class="section-title">Recent Achievement</span>
                            <!-- THE FIX: Updated to my-certificates.php -->
                            <a href="my-certificates.php" class="section-link">View all →</a>
                        </div>
                        <div class="achievement-box">
                            <div class="ach-icon"><ion-icon name="<?php echo $achievement_icon; ?>"></ion-icon></div>
                            <div style="font-size:0.825rem;font-weight:800;color:var(--text-1);margin-bottom:4px;"><?php echo htmlspecialchars($achievement_title); ?></div>
                            <div style="font-size:0.75rem;font-weight:600;color:var(--text-2);margin-bottom:4px;max-width:200px;text-align:center;line-height:1.4;"><?php echo htmlspecialchars($achievement_desc); ?></div>
                            <div style="font-size:0.65rem;color:var(--text-3);margin-bottom:14px;"><?php echo $achievement_date; ?></div>
                            <a href="<?php echo htmlspecialchars($achievement_link); ?>" class="btn-ghost" style="padding:8px 18px;font-size:0.75rem;">
                                <?php echo $achievement_cta; ?>
                            </a>
                        </div>
                    </div>

                    <!-- Career Readiness Score -->
                    <div class="card" style="padding:22px;flex:1;">
                        <div class="section-hd">
                            <span class="section-title">Career Readiness</span>
                            <a href="my-path.php" class="section-link">Details →</a>
                        </div>

                        <div class="gauge-wrap">
                            <div class="gauge-inner">
                                <div class="gauge-val"><?php echo $path_percent; ?></div>
                                <div class="gauge-unit">/ 100</div>
                            </div>
                        </div>

                        <div style="text-align:center;margin-top:16px;">
                            <div style="font-size:0.875rem;font-weight:800;color:var(--text-1);margin-bottom:4px;">
                                <?php
                                if ($path_percent >= 100) echo '🎉 Fully Mastered!';
                                elseif ($path_percent >= 66) echo '🚀 Great Progress!';
                                elseif ($path_percent >= 33) echo '📈 Keep It Up!';
                                else echo '🌱 Just Getting Started';
                                ?>
                            </div>
                            <p style="font-size:0.72rem;color:var(--text-3);line-height:1.5;max-width:180px;margin:0 auto;">
                                <?php echo $path_percent < 100 ? 'Keep learning to unlock more opportunities.' : 'You\'ve unlocked the full talent pool.'; ?>
                            </p>
                        </div>
                    </div>
                </div>

            </div><!-- /main-grid -->

            <!-- ══ BOTTOM ROW ════════════════════════════════════════ -->
            <div class="bottom-grid anim-in delay-3">

                <!-- Recommended -->
                <div>
                    <div class="section-hd">
                        <div>
                            <div class="section-title">Recommended for You</div>
                            <div style="font-size:0.7rem;color:var(--text-3);margin-top:2px;">Based on your recent activity</div>
                        </div>
                        <a href="courses.php" class="section-link">View all →</a>
                    </div>
                    <div class="rec-grid">
                        <?php foreach ($smart_recommendations as $rec):
                            $thumb   = !empty($rec['thumbnail']) ? str_replace('../', '', $rec['thumbnail']) : 'assets/images/courses/img-1.jpg';
                            $is_path = (($rec['type'] ?? '') === 'path') || !empty($rec['is_path']);
                            $badge   = $rec['badge'] ?? $rec['category'] ?? 'Recommended';
                        ?>
                        <a href="<?php echo htmlspecialchars($rec['url']); ?>" class="rec-card card-link">
                            <div class="rec-thumb">
                                <img src="<?php echo htmlspecialchars($thumb); ?>" alt="<?php echo htmlspecialchars($rec['title']); ?>">
                                <?php if ($is_path): ?>
                                <div class="rec-overlay"><ion-icon name="map"></ion-icon></div>
                                <?php endif; ?>
                            </div>
                            <div class="rec-cat"><?php echo htmlspecialchars($badge); ?></div>
                            <div class="rec-title"><?php echo htmlspecialchars($rec['title']); ?></div>
                            <div class="rec-level"><?php echo htmlspecialchars($rec['level']); ?></div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Blog Posts -->
                <div>
                    <div class="section-hd">
                        <div>
                            <div class="section-title">Latest Blog Posts</div>
                            <div style="font-size:0.7rem;color:var(--text-3);margin-top:2px;">Fresh insights and guides</div>
                        </div>
                        <a href="articles.php" class="section-link">View all →</a>
                    </div>
                    <div style="display:flex;flex-direction:column;gap:4px;">
                        <?php while ($b = $blogs->fetch_assoc()): ?>
                        <a href="article-read.php?id=<?php echo (int)$b['id']; ?>" class="blog-row">
                            <img src="<?php echo htmlspecialchars(str_replace('../', '', $b['image'])); ?>" class="blog-img" alt="<?php echo htmlspecialchars($b['title']); ?>">
                            <div>
                                <div class="blog-title"><?php echo htmlspecialchars($b['title']); ?></div>
                                <div class="blog-meta"><?php echo date('M d, Y', strtotime($b['created_at'])); ?> · 5 min read</div>
                            </div>
                        </a>
                        <?php endwhile; ?>
                    </div>
                </div>

                <!-- Opportunities -->
                <div>
                    <div class="section-hd">
                        <div>
                            <div class="section-title">Opportunities for You</div>
                            <div style="font-size:0.7rem;color:var(--text-3);margin-top:2px;">Open roles &amp; events</div>
                        </div>
                        <a href="career.php" class="section-link">View all →</a>
                    </div>
                    <div>
                        <a href="career.php?loc=nigeria" class="opp-row">
                            <div class="opp-left">
                                <ion-icon name="location-outline" class="opp-icon"></ion-icon>
                                <span class="opp-label">Jobs in Nigeria</span>
                            </div>
                            <span class="opp-badge"><?php echo $count_nigeria; ?></span>
                        </a>
                        <a href="career.php?level[]=Entry+Level" class="opp-row">
                            <div class="opp-left">
                                <ion-icon name="rocket-outline" class="opp-icon"></ion-icon>
                                <span class="opp-label">Entry Level Jobs</span>
                            </div>
                            <span class="opp-badge"><?php echo $count_entry; ?></span>
                        </a>
                        <a href="career.php?type[]=Internship" class="opp-row">
                            <div class="opp-left">
                                <ion-icon name="briefcase-outline" class="opp-icon"></ion-icon>
                                <span class="opp-label">Internships</span>
                            </div>
                            <span class="opp-badge"><?php echo $count_internships; ?></span>
                        </a>
                        <a href="career.php?loc=Remote" class="opp-row">
                            <div class="opp-left">
                                <ion-icon name="laptop-outline" class="opp-icon"></ion-icon>
                                <span class="opp-label">Remote Jobs</span>
                            </div>
                            <span class="opp-badge"><?php echo $count_remote; ?></span>
                        </a>
                        <a href="events.php" class="opp-row">
                            <div class="opp-left">
                                <ion-icon name="calendar-outline" class="opp-icon"></ion-icon>
                                <span class="opp-label">Webinars &amp; Events</span>
                            </div>
                            <ion-icon name="chevron-forward" style="color:var(--text-3);flex-shrink:0;"></ion-icon>
                        </a>
                    </div>
                </div>

            </div><!-- /bottom-grid -->

            <!-- Footer Content (untouched) -->
            <?php include 'includes/footer_content.php'; ?>

        </div><!-- /dash-wrap -->
    </div><!-- /main_content -->

    <?php include 'includes/sidebar.php'; ?>
</div><!-- /wrapper -->

<?php include 'includes/footer.php'; ?>

<!-- ══ CELEBRATION MODAL ════════════════════════════════════════════ -->
<?php if ($show_celebration): ?>
<div id="modal-celebration" uk-modal="bg-close: false">
    <div class="uk-modal-dialog uk-margin-auto-vertical" style="max-width:480px;border-radius:24px;overflow:hidden;border:1px solid var(--border);background:var(--surface);">
        <button class="uk-modal-close-default" type="button" uk-close
                style="position:absolute;top:12px;right:12px;z-index:10;background:rgba(255,255,255,0.2);border-radius:50%;padding:6px;color:#fff;"></button>

        <!-- Hero gradient banner -->
        <div style="background:linear-gradient(135deg,#f59e0b,#d97706);padding:40px 32px;text-align:center;position:relative;overflow:hidden;">
            <div style="position:absolute;top:-20px;right:-20px;width:120px;height:120px;border-radius:50%;background:rgba(255,255,255,0.08);"></div>
            <div style="position:absolute;bottom:-30px;left:-10px;width:90px;height:90px;border-radius:50%;background:rgba(255,255,255,0.06);"></div>
            <div style="font-size:3.5rem;margin-bottom:12px;position:relative;">🏆</div>
            <h2 style="font-size:1.5rem;font-weight:900;color:#fff;margin-bottom:6px;position:relative;">Roadmap Complete!</h2>
            <p style="font-size:0.85rem;color:rgba(255,255,255,0.88);position:relative;">You've mastered all skills in <strong><?php echo htmlspecialchars($path_info['title'] ?? 'your path'); ?></strong></p>
        </div>

        <!-- Action cards -->
        <div style="padding:24px;display:flex;flex-direction:column;gap:12px;background:var(--surface);">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;background:var(--yellow-bg);border:1px solid rgba(245,158,11,0.2);border-radius:var(--radius-md);padding:16px;">
                <div style="display:flex;align-items:center;gap:12px;">
                    <div style="width:42px;height:42px;border-radius:50%;background:rgba(245,158,11,0.15);color:#d97706;display:flex;align-items:center;justify-content:center;font-size:1.2rem;flex-shrink:0;"><ion-icon name="document-text"></ion-icon></div>
                    <div>
                        <div style="font-size:0.825rem;font-weight:800;color:var(--text-1);">Professional Diploma</div>
                        <div style="font-size:0.72rem;color:var(--text-3);margin-top:1px;">Download and share your achievement.</div>
                    </div>
                </div>
                <a href="master-certificate.php?code=<?php echo base64_encode($user_id . '-' . $path_id); ?>" class="bg-yellow-500 hover:bg-yellow-600 text-black font-bold px-4 py-2 rounded-lg text-xs transition shadow-lg shadow-yellow-500/20 whitespace-nowrap">View Diploma</a>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;background:var(--purple-bg);border:1px solid rgba(124,58,237,0.15);border-radius:var(--radius-md);padding:16px;">
                <div style="display:flex;align-items:center;gap:12px;">
                    <div style="width:42px;height:42px;border-radius:50%;background:rgba(124,58,237,0.12);color:var(--purple);display:flex;align-items:center;justify-content:center;font-size:1.2rem;flex-shrink:0;"><ion-icon name="rocket"></ion-icon></div>
                    <div>
                        <div style="font-size:0.825rem;font-weight:800;color:var(--text-1);">Join the Talent Pool</div>
                        <div style="font-size:0.72rem;color:var(--text-3);margin-top:1px;">Get matched with remote job opportunities.</div>
                    </div>
                </div>
                <a href="<?php echo htmlspecialchars($path_info['talent_pool_url'] ?? 'career.php'); ?>" class="btn-primary" style="background:var(--purple);box-shadow:0 4px 12px rgba(124,58,237,0.3);padding:8px 16px;font-size:0.78rem;">Join</a>
            </div>
        </div>
		<!-- Action 3: Start New Roadmap -->
                <div class="bg-gray-50 dark:bg-[#1e293b] p-5 rounded-2xl border border-gray-100 dark:border-gray-700 flex items-center justify-between group hover:border-green-500/50 transition">
                    <div class="flex items-center gap-4">
                        <div class="w-12 h-12 rounded-full bg-green-100 dark:bg-green-500/20 text-green-600 dark:text-green-400 flex items-center justify-center text-2xl shrink-0"><ion-icon name="compass"></ion-icon></div>
                        <div>
                            <h4 class="font-bold text-gray-900 dark:text-white text-sm">Start a New Roadmap</h4>
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">Choose your next career track and keep growing.</p>
                        </div>
                    </div>
                    <a href="all-paths.php" class="bg-green-600 hover:bg-green-700 text-white font-bold px-4 py-2 rounded-lg text-xs transition shadow-lg shadow-green-500/20 whitespace-nowrap">Explore</a>
                </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.6.0/dist/confetti.browser.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    UIkit.modal('#modal-celebration').show();
    var end = Date.now() + 3000;
    (function burst() {
        if (Date.now() > end) return;
        confetti({ particleCount: 40, spread: 360, startVelocity: 28, ticks: 60, zIndex: 99999,
                   origin: { x: 0.2 + Math.random() * 0.6, y: Math.random() * 0.4 } });
        setTimeout(burst, 260);
    })();
});
</script>
<?php endif; ?>

<script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>