<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// =========================================================
// HELPERS
// =========================================================

require_once 'includes/audience_helpers.php';

// =========================================================
// 1. WHATSAPP / CRM CSV EXPORT
//    Rebuilt server-side from the filters (no SQL is trusted from the browser)
// =========================================================
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['export_audience'])) {
    parse_str($_POST['filters'] ?? '', $filters);
    $where_clause = build_audience_query($filters, $conn);

    $phone_only = !empty($_POST['phone_only']);
    $wa_format  = !empty($_POST['wa_format']);
    if ($phone_only) $where_clause .= " AND " . PHONE_PRESENT;

    if (ob_get_length()) { ob_clean(); }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audience_segment_' . date('Y-m-d_H-i') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows names correctly
    fputcsv($output, ['First Name', 'Last Name', 'Email', 'Phone (WhatsApp)', 'WhatsApp Link', 'Status', 'Date Joined', 'Last Login', 'Courses Enrolled', 'Certificates', 'Goal', 'Interest']);

    $ex_sql = "SELECT first_name, last_name, email, phone_number, status, created_at, last_login, user_goal, interest_area,
                      (SELECT COUNT(*) FROM enrollments e WHERE e.user_id = users.id) AS courses_enrolled,
                      (SELECT COUNT(*) FROM certificates c WHERE c.user_id = users.id) AS certs
               FROM users WHERE $where_clause ORDER BY created_at DESC";
    $ex_res = $conn->query($ex_sql);

    $seen = [];
    if ($ex_res && $ex_res->num_rows > 0) {
        while ($row = $ex_res->fetch_assoc()) {
            $phone = $wa_format ? normalize_phone($row['phone_number']) : trim((string)$row['phone_number']);
            if ($phone !== '') {
                if (isset($seen[$phone])) continue;      // skip duplicate numbers
                $seen[$phone] = true;
            }
            $link = ($phone !== '') ? 'https://wa.me/' . normalize_phone($row['phone_number']) : '';
            fputcsv($output, [
                $row['first_name'],
                $row['last_name'],
                $row['email'],
                $phone,
                $link,
                $row['status'],
                date("Y-m-d", strtotime($row['created_at'])),
                $row['last_login'] ? date("Y-m-d", strtotime($row['last_login'])) : 'Never',
                $row['courses_enrolled'],
                $row['certs'],
                $row['user_goal'],
                $row['interest_area'],
            ]);
        }
    }
    fclose($output);
    exit;
}

// =========================================================
// 2. AJAX ENDPOINT (real-time audience count + sample)
// =========================================================
if (isset($_GET['ajax_count'])) {
    header('Content-Type: application/json');

    $where_clause = build_audience_query($_GET, $conn);

    $count_res = $conn->query("SELECT COUNT(*) FROM users WHERE $where_clause");
    $total = $count_res ? (int)$count_res->fetch_row()[0] : 0;

    $phone_res = $conn->query("SELECT COUNT(*) FROM users WHERE $where_clause AND " . PHONE_PRESENT);
    $with_phone = $phone_res ? (int)$phone_res->fetch_row()[0] : 0;

    $sample = [];
    $sample_res = $conn->query("SELECT username, email, phone_number, last_login,
                                       (SELECT COUNT(*) FROM enrollments e WHERE e.user_id = users.id) AS enrolled
                                FROM users WHERE $where_clause ORDER BY created_at DESC LIMIT 5");
    if ($sample_res) {
        while ($row = $sample_res->fetch_assoc()) {
            $sample[] = [
                'username'  => $row['username'],
                'email'     => $row['email'],
                'has_phone' => trim((string)$row['phone_number']) !== '',
                'enrolled'  => (int)$row['enrolled'],
                'last_login'=> $row['last_login'] ? date('M j, Y', strtotime($row['last_login'])) : 'Never',
            ];
        }
    }

    echo json_encode([
        'total'        => number_format($total),
        'raw_total'    => $total,
        'with_phone'   => $with_phone,
        'phone_total'  => number_format($with_phone),
        'sql_base64'   => base64_encode($where_clause), // kept for process_campaign
        'sample'       => $sample
    ]);
    exit;
}

// =========================================================
// 3. NORMAL PAGE LOAD DATA
// =========================================================
$paths     = $conn->query("SELECT id, title FROM learning_paths WHERE is_active = 1");
$courses   = $conn->query("SELECT id, title FROM courses WHERE status = 'Active'");
$templates = $conn->query("SELECT id, name, type, channel FROM email_templates WHERE type != 'Transactional'");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Campaign Builder - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">

    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --sg-bg: #f5f6fa; --sg-card: #ffffff; --sg-line: #e6e9f2; --sg-ink: #0f172a; --sg-muted: #64748b;
            --sg-field: #f8fafc; --sg-brand: #2563eb; --sg-brand-soft: #eef3ff; --sg-brand-line: #d6e2ff;
            --sg-wa: #16a34a; --sg-wa-soft: #ecfdf3; --sg-warn: #b45309; --sg-warn-soft: #fff7e6;
        }
        html.night-mode {
            --sg-bg: #0f1115; --sg-card: #111318; --sg-line: #1f2937; --sg-ink: #f3f4f6; --sg-muted: #9ca3af;
            --sg-field: #0f1115; --sg-brand-soft: #14203d; --sg-brand-line: #1e3a8a; --sg-wa-soft: #0f2a1b; --sg-warn-soft: #2a1f0a;
        }
        body { font-family: 'Inter', sans-serif; background: var(--sg-bg); color: var(--sg-ink); }
        html.night-mode body, html.night-mode .main_content { background-color: var(--sg-bg) !important; color: var(--sg-ink) !important; }

        .sg-card { background: var(--sg-card); border: 1px solid var(--sg-line); border-radius: 1.25rem; }
        .sg-title { color: var(--sg-ink); }
        .sg-muted { color: var(--sg-muted); }
        .sg-label { display: block; font-size: .75rem; font-weight: 600; color: var(--sg-muted); margin-bottom: .35rem; }
        .sg-input { width: 100%; border-radius: .75rem; border: 1px solid var(--sg-line); padding: .65rem .9rem; font-size: .875rem;
                    outline: none; transition: .15s; background: var(--sg-field); color: var(--sg-ink); }
        .sg-input:focus { border-color: var(--sg-brand); box-shadow: 0 0 0 3px rgba(37,99,235,.15); }
        .sg-input:disabled { opacity: .55; cursor: not-allowed; }
        .sg-input.is-set { border-color: var(--sg-brand); background: var(--sg-brand-soft); }

        .sg-section { border: 1px solid var(--sg-line); border-radius: 1rem; padding: 1.1rem 1.1rem 1.2rem; }
        .sg-section.course { background: var(--sg-brand-soft); border-color: var(--sg-brand-line); }
        .sg-section h4 { font-size: .9rem; font-weight: 700; display: flex; align-items: center; gap: .5rem; margin-bottom: .9rem; color: var(--sg-ink); }
        .sg-section h4 ion-icon { color: var(--sg-brand); font-size: 1.1rem; }

        .sg-chip { display: inline-flex; align-items: center; gap: .4rem; font-size: .75rem; font-weight: 600; padding: .4rem .75rem;
                   border-radius: 999px; border: 1px solid var(--sg-line); background: var(--sg-card); color: var(--sg-ink); cursor: pointer; transition: .15s; }
        .sg-chip:hover { border-color: var(--sg-brand); color: var(--sg-brand); }
        .sg-chip.active-filter { background: var(--sg-brand-soft); border-color: var(--sg-brand-line); color: var(--sg-brand); cursor: default; }
        .sg-chip.active-filter button { line-height: 1; font-size: 1rem; opacity: .7; }
        .sg-chip.active-filter button:hover { opacity: 1; }

        .sg-hint { font-size: .75rem; color: var(--sg-brand); background: var(--sg-card); border: 1px dashed var(--sg-brand-line);
                   border-radius: .75rem; padding: .55rem .8rem; margin-top: .9rem; display: flex; gap: .5rem; align-items: flex-start; }

        .sg-count { font-size: 2.6rem; font-weight: 800; line-height: 1; letter-spacing: -.03em; color: var(--sg-brand); }
        .sg-bar { height: .5rem; border-radius: 999px; background: var(--sg-line); overflow: hidden; }
        .sg-bar > div { height: 100%; background: var(--sg-wa); border-radius: 999px; transition: width .4s ease; }

        .sg-btn-primary { width: 100%; background: var(--sg-brand); color: #fff; padding: .9rem; border-radius: .9rem; font-weight: 700;
                          display: flex; align-items: center; justify-content: center; gap: .5rem; transition: .15s; }
        .sg-btn-primary:hover:not(:disabled) { filter: brightness(.92); }
        .sg-btn-wa { width: 100%; background: var(--sg-wa); color: #fff; padding: .9rem; border-radius: .9rem; font-weight: 700;
                     display: flex; align-items: center; justify-content: center; gap: .5rem; transition: .15s; }
        .sg-btn-wa:hover:not(:disabled) { filter: brightness(.92); }
        .sg-btn-primary:disabled, .sg-btn-wa:disabled { opacity: .45; cursor: not-allowed; }
        .sg-btn-ghost { font-size: .75rem; font-weight: 600; color: var(--sg-muted); }
        .sg-btn-ghost:hover { color: var(--sg-brand); }

        .sg-row { display: flex; align-items: center; justify-content: space-between; gap: .75rem; padding: .6rem 0; border-bottom: 1px solid var(--sg-line); font-size: .8rem; }
        .sg-row:last-child { border-bottom: 0; }
        .sg-pill { font-size: .65rem; font-weight: 700; padding: .15rem .5rem; border-radius: 999px; }
        .sg-pill.ok { background: var(--sg-wa-soft); color: var(--sg-wa); }
        .sg-pill.no { background: var(--sg-warn-soft); color: var(--sg-warn); }

        .sg-sticky { position: sticky; top: 1.25rem; }
        .sg-switch { display: flex; gap: .6rem; align-items: flex-start; font-size: .8rem; cursor: pointer; }
        .sg-switch input { margin-top: .2rem; accent-color: var(--sg-wa); }

        @media (prefers-reduced-motion: reduce) { * { transition: none !important; animation: none !important; } }
    </style>

    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
</head>
<body>
    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container max-w-7xl mx-auto p-4 md:p-8">

                <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 class="text-2xl md:text-3xl font-extrabold tracking-tight sg-title">Smart Segmentation Engine</h2>
                        <p class="text-sm sg-muted mt-1">Build an audience, then email it or export it for WhatsApp outreach.</p>
                    </div>
                    <button type="button" id="resetAll" class="sg-btn-ghost flex items-center gap-1">
                        <ion-icon name="refresh-outline"></ion-icon> Reset all filters
                    </button>
                </div>

                <!-- QUICK SEGMENTS -->
                <div class="sg-card p-4 md:p-5 mb-6">
                    <div class="flex items-center gap-2 mb-3">
                        <ion-icon name="flash" class="text-blue-600"></ion-icon>
                        <span class="text-sm font-bold sg-title">Quick segments</span>
                        <span class="text-xs sg-muted">One click, ready to export</span>
                    </div>
                    <div class="flex flex-wrap gap-2" id="presetRow">
                        <button type="button" class="sg-chip" data-preset="activate"><ion-icon name="play-circle-outline"></ion-icon> Enrolled, not finished</button>
                        <button type="button" class="sg-chip" data-preset="idle_learners"><ion-icon name="hourglass-outline"></ion-icon> Abandoned learners (14d idle)</button>
                        <button type="button" class="sg-chip" data-preset="no_course"><ion-icon name="person-add-outline"></ion-icon> Signed up, no course yet</button>
                        <button type="button" class="sg-chip" data-preset="new_week"><ion-icon name="sparkles-outline"></ion-icon> New this week</button>
                        <button type="button" class="sg-chip" data-preset="winback"><ion-icon name="return-up-back-outline"></ion-icon> Win-back (30d+)</button>
                        <button type="button" class="sg-chip" data-preset="alumni"><ion-icon name="ribbon-outline"></ion-icon> Alumni (certified)</button>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center gap-2" id="savedRow"></div>
                </div>

                <div class="grid lg:grid-cols-12 gap-6 lg:gap-8">

                    <!-- LEFT: FILTERS -->
                    <div class="lg:col-span-7">
                        <div class="sg-card p-5 md:p-7">
                            <h3 class="font-bold sg-title mb-1 flex items-center gap-2 text-lg">
                                <ion-icon name="funnel" class="text-blue-600"></ion-icon> Define target audience
                            </h3>
                            <p class="text-xs sg-muted mb-5">Only active students are ever included. Filters combine (AND).</p>

                            <div id="activeChips" class="flex flex-wrap gap-2 mb-5 empty:hidden"></div>

                            <form id="filterForm" class="space-y-5" onsubmit="return false;">

                                <!-- Course progress -->
                                <div class="sg-section course">
                                    <h4><ion-icon name="school"></ion-icon> Course progress</h4>
                                    <div class="grid md:grid-cols-2 gap-4">
                                        <div>
                                            <label class="sg-label">Target course</label>
                                            <select name="course_id" id="course_id" class="sg-input filter-input">
                                                <option value="">No course filter</option>
                                                <option value="any">★ Any course (all courses)</option>
                                                <?php while($c = $courses->fetch_assoc()): ?>
                                                    <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['title']); ?></option>
                                                <?php endwhile; ?>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="sg-label">Course status</label>
                                            <select name="course_status" id="course_status" class="sg-input filter-input" disabled>
                                                <option value="started">Has started (enrolled)</option>
                                                <option value="in_progress">In progress (enrolled, not certified)</option>
                                                <option value="not_started">Has not started</option>
                                                <option value="completed">Completed (certified)</option>
                                                <option value="abandoned">Abandoned (idle 14+ days)</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="sg-hint" id="courseHint" hidden>
                                        <ion-icon name="information-circle-outline" class="text-base mt-px"></ion-icon>
                                        <span id="courseHintText"></span>
                                    </div>
                                    <div class="mt-4">
                                        <label class="sg-label">Global certification</label>
                                        <select name="is_certified" class="sg-input filter-input">
                                            <option value="">Any</option>
                                            <option value="yes">Is certified (has at least 1 diploma)</option>
                                            <option value="no">Not certified yet</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Onboarding -->
                                <div class="sg-section">
                                    <h4><ion-icon name="compass-outline"></ion-icon> Goals and interests</h4>
                                    <div class="grid md:grid-cols-2 gap-4 mb-4">
                                        <div>
                                            <label class="sg-label">User goal</label>
                                            <select name="goal" class="sg-input filter-input">
                                                <option value="">Any goal</option>
                                                <option value="Get my first tech / remote job">Get my first tech job</option>
                                                <option value="Learn Data Analytics">Data Analytics</option>
                                                <option value="Learn AI & Automation">AI & Automation</option>
                                                <option value="Learn Web3 / Crypto">Web3 / Crypto</option>
                                                <option value="Become a Digital Creator">Digital Creator</option>
                                                <option value="Start Freelancing">Freelancing</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="sg-label">Assigned path</label>
                                            <select name="path" class="sg-input filter-input">
                                                <option value="">Any path</option>
                                                <?php while($p = $paths->fetch_assoc()): ?>
                                                    <option value="<?php echo $p['id']; ?>"><?php echo htmlspecialchars($p['title']); ?></option>
                                                <?php endwhile; ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div>
                                        <label class="sg-label">Interest area</label>
                                        <select name="interest" class="sg-input filter-input">
                                            <option value="">Any interest</option>
                                            <option value="Customer Support">Customer Support</option>
                                            <option value="Data Analytics">Data Analytics</option>
                                            <option value="AI Automation">AI Automation</option>
                                            <option value="Cybersecurity">Cybersecurity</option>
                                            <option value="Web3 / Crypto">Web3 / Crypto</option>
                                            <option value="Content Creation">Content Creation</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Activity & registration -->
                                <div class="sg-section">
                                    <h4><ion-icon name="pulse-outline"></ion-icon> Activity and registration</h4>
                                    <div class="grid md:grid-cols-2 gap-4 mb-4">
                                        <div>
                                            <label class="sg-label">Inactivity (win-back)</label>
                                            <select name="inactive" class="sg-input filter-input">
                                                <option value="">Any activity level</option>
                                                <option value="7">Inactive for 7+ days</option>
                                                <option value="14">Inactive for 14+ days</option>
                                                <option value="30">Inactive for 30+ days</option>
                                                <option value="never">Never logged in</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="sg-label">Contact reach</label>
                                            <select name="reach" class="sg-input filter-input">
                                                <option value="">Any</option>
                                                <option value="phone">Has a phone number (WhatsApp-ready)</option>
                                                <option value="no_phone">Missing phone number (email only)</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="grid md:grid-cols-2 gap-4">
                                        <div>
                                            <label class="sg-label">Registered from</label>
                                            <input type="date" name="reg_start" class="sg-input filter-input">
                                        </div>
                                        <div>
                                            <label class="sg-label">Registered to</label>
                                            <input type="date" name="reg_end" class="sg-input filter-input">
                                        </div>
                                    </div>
                                </div>

                            </form>
                        </div>
                    </div>

                    <!-- RIGHT: LAUNCHER -->
                    <div class="lg:col-span-5">
                        <div class="sg-sticky flex flex-col gap-6">

                            <div class="sg-card p-5 md:p-7" style="border-top: 4px solid var(--sg-brand);">
                                <div class="flex items-center justify-between mb-4">
                                    <h3 class="text-lg font-bold sg-title flex items-center gap-2">
                                        <ion-icon name="rocket" class="text-blue-600"></ion-icon> Launch campaign
                                    </h3>
                                    <div id="loader" class="hidden"><ion-icon name="sync" class="animate-spin text-xl text-blue-500"></ion-icon></div>
                                </div>

                                <!-- Audience summary -->
                                <div class="rounded-xl p-4 mb-5" style="background: var(--sg-brand-soft); border: 1px solid var(--sg-brand-line);">
                                    <div class="flex items-end justify-between">
                                        <div>
                                            <div class="text-xs font-semibold sg-muted mb-1">Targeting</div>
                                            <div class="sg-count" id="audience_count">0</div>
                                            <div class="text-xs sg-muted mt-1">students</div>
                                        </div>
                                        <div class="text-right">
                                            <div class="text-xl font-bold" style="color: var(--sg-wa);" id="phone_count">0</div>
                                            <div class="text-xs sg-muted">with WhatsApp numbers</div>
                                        </div>
                                    </div>
                                    <div class="sg-bar mt-4"><div id="phoneBar" style="width:0%"></div></div>
                                    <div class="text-xs sg-muted mt-2" id="phoneBarText">Phone coverage: 0%</div>
                                </div>

                                <!-- Blast (posts filters + template_id to process_campaign, which rebuilds the audience server-side) -->
                                <form action="process_campaign" method="POST" id="launchForm" class="space-y-4">
                                    <input type="hidden" name="filters" id="launch_filters" value="">
                                    <div>
                                        <label class="sg-label">Email template</label>
                                        <select name="template_id" id="template_select" class="sg-input cursor-pointer" required>
                                            <option value="">Choose a template</option>
                                            <?php
                                            $templates->data_seek(0);
                                            while($t = $templates->fetch_assoc()):
                                            ?>
                                                <?php $ch = ($t['channel'] ?? 'email') === 'whatsapp' ? 'whatsapp' : 'email'; ?>
                                                <option value="<?php echo $t['id']; ?>" data-channel="<?php echo $ch; ?>"><?php echo htmlspecialchars($t['name']); ?> (<?php echo htmlspecialchars($t['type']); ?> · <?php echo $ch === 'whatsapp' ? 'WhatsApp' : 'Email'; ?>)</option>
                                            <?php endwhile; ?>
                                        </select>
                                    </div>
                                    <button type="submit" id="sendBtn" disabled class="sg-btn-primary">
                                        <ion-icon name="paper-plane-outline" class="text-lg"></ion-icon> <span id="btn_verb">Send email to</span> <span id="btn_count">0</span> students
                                    </button>
                                </form>

                                <div class="my-5 flex items-center gap-3 text-xs sg-muted">
                                    <span class="flex-1 h-px" style="background: var(--sg-line);"></span> or <span class="flex-1 h-px" style="background: var(--sg-line);"></span>
                                </div>

                                <!-- WhatsApp export (rebuilt server-side from the filters) -->
                                <form method="POST" action="" id="exportForm" class="space-y-3">
                                    <input type="hidden" name="filters" id="export_filters" value="">
                                    <label class="sg-switch sg-title">
                                        <input type="checkbox" name="phone_only" id="phone_only" value="1" checked>
                                        <span><strong>Only people with a phone number</strong><br><span class="sg-muted">Skips blank numbers so your ops lead gets a clean list.</span></span>
                                    </label>
                                    <label class="sg-switch sg-title">
                                        <input type="checkbox" name="wa_format" value="1" checked>
                                        <span><strong>Format numbers for WhatsApp</strong><br><span class="sg-muted">0803… becomes 234803…, duplicates removed, wa.me link added.</span></span>
                                    </label>
                                    <button type="submit" name="export_audience" id="exportBtn" disabled class="sg-btn-wa">
                                        <ion-icon name="logo-whatsapp" class="text-xl"></ion-icon> Export <span id="export_count">0</span> contacts (CSV)
                                    </button>
                                </form>
                            </div>

                            <!-- Preview -->
                            <div class="sg-card p-5">
                                <h4 class="font-bold sg-title text-sm mb-2 flex items-center justify-between">
                                    Latest 5 in this audience <ion-icon name="people" class="text-blue-500"></ion-icon>
                                </h4>
                                <div id="audience_sample">
                                    <div class="text-center sg-muted text-xs py-6 italic">Adjust filters to load preview...</div>
                                </div>
                            </div>

                        </div>
                    </div>

                </div>
            </div>

            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>

    </div>

    <?php include 'includes/footer.php'; ?>

    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const $ = id => document.getElementById(id);
        const form          = $('filterForm');
        const filterInputs  = [...document.querySelectorAll('.filter-input')];
        const loader        = $('loader');
        const sampleBox     = $('audience_sample');
        const launchFilters = $('launch_filters');
        const exportFilters = $('export_filters');
        const sendBtn       = $('sendBtn');
        const exportBtn     = $('exportBtn');
        const templateSel   = $('template_select');
        const phoneOnly     = $('phone_only');
        const courseSel     = $('course_id');
        const statusSel     = $('course_status');

        const FIELD_LABELS = {
            goal: 'Goal', path: 'Path', interest: 'Interest', inactive: 'Activity', reach: 'Reach',
            reg_start: 'From', reg_end: 'To', course_id: 'Course', course_status: 'Status', is_certified: 'Certified'
        };

        let lastData = { raw_total: 0, with_phone: 0 };
        let controller = null;
        let timer = null;

        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

        // Only send filters that actually have a value
        const currentParams = () => {
            const p = new URLSearchParams();
            filterInputs.forEach(i => {
                if (i.disabled) return;
                if (i.value !== '') p.append(i.name, i.value);
            });
            return p;
        };

        // Course status only makes sense once a course (or "Any") is chosen
        const syncCourseUI = () => {
            const on = courseSel.value !== '';
            statusSel.disabled = !on;
            const hint = $('courseHint');
            if (!on) { hint.hidden = true; return; }
            const scope = courseSel.value === 'any' ? 'any course' : 'this course';
            const text = {
                started:     `Students enrolled in ${scope}.`,
                in_progress: courseSel.value === 'any'
                                ? 'Students enrolled in at least one course they have not finished yet. Ideal for "come back and continue" nudges.'
                                : 'Students enrolled in this course who have not earned its certificate.',
                not_started: courseSel.value === 'any' ? 'Students who have never enrolled in any course.' : 'Students who have not enrolled in this course.',
                completed:   courseSel.value === 'any' ? 'Students who earned at least one certificate.' : 'Students certified in this course.',
                abandoned:   `Enrolled in ${scope}, not certified, and no login for 14+ days.`
            }[statusSel.value];
            $('courseHintText').textContent = text;
            hint.hidden = false;
        };

        const renderChips = () => {
            const box = $('activeChips');
            box.innerHTML = '';
            filterInputs.forEach(i => {
                if (i.disabled || i.value === '') return;
                i.classList.add('is-set');
                const val = i.tagName === 'SELECT' ? i.options[i.selectedIndex].text.replace('★ ', '') : i.value;
                const chip = document.createElement('span');
                chip.className = 'sg-chip active-filter';
                chip.innerHTML = `<span>${esc(FIELD_LABELS[i.name])}: ${esc(val)}</span><button type="button" aria-label="Remove filter">&times;</button>`;
                chip.querySelector('button').onclick = () => {
                    i.value = '';
                    if (i === courseSel) statusSel.value = 'started';
                    update();
                };
                box.appendChild(chip);
            });
            filterInputs.forEach(i => { if (i.value === '' || i.disabled) i.classList.remove('is-set'); });
        };

        const checkSendAbility = () => {
            // WhatsApp templates can only reach students who have a phone number
            const isWA = templateSel.selectedOptions[0]?.dataset.channel === 'whatsapp';
            const total = isWA ? lastData.with_phone : lastData.raw_total;
            $('btn_verb').textContent = isWA ? 'Send WhatsApp to' : 'Send email to';
            $('btn_count').textContent = Number(total || 0).toLocaleString();
            sendBtn.disabled = !(total > 0 && templateSel.value !== '');
            const exportable = phoneOnly.checked ? lastData.with_phone : total;
            $('export_count').textContent = exportable.toLocaleString();
            exportBtn.disabled = !(exportable > 0);
        };

        const fetchAudience = () => {
            if (controller) controller.abort();
            controller = new AbortController();
            loader.classList.remove('hidden');

            const params = currentParams();
            exportFilters.value = params.toString();
            launchFilters.value = params.toString();

            fetch(window.location.pathname + '?ajax_count=1&' + params.toString(), { signal: controller.signal })
                .then(r => r.json())
                .then(data => {
                    loader.classList.add('hidden');
                    lastData = data;

                    $('audience_count').textContent = data.total;
                    $('phone_count').textContent = data.phone_total;
                    const pct = data.raw_total > 0 ? Math.round((data.with_phone / data.raw_total) * 100) : 0;
                    $('phoneBar').style.width = pct + '%';
                    $('phoneBarText').textContent = `Phone coverage: ${pct}%` + (data.raw_total > data.with_phone ? ` (${(data.raw_total - data.with_phone).toLocaleString()} have no number)` : '');

                                        checkSendAbility();

                    if (data.sample.length > 0) {
                        sampleBox.innerHTML = data.sample.map(u => `
                            <div class="sg-row">
                                <div class="min-w-0">
                                    <div class="font-semibold sg-title truncate">${esc(u.username)}</div>
                                    <div class="sg-muted truncate">${esc(u.email)}</div>
                                </div>
                                <div class="text-right shrink-0">
                                    <span class="sg-pill ${u.has_phone ? 'ok' : 'no'}">${u.has_phone ? 'WhatsApp' : 'No phone'}</span>
                                    <div class="sg-muted mt-1">${u.enrolled} course${u.enrolled === 1 ? '' : 's'} &middot; ${esc(u.last_login)}</div>
                                </div>
                            </div>`).join('');
                    } else {
                        sampleBox.innerHTML = '<div class="text-center text-red-400 text-xs py-6">No students match these filters. Try removing one.</div>';
                    }
                })
                .catch(err => {
                    if (err.name === 'AbortError') return;
                    console.error('Error:', err);
                    loader.classList.add('hidden');
                });
        };

        const update = () => {
            syncCourseUI();
            renderChips();
            clearTimeout(timer);
            timer = setTimeout(fetchAudience, 200); // debounce rapid changes
        };

        // ---------- Quick segments ----------
        const setFilters = (obj) => {
            filterInputs.forEach(i => { i.value = ''; });
            statusSel.value = 'started';
            Object.entries(obj).forEach(([k, v]) => {
                const el = form.elements[k];
                if (el) el.value = v;
            });
            update();
        };
        const iso = d => d.toISOString().slice(0, 10);
        const PRESETS = {
            activate:      () => ({ course_id: 'any', course_status: 'in_progress' }),
            idle_learners: () => ({ course_id: 'any', course_status: 'abandoned' }),
            no_course:     () => ({ course_id: 'any', course_status: 'not_started' }),
            new_week:      () => ({ reg_start: iso(new Date(Date.now() - 7 * 864e5)), reg_end: iso(new Date()) }),
            winback:       () => ({ inactive: '30' }),
            alumni:        () => ({ is_certified: 'yes' })
        };
        document.querySelectorAll('[data-preset]').forEach(b => {
            b.addEventListener('click', () => setFilters(PRESETS[b.dataset.preset]()));
        });

        // ---------- Saved segments (stored in this browser) ----------
        const STORE_KEY = 'gmtSegments';
        const loadSaved = () => { try { return JSON.parse(localStorage.getItem(STORE_KEY)) || []; } catch (e) { return []; } };
        const saveSaved = list => { try { localStorage.setItem(STORE_KEY, JSON.stringify(list)); } catch (e) {} };
        const renderSaved = () => {
            const row = $('savedRow');
            const list = loadSaved();
            row.innerHTML = '<button type="button" id="saveSeg" class="sg-chip"><ion-icon name="bookmark-outline"></ion-icon> Save current filters</button>';
            list.forEach((s, idx) => {
                const wrap = document.createElement('span');
                wrap.className = 'sg-chip';
                wrap.innerHTML = `<span><ion-icon name="bookmark"></ion-icon> ${esc(s.name)}</span><button type="button" aria-label="Delete segment" class="sg-muted">&times;</button>`;
                wrap.querySelector('span').onclick = () => setFilters(s.filters);
                wrap.querySelector('button').onclick = (e) => { e.stopPropagation(); list.splice(idx, 1); saveSaved(list); renderSaved(); };
                row.appendChild(wrap);
            });
            $('saveSeg').onclick = () => {
                const filters = Object.fromEntries(currentParams());
                if (Object.keys(filters).length === 0) { alert('Set at least one filter first.'); return; }
                const name = prompt('Name this segment:');
                if (!name) return;
                list.push({ name: name.trim().slice(0, 40), filters });
                saveSaved(list);
                renderSaved();
            };
        };

        // ---------- Events ----------
        filterInputs.forEach(i => {
            i.addEventListener('change', update);
            if (i.type === 'date') i.addEventListener('input', update);
        });
        $('resetAll').addEventListener('click', () => setFilters({}));
        templateSel.addEventListener('change', checkSendAbility);
        phoneOnly.addEventListener('change', checkSendAbility);

        // Make sure the export form always carries the latest filters
        $('exportForm').addEventListener('submit', () => { exportFilters.value = currentParams().toString(); });

        // Initial load
        renderSaved();
        update();
    });
    </script>
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>