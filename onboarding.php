<?php
// ─────────────────────────────────────────────────────────────
// 1. INITIALIZE & SECURITY
// ─────────────────────────────────────────────────────────────
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php"); exit;
}
$user_id = (int) $_SESSION['user_id'];

/** Small escape helper for all HTML output */
function h($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// Prevent re-entry if already completed
$stmt = $conn->prepare("SELECT onboarding_completed FROM users WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$chk = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($chk && (int) $chk['onboarding_completed'] === 1) {
    header("Location: student-dashboard.php"); exit;
}

// ─────────────────────────────────────────────────────────────
// 2. FETCH DYNAMIC RULES FROM THE ADMIN MANAGER
// ─────────────────────────────────────────────────────────────

// A. Fetch Goals (from system_settings)
$onboarding_goals = [];
$goals_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'available_user_goals'");
if ($goals_res && ($goals_row = $goals_res->fetch_assoc())) {
    $decoded_goals = json_decode($goals_row['setting_value'] ?? '[]', true);
    if (is_array($decoded_goals)) {
        $onboarding_goals = array_values(array_filter($decoded_goals, 'is_string'));
    }
}

// B. Fetch All Active Interest Rules (The Bridge to Paths)
// We join with learning_paths to ensure we only show interests linked to LIVE paths
$matchmaker_rules = [];
$interests_res = $conn->query("
    SELECT oi.*, lp.title as path_name 
    FROM onboarding_interests oi 
    JOIN learning_paths lp ON oi.learning_path_id = lp.id 
    WHERE oi.is_active = 1 AND lp.is_active = 1
    ORDER BY oi.sort_order ASC
");
if ($interests_res) {
    while ($row = $interests_res->fetch_assoc()) {
        $matchmaker_rules[] = $row;
    }
}

// ─────────────────────────────────────────────────────────────
// Static option sets (value => icon). Values are what gets saved.
// ─────────────────────────────────────────────────────────────
$statuses = [
    "Student"         => "school-outline",
    "Graduate"        => "ribbon-outline",
    "Employed"        => "briefcase-outline",
    "Career Switcher" => "swap-horizontal-outline",
    "Business owner"  => "storefront-outline",
    "Freelancer"      => "laptop-outline",
];
$times = [
    "15 mins daily" => ["flash-outline",    "Quick daily wins"],
    "1 hour daily"  => ["time-outline",     "Deep, steady progress"],
    "Weekends only" => ["calendar-outline", "Learn at your own rhythm"],
];
$lvls = [
    "Complete beginner" => ["leaf-outline",        "I'm starting from zero"],
    "Some knowledge"    => ["book-outline",        "I know the basics"],
    "Intermediate"      => ["trending-up-outline", "I've built or traded before"],
    "Professional"      => ["ribbon-outline",      "I work with this daily"],
];
$goal_icons = ["rocket-outline", "briefcase-outline", "trending-up-outline", "compass-outline", "flash-outline", "bulb-outline"];

$allowed_sources = ["Campus Outreach", "NYSC", "Community Event", "Social Media", "Telegram", "Friend", "Search", "Direct"];
$detail_required_sources = ["Campus Outreach", "NYSC", "Community Event", "Social Media"];
$detail_enabled_sources  = ["Campus Outreach", "NYSC", "Community Event", "Social Media", "Telegram", "Friend"];

// ─────────────────────────────────────────────────────────────
// 3. HANDLE FINAL SUBMISSION (validated + prepared statement)
// ─────────────────────────────────────────────────────────────
$form_error = '';
$old = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_onboarding'])) {
    $old = [
        'user_goal'          => trim((string) ($_POST['user_goal'] ?? '')),
        'interest_area'      => trim((string) ($_POST['interest_area'] ?? '')),
        'assigned_path_id'   => (int) ($_POST['assigned_path_id'] ?? 0),
        'user_status'        => trim((string) ($_POST['user_status'] ?? '')),
        'experience_level'   => trim((string) ($_POST['experience_level'] ?? '')),
        'learning_time'      => trim((string) ($_POST['learning_time'] ?? '')),
        'phone_number'       => trim((string) ($_POST['phone_number'] ?? '')),
        // Analytics & Source Logic (Preserved for admin/analytics.php)
        'acquisition_source' => trim((string) ($_POST['acquisition_source'] ?? 'Direct')),
        'acquisition_detail' => trim((string) ($_POST['acquisition_detail'] ?? '')),
    ];

    $goal     = $old['user_goal'];
    $interest = $old['interest_area'];
    $path_id  = $old['assigned_path_id'];
    $status   = $old['user_status'];
    $level    = $old['experience_level'];
    $time     = $old['learning_time'];
    $phone    = $old['phone_number'];
    $source   = $old['acquisition_source'] !== '' ? $old['acquisition_source'] : 'Direct';
    $detail   = mb_substr($old['acquisition_detail'], 0, 255);

    // Goal / interest / path must match a real, active admin rule
    $rule_ok = false;
    foreach ($matchmaker_rules as $rule) {
        if ((string) $rule['goal_name'] === $goal
            && (string) $rule['interest_name'] === $interest
            && (int) $rule['learning_path_id'] === $path_id) {
            $rule_ok = true; break;
        }
    }

    $phone_digits = preg_replace('/\D/', '', $phone);

    if (!in_array($goal, $onboarding_goals, true) || !$rule_ok || $path_id <= 0) {
        $form_error = "Please re-select your goal and specialization.";
    } elseif (!array_key_exists($status, $statuses)) {
        $form_error = "Please choose your current status.";
    } elseif (!array_key_exists($time, $times)) {
        $form_error = "Please choose how much time you can learn.";
    } elseif (!array_key_exists($level, $lvls)) {
        $form_error = "Please choose your experience level.";
    } elseif (!preg_match('/^\+?[0-9\s\-()]{7,20}$/', $phone) || strlen($phone_digits) < 7) {
        $form_error = "Please enter a valid WhatsApp phone number.";
    } elseif (!in_array($source, $allowed_sources, true)) {
        $form_error = "Please tell us how you heard about us.";
    } elseif (in_array($source, $detail_required_sources, true) && $detail === '') {
        $form_error = "Please complete the extra detail about where you found us.";
    } else {
        // Direct / Search carry no detail — avoid saving junk data
        if (!in_array($source, $detail_enabled_sources, true)) {
            $detail = '';
        }

        $sql = "UPDATE users SET 
                user_goal = ?, 
                interest_area = ?, 
                user_status = ?, 
                experience_level = ?, 
                learning_time = ?, 
                phone_number = ?, 
                acquisition_source = ?,
                acquisition_detail = ?,
                assigned_learning_path_id = ?,
                onboarding_completed = 1 
                WHERE id = ?";
        $upd = $conn->prepare($sql);
        if ($upd) {
            $upd->bind_param("ssssssssii", $goal, $interest, $status, $level, $time, $phone, $source, $detail, $path_id, $user_id);
            if ($upd->execute()) {
                $upd->close();
                // Redirect with "Success" flag to trigger dashboard popup
                header("Location: my-path.php?onboarding=success");
                exit;
            }
            error_log("Onboarding update failed: " . $upd->error);
            $upd->close();
        } else {
            error_log("Onboarding prepare failed: " . $conn->error);
        }
        $form_error = "We couldn't save your answers just now. Please try again.";
    }
}

// Logo Fetch
$res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_logo' LIMIT 1");
$site_logo = ($res && $res->num_rows > 0) ? str_replace("../", "", $res->fetch_assoc()['setting_value']) : 'assets/images/logo.png';

$json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#070b14">
    <title>Find Your Learning Path - Crypto Evangelist Hub</title>
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

    <style>
        :root {
            --bg: #070b14;
            --surface: rgba(15, 22, 38, 0.72);
            --surface-2: #131b2e;
            --surface-3: #18223a;
            --line: rgba(255, 255, 255, 0.08);
            --line-strong: rgba(255, 255, 255, 0.16);
            --text: #f3f6fb;
            --muted: #8d99b0;
            --muted-2: #5f6b84;
            --brand: #10b981;
            --brand-2: #2dd4bf;
            --brand-glow: rgba(16, 185, 129, 0.35);
            --violet: #7c5cff;
            --danger: #f87171;
            --ease: cubic-bezier(0.22, 1, 0.36, 1);
        }

        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            background-color: var(--bg);
            color: var(--text);
            font-family: 'Inter', sans-serif;
            overflow-x: hidden;
            min-height: 100vh;
            -webkit-font-smoothing: antialiased;
        }

        /* ── AMBIENT BACKGROUND ── */
        .ambient { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; }
        .orb { position: absolute; border-radius: 50%; filter: blur(110px); opacity: 0.5; will-change: transform; }
        .orb.o1 { width: 520px; height: 520px; background: radial-gradient(circle, #10b981 0%, transparent 70%); top: -180px; left: -120px; animation: float1 18s ease-in-out infinite; }
        .orb.o2 { width: 480px; height: 480px; background: radial-gradient(circle, #7c5cff 0%, transparent 70%); bottom: -200px; right: -100px; opacity: 0.38; animation: float2 22s ease-in-out infinite; }
        .orb.o3 { width: 320px; height: 320px; background: radial-gradient(circle, #2dd4bf 0%, transparent 70%); top: 45%; left: 55%; opacity: 0.18; animation: float1 26s ease-in-out infinite reverse; }
        .grid-bg {
            position: absolute; inset: 0;
            background-image: linear-gradient(var(--line) 1px, transparent 1px), linear-gradient(90deg, var(--line) 1px, transparent 1px);
            background-size: 56px 56px;
            mask-image: radial-gradient(ellipse at 50% 20%, #000 0%, transparent 70%);
            -webkit-mask-image: radial-gradient(ellipse at 50% 20%, #000 0%, transparent 70%);
            opacity: 0.35;
        }
        @keyframes float1 { 0%,100% { transform: translate(0,0); } 50% { transform: translate(60px, 50px); } }
        @keyframes float2 { 0%,100% { transform: translate(0,0); } 50% { transform: translate(-70px, -40px); } }

        .page { position: relative; z-index: 1; max-width: 1180px; margin: 0 auto; padding: 28px 24px 56px; }

        /* ── TOP BAR ── */
        .topbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 36px; gap: 16px; }
        .topbar img { height: 32px; width: auto; }
        .topbar-right { display: flex; align-items: center; gap: 14px; font-size: 11px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: 0.14em; }
        .topbar-right .count { color: var(--text); }
        .exit-link {
            color: var(--text); border: 1px solid var(--line-strong); padding: 7px 14px; border-radius: 10px;
            text-decoration: none; transition: 0.25s var(--ease); background: rgba(255,255,255,0.03);
        }
        .exit-link:hover { background: rgba(255,255,255,0.09); transform: translateY(-1px); }

        /* ── PROGRESS ── */
        .progress-track { height: 4px; border-radius: 99px; background: rgba(255,255,255,0.07); overflow: hidden; margin: 0 auto 26px; max-width: 760px; }
        .progress-fill { height: 100%; width: 20%; border-radius: 99px; background: linear-gradient(90deg, var(--brand), var(--brand-2)); box-shadow: 0 0 18px var(--brand-glow); transition: width 0.6s var(--ease); }

        /* ── STEPPER ── */
        .stepper { max-width: 760px; margin: 0 auto 44px; display: flex; align-items: flex-start; }
        .stepper-item { display: flex; flex-direction: column; align-items: center; gap: 10px; width: 64px; flex: none; }
        .step-indicator {
            width: 34px; height: 34px; border-radius: 50%; background: var(--surface-2); border: 1.5px solid var(--line-strong);
            display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 800; color: var(--muted);
            transition: 0.45s var(--ease); cursor: default; padding: 0; font-family: inherit;
        }
        .step-indicator ion-icon { font-size: 16px; display: none; }
        .step-indicator.active { background: var(--brand); border-color: var(--brand); color: #04120c; box-shadow: 0 0 0 5px rgba(16,185,129,0.16), 0 0 22px var(--brand-glow); transform: scale(1.08); }
        .step-indicator.done { background: rgba(16,185,129,0.14); border-color: var(--brand); color: var(--brand); cursor: pointer; }
        .step-indicator.done .num { display: none; }
        .step-indicator.done ion-icon { display: block; }
        .step-indicator.done:hover { background: rgba(16,185,129,0.26); }
        .step-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: var(--muted-2); transition: 0.3s; text-align: center; }
        .stepper-item.is-active .step-label { color: var(--text); }
        .stepper-item.is-done .step-label { color: var(--brand); }
        .step-line { height: 2px; background: var(--line-strong); flex: 1; margin-top: 16px; border-radius: 2px; position: relative; overflow: hidden; }
        .step-line::after { content: ""; position: absolute; inset: 0; background: linear-gradient(90deg, var(--brand), var(--brand-2)); transform: scaleX(0); transform-origin: left; transition: transform 0.6s var(--ease); }
        .step-line.active::after { transform: scaleX(1); }

        /* ── LAYOUT ── */
        .layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 32px; align-items: start; }
        @media (min-width: 1024px) { .layout { grid-template-columns: minmax(0, 1fr) 340px; } }

        /* ── GLASS CARD ── */
        .glass-card {
            background: var(--surface);
            border: 1px solid var(--line);
            backdrop-filter: blur(22px); -webkit-backdrop-filter: blur(22px);
            border-radius: 32px;
            padding: 48px;
            position: relative;
            min-height: 560px;
            display: flex; flex-direction: column;
            box-shadow: 0 30px 80px -30px rgba(0,0,0,0.7), inset 0 1px 0 rgba(255,255,255,0.05);
        }
        .glass-card::before {
            content: ""; position: absolute; inset: 0; border-radius: inherit; padding: 1px; pointer-events: none;
            background: linear-gradient(145deg, rgba(16,185,129,0.35), transparent 35%, transparent 65%, rgba(124,92,255,0.28));
            -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
            -webkit-mask-composite: xor; mask-composite: exclude;
        }
        @media (max-width: 640px) { .glass-card { padding: 28px 20px; border-radius: 26px; min-height: 0; } }

        .steps-wrap { flex: 1; }
        .eyebrow { display: inline-flex; align-items: center; gap: 8px; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.16em; color: var(--brand-2); margin-bottom: 14px; }
        .eyebrow::before { content: ""; width: 18px; height: 2px; border-radius: 2px; background: var(--brand-2); }
        .step-title { font-size: clamp(28px, 4.2vw, 40px); line-height: 1.1; font-weight: 900; letter-spacing: -0.02em; margin: 0 0 12px; }
        .step-sub { color: var(--muted); font-size: 16px; line-height: 1.6; margin: 0 0 32px; max-width: 560px; }
        .field-label { display: block; font-size: 11px; font-weight: 800; color: var(--muted); text-transform: uppercase; letter-spacing: 0.14em; margin-bottom: 14px; }

        .step-box { display: block; }
        .hidden-step { display: none !important; }
        .slide-forward { animation: slideFwd 0.55s var(--ease) both; }
        .slide-back    { animation: slideBack 0.55s var(--ease) both; }
        @keyframes slideFwd  { from { opacity: 0; transform: translateX(36px); }  to { opacity: 1; transform: translateX(0); } }
        @keyframes slideBack { from { opacity: 0; transform: translateX(-36px); } to { opacity: 1; transform: translateX(0); } }

        /* ── OPTION GRIDS ── */
        .opt-grid { display: grid; gap: 14px; grid-template-columns: 1fr; }
        @media (min-width: 640px) { .opt-grid.cols-2 { grid-template-columns: repeat(2, 1fr); } .opt-grid.cols-3 { grid-template-columns: repeat(3, 1fr); } }
        .opt-grid.status-grid { grid-template-columns: repeat(2, 1fr); }
        @media (min-width: 640px) { .opt-grid.status-grid { grid-template-columns: repeat(3, 1fr); } }
        .opt-stack { display: grid; gap: 14px; }
        .block-gap { margin-bottom: 34px; }

        /* ── OPTION CARDS ── */
        .opt-card {
            appearance: none; -webkit-appearance: none; font: inherit; color: inherit; text-align: left; width: 100%;
            background: linear-gradient(180deg, rgba(255,255,255,0.045), rgba(255,255,255,0.02));
            border: 1.5px solid var(--line); border-radius: 18px; padding: 18px 20px; cursor: pointer; position: relative;
            display: flex; align-items: center; gap: 14px;
            transition: transform 0.25s var(--ease), border-color 0.25s, background 0.25s, box-shadow 0.25s;
            outline: none;
        }
        .opt-card:hover { background: rgba(255,255,255,0.07); border-color: rgba(45,212,191,0.4); transform: translateY(-2px); }
        .opt-card:active { transform: translateY(0) scale(0.985); }
        .opt-card:focus-visible { border-color: var(--brand-2); box-shadow: 0 0 0 4px rgba(45,212,191,0.2); }
        .opt-card.selected { border-color: var(--brand); background: linear-gradient(180deg, rgba(16,185,129,0.16), rgba(16,185,129,0.05)); box-shadow: 0 10px 34px -12px var(--brand-glow); }
        .opt-icon {
            flex: none; width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center;
            background: rgba(255,255,255,0.06); color: var(--muted); font-size: 21px; transition: 0.3s var(--ease);
        }
        .opt-card:hover .opt-icon { color: var(--brand-2); }
        .opt-card.selected .opt-icon { background: var(--brand); color: #04120c; transform: rotate(-6deg) scale(1.05); }
        .opt-body { flex: 1; min-width: 0; }
        .opt-title { display: block; font-weight: 700; font-size: 15.5px; color: #e6ebf5; line-height: 1.35; }
        .opt-desc { display: block; font-size: 12.5px; color: var(--muted); margin-top: 3px; line-height: 1.4; }
        .opt-path { display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 700; color: var(--brand-2); margin-top: 6px; letter-spacing: 0.02em; }
        .opt-card.compact { flex-direction: column; justify-content: center; text-align: center; padding: 20px 10px; gap: 10px; }
        .opt-card.compact .opt-title { font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.12em; }
        .opt-card.tall { padding: 22px 22px; }
        .opt-card.tall .opt-title { font-size: 17px; }

        .check-mark {
            position: absolute; top: -9px; right: -9px; width: 24px; height: 24px; border-radius: 50%;
            background: var(--brand); color: #04120c; display: flex; align-items: center; justify-content: center; font-size: 15px;
            transform: scale(0); opacity: 0; transition: 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
            box-shadow: 0 4px 14px var(--brand-glow);
        }
        .opt-card.selected .check-mark { transform: scale(1); opacity: 1; }

        .empty-state { grid-column: 1 / -1; text-align: center; padding: 48px 20px; color: var(--muted); font-style: italic; border: 1.5px dashed var(--line-strong); border-radius: 18px; }

        /* ── BUTTONS ── */
        .btn-continue {
            background: linear-gradient(135deg, var(--brand), var(--brand-2)); color: #04120c; font-weight: 800; border: 0; cursor: pointer; font-family: inherit;
            transition: transform 0.3s var(--ease), box-shadow 0.3s, filter 0.3s; position: relative; overflow: hidden;
        }
        .btn-continue::after { content: ""; position: absolute; inset: 0; background: linear-gradient(120deg, transparent 30%, rgba(255,255,255,0.35) 50%, transparent 70%); transform: translateX(-120%); transition: transform 0.7s var(--ease); }
        .btn-continue:hover { transform: translateY(-2px); box-shadow: 0 14px 34px -10px var(--brand-glow); filter: brightness(1.05); }
        .btn-continue:hover::after { transform: translateX(120%); }
        .btn-continue:active { transform: translateY(0) scale(0.98); }
        .btn-continue:disabled { opacity: 0.7; cursor: wait; transform: none; }
        .btn-back { background: none; border: 0; color: var(--muted); font: inherit; font-weight: 700; cursor: pointer; padding: 10px 6px; display: inline-flex; align-items: center; gap: 8px; transition: 0.25s; }
        .btn-back:hover { color: var(--text); transform: translateX(-3px); }

        #nav-actions { margin-top: 40px; padding-top: 24px; border-top: 1px solid var(--line); display: flex; justify-content: space-between; align-items: center; }
        #nextBtn { padding: 14px 34px; border-radius: 14px; font-size: 14px; display: inline-flex; align-items: center; gap: 10px; }
        #prevBtn.is-hidden { opacity: 0; pointer-events: none; }
        .submit-btn { width: 100%; margin-top: 34px; padding: 20px; border-radius: 18px; font-size: 17px; display: flex; align-items: center; justify-content: center; gap: 10px; box-shadow: 0 18px 40px -16px var(--brand-glow); }
        .spinner { width: 18px; height: 18px; border: 2.5px solid rgba(4,18,12,0.3); border-top-color: #04120c; border-radius: 50%; animation: spin 0.7s linear infinite; display: none; }
        .is-loading .spinner { display: block; }
        .is-loading .btn-icon { display: none; }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* ── STEP 5 FORM CONTROLS ── */
        .form-stack { display: grid; gap: 24px; }
        #step-5-content input,
        #step-5-content select,
        .onboarding-dark-input {
            background-color: var(--surface-2) !important;
            border: 1.5px solid #2a3552 !important;
            color: #ffffff !important;
            border-radius: 16px !important;
            width: 100%;
            padding: 17px 20px;
            font-family: inherit;
            font-size: 16px;
            transition: border-color 0.25s, box-shadow 0.25s, background 0.25s;
        }
        #step-5-content select { appearance: none; -webkit-appearance: none; cursor: pointer; padding-right: 48px;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='20' height='20' viewBox='0 0 24 24' fill='none' stroke='%238d99b0' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E") !important;
            background-repeat: no-repeat !important; background-position: right 18px center !important; }
        #step-5-content input::placeholder { color: #66728d !important; }
        #step-5-content select option { background-color: #0f1626 !important; color: #ffffff !important; padding: 12px; }
        #step-5-content input:focus,
        #step-5-content select:focus {
            border-color: var(--brand) !important;
            box-shadow: 0 0 0 4px rgba(16, 185, 129, 0.2) !important;
            outline: none !important;
        }
        .req { color: var(--danger); }
        .field-hint { font-size: 12px; color: var(--muted-2); margin-top: 8px; display: block; line-height: 1.5; }
        .field-label.small { margin-bottom: 10px; }

        #detail_reveal_container {
            display: none; padding: 22px; background: rgba(255,255,255,0.035); border: 1px solid var(--line-strong); border-radius: 20px;
        }
        #detail_reveal_container.show { display: block; animation: reveal 0.45s var(--ease) both; }
        @keyframes reveal { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        #detail_label { display: flex; align-items: center; gap: 8px; color: var(--brand-2); margin-bottom: 12px; }
        #detail_label ion-icon { font-size: 18px; }
        #detail_hint { font-size: 12px; color: var(--muted); margin: 10px 0 0; }

        /* ── SIDEBAR PREVIEW ── */
        .sidebar { display: none; }
        @media (min-width: 1024px) { .sidebar { display: block; position: sticky; top: 28px; } }
        .preview-card {
            padding: 34px 30px; border-radius: 28px; border: 1px solid var(--line);
            background: linear-gradient(180deg, rgba(255,255,255,0.06), rgba(255,255,255,0.02));
            backdrop-filter: blur(16px); -webkit-backdrop-filter: blur(16px);
        }
        .preview-head { display: flex; align-items: center; gap: 12px; color: var(--brand-2); font-weight: 900; font-size: 11px; text-transform: uppercase; letter-spacing: 0.16em; margin-bottom: 28px; }
        .preview-head ion-icon { font-size: 26px; }
        .preview-row { position: relative; padding-left: 22px; margin-bottom: 22px; }
        .preview-row::before { content: ""; position: absolute; left: 4px; top: 22px; bottom: -22px; width: 2px; background: var(--line); }
        .preview-row:last-child::before { display: none; }
        .preview-row::after { content: ""; position: absolute; left: 0; top: 5px; width: 10px; height: 10px; border-radius: 50%; background: var(--surface-3); border: 2px solid var(--line-strong); transition: 0.4s var(--ease); }
        .preview-row.filled::after { background: var(--brand); border-color: var(--brand); box-shadow: 0 0 12px var(--brand-glow); }
        .preview-row label { font-size: 10px; font-weight: 800; color: var(--muted-2); text-transform: uppercase; letter-spacing: 0.14em; display: block; }
        .preview-val { font-size: 16px; font-weight: 700; color: var(--text); margin-top: 4px; line-height: 1.35; word-break: break-word; }
        .preview-val.accent { color: var(--brand-2); }
        .preview-val.empty { color: var(--muted-2); }
        .preview-val.pop { animation: pop 0.45s var(--ease); }
        @keyframes pop { 0% { opacity: 0; transform: translateY(6px); } 100% { opacity: 1; transform: translateY(0); } }
        .preview-divider { border: 0; border-top: 1px solid var(--line); margin: 28px 0; }
        .perk-list { list-style: none; padding: 0; margin: 0; display: grid; gap: 16px; font-size: 13.5px; color: var(--muted); line-height: 1.5; }
        .perk-list li { display: flex; align-items: flex-start; gap: 12px; }
        .perk-list ion-icon { color: var(--brand); font-size: 20px; flex: none; margin-top: 1px; }
        .perk-list strong { color: var(--text); }

        /* ── TOAST + ALERT ── */
        .toast {
            position: fixed; left: 50%; bottom: 28px; transform: translate(-50%, 30px); opacity: 0; pointer-events: none; z-index: 50;
            background: #1b2438; border: 1px solid rgba(248,113,113,0.5); color: #fecaca; padding: 13px 20px; border-radius: 14px;
            font-size: 14px; font-weight: 600; display: flex; align-items: center; gap: 10px; max-width: calc(100vw - 32px);
            box-shadow: 0 18px 50px -12px rgba(0,0,0,0.8); transition: 0.4s var(--ease);
        }
        .toast.show { transform: translate(-50%, 0); opacity: 1; }
        .toast ion-icon { color: var(--danger); font-size: 20px; flex: none; }
        .alert-error { display: flex; gap: 12px; align-items: center; background: rgba(248,113,113,0.1); border: 1px solid rgba(248,113,113,0.4); color: #fecaca; padding: 14px 18px; border-radius: 16px; margin-bottom: 26px; font-size: 14px; font-weight: 600; }
        .alert-error ion-icon { font-size: 20px; flex: none; color: var(--danger); }
        .shake { animation: shake 0.45s var(--ease); }
        @keyframes shake { 10%,90% { transform: translateX(-2px); } 20%,80% { transform: translateX(4px); } 30%,50%,70% { transform: translateX(-7px); } 40%,60% { transform: translateX(7px); } }

        .mobile-preview { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 22px; }
        .mobile-preview:empty { display: none; }
        .chip { font-size: 11px; font-weight: 700; padding: 6px 12px; border-radius: 99px; background: rgba(16,185,129,0.12); border: 1px solid rgba(16,185,129,0.35); color: var(--brand-2); }
        @media (min-width: 1024px) { .mobile-preview { display: none !important; } }

        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0,0,0,0); border: 0; }

        @media (max-width: 640px) {
            .stepper-item { width: 44px; }
            .step-label { display: none; }
            .step-line { margin-top: 16px; }
            .stepper { margin-bottom: 30px; }
            .topbar { margin-bottom: 24px; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: 0.001ms !important; animation-iteration-count: 1 !important; transition-duration: 0.001ms !important; }
        }
    </style>
</head>

<body>

    <!-- Ambient background -->
    <div class="ambient" aria-hidden="true">
        <div class="orb o1"></div><div class="orb o2"></div><div class="orb o3"></div>
        <div class="grid-bg"></div>
    </div>

    <div class="page">

        <!-- HEADER -->
        <div class="topbar">
            <img src="<?php echo h($site_logo); ?>" alt="Crypto Evangelist Hub">
            <div class="topbar-right">
                <span>Section <span class="count" id="step-number">1</span> of 5</span>
                <a href="logout.php" class="exit-link">Exit</a>
            </div>
        </div>

        <!-- PROGRESS BAR -->
        <div class="progress-track" aria-hidden="true"><div class="progress-fill" id="progress-fill"></div></div>

        <!-- STEPPER BAR -->
        <div class="stepper" id="stepper" aria-label="Onboarding progress">
            <?php
            $step_names = ["Goal", "Path", "Context", "Level", "Finish"];
            for ($i = 1; $i <= 5; $i++): ?>
                <div class="stepper-item" id="item-<?php echo $i; ?>">
                    <button type="button" class="step-indicator <?php echo $i === 1 ? 'active' : ''; ?>" id="dot-<?php echo $i; ?>" data-step="<?php echo $i; ?>" aria-label="Step <?php echo $i; ?>: <?php echo h($step_names[$i-1]); ?>">
                        <span class="num"><?php echo $i; ?></span>
                        <ion-icon name="checkmark"></ion-icon>
                    </button>
                    <span class="step-label"><?php echo h($step_names[$i-1]); ?></span>
                </div>
                <?php if ($i < 5): ?><div class="step-line" id="line-<?php echo $i; ?>"></div><?php endif; ?>
            <?php endfor; ?>
        </div>

        <noscript>
            <div class="alert-error">JavaScript is required to complete onboarding. Please enable it and reload this page.</div>
        </noscript>

        <form id="onboardingForm" method="POST" class="layout" novalidate>

            <!-- LEFT: QUESTIONS -->
            <div class="glass-card" id="main-card">

                <?php if ($form_error !== ''): ?>
                    <div class="alert-error" role="alert">
                        <ion-icon name="alert-circle-outline"></ion-icon>
                        <span><?php echo h($form_error); ?></span>
                    </div>
                <?php endif; ?>

                <div class="mobile-preview" id="mobile-preview" aria-hidden="true"></div>

                <div class="steps-wrap">

                    <!-- STEP 1: GOAL SELECTION -->
                    <div class="step-box" id="step-1-content">
                        <span class="eyebrow">Step 1</span>
                        <h2 class="step-title">What is your main goal?</h2>
                        <p class="step-sub">Select an objective to help us find the right path for you.</p>

                        <div class="opt-grid cols-2" role="radiogroup" aria-label="Main goal">
                            <?php if (count($onboarding_goals) === 0): ?>
                                <div class="empty-state">No goals are available right now. Please contact admin.</div>
                            <?php endif; ?>
                            <?php foreach ($onboarding_goals as $gi => $g): ?>
                                <button type="button" class="opt-card goal-card" role="radio" aria-checked="false" data-goal="<?php echo h($g); ?>">
                                    <span class="opt-icon"><ion-icon name="<?php echo h($goal_icons[$gi % count($goal_icons)]); ?>"></ion-icon></span>
                                    <span class="opt-body"><span class="opt-title"><?php echo h($g); ?></span></span>
                                    <span class="check-mark"><ion-icon name="checkmark"></ion-icon></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <input type="hidden" name="user_goal" id="user_goal" value="" required>
                    </div>

                    <!-- STEP 2: INTERESTS (DYNAMICALLY FILTERED) -->
                    <div class="step-box hidden-step" id="step-2-content">
                        <span class="eyebrow">Step 2</span>
                        <h2 class="step-title">Which path interests you?</h2>
                        <p class="step-sub">We've found these specific specializations for your goal.</p>

                        <div id="interest-list" class="opt-grid cols-2" role="radiogroup" aria-label="Specialization">
                            <!-- INJECTED BY JAVASCRIPT BASED ON STEP 1 -->
                        </div>
                        <input type="hidden" name="interest_area" id="interest_area" value="" required>
                        <input type="hidden" name="assigned_path_id" id="assigned_path_id" value="" required>
                    </div>

                    <!-- STEP 3: STATUS & TIME -->
                    <div class="step-box hidden-step" id="step-3-content">
                        <span class="eyebrow">Step 3</span>
                        <h2 class="step-title">Tell us about your context</h2>
                        <p class="step-sub">A little about where you are helps us pace your roadmap.</p>

                        <div class="block-gap">
                            <label class="field-label">Current Status</label>
                            <div class="opt-grid status-grid" role="radiogroup" aria-label="Current status">
                                <?php foreach ($statuses as $s => $s_icon): ?>
                                    <button type="button" class="opt-card compact" role="radio" aria-checked="false" data-target="user_status" data-value="<?php echo h($s); ?>" data-preview="prev-status">
                                        <span class="opt-icon"><ion-icon name="<?php echo h($s_icon); ?>"></ion-icon></span>
                                        <span class="opt-title"><?php echo h($s); ?></span>
                                        <span class="check-mark"><ion-icon name="checkmark"></ion-icon></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <input type="hidden" name="user_status" id="user_status" value="">
                        </div>

                        <div>
                            <label class="field-label">Learning Time</label>
                            <div class="opt-grid cols-3" role="radiogroup" aria-label="Learning time">
                                <?php foreach ($times as $t => $t_meta): ?>
                                    <button type="button" class="opt-card" role="radio" aria-checked="false" data-target="learning_time" data-value="<?php echo h($t); ?>" data-preview="prev-time">
                                        <span class="opt-icon"><ion-icon name="<?php echo h($t_meta[0]); ?>"></ion-icon></span>
                                        <span class="opt-body">
                                            <span class="opt-title"><?php echo h($t); ?></span>
                                            <span class="opt-desc"><?php echo h($t_meta[1]); ?></span>
                                        </span>
                                        <span class="check-mark"><ion-icon name="checkmark"></ion-icon></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <input type="hidden" name="learning_time" id="learning_time" value="">
                        </div>
                    </div>

                    <!-- STEP 4: EXPERIENCE -->
                    <div class="step-box hidden-step" id="step-4-content">
                        <span class="eyebrow">Step 4</span>
                        <h2 class="step-title">What's your experience?</h2>
                        <p class="step-sub">Be honest — there's no wrong answer. We'll start exactly where you are.</p>
                        <div class="opt-stack" role="radiogroup" aria-label="Experience level">
                            <?php foreach ($lvls as $l => $l_meta): ?>
                                <button type="button" class="opt-card tall" role="radio" aria-checked="false" data-target="experience_level" data-value="<?php echo h($l); ?>" data-preview="prev-level">
                                    <span class="opt-icon"><ion-icon name="<?php echo h($l_meta[0]); ?>"></ion-icon></span>
                                    <span class="opt-body">
                                        <span class="opt-title"><?php echo h($l); ?></span>
                                        <span class="opt-desc"><?php echo h($l_meta[1]); ?></span>
                                    </span>
                                    <span class="check-mark"><ion-icon name="checkmark"></ion-icon></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <input type="hidden" name="experience_level" id="experience_level" value="">
                    </div>

                    <!-- ── STEP 5: CONTACT & SMART ACQUISITION ENGINE ── -->
                    <div class="step-box hidden-step" id="step-5-content">
                        <span class="eyebrow">Step 5</span>
                        <h2 class="step-title">Final Step! 🙌</h2>
                        <p class="step-sub">Connect your WhatsApp and let us know where you found us so we can credit your local cohort.</p>

                        <div class="form-stack">
                            <!-- 1. WhatsApp Contact -->
                            <div>
                                <label class="field-label small" for="phone_number">
                                    WhatsApp Phone Number <span class="req">*</span>
                                </label>
                                <input type="tel" name="phone_number" id="phone_number" inputmode="tel" autocomplete="tel"
                                       class="onboarding-dark-input"
                                       pattern="\+?[0-9\s\-()]{7,20}" maxlength="20"
                                       value="<?php echo h($old['phone_number'] ?? ''); ?>"
                                       placeholder="+234 801 234 5678" required>
                                <span class="field-hint">Used strictly for learning updates, mentor access, and scholarship opportunities.</span>
                            </div>

                            <!-- 2. Primary Source Selector -->
                            <div>
                                <label class="field-label small" for="acq_source_select">
                                    How did you hear about us? <span class="req">*</span>
                                </label>
                                <select name="acquisition_source" id="acq_source_select" class="onboarding-dark-input" required>
                                    <option value="" disabled selected hidden>-- Select where you found us --</option>
                                    <option value="Campus Outreach">🎓 Campus Outreach / School Event</option>
                                    <option value="NYSC">🇳🇬 NYSC / SAED Orientation Program</option>
                                    <option value="Community Event">🚀 Tech Meetup / Physical Event</option>
                                    <option value="Social Media">📱 Social Media (X / LinkedIn / Instagram)</option>
                                    <option value="Telegram">💬 Telegram Community / Channel</option>
                                    <option value="Friend">👥 Friend / Colleague Referral</option>
                                    <option value="Search">🔍 Google Search / Organic</option>
                                    <option value="Direct">🌐 Direct Visit</option>
                                </select>
                            </div>

                            <!-- 3. Dynamic Secondary Detail Container -->
                            <div id="detail_reveal_container">
                                <label id="detail_label" class="field-label" for="acq_detail_input" style="margin-bottom:12px;">
                                    <ion-icon name="location-outline" id="detail_icon"></ion-icon>
                                    <span id="detail_title">Specific Location / School</span>
                                </label>

                                <input type="text" name="acquisition_detail" id="acq_detail_input" list="detail_suggestions"
                                       class="onboarding-dark-input" maxlength="255" autocomplete="off"
                                       value="<?php echo h($old['acquisition_detail'] ?? ''); ?>"
                                       placeholder="e.g. UNILAG, FUTA, OAU">

                                <datalist id="detail_suggestions">
                                    <!-- Populated dynamically by JavaScript -->
                                </datalist>

                                <p id="detail_hint">Type your institution or choose from the suggested list.</p>
                            </div>
                        </div>

                        <input type="hidden" name="complete_onboarding" value="1">
                        <button type="submit" id="submitBtn" class="btn-continue submit-btn">
                            <span class="spinner" aria-hidden="true"></span>
                            <span id="submitLabel">Generate My Personalized Roadmap</span>
                            <ion-icon name="arrow-forward-outline" class="btn-icon" style="font-size:22px;"></ion-icon>
                        </button>
                    </div>
                </div>

                <!-- NAVIGATION ACTIONS -->
                <div id="nav-actions">
                    <button type="button" id="prevBtn" class="btn-back is-hidden">
                        <ion-icon name="arrow-back-outline"></ion-icon> Back
                    </button>
                    <button type="button" id="nextBtn" class="btn-continue">
                        <span>Continue</span> <ion-icon name="arrow-forward-outline"></ion-icon>
                    </button>
                </div>
            </div>

            <!-- RIGHT: PREVIEW SIDEBAR -->
            <aside class="sidebar" aria-label="Roadmap preview">
                <div class="preview-card">
                    <div class="preview-head">
                        <ion-icon name="map"></ion-icon>
                        <span>Roadmap Preview</span>
                    </div>

                    <div>
                        <div class="preview-row" id="row-goal">
                            <label>Selected Goal</label>
                            <div class="preview-val empty" id="prev-goal">---</div>
                        </div>
                        <div class="preview-row" id="row-interest">
                            <label>Career Specialization</label>
                            <div class="preview-val empty" id="prev-interest">---</div>
                        </div>
                        <div class="preview-row" id="row-path">
                            <label>Your Learning Path</label>
                            <div class="preview-val empty" id="prev-path">---</div>
                        </div>
                        <div class="preview-row" id="row-status">
                            <label>Status</label>
                            <div class="preview-val empty" id="prev-status">---</div>
                        </div>
                        <div class="preview-row" id="row-time">
                            <label>Learning Time</label>
                            <div class="preview-val empty" id="prev-time">---</div>
                        </div>
                        <div class="preview-row" id="row-level">
                            <label>Experience</label>
                            <div class="preview-val empty" id="prev-level">---</div>
                        </div>
                    </div>

                    <hr class="preview-divider">

                    <ul class="perk-list">
                        <li>
                            <ion-icon name="checkmark-circle"></ion-icon>
                            <span><strong>Structured Paths</strong> tailored to your specific goals.</span>
                        </li>
                        <li>
                            <ion-icon name="checkmark-circle"></ion-icon>
                            <span><strong>Direct Tracking</strong> of your skill progress.</span>
                        </li>
                    </ul>
                </div>
            </aside>
        </form>
    </div>

    <div class="toast" id="toast" role="status" aria-live="polite">
        <ion-icon name="alert-circle-outline"></ion-icon><span id="toast-msg"></span>
    </div>

    <script type="module" src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.esm.js"></script>
    <script nomodule src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
    <script>
    (function () {
        'use strict';

        // PASS PHP MATCHMAKER RULES TO JS (safely encoded)
        const matchmakerRules = <?php echo json_encode($matchmaker_rules, $json_flags); ?>;
        // Previously submitted values (only populated if the server rejected the submission)
        const oldState = <?php echo json_encode($old, $json_flags); ?>;

        const TOTAL_STEPS = 5;
        let step = 1;
        let autoTimer = null;
        let lastSource = '';

        const $ = (id) => document.getElementById(id);

        /* ───────────────── helpers ───────────────── */
        function markSelected(el) {
            el.parentElement.querySelectorAll('.opt-card').forEach(c => {
                c.classList.remove('selected');
                c.setAttribute('aria-checked', 'false');
            });
            el.classList.add('selected');
            el.setAttribute('aria-checked', 'true');
        }

        function setPreview(id, text) {
            const el = $(id);
            if (!el) return;
            const row = el.closest('.preview-row');
            const has = !!text;
            el.textContent = has ? text : '---';
            el.classList.toggle('empty', !has);
            if (has) {
                el.classList.remove('pop'); void el.offsetWidth; el.classList.add('pop');
            }
            if (row) row.classList.toggle('filled', has);
            renderMobileChips();
        }

        function renderMobileChips() {
            const box = $('mobile-preview');
            if (!box) return;
            box.innerHTML = '';
            ['prev-goal', 'prev-interest'].forEach(id => {
                const el = $(id);
                if (el && !el.classList.contains('empty')) {
                    const chip = document.createElement('span');
                    chip.className = 'chip';
                    chip.textContent = el.textContent;
                    box.appendChild(chip);
                }
            });
        }

        let toastTimer = null;
        function showToast(msg) {
            $('toast-msg').textContent = msg;
            const t = $('toast');
            t.classList.add('show');
            clearTimeout(toastTimer);
            toastTimer = setTimeout(() => t.classList.remove('show'), 3200);
            const card = $('main-card');
            card.classList.remove('shake'); void card.offsetWidth; card.classList.add('shake');
        }

        function scheduleAdvance() {
            clearTimeout(autoTimer);
            autoTimer = setTimeout(() => move(1), 420);
        }

        /* ───────────────── STEP 1: Goal Selection (filters Step 2) ───────────────── */
        function handleGoalSelection(goal, el, auto) {
            const changed = $('user_goal').value !== goal;
            $('user_goal').value = goal;
            setPreview('prev-goal', goal);
            markSelected(el);

            // A different goal invalidates any previously chosen interest/path
            if (changed) {
                $('interest_area').value = '';
                $('assigned_path_id').value = '';
                setPreview('prev-interest', '');
                setPreview('prev-path', '');
            }

            renderInterests(goal);
            if (auto) scheduleAdvance();
        }

        /* Builds the Step 2 list for the chosen goal (DOM-built: no injection / quote bugs) */
        function renderInterests(goal) {
            const container = $('interest-list');
            container.innerHTML = '';
            const filtered = matchmakerRules.filter(r => String(r.goal_name) === goal);

            if (filtered.length === 0) {
                const p = document.createElement('p');
                p.className = 'empty-state';
                p.textContent = 'No specific roadmap rules found for this goal. Please contact admin.';
                container.appendChild(p);
                return;
            }

            const currentName = $('interest_area').value;
            const currentPath = $('assigned_path_id').value;

            filtered.forEach(rule => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'opt-card';
                btn.setAttribute('role', 'radio');
                btn.setAttribute('aria-checked', 'false');
                btn.dataset.interest = rule.interest_name;
                btn.dataset.pathId = rule.learning_path_id;
                btn.dataset.pathName = rule.path_name || '';

                const icon = document.createElement('span');
                icon.className = 'opt-icon';
                icon.innerHTML = '<ion-icon name="compass-outline"></ion-icon>';

                const body = document.createElement('span');
                body.className = 'opt-body';
                const title = document.createElement('span');
                title.className = 'opt-title';
                title.textContent = rule.interest_name;
                body.appendChild(title);
                if (rule.path_name) {
                    const path = document.createElement('span');
                    path.className = 'opt-path';
                    path.innerHTML = '<ion-icon name="git-branch-outline"></ion-icon>';
                    path.appendChild(document.createTextNode(rule.path_name));
                    body.appendChild(path);
                }

                const check = document.createElement('span');
                check.className = 'check-mark';
                check.innerHTML = '<ion-icon name="checkmark"></ion-icon>';

                btn.appendChild(icon); btn.appendChild(body); btn.appendChild(check);

                if (currentName === String(rule.interest_name) && String(currentPath) === String(rule.learning_path_id)) {
                    btn.classList.add('selected');
                    btn.setAttribute('aria-checked', 'true');
                }
                container.appendChild(btn);
            });
        }

        /* ───────────────── STEP 2: Interest Selection (captures Path ID) ───────────────── */
        function handleInterestSelection(name, pathId, pathName, el, auto) {
            $('interest_area').value = name;
            $('assigned_path_id').value = pathId;
            setPreview('prev-interest', name);
            setPreview('prev-path', pathName);
            markSelected(el);
            if (auto) scheduleAdvance();
        }

        /* ───────────────── STEPS 3-4: Simple selection ───────────────── */
        function setSimple(id, val, el) {
            $(id).value = val;
            markSelected(el);
            if (el.dataset.preview) setPreview(el.dataset.preview, val);
        }

        /* ───────────────── validation per step ───────────────── */
        function validateStep(n) {
            if (n === 1 && !$('user_goal').value) return 'Please choose your main goal to continue.';
            if (n === 2 && (!$('interest_area').value || !$('assigned_path_id').value)) return 'Please pick the path that interests you.';
            if (n === 3) {
                if (!$('user_status').value) return 'Please select your current status.';
                if (!$('learning_time').value) return 'Please select how much time you can learn.';
            }
            if (n === 4 && !$('experience_level').value) return 'Please select your experience level.';
            return null;
        }

        /* ───────────────── STEPPER ENGINE ───────────────── */
        function move(dir) {
            clearTimeout(autoTimer);
            const target = step + dir;
            if (target < 1 || target > TOTAL_STEPS) return;

            if (dir > 0) {
                const msg = validateStep(step);
                if (msg) { showToast(msg); return; }
            }
            goTo(target, dir);
        }

        function goTo(n, dir) {
            if (n < 1 || n > TOTAL_STEPS || n === step) return;
            clearTimeout(autoTimer);

            $('step-' + step + '-content').classList.add('hidden-step');
            step = n;
            const next = $('step-' + step + '-content');
            next.classList.remove('hidden-step', 'slide-forward', 'slide-back');
            void next.offsetWidth;
            next.classList.add(dir >= 0 ? 'slide-forward' : 'slide-back');

            updateUI();

            const card = $('main-card');
            const top = card.getBoundingClientRect().top + window.scrollY - 20;
            if (window.scrollY > top) window.scrollTo({ top: Math.max(top, 0), behavior: 'smooth' });
        }

        function updateUI() {
            $('step-number').textContent = step;
            $('progress-fill').style.width = (step / TOTAL_STEPS * 100) + '%';

            const prev = $('prevBtn');
            prev.classList.toggle('is-hidden', step === 1);
            $('nextBtn').style.display = (step === TOTAL_STEPS) ? 'none' : 'inline-flex';

            // Sync Stepper Dots
            for (let i = 1; i <= TOTAL_STEPS; i++) {
                const dot = $('dot-' + i);
                const item = $('item-' + i);
                dot.classList.toggle('active', i === step);
                dot.classList.toggle('done', i < step);
                item.classList.toggle('is-active', i === step);
                item.classList.toggle('is-done', i < step);
                if (i < TOTAL_STEPS) $('line-' + i).classList.toggle('active', i < step);
            }
        }

        /* ───────────────── DYNAMIC SECONDARY ACQUISITION LOGIC ───────────────── */
        const campusSuggestions = [
            "UNILAG (University of Lagos)",
            "FUTA (Federal University of Technology Akure)",
            "OAU (Obafemi Awolowo University)",
            "UI (University of Ibadan)",
            "UNN (University of Nigeria Nsukka)",
            "UNIBEN (University of Benin)",
            "LASU (Lagos State University)",
            "ABU (Ahmadu Bello University)",
            "UniIlorin (University of Ilorin)",
            "Covenant University",
            "Babcock University",
            "Landmark University"
        ];

        const nyscSuggestions = [
            "Lagos Camp (Iyana-Ipaja)",
            "Abuja Orientation Camp (Kubwa)",
            "Oyo State Camp (Iseyin)",
            "Rivers State Camp (Nonwa-Gbam)",
            "Kaduna State Camp",
            "Enugu State Camp (Awgu)",
            "Ogun State Camp (Sagamu)",
            "Kano State Camp (Kusalla)"
        ];

        const socialSuggestions = [
            "X / Twitter",
            "LinkedIn",
            "Instagram",
            "TikTok",
            "YouTube Channel"
        ];

        const sourceConfig = {
            'Campus Outreach': {
                title: 'Which University / School?', icon: 'school-outline',
                placeholder: 'e.g. UNILAG, FUTA, UI (Select or type yours)', required: true,
                hint: 'Helps us link your account to your campus community cohort.', list: campusSuggestions
            },
            'NYSC': {
                title: 'Which State / Orientation Camp?', icon: 'flag-outline',
                placeholder: 'e.g. Lagos Batch B, Abuja Kubwa Camp', required: true,
                hint: 'Enter your current NYSC deployment state or batch.', list: nyscSuggestions
            },
            'Community Event': {
                title: 'Which Event / Meetup?', icon: 'calendar-outline',
                placeholder: 'e.g. Web3 Lagos, Tech Meetup', required: true,
                hint: 'Enter the name of the workshop or event you attended.', list: []
            },
            'Social Media': {
                title: 'Which Platform?', icon: 'share-social-outline',
                placeholder: 'e.g. X / Twitter, LinkedIn, Instagram', required: true,
                hint: 'Tell us which platform you saw our announcement on.', list: socialSuggestions
            },
            'Telegram': {
                title: 'Which Telegram Channel / Group?', icon: 'chatbubbles-outline',
                placeholder: 'e.g. Crypto Evangelist Community, Web3 Alpha Hub', required: false,
                hint: 'Optional: name of the group where the link was shared.', list: []
            },
            'Friend': {
                title: 'Who referred you? (Optional)', icon: 'people-outline',
                placeholder: "Friend's Name or Username", required: false,
                hint: "We'll credit their community referral score!", list: []
            }
        };

        function handleSourceChange(source) {
            const container = $('detail_reveal_container');
            const input = $('acq_detail_input');
            const datalist = $('detail_suggestions');
            const cfg = sourceConfig[source];

            // Clear previous datalist options
            datalist.innerHTML = '';

            // Switching to a different source: drop the old (now irrelevant) detail text
            if (lastSource !== source) { input.value = ''; }
            lastSource = source;

            if (cfg) {
                $('detail_title').textContent = cfg.title;
                $('detail_icon').setAttribute('name', cfg.icon);
                input.placeholder = cfg.placeholder;
                input.required = cfg.required;
                $('detail_hint').textContent = cfg.hint;
                cfg.list.forEach(item => {
                    const opt = document.createElement('option');
                    opt.value = item;
                    datalist.appendChild(opt);
                });
                container.classList.remove('show'); void container.offsetWidth;
                container.classList.add('show');
            } else {
                // Direct or Search -> hide and clear to avoid sending junk data
                container.classList.remove('show');
                input.required = false;
                input.value = '';
            }
        }

        /* ───────────────── EVENT WIRING ───────────────── */
        // Goal cards
        document.querySelectorAll('.goal-card').forEach(btn => {
            btn.addEventListener('click', () => handleGoalSelection(btn.dataset.goal, btn, true));
        });

        // Interest cards (delegated — they are created dynamically)
        $('interest-list').addEventListener('click', (e) => {
            const btn = e.target.closest('button.opt-card');
            if (!btn || !btn.dataset.interest) return;
            handleInterestSelection(btn.dataset.interest, btn.dataset.pathId, btn.dataset.pathName, btn, true);
        });

        // Simple cards (status, time, experience)
        document.querySelectorAll('[data-target][data-value]').forEach(btn => {
            btn.addEventListener('click', () => setSimple(btn.dataset.target, btn.dataset.value, btn));
        });

        // Navigation
        $('nextBtn').addEventListener('click', () => move(1));
        $('prevBtn').addEventListener('click', () => move(-1));

        // Clickable completed dots
        document.querySelectorAll('.step-indicator').forEach(dot => {
            dot.addEventListener('click', () => {
                const n = parseInt(dot.dataset.step, 10);
                if (n < step) goTo(n, -1);
            });
        });

        // Source select
        $('acq_source_select').addEventListener('change', (e) => handleSourceChange(e.target.value));

        // Enter key advances through steps 1-4 (step 5 uses native form submit)
        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Enter' || step >= TOTAL_STEPS) return;
            const t = e.target;
            if (t && t.tagName === 'BUTTON' && t.type === 'button' && t.classList.contains('opt-card')) return; // card handles its own click
            e.preventDefault();
            move(1);
        });

        // Final submission guard
        $('onboardingForm').addEventListener('submit', (e) => {
            for (let s = 1; s <= 4; s++) {
                const msg = validateStep(s);
                if (msg) {
                    e.preventDefault();
                    if (s !== step) goTo(s, s < step ? -1 : 1);
                    showToast(msg);
                    return;
                }
            }

            const phone = $('phone_number');
            const digits = phone.value.replace(/\D/g, '');
            if (!phone.value.trim() || !/^\+?[0-9\s\-()]{7,20}$/.test(phone.value.trim()) || digits.length < 7) {
                e.preventDefault();
                if (step !== 5) goTo(5, 1);
                phone.focus();
                showToast('Please enter a valid WhatsApp phone number.');
                return;
            }

            const src = $('acq_source_select');
            if (!src.value) {
                e.preventDefault();
                if (step !== 5) goTo(5, 1);
                src.focus();
                showToast('Please tell us how you heard about us.');
                return;
            }

            const detail = $('acq_detail_input');
            if (detail.required && !detail.value.trim()) {
                e.preventDefault();
                if (step !== 5) goTo(5, 1);
                detail.focus();
                showToast('Please complete the extra detail above.');
                return;
            }

            // Prevent double-submits
            const btn = $('submitBtn');
            btn.classList.add('is-loading');
            $('submitLabel').textContent = 'Building your roadmap…';
            setTimeout(() => { btn.disabled = true; }, 0);
        });

        // Restore button state when returning via browser back (bfcache)
        window.addEventListener('pageshow', (ev) => {
            if (ev.persisted) {
                const btn = $('submitBtn');
                btn.disabled = false;
                btn.classList.remove('is-loading');
                $('submitLabel').textContent = 'Generate My Personalized Roadmap';
            }
        });

        /* ───────────────── RESTORE STATE AFTER A SERVER-SIDE REJECTION ───────────────── */
        function restoreState() {
            if (!oldState || !oldState.user_goal) return false;

            const goalBtn = Array.from(document.querySelectorAll('.goal-card')).find(b => b.dataset.goal === oldState.user_goal);
            if (goalBtn) {
                handleGoalSelection(oldState.user_goal, goalBtn, false);
                const rule = matchmakerRules.find(r =>
                    String(r.goal_name) === oldState.user_goal &&
                    String(r.interest_name) === oldState.interest_area &&
                    String(r.learning_path_id) === String(oldState.assigned_path_id));
                if (rule) {
                    const btn = Array.from($('interest-list').querySelectorAll('button.opt-card'))
                        .find(b => b.dataset.interest === String(rule.interest_name) && b.dataset.pathId === String(rule.learning_path_id));
                    if (btn) handleInterestSelection(btn.dataset.interest, btn.dataset.pathId, btn.dataset.pathName, btn, false);
                }
            }

            ['user_status', 'learning_time', 'experience_level'].forEach(key => {
                const val = oldState[key];
                if (!val) return;
                const btn = Array.from(document.querySelectorAll('[data-target="' + key + '"]')).find(b => b.dataset.value === val);
                if (btn) setSimple(key, val, btn);
            });

            if (oldState.acquisition_source) {
                $('acq_source_select').value = oldState.acquisition_source;
                handleSourceChange(oldState.acquisition_source);
                $('acq_detail_input').value = oldState.acquisition_detail || '';
            }

            // Jump to the first incomplete step, or the final step
            let target = TOTAL_STEPS;
            for (let s = 1; s <= 4; s++) { if (validateStep(s)) { target = s; break; } }
            goTo(target, 1);
            return true;
        }

        updateUI();
        restoreState();
    })();
    </script>
</body>
</html>