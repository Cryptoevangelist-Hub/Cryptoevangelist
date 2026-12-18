<?php
session_start();
require_once 'db.php';

// 1. AUTH CHECK
if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }
$user_id = $_SESSION['user_id'];

// 2. FETCH USER & PATH DATA
$u_stmt = $conn->prepare("SELECT assigned_learning_path_id, user_goal, experience_level FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$user_data = $u_stmt->get_result()->fetch_assoc();

if (empty($user_data['assigned_learning_path_id'])) { 
    header("Location: all-paths.php"); 
    exit; 
}
$path_id = intval($user_data['assigned_learning_path_id']);

// Fetch Path Info
$path = $conn->query("SELECT * FROM learning_paths WHERE id = $path_id")->fetch_assoc();
$talent_pool_link = !empty($path['talent_pool_url']) ? $path['talent_pool_url'] : 'career.php';

// 3. FETCH ROADMAP STAGES & CALCULATE REAL STATS
$c_sql = "SELECT lpc.*, c.title, c.short_description, c.thumbnail, c.id as course_real_id 
          FROM learning_path_courses lpc 
          JOIN courses c ON lpc.course_id = c.id 
          WHERE lpc.learning_path_id = $path_id 
          ORDER BY lpc.order_number ASC";
$path_courses_res = $conn->query($c_sql);

$roadmap = [];
$completed_count = 0;
$first_unlocked_course_id = 0;
$has_started_any = false;

$prog_check_sql = "SELECT id FROM course_progress WHERE user_id = $user_id AND course_id IN (SELECT course_id FROM learning_path_courses WHERE learning_path_id = $path_id) LIMIT 1";
if ($conn->query($prog_check_sql)->num_rows > 0) {
    $has_started_any = true;
}

$next_recommended_id = 0;
while($row = $path_courses_res->fetch_assoc()) {
    $cid = $row['course_real_id'];
    
    $lesson_count = $conn->query("SELECT COUNT(id) FROM lessons WHERE course_id = $cid")->fetch_row()[0];
    $row['lesson_count'] = $lesson_count;

    $prog_check = $conn->query("SELECT id FROM certificates WHERE user_id = $user_id AND course_id = $cid");
    $is_done = ($prog_check->num_rows > 0);
    
    $row['is_completed'] = $is_done;
    
    if ($is_done) {
        $completed_count++;
    } elseif ($next_recommended_id == 0) {
        // Highlighting the first thing they haven't done as "Recommended"
        $next_recommended_id = $cid;
    }
    
    $roadmap[] = $row;
}
// For the big floating CTA button
$first_unlocked_course_id = ($next_recommended_id > 0) ? $next_recommended_id : ($roadmap[0]['course_real_id'] ?? 0);

$total_courses = count($roadmap);
$path_percent = ($total_courses > 0) ? round(($completed_count / $total_courses) * 100) : 0;
$is_path_completed = ($completed_count >= $total_courses && $total_courses > 0);

// 4. SMART CTA BUTTON LOGIC
if ($is_path_completed) {
    $cta_text = "Claim Professional Diploma & Access Pool";
    $cta_target = "uk-toggle=\"target: #modal-path-completed\"";
    $cta_class = "cta-gold";
    $cta_icon = "ribbon-outline";
} elseif ($has_started_any || $completed_count > 0) {
    $cta_text = "Resume Learning";
    $cta_target = "href=\"course-watch.php?id=" . $first_unlocked_course_id . "&path_id=" . $path_id . "\"";
    $cta_class = "cta-blue";
    $cta_icon = "play-forward-outline";
} else {
    $cta_text = "Start My First Course";
    $cta_target = "href=\"course-watch.php?id=" . $first_unlocked_course_id . "&path_id=" . $path_id . "\"";
    $cta_class = "cta-green";
    $cta_icon = "arrow-forward-outline";
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Your Learning Path - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        /* ─── ROOT VARIABLES ─── */
        :root {
            --bg-page:    #060d1a;
            --bg-panel:   #0c1526;
            --bg-card:    #101d30;
            --border:     #1a2d4a;
            --border-mid: #22385a;
            --text-white: #f0f6ff;
            --text-muted: #5b7a9d;
            --text-dim:   #8aa4c0;

            --green:      #00e676;
            --green-glow: rgba(0,230,118,.25);
            --blue:       #2979ff;
            --blue-glow:  rgba(41,121,255,.25);
            --indigo:     #651fff;
            --indigo-glow:rgba(101,31,255,.25);
            --gold:       #ffd600;
            --gold-glow:  rgba(255,214,0,.25);
            --purple:     #d500f9;
            --teal:       #1de9b6;

            --radius-xl:  1.25rem;
            --radius-lg:  .875rem;
            --radius-md:  .625rem;
        }

        /* ─── RESET & BASE ─── */
        *, *::before, *::after { box-sizing: border-box; }

        body {
            background: var(--bg-page);
            font-family: 'Inter', sans-serif;
            color: var(--text-white);
            -webkit-font-smoothing: antialiased;
            min-height: 100vh;
        }

        /* ─── NIGHT-MODE COMPATIBILITY ─── */
        html.night-mode body { background: var(--bg-page) !important; color: var(--text-white) !important; }
        html.night-mode .main_content { background: var(--bg-page) !important; }

        /* Kill any white sidebar / wrapper backgrounds */
        #wrapper, .main_content, #main-content { background: transparent !important; }

        /* ─── LAYOUT ─── */
        .lp-container {
            width: 100%;
            max-width: 860px;
            margin: 0 auto;
            padding: 2rem 1rem 11rem;
        }

        @media (min-width: 640px) {
            .lp-container { padding: 2.5rem 1.5rem 11rem; }
        }

        /* ─── GLASS PANEL ─── */
        .panel {
            background: var(--bg-panel);
            border: 1px solid var(--border);
            border-radius: var(--radius-xl);
        }

        /* ─── PAGE HEADER ─── */
        .page-header { text-align: center; margin-bottom: 2.5rem; }
        .page-header h1 {
            font-size: clamp(1.6rem, 5vw, 2.8rem);
            font-weight: 900;
            line-height: 1.15;
            letter-spacing: -.03em;
            color: var(--text-white);
            margin-bottom: .75rem;
        }
        .page-header p { color: var(--text-dim); font-size: .9rem; max-width: 500px; margin: 0 auto; }

        /* ─── KPI STRIP ─── */
        .kpi-strip {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: .75rem;
            margin-bottom: 2rem;
        }
        @media (min-width: 640px) { .kpi-strip { grid-template-columns: repeat(4, 1fr); gap: 1rem; } }

        .kpi-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 1rem;
            display: flex;
            align-items: center;
            gap: .875rem;
        }
        .kpi-icon {
            width: 44px; height: 44px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.3rem;
            flex-shrink: 0;
        }
        .kpi-label { font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .1em; color: var(--text-muted); margin-bottom: .25rem; }
        .kpi-value { font-size: .85rem; font-weight: 800; color: var(--text-white); line-height: 1.3; }

        /* ─── PROGRESS BAR ─── */
        .prog-wrap { margin-bottom: 2rem; }
        .prog-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: .5rem; }
        .prog-label { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .12em; color: var(--text-muted); }
        .prog-pct { font-size: .8rem; font-weight: 900; color: var(--blue); }
        .prog-track {
            height: 6px;
            background: var(--border);
            border-radius: 99px;
            overflow: hidden;
        }
        .prog-fill {
            height: 100%;
            border-radius: 99px;
            background: linear-gradient(90deg, var(--blue), var(--indigo));
            transition: width .8s ease;
        }

        /* ─── ROADMAP TIMELINE ─── */
        .roadmap-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid var(--border);
            flex-wrap: wrap;
            gap: .5rem;
        }
        .roadmap-title { font-size: .7rem; font-weight: 800; text-transform: uppercase; letter-spacing: .15em; color: var(--text-muted); }
        .roadmap-badge {
            display: flex; align-items: center; gap: .35rem;
            background: rgba(101,31,255,.15);
            color: #b388ff;
            border: 1px solid rgba(101,31,255,.3);
            font-size: .65rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em;
            padding: .35rem .8rem;
            border-radius: 99px;
        }

        .timeline {
            position: relative;
            padding-left: 0;
        }
        /* Vertical spine */
        .timeline::before {
            content: '';
            position: absolute;
            left: 22px;
            top: 24px;
            bottom: 40px;
            width: 2px;
            background: var(--border-mid);
            z-index: 0;
        }

        .tl-row {
            display: flex;
            align-items: flex-start;
            gap: 1rem;
            margin-bottom: 1rem;
            position: relative;
            z-index: 1;
        }
        .tl-row:last-child { margin-bottom: 0; }

        /* Node circle */
        .tl-node {
            width: 44px; height: 44px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-weight: 900; font-size: .8rem;
            flex-shrink: 0;
            border: 3px solid var(--bg-page);
            transition: box-shadow .3s;
        }
        .tl-node.done   { background: var(--green);  color: #000; box-shadow: 0 0 0 4px var(--green-glow); }
        .tl-node.active { background: var(--blue);   color: #fff; box-shadow: 0 0 0 4px var(--blue-glow); }
        .tl-node.locked { background: var(--bg-card); color: var(--text-dim); border-color: var(--border); }
        .tl-node.available { background: var(--bg-card); color: var(--blue); border-color: var(--blue); }
        .tl-node.final.unlocked { background: var(--indigo); color: #fff; box-shadow: 0 0 0 4px var(--indigo-glow); }

        /* Course card */
        .tl-card {
            flex: 1;
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: .875rem 1rem;
            display: flex;
            flex-direction: column;
            gap: .75rem;
            transition: border-color .25s, transform .2s;
            min-width: 0; /* prevent overflow */
        }
        .tl-card:hover:not(.locked) { border-color: var(--border-mid); transform: translateX(3px); }
        .tl-card.done   { border-color: rgba(0,230,118,.2); }
        .tl-card.active { border-color: rgba(41,121,255,.3); background: rgba(41,121,255,.04); }
        .tl-card.locked { opacity: 0.8; cursor: pointer; } /* No longer grayscale or non-clickable */
        .tl-card.available { border-color: var(--border); }
        .tl-card:hover { border-color: var(--blue) !important; transform: translateX(5px); }
        .tl-card.final  { border-color: rgba(101,31,255,.3); border-width: 2px; }

        .tl-card-top { display: flex; align-items: center; gap: .875rem; min-width: 0; }

        .tl-course-icon {
            width: 42px; height: 42px;
            border-radius: var(--radius-md);
            display: flex; align-items: center; justify-content: center;
            font-size: 1.25rem;
            flex-shrink: 0;
        }
        .icon-done   { background: rgba(0,230,118,.12);  color: var(--green); }
        .icon-active { background: rgba(41,121,255,.12); color: var(--blue); }
        .icon-locked { background: var(--border);        color: var(--text-muted); }
        .icon-indigo { background: rgba(101,31,255,.15); color: #b388ff; }

        .tl-course-title {
            font-size: .875rem;
            font-weight: 700;
            color: var(--text-white);
            line-height: 1.35;
            margin-bottom: .2rem;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .tl-course-desc {
            font-size: .72rem;
            color: var(--text-dim);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .tl-card-meta {
            display: flex;
            align-items: center;
            gap: 1rem;
            font-size: .68rem;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: .07em;
        }
        .tl-meta-item { display: flex; align-items: center; gap: .3rem; }
        .tl-meta-item ion-icon { font-size: 1rem; }

        .badge-done {
            margin-left: auto;
            background: rgba(0,230,118,.15);
            color: var(--green);
            border: 1px solid rgba(0,230,118,.3);
            font-size: .6rem; font-weight: 800; text-transform: uppercase; letter-spacing: .1em;
            padding: .25rem .65rem;
            border-radius: 99px;
        }

        /* ─── PERKS STRIP ─── */
        .perks-section { text-align: center; margin-bottom: 2.5rem; }
        .perks-label { font-size: .6rem; font-weight: 800; text-transform: uppercase; letter-spacing: .25em; color: var(--text-muted); margin-bottom: 1.5rem; }
        .perks-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
        }
        @media (min-width: 640px) { .perks-grid { grid-template-columns: repeat(5, 1fr); } }

        .perk-item {
            display: flex; flex-direction: column; align-items: center; gap: .5rem;
            padding: 1rem .5rem;
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            transition: border-color .25s, transform .25s;
        }
        .perk-item:hover { border-color: var(--border-mid); transform: translateY(-3px); }
        .perk-item ion-icon { font-size: 1.75rem; }
        .perk-item p { font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--text-dim); line-height: 1.4; }

        /* ─── FLOATING CTA ─── */
        .cta-bar {
            position: fixed;
            bottom: 0; left: 0; right: 0;
            z-index: 100;
            padding: 1rem 1rem 1.25rem;
            background: linear-gradient(to top, var(--bg-page) 60%, transparent);
            pointer-events: none;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: .625rem;
        }

        .cta-btn {
            width: 100%;
            max-width: 580px;
            display: flex; align-items: center; justify-content: center; gap: .75rem;
            padding: 1.1rem 1.5rem;
            border-radius: var(--radius-xl);
            font-weight: 900;
            font-size: 1rem;
            letter-spacing: -.01em;
            border: none;
            cursor: pointer;
            pointer-events: auto;
            text-decoration: none;
            transition: transform .2s, box-shadow .2s, filter .2s;
        }
        .cta-btn:hover { transform: translateY(-3px); filter: brightness(1.1); }
        .cta-btn:active { transform: translateY(0); }
        .cta-btn ion-icon { font-size: 1.3rem; }

        .cta-green { background: linear-gradient(135deg, #00c853, #00e676); color: #001a09; box-shadow: 0 8px 30px var(--green-glow); }
        .cta-blue  { background: linear-gradient(135deg, #1565c0, #2979ff); color: #fff;     box-shadow: 0 8px 30px var(--blue-glow); }
        .cta-gold  { background: linear-gradient(135deg, #f9a825, #ffd600); color: #1a1200;  box-shadow: 0 8px 30px var(--gold-glow); }

        .cta-sub {
            pointer-events: auto;
            font-size: .65rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .12em;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: .35rem;
        }
        .cta-sub ion-icon { font-size: .9rem; color: var(--blue); }

        /* ─── MAGIC LOADER ─── */
        #magic-loader {
            position: fixed; inset: 0; z-index: 9999;
            background: var(--bg-page);
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            gap: 1.5rem;
            transition: opacity .5s;
        }
        .loader-ring {
            position: relative; width: 80px; height: 80px;
        }
        .loader-ring::before, .loader-ring::after {
            content: ''; position: absolute; inset: 0;
            border-radius: 50%; border: 3px solid transparent;
        }
        .loader-ring::before { border-top-color: var(--blue); animation: spin 1s linear infinite; }
        .loader-ring::after  { border-top-color: var(--indigo); animation: spin 1.5s linear infinite reverse; inset: 8px; }
        .loader-icon {
            position: absolute; inset: 0;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.5rem; color: var(--blue);
        }
        .loader-title { font-size: 1.4rem; font-weight: 900; color: var(--text-white); text-align: center; padding: 0 1rem; }
        .loader-sub { font-size: .65rem; font-weight: 700; text-transform: uppercase; letter-spacing: .18em; color: var(--text-muted); }

        @keyframes spin { to { transform: rotate(360deg); } }

        /* ─── MODAL OVERRIDES ─── */
        .uk-modal-dialog {
            background: var(--bg-panel) !important;
            border: 1px solid var(--border) !important;
            border-radius: var(--radius-xl) !important;
            overflow: hidden;
        }

        .modal-action-row {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 1.1rem 1.25rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            flex-wrap: wrap;
            transition: border-color .25s;
        }
        .modal-action-row:hover { border-color: var(--border-mid); }
        .modal-action-btn {
            padding: .6rem 1.25rem;
            border-radius: var(--radius-md);
            font-weight: 800; font-size: .8rem;
            white-space: nowrap; text-decoration: none;
            transition: filter .2s, transform .2s;
        }
        .modal-action-btn:hover { filter: brightness(1.15); transform: scale(1.02); }
        .modal-btn-gold   { background: var(--gold);   color: #1a1200; }
        .modal-btn-indigo { background: var(--indigo); color: #fff; }

        /* ─── UTILITY ─── */
        .text-green  { color: var(--green) !important; }
        .text-blue   { color: var(--blue)  !important; }
        .text-indigo { color: #b388ff !important; }
        .text-gold   { color: var(--gold)  !important; }
        .text-purple { color: var(--purple)!important; }
        .text-teal   { color: var(--teal)  !important; }
    </style>

    <script>if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }</script>
</head>

<body>

    <!-- ─── MAGIC LOADER (onboarding only) ─── -->
    <?php if(isset($_GET['onboarding']) && $_GET['onboarding'] == 'success'): ?>
    <div id="magic-loader">
        <div class="loader-ring">
            <div class="loader-icon"><ion-icon name="color-wand-outline"></ion-icon></div>
        </div>
        <div>
            <div id="loader-text" class="loader-title">Analyzing your goals…</div>
            <p class="loader-sub" style="text-align:center;margin-top:.5rem;">Building your personalized roadmap</p>
        </div>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const overlay = document.getElementById('magic-loader');
            const textEl  = document.getElementById('loader-text');
            if (!overlay) return;
            const steps = [
                [1200, 'Structuring your modules…'],
                [2500, 'Finalizing your roadmap 🎉'],
            ];
            steps.forEach(([ms, txt]) => setTimeout(() => { textEl.textContent = txt; }, ms));
            setTimeout(() => {
                overlay.style.opacity = '0';
                setTimeout(() => overlay.remove(), 500);
            }, 3800);
        });
    </script>
    <?php endif; ?>

    <div id="wrapper" class="is-verticle">
        <?php include 'includes/header.php'; ?>

        <div class="main_content" style="margin-left:0!important;width:100%;">
            <div class="lp-container">

                <!-- ── PAGE HEADER ── -->
                <div class="page-header">
                    <h1>Your Roadmap is Ready 🎉</h1>
                    <p>A personalized learning path built around your goals, experience, and available time.</p>
                </div>

                <!-- ── PROGRESS BAR ── -->
                <div class="prog-wrap">
                    <div class="prog-header">
                        <span class="prog-label"><?php echo $completed_count; ?> of <?php echo $total_courses; ?> courses completed</span>
                        <span class="prog-pct"><?php echo $path_percent; ?>%</span>
                    </div>
                    <div class="prog-track">
                        <div class="prog-fill" style="width:<?php echo $path_percent; ?>%"></div>
                    </div>
                </div>

                <!-- ── KPI STRIP ── -->
                <div class="kpi-strip">
                    <div class="kpi-card">
                        <div class="kpi-icon" style="background:rgba(0,230,118,.1);">
                            <ion-icon name="locate" class="text-green"></ion-icon>
                        </div>
                        <div>
                            <div class="kpi-label">Your Goal</div>
                            <div class="kpi-value"><?php echo htmlspecialchars($user_data['user_goal']); ?></div>
                        </div>
                    </div>

                    <div class="kpi-card">
                        <div class="kpi-icon" style="background:rgba(213,0,249,.1);">
                            <ion-icon name="time" class="text-purple"></ion-icon>
                        </div>
                        <div>
                            <div class="kpi-label">Est. Time</div>
                            <div class="kpi-value"><?php echo htmlspecialchars($path['estimated_duration'] ?? '6–8 Hours'); ?></div>
                        </div>
                    </div>

                    <div class="kpi-card">
                        <div class="kpi-icon" style="background:rgba(41,121,255,.1);">
                            <ion-icon name="school" class="text-blue"></ion-icon>
                        </div>
                        <div>
                            <div class="kpi-label">Courses</div>
                            <div class="kpi-value"><?php echo $total_courses; ?> Courses</div>
                        </div>
                    </div>

                    <div class="kpi-card">
                        <div class="kpi-icon" style="background:rgba(255,214,0,.1);">
                            <ion-icon name="trophy" class="text-gold"></ion-icon>
                        </div>
                        <div>
                            <div class="kpi-label">Outcome</div>
                            <div class="kpi-value">Career Ready<br><span style="font-size:.65rem;color:var(--gold);">+ Talent Pool</span></div>
                        </div>
                    </div>
                </div>

                <!-- ── ROADMAP PANEL ── -->
                <div class="panel" style="padding:1.5rem;margin-bottom:2rem;">
                    <div class="roadmap-header">
                        <span class="roadmap-title">Your <?php echo $total_courses; ?>-Step Roadmap</span>
                        <span class="roadmap-badge">
                            <ion-icon name="star"></ion-icon>
                            <?php echo htmlspecialchars($user_data['experience_level']); ?> Friendly
                        </span>
                    </div>

                    <div class="timeline">
                        <?php
                        foreach ($roadmap as $index => $stage):
                            $cid     = $stage['course_real_id'];
                            $is_done = $stage['is_completed'];
                            $is_next = ($cid == $next_recommended_id);

                            // NODE LOGIC: Done = Green, Next = Blue Glow, Others = Standard Blue Border
                            $node_class = $is_done ? 'done' : ($is_next ? 'active' : 'available');
                            $card_class = $is_done ? 'done' : ($is_next ? 'active' : 'available');
                            $icon_class = $is_done ? 'icon-done' : ($is_next ? 'icon-active' : 'icon-indigo');

                            $course_icon = 'book-outline';
                            if (stripos($stage['title'], 'linkedin')  !== false) $course_icon = 'logo-linkedin';
                            if (stripos($stage['title'], 'cv')        !== false || stripos($stage['title'], 'resume') !== false) $course_icon = 'document-outline';
                        ?>
                        <div class="tl-row">
                            <!-- Node -->
                            <div class="tl-node <?php echo $node_class; ?>">
                                <?php if ($is_done): ?>
                                    <ion-icon name="checkmark-sharp"></ion-icon>
                                <?php else: ?>
                                    <?php echo ($index + 1); ?>
                                <?php endif; ?>
                            </div>

                            <!-- Card (Now wrapped in a link for Flexible Access) -->
                            <a href="course-details.php?id=<?php echo $cid; ?>&path_id=<?php echo $path_id; ?>" class="tl-card <?php echo $card_class; ?> group">
                                <div class="tl-card-top">
                                    <div class="tl-course-icon <?php echo $icon_class; ?>">
                                        <ion-icon name="<?php echo $course_icon; ?>"></ion-icon>
                                    </div>
                                    <div style="min-width:0;flex:1;">
                                        <div class="tl-course-title"><?php echo htmlspecialchars($stage['title']); ?></div>
                                        <div class="tl-course-desc">
                                            <?php 
                                            // FIX: Strip tags removes the <div> junk from the database
                                            echo htmlspecialchars(trim(preg_replace('/\s+/', ' ', strip_tags($stage['short_description'])))); 
                                            ?>
                                        </div>
                                    </div>
                                    <?php if ($is_done): ?>
                                        <span class="badge-done" style="flex-shrink:0;">Done ✓</span>
                                    <?php elseif ($is_next): ?>
                                        <span class="badge-done" style="flex-shrink:0; background:var(--blue-glow); color:var(--blue); border-color:var(--blue);">Recommended</span>
                                    <?php endif; ?>
                                </div>

                                <div class="tl-card-meta">
                                    <span class="tl-meta-item">
                                        <ion-icon name="time-outline"></ion-icon> 1–2 hrs
                                    </span>
                                    <span class="tl-meta-item">
                                        <ion-icon name="library-outline"></ion-icon>
                                        <?php echo $stage['lesson_count']; ?> lessons
                                    </span>
                                    <span class="tl-meta-item text-blue opacity-0 group-hover:opacity-100 transition-opacity" style="margin-left:auto;">
                                        Open Course &rarr;
                                    </span>
                                </div>
                            </a>
                        </div>
                        <?php endforeach; ?>

                        <!-- FINAL NODE: Talent Pool -->
                        <?php
                        $tp_unlocked   = $is_path_completed;
                        $tp_node_class = $tp_unlocked ? 'final unlocked' : 'locked';
                        $tp_card_class = $tp_unlocked ? 'final active'   : 'final locked';
                        $tp_icon_class = $tp_unlocked ? 'icon-indigo'     : 'icon-locked';
                        ?>
                        <div class="tl-row" style="margin-bottom:0;">
                            <div class="tl-node <?php echo $tp_node_class; ?>">
                                <?php if ($tp_unlocked): ?>
                                    <ion-icon name="rocket"></ion-icon>
                                <?php else: ?>
                                    <ion-icon name="lock-closed"></ion-icon>
                                <?php endif; ?>
                            </div>
                            <div class="tl-card <?php echo $tp_card_class; ?>">
                                <div class="tl-card-top">
                                    <div class="tl-course-icon <?php echo $tp_icon_class; ?>">
                                        <ion-icon name="people-outline"></ion-icon>
                                    </div>
                                    <div style="min-width:0;flex:1;">
                                        <div class="tl-course-title">Join the Talent Pool</div>
                                        <div class="tl-course-desc">Get matched with real job opportunities and kickstart your career.</div>
                                    </div>
                                </div>
                                <div class="tl-card-meta">
                                    <span class="tl-meta-item">
                                        <ion-icon name="briefcase-outline"></ion-icon> Career Access
                                    </span>
                                    <?php if (!$tp_unlocked): ?>
                                    <span class="tl-meta-item" style="margin-left:auto;font-size:.65rem;">
                                        <ion-icon name="lock-closed-outline"></ion-icon> Complete all courses to unlock
                                    </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div><!-- /timeline -->
                </div><!-- /roadmap panel -->

                <!-- ── PERKS ── -->
                <div class="perks-section">
                    <div class="perks-label">What you'll get</div>
                    <div class="perks-grid">
                        <div class="perk-item">
                            <ion-icon name="ribbon-outline" class="text-gold"></ion-icon>
                            <p>Industry<br>Certificates</p>
                        </div>
                        <div class="perk-item">
                            <ion-icon name="briefcase-outline" class="text-blue"></ion-icon>
                            <p>Job<br>Opportunities</p>
                        </div>
                        <div class="perk-item">
                            <ion-icon name="star-outline" class="text-green"></ion-icon>
                            <p>Mentorship &amp;<br>Community</p>
                        </div>
                        <div class="perk-item">
                            <ion-icon name="trending-up-outline" class="text-purple"></ion-icon>
                            <p>Career Growth<br>Resources</p>
                        </div>
                        <div class="perk-item" style="grid-column:span 3;" class-mobile="span-3">
                            <ion-icon name="lock-open-outline" class="text-teal"></ion-icon>
                            <p>Lifetime<br>Access</p>
                        </div>
                    </div>
                </div>

            </div><!-- /lp-container -->

            <?php include 'includes/footer_content.php'; ?>
        </div>
    </div>

    <?php include 'includes/footer.php'; ?>

    <!-- ── FLOATING CTA ── -->
    <div class="cta-bar">
        <a <?php echo $cta_target; ?> class="cta-btn <?php echo $cta_class; ?>">
            <ion-icon name="<?php echo $cta_icon; ?>"></ion-icon>
            <span><?php echo $cta_text; ?></span>
        </a>
        <span class="cta-sub">
            <ion-icon name="lock-open-outline"></ion-icon> Pause &amp; continue anytime
        </span>
    </div>

    <!-- ── PATH COMPLETED MODAL ── -->
    <?php if ($is_path_completed): ?>
    <div id="modal-path-completed" class="uk-flex-top" uk-modal="bg-close: false">
        <div class="uk-modal-dialog uk-margin-auto-vertical">
            <button class="uk-modal-close-default" type="button" uk-close style="color:var(--text-dim);top:.75rem;right:.75rem;"></button>

            <!-- Modal hero -->
            <div style="background:linear-gradient(135deg,#e65100,#f9a825);padding:2rem;text-align:center;position:relative;overflow:hidden;">
                <ion-icon name="ribbon" style="position:absolute;right:-1.5rem;bottom:-1.5rem;font-size:6rem;color:#fff;opacity:.15;"></ion-icon>
                <div style="width:5rem;height:5rem;background:#fff;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:2.5rem;margin:0 auto 1rem;box-shadow:0 6px 24px rgba(0,0,0,.3);">🏆</div>
                <h2 style="font-size:1.6rem;font-weight:900;color:#fff;margin-bottom:.4rem;">Path Complete!</h2>
                <p style="color:rgba(255,255,255,.85);font-size:.85rem;">You've mastered every skill in this roadmap. Time to unlock your future.</p>
            </div>

            <div style="padding:1.5rem;display:flex;flex-direction:column;gap:1rem;">
                <div class="modal-action-row">
                    <div style="display:flex;align-items:center;gap:1rem;min-width:0;">
                        <div style="width:44px;height:44px;border-radius:50%;background:rgba(255,214,0,.15);color:var(--gold);display:flex;align-items:center;justify-content:center;font-size:1.3rem;flex-shrink:0;">
                            <ion-icon name="document-text"></ion-icon>
                        </div>
                        <div>
                            <div style="font-weight:800;color:var(--text-white);font-size:.9rem;">Your Professional Diploma</div>
                            <div style="font-size:.72rem;color:var(--text-muted);margin-top:.2rem;">Download &amp; share your achievement</div>
                        </div>
                    </div>
                    <a href="claim-certificate.php?path_id=<?php echo $path_id; ?>" class="modal-action-btn modal-btn-gold">View →</a>
                </div>

                <div class="modal-action-row">
                    <div style="display:flex;align-items:center;gap:1rem;min-width:0;">
                        <div style="width:44px;height:44px;border-radius:50%;background:rgba(101,31,255,.15);color:#b388ff;display:flex;align-items:center;justify-content:center;font-size:1.3rem;flex-shrink:0;">
                            <ion-icon name="rocket"></ion-icon>
                        </div>
                        <div>
                            <div style="font-weight:800;color:var(--text-white);font-size:.9rem;">Access Talent Pool</div>
                            <div style="font-size:.72rem;color:var(--text-muted);margin-top:.2rem;">Submit your profile for job matching</div>
                        </div>
                    </div>
                    <a href="<?php echo htmlspecialchars($talent_pool_link); ?>" class="modal-action-btn modal-btn-indigo">Join →</a>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>

    <style>
        /* Mobile: last perk spans full width */
        @media (max-width: 639px) {
            .perks-grid .perk-item:last-child { grid-column: span 3; }
        }
        @media (min-width: 640px) {
            .perks-grid .perk-item:last-child { grid-column: span 1; }
        }
    </style>
</body>
</html>