<?php
session_start();

// AJAX mode (date-range switcher): ?ajax=perf returns JSON only.
$is_ajax = (isset($_GET['ajax']) && $_GET['ajax'] === 'perf');
if ($is_ajax) {
    ob_start(); // swallow any stray output from includes so the JSON stays clean
}

require_once '../db.php';
require_once 'includes/security.php'; // Ensures proper access control

// =========================================================================
// 1. DETERMINE CONTEXT
// =========================================================================
$current_user_id = $_SESSION['user_id'] ?? null;
$user_role       = $_SESSION['role'] ?? '';
$username        = $_SESSION['username'] ?? '';
$is_admin        = ($user_role === 'Admin');

if ($current_user_id === null) {
    if ($is_ajax) {
        while (ob_get_level()) { ob_end_clean(); }
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'unauthenticated']);
    } else {
        http_response_code(403);
        echo 'Forbidden';
    }
    exit;
}

// =========================================================================
// HELPERS (prefixed dash_ so they can't clash with your includes)
// =========================================================================

/** Run a prepared statement. Returns a result set or null (and logs) on failure. */
function dash_query(mysqli $conn, string $sql, string $types = '', array $params = []): ?mysqli_result {
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('[dashboard] prepare failed: ' . $conn->error);
            return null;
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            error_log('[dashboard] execute failed: ' . $stmt->error);
            $stmt->close();
            return null;
        }
        $res = $stmt->get_result();
        $stmt->close();
        return $res ?: null;
    } catch (Throwable $e) {
        error_log('[dashboard] query error: ' . $e->getMessage());
        return null;
    }
}

/** First column of the first row (0 when empty / NULL / failed). */
function dash_value(mysqli $conn, string $sql, string $types = '', array $params = []) {
    $res = dash_query($conn, $sql, $types, $params);
    if (!$res) { return 0; }
    $row = $res->fetch_row();
    return $row[0] ?? 0;
}

/** All rows as an array of associative arrays. */
function dash_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $res = dash_query($conn, $sql, $types, $params);
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

/** Strict Y-m-d validation. Returns the same string or null. */
function dash_ymd($value): ?string {
    if (!is_string($value) || $value === '') { return null; }
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

/** Avatar URL: only http(s) URLs or local paths – never javascript:/data: etc. */
function dash_avatar($raw): string {
    $fallback = '../assets/images/avatars/placeholder.png';
    $raw = trim((string)$raw);
    if ($raw === '') { return $fallback; }
    if (preg_match('#^https?://#i', $raw)) {
        return filter_var($raw, FILTER_VALIDATE_URL) ? $raw : $fallback;
    }
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $raw)) { return $fallback; }
    return '../' . str_replace('../', '', ltrim($raw, '/'));
}

/** Course thumbnail path (same rules as before). */
function dash_thumb($raw): string {
    $thumb = !empty($raw) ? str_replace('../', '', $raw) : 'assets/images/courses/img-1.jpg';
    if (strpos($thumb, 'assets') === 0) { $thumb = '../' . $thumb; }
    return $thumb;
}

/** Display-only: cleans text that was double-escaped when it was saved (literal \r\n, \', \"). */
function dash_clean_text($text): string {
    $text = (string)$text;
    $text = str_replace(['\r\n', '\n', '\r'], ' ', $text); // literal backslash sequences -> space
    $text = stripslashes($text);                              // \' -> '   \" -> "
    return trim(preg_replace('/\s+/', ' ', $text));
}

/** Human label for the selected performance range. */
function dash_range_label(string $filter, string $start, string $end): string {
    if ($filter === 'all')   { return 'All time'; }
    if ($filter === 'today') { return 'Today, ' . date('M j, Y', strtotime($end)); }
    $s = date('M j, Y', strtotime($start));
    $e = date('M j, Y', strtotime($end));
    return ($s === $e) ? $s : "$s – $e";
}

/** Renders the course-performance cards (used on first load AND for AJAX responses). */
function dash_render_perf(array $courses): string {
    ob_start();
    if (!empty($courses)): ?>
        <div class="pf-list">
            <?php foreach ($courses as $course):
                $rate = (float)$course['completion_rate'];
            ?>
            <article class="dash-card pf-card">
                <div class="pf-top">
                    <div class="flex items-center gap-3 min-w-0">
                        <span class="pf-ico"><ion-icon name="book-outline"></ion-icon></span>
                        <div class="min-w-0">
                            <h3 class="pf-title"><?php echo htmlspecialchars($course['title']); ?></h3>
                            <span class="chip <?php echo htmlspecialchars($course['status_class']); ?>"><?php echo htmlspecialchars($course['status_label']); ?></span>
                        </div>
                    </div>

                    <div class="pf-health">
                        <div class="pf-health-head"><span>Health score</span><strong><?php echo $rate; ?>%</strong></div>
                        <div class="pf-track"><span class="pf-fill <?php echo htmlspecialchars($course['bar_class']); ?>" style="width: <?php echo min(100, max(0, $rate)); ?>%"></span></div>
                    </div>
                </div>

                <div class="pf-metrics">
                    <div class="pf-metric">
                        <div class="pf-val"><ion-icon name="people-outline" class="t-muted"></ion-icon><?php echo number_format((int)$course['enrolled_count']); ?></div>
                        <div class="pf-label">Enrolled</div>
                    </div>
                    <div class="pf-metric">
                        <div class="pf-val"><ion-icon name="pulse-outline" class="t-teal"></ion-icon><?php echo number_format((int)$course['active_count']); ?></div>
                        <div class="pf-label">Active</div>
                    </div>
                    <div class="pf-metric">
                        <div class="pf-val"><ion-icon name="checkmark-circle-outline" class="t-green"></ion-icon><?php echo (float)$course['completion_rate']; ?>%</div>
                        <div class="pf-label">Completion</div>
                    </div>
                    <div class="pf-metric">
                        <div class="pf-val"><ion-icon name="help-circle-outline" class="t-blue"></ion-icon><?php echo (float)$course['quiz_pass_rate']; ?>%</div>
                        <div class="pf-label">Quiz pass</div>
                    </div>
                    <div class="pf-metric">
                        <div class="pf-val"><ion-icon name="ribbon-outline" class="t-amber"></ion-icon><?php echo number_format((int)$course['cert_count']); ?></div>
                        <div class="pf-label">Certificates</div>
                    </div>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="dash-empty">
            <ion-icon name="book-outline"></ion-icon>
            <p>No course performance data for this date range.</p>
        </div>
    <?php endif;
    return ob_get_clean();
}

// =========================================================================
// 2. QUERY SCOPE (instructors only see their own data)
//    The username is always BOUND as a parameter, never concatenated.
// =========================================================================
$course_cond  = $is_admin ? "1=1" : "instructor_name = ?";
$trans_cond   = $is_admin ? "1=1" : "course_id IN (SELECT id FROM courses WHERE instructor_name = ?)";
$enroll_cond  = $trans_cond;
$review_cond  = $trans_cond;
$scope_types  = $is_admin ? '' : 's';
$scope_params = $is_admin ? [] : [$username];

// =========================================================================
// 3. COURSE PERFORMANCE METRICS ENGINE (Synchronized with Analytics)
// =========================================================================

// A. Date range filter (whitelisted + strictly validated)
$perf_allowed = ['all', 'today', 'week', 'month', '30', 'year', 'custom'];
$perf_filter  = (isset($_GET['perf_filter']) && is_string($_GET['perf_filter']) && in_array($_GET['perf_filter'], $perf_allowed, true))
    ? $_GET['perf_filter']
    : 'all';

$today   = date('Y-m-d');
$p_start = '';
$p_end   = $today;

switch ($perf_filter) {
    case 'today':
        $p_start = $today;
        break;
    case 'week':
        $p_start = date('Y-m-d', strtotime('monday this week'));
        break;
    case 'month':
        $p_start = date('Y-m-01');
        break;
    case '30':
        $p_start = date('Y-m-d', strtotime('-30 days'));
        break;
    case 'year':
        $p_start = date('Y-01-01');
        break;
    case 'custom':
        $p_start = dash_ymd($_GET['perf_start'] ?? null) ?? date('Y-m-d', strtotime('-30 days'));
        $p_end   = dash_ymd($_GET['perf_end'] ?? null)   ?? $today;
        if ($p_end > $today)          { $p_end = $today; }              // no future dates
        if ($p_start > $p_end)        { [$p_start, $p_end] = [$p_end, $p_start]; } // swapped range
        if ($p_start < '2020-01-01')  { $p_start = '2020-01-01'; }      // platform start
        break;
    case 'all':
    default:
        $perf_filter = 'all';
        $p_start = '2020-01-01'; // Beginning of platform
        break;
}

$p_ds = "$p_start 00:00:00";
$p_de = "$p_end 23:59:59";

// B. Top 5 courses (instructor scope + Active only). Dates and scope are bound parameters.
$perf_sql = "
    SELECT 
        c.id, c.title,

        -- 1. ENROLLED (within selected date range)
        (SELECT COUNT(*) FROM enrollments WHERE course_id = c.id AND enrolled_at BETWEEN ? AND ?) AS enrolled_count,

        -- 2. ACTIVE (strict: completed a lesson OR took a quiz in this period)
        (SELECT COUNT(DISTINCT user_id) FROM (
            SELECT user_id, course_id FROM course_progress 
            WHERE completed_at BETWEEN ? AND ? AND completed_at IS NOT NULL
            UNION
            SELECT qa.user_id, l.course_id FROM quiz_attempts qa 
            JOIN lessons l ON qa.lesson_id = l.id 
            WHERE qa.created_at BETWEEN ? AND ?
        ) act WHERE act.course_id = c.id) AS active_count,

        -- 3. CERTIFICATES (issued in period)
        (SELECT COUNT(*) FROM certificates WHERE course_id = c.id AND issued_at BETWEEN ? AND ?) AS cert_count,

        -- 4. QUIZ STATS (total & passed)
        (SELECT COUNT(*) FROM quiz_attempts qa JOIN lessons l ON qa.lesson_id = l.id WHERE l.course_id = c.id AND qa.created_at BETWEEN ? AND ?) AS quiz_total,
        (SELECT COUNT(*) FROM quiz_attempts qa JOIN lessons l ON qa.lesson_id = l.id WHERE l.course_id = c.id AND qa.passed = 1 AND qa.created_at BETWEEN ? AND ?) AS quiz_passed

    FROM courses c
    WHERE $course_cond 
      AND c.status = 'Active'
    ORDER BY enrolled_count DESC, c.id DESC 
    LIMIT 5";

$perf_params = [];
for ($i = 0; $i < 6; $i++) {          // six date pairs, in the order they appear above
    $perf_params[] = $p_ds;
    $perf_params[] = $p_de;
}
$perf_params = array_merge($perf_params, $scope_params);
$perf_types  = str_repeat('s', 12) . $scope_types;

$perf_courses = [];
foreach (dash_rows($conn, $perf_sql, $perf_types, $perf_params) as $row) {
    $enrolled = (int)$row['enrolled_count'];
    $q_tot    = (int)$row['quiz_total'];
    $q_pass   = (int)$row['quiz_passed'];
    $certs    = (int)$row['cert_count'];

    // Completion Rate (capped at 100%)
    $row['completion_rate'] = ($enrolled > 0) ? min(100, round(($certs / $enrolled) * 100, 1)) : 0;

    // Quiz Pass Rate
    $row['quiz_pass_rate'] = ($q_tot > 0) ? round(($q_pass / $q_tot) * 100, 1) : 0;

    // Health Status
    if ($row['completion_rate'] >= 50) {
        $row['status'] = 'PERFORMING'; $row['status_label'] = 'Performing';
        $row['status_class'] = 'chip-green'; $row['bar_class'] = 'bar-green';
    } elseif ($row['completion_rate'] <= 15 && $enrolled >= 5) {
        $row['status'] = 'CRITICAL'; $row['status_label'] = 'Critical';
        $row['status_class'] = 'chip-red'; $row['bar_class'] = 'bar-red';
    } else {
        $row['status'] = 'STABLE'; $row['status_label'] = 'Stable';
        $row['status_class'] = 'chip-amber'; $row['bar_class'] = 'bar-amber';
    }

    $perf_courses[] = $row;
}

$perf_label = dash_range_label($perf_filter, $p_start, $p_end);

// AJAX: return only the performance cards + normalised range, skip everything else
if ($is_ajax) {
    $payload = json_encode([
        'html'   => dash_render_perf($perf_courses),
        'filter' => $perf_filter,
        'start'  => $p_start,
        'end'    => $p_end,
        'label'  => $perf_label,
        'count'  => count($perf_courses),
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP);

    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($payload === false) {
        http_response_code(500);
        echo json_encode(['error' => 'encode_failed']);
    } else {
        echo $payload;
    }
    exit;
}

// =========================================================================
// 4. KEY STATS
// =========================================================================

// A. Total Revenue
$total_earnings = (float)dash_value($conn, "SELECT SUM(amount) FROM transactions WHERE status = 'Completed' AND $trans_cond", $scope_types, $scope_params);

// B. Active Courses
$active_courses = (int)dash_value($conn, "SELECT COUNT(*) FROM courses WHERE status = 'Active' AND $course_cond", $scope_types, $scope_params);

// C. Total Students (Unique Enrollments)
if ($is_admin) {
    $total_students = (int)dash_value($conn, "SELECT COUNT(*) FROM users WHERE role = 'Student'");
    $new_students   = (int)dash_value($conn, "SELECT COUNT(*) FROM users WHERE role = 'Student' AND created_at > (NOW() - INTERVAL 30 DAY)");
} else {
    $total_students = (int)dash_value($conn, "SELECT COUNT(DISTINCT user_id) FROM enrollments WHERE $enroll_cond", $scope_types, $scope_params);
    $new_students   = 0;
}

// D. Gamification Stats
$total_badges = (int)dash_value($conn, "SELECT COUNT(*) FROM user_badges");

// E. Pending Payments (Action Alert)
$pending_payments = (int)dash_value($conn, "SELECT COUNT(*) FROM transactions WHERE status = 'Pending' AND $trans_cond", $scope_types, $scope_params);

// F. Pending Courses (for notification)
$pending_courses_count = (int)dash_value($conn, "SELECT COUNT(*) FROM courses WHERE status = 'Pending' AND $course_cond", $scope_types, $scope_params);

// =========================================================================
// 5. DATA TABLES
// =========================================================================

// A. Recent Enrollments
$enroll_recent_rows = dash_rows($conn,
    "SELECT e.*, u.username, u.avatar, c.title, c.thumbnail 
     FROM enrollments e 
     JOIN users u ON e.user_id = u.id 
     JOIN courses c ON e.course_id = c.id 
     WHERE $enroll_cond
     ORDER BY e.enrolled_at DESC LIMIT 5",
    $scope_types, $scope_params);

// B. Popular Courses (Active only)
$top_rows = dash_rows($conn,
    "SELECT c.title, COUNT(e.id) AS students, c.price 
     FROM courses c 
     LEFT JOIN enrollments e ON c.id = e.course_id 
     WHERE $course_cond
       AND c.status = 'Active'
     GROUP BY c.id 
     ORDER BY students DESC LIMIT 5",
    $scope_types, $scope_params);

// C. Latest Reviews
$rev_rows = dash_rows($conn,
    "SELECT r.*, u.username, u.avatar, c.title 
     FROM reviews r 
     JOIN users u ON r.user_id = u.id 
     JOIN courses c ON r.course_id = c.id 
     WHERE $review_cond
     ORDER BY r.created_at DESC LIMIT 5",
    $scope_types, $scope_params);

// D. Top Students (Leaderboard)
$leader_rows = dash_rows($conn,
    "SELECT u.username, u.avatar, u.reputation, u.title_tag,
            (SELECT b.name FROM user_badges ub 
             JOIN badges b ON ub.badge_id = b.id 
             WHERE ub.user_id = u.id 
             ORDER BY b.criteria_value DESC LIMIT 1) AS top_badge
     FROM users u 
     WHERE u.role = 'Student'
     ORDER BY u.reputation DESC LIMIT 5");

// E. Popular Instructors (Admin only)
$inst_rows = [];
if ($is_admin) {
    $inst_rows = dash_rows($conn,
        "SELECT u.username, u.email, u.avatar, u.role, 
                (SELECT COUNT(*) FROM courses WHERE instructor_name = u.username) AS course_count 
         FROM users u 
         WHERE u.role IN ('Admin', 'Instructor') 
         ORDER BY course_count DESC LIMIT 5");
}

$perf_scope_label = $is_admin ? 'All courses' : 'My courses only';
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Dashboard - <?php echo htmlspecialchars($user_role); ?> Panel</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        /* Night mode page background (unchanged from before) */
        html.night-mode body { background-color: #1f2937 !important; color: #f3f4f6 !important; }

        /* ---------- Tokens ---------- */
        .dash {
            --ink: #0f172a;
            --muted: #64748b;
            --faint: #94a3b8;
            --line: #e5e9f0;
            --line-strong: #cbd5e1;
            --surface: #ffffff;
            --soft: #f1f5f9;
            --accent: #2563eb;
            --accent-soft: rgba(37, 99, 235, 0.10);
            --green: #15803d;  --green-bg: rgba(22, 163, 74, 0.12);
            --amber: #b45309;  --amber-bg: rgba(245, 158, 11, 0.15);
            --red: #b91c1c;    --red-bg: rgba(239, 68, 68, 0.12);
            --purple: #7e22ce; --purple-bg: rgba(147, 51, 234, 0.12);
            --teal: #0f766e;
            --shadow: 0 10px 28px -14px rgba(15, 23, 42, 0.25);
            font-family: 'Plus Jakarta Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            color: var(--ink);
        }
        html.night-mode .dash {
            --ink: #f3f4f6;
            --muted: #9ca3af;
            --faint: #6b7280;
            --line: #374151;
            --line-strong: #4b5563;
            --surface: #273244;
            --soft: #1f2937;
            --accent: #60a5fa;
            --accent-soft: rgba(96, 165, 250, 0.16);
            --green: #4ade80;  --green-bg: rgba(74, 222, 128, 0.14);
            --amber: #fbbf24;  --amber-bg: rgba(251, 191, 36, 0.14);
            --red: #f87171;    --red-bg: rgba(248, 113, 113, 0.14);
            --purple: #c084fc; --purple-bg: rgba(192, 132, 252, 0.15);
            --teal: #2dd4bf;
            --shadow: 0 10px 28px -14px rgba(0, 0, 0, 0.6);
        }
        .dash a { text-decoration: none; }
        .dash ion-icon { flex-shrink: 0; }
        .dash :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

        /* ---------- Page header ---------- */
        .dash-h1 { font-size: clamp(1.4rem, 1.1rem + 1.2vw, 1.9rem); font-weight: 800; letter-spacing: -0.025em; line-height: 1.15; margin: 0.5rem 0 0; color: var(--ink); }
        .dash-section-title { font-size: 1.1rem; font-weight: 800; letter-spacing: -0.015em; margin: 0; color: var(--ink); }
        .dash-sub { font-size: 0.82rem; color: var(--muted); margin: 0.25rem 0 0; }

        /* ---------- Chips ---------- */
        .chip { display: inline-flex; align-items: center; padding: 0.18rem 0.62rem; border-radius: 9999px; font-size: 0.7rem; font-weight: 700; line-height: 1.4; white-space: nowrap; }
        .chip-blue   { background: var(--accent-soft); color: var(--accent); }
        .chip-green  { background: var(--green-bg);  color: var(--green); }
        .chip-amber  { background: var(--amber-bg);  color: var(--amber); }
        .chip-red    { background: var(--red-bg);    color: var(--red); }
        .chip-purple { background: var(--purple-bg); color: var(--purple); }
        .chip-soft   { background: var(--soft);      color: var(--muted); }

        .chip-sm-up { display: none; }
        @media (min-width: 640px) { .chip-sm-up { display: inline-flex; } }

        .t-muted { color: var(--faint); } .t-teal { color: var(--teal); } .t-green { color: var(--green); }
        .t-blue { color: var(--accent); } .t-amber { color: var(--amber); }

        /* ---------- Cards ---------- */
        .dash-card { background: var(--surface); border: 1px solid var(--line); border-radius: 14px; }
        .dash-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 16px 20px; border-bottom: 1px solid var(--line); }
        .dash-title { font-size: 0.95rem; font-weight: 700; letter-spacing: -0.01em; margin: 0; color: var(--ink); }
        .dash-link { font-size: 0.8rem; font-weight: 600; color: var(--accent) !important; }
        .dash-link:hover { text-decoration: underline !important; }
        .dash-body { padding: 4px 20px 6px; }

        .d-row { display: flex; align-items: center; gap: 12px; padding: 12px 0; }
        .d-row + .d-row { border-top: 1px solid var(--line); }
        .d-name { font-size: 0.85rem; font-weight: 600; color: var(--ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .d-meta { font-size: 0.75rem; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .clamp-2 { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

        .av { width: 34px; height: 34px; border-radius: 9999px; object-fit: cover; border: 1px solid var(--line); background: var(--soft); flex-shrink: 0; }
        .thumb { width: 42px; height: 42px; border-radius: 10px; object-fit: cover; border: 1px solid var(--line); background: var(--soft); flex-shrink: 0; }

        .rank { width: 26px; height: 26px; border-radius: 9999px; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 800; background: var(--soft); color: var(--muted); flex-shrink: 0; }
        .rank-1 { background: var(--amber-bg); color: var(--amber); }
        .rank-2 { background: var(--accent-soft); color: var(--accent); }
        .rank-3 { background: var(--purple-bg); color: var(--purple); }

        .stars { display: inline-flex; gap: 1px; color: #f59e0b; font-size: 0.8rem; }
        .stars .off { color: var(--line-strong); }

        .dash-empty { text-align: center; padding: 2.5rem 1rem; color: var(--muted); font-size: 0.85rem; }
        .dash-empty ion-icon { font-size: 2rem; color: var(--faint); display: block; margin: 0 auto 0.4rem; }
        .dash-empty p { margin: 0; }
        .dash-card .dash-empty { padding: 2rem 1rem; }
        .pf-list + .dash-empty, #perfResults > .dash-empty { background: var(--surface); border: 1px dashed var(--line-strong); border-radius: 14px; padding: 3rem 1rem; }

        /* ---------- Alerts ---------- */
        .dash-alert { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; padding: 14px 16px; border-radius: 14px; background: var(--amber-bg); border: 1px solid rgba(245, 158, 11, 0.35); }
        .dash-alert-ico { width: 38px; height: 38px; border-radius: 11px; background: rgba(245, 158, 11, 0.2); color: var(--amber); display: flex; align-items: center; justify-content: center; font-size: 1.3rem; }
        .dash-alert strong { color: var(--ink); font-size: 0.9rem; }
        .dash-alert p { margin: 0; font-size: 0.82rem; color: var(--muted); }
        .dash-btn { display: inline-flex; align-items: center; justify-content: center; padding: 0.5rem 1rem; border-radius: 10px; font-size: 0.82rem; font-weight: 700; background: var(--ink); color: var(--surface) !important; border: 0; cursor: pointer; transition: opacity .15s; }
        .dash-btn:hover { opacity: .88; }
        .dash-btn.is-accent { background: var(--accent); color: #fff !important; }
        .dash-note { display: flex; align-items: center; gap: 8px; padding: 12px 14px; border-radius: 12px; background: var(--accent-soft); color: var(--accent); font-size: 0.82rem; font-weight: 600; }
        .dash-note strong { color: inherit; }

        /* ---------- Stat cards ---------- */
        .stat-grid { display: grid; gap: 14px; grid-template-columns: repeat(2, minmax(0, 1fr)); }
        @media (min-width: 1024px) { .stat-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
        .stat { padding: 16px 18px; display: flex; flex-direction: column; justify-content: space-between; gap: 10px; min-height: 120px; transition: border-color .2s, box-shadow .2s; }
        .stat:hover { border-color: var(--line-strong); box-shadow: var(--shadow); }
        .stat-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
        .stat-label { font-size: 0.8rem; font-weight: 600; color: var(--muted); }
        .stat-value { font-size: clamp(1.2rem, 0.95rem + 1vw, 1.65rem); font-weight: 800; letter-spacing: -0.02em; margin-top: 0.3rem; font-variant-numeric: tabular-nums; color: var(--ink); overflow-wrap: anywhere; }
        .stat-ico { width: 38px; height: 38px; border-radius: 11px; display: flex; align-items: center; justify-content: center; font-size: 1.25rem; }
        .stat-sub { font-size: 0.75rem; font-weight: 600; }
        .stat-link { display: inline-flex; align-items: center; gap: 2px; font-size: 0.78rem; font-weight: 600; color: var(--muted) !important; }
        .stat-link:hover { color: var(--accent) !important; }
        .tone-blue   { background: var(--accent-soft); color: var(--accent); }
        .tone-green  { background: var(--green-bg);    color: var(--green); }
        .tone-amber  { background: var(--amber-bg);    color: var(--amber); }
        .tone-purple { background: var(--purple-bg);   color: var(--purple); }

        /* ---------- Date range bar ---------- */
        .range-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 14px; }
        .range-label { display: inline-flex; align-items: center; gap: 6px; font-size: 0.8rem; font-weight: 600; color: var(--muted); }
        .range-label ion-icon { color: var(--accent); font-size: 1rem; }
        .seg { display: inline-flex; padding: 3px; gap: 2px; background: var(--soft); border-radius: 9999px; max-width: 100%; }
        .seg-scroll { overflow-x: auto; scrollbar-width: none; -ms-overflow-style: none; }
        .seg-scroll::-webkit-scrollbar { display: none; }
        .seg-btn { display: inline-flex; align-items: center; gap: 4px; padding: 0.4rem 0.9rem; border-radius: 9999px; font-size: 0.78rem; font-weight: 600; white-space: nowrap; color: var(--muted) !important; background: transparent; border: 0; cursor: pointer; transition: background-color .18s, color .18s, box-shadow .18s; }
        .seg-btn:hover { color: var(--ink) !important; }
        .seg-btn.is-active { background: var(--surface); color: var(--ink) !important; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.14), 0 0 0 1px var(--line); }

        .range-custom { padding: 14px 16px; border-radius: 14px; background: var(--surface); border: 1px solid var(--line); }
        .range-custom[hidden] { display: none; }
        .range-custom form { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; }
        .range-custom label { display: block; font-size: 0.72rem; font-weight: 600; color: var(--muted); margin-bottom: 4px; }
        .range-custom input[type="date"] { font-family: inherit; font-size: 0.82rem; padding: 0.45rem 0.6rem; border-radius: 10px; border: 1px solid var(--line-strong); background: var(--soft); color: var(--ink); }

        .perf-meta { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 0.8rem; color: var(--muted); }
        .perf-meta strong { color: var(--ink); font-weight: 700; }

        .res-progress { height: 2px; background: var(--line); border-radius: 2px; overflow: hidden; position: relative; }
        .res-progress::after { content: ""; position: absolute; inset: 0 auto 0 0; width: 35%; background: var(--accent); border-radius: 2px; opacity: 0; transform: translateX(-100%); }
        #perfSection.is-loading .res-progress::after { opacity: 1; animation: perfSlide .9s ease-in-out infinite; }
        @keyframes perfSlide { to { transform: translateX(300%); } }
        #perfResults { transition: opacity .15s ease; }
        #perfSection.is-loading #perfResults { opacity: .45; pointer-events: none; }

        /* ---------- Performance cards ---------- */
        .pf-list { display: grid; gap: 14px; }
        .pf-card { padding: 18px 20px; transition: border-color .2s, box-shadow .2s; }
        .pf-card:hover { border-color: var(--line-strong); box-shadow: var(--shadow); }
        .pf-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
        .pf-ico { width: 44px; height: 44px; border-radius: 12px; background: var(--accent-soft); color: var(--accent); display: flex; align-items: center; justify-content: center; font-size: 1.35rem; flex-shrink: 0; }
        .pf-title { font-size: 0.97rem; font-weight: 700; letter-spacing: -0.01em; line-height: 1.35; margin: 0 0 0.3rem; color: var(--ink); overflow-wrap: anywhere; }
        .pf-health { width: 100%; max-width: 190px; }
        @media (max-width: 520px) { .pf-health { max-width: none; } }
        .pf-health-head { display: flex; justify-content: space-between; font-size: 0.72rem; font-weight: 600; color: var(--muted); margin-bottom: 6px; }
        .pf-health-head strong { color: var(--ink); font-weight: 800; }
        .pf-track { height: 6px; border-radius: 9999px; background: var(--soft); overflow: hidden; }
        .pf-fill { display: block; height: 100%; border-radius: 9999px; transition: width .5s ease; }
        .bar-green { background: #22c55e; } .bar-amber { background: #f59e0b; } .bar-red { background: #ef4444; }

        .pf-metrics { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px 12px; margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--line); }
        @media (min-width: 768px) {
            .pf-metrics { grid-template-columns: repeat(5, minmax(0, 1fr)); }
            .pf-metric + .pf-metric { border-left: 1px solid var(--line); padding-left: 16px; }
        }
        .pf-val { display: flex; align-items: center; gap: 8px; font-size: 1.1rem; font-weight: 800; letter-spacing: -0.01em; color: var(--ink); font-variant-numeric: tabular-nums; }
        .pf-val ion-icon { font-size: 1.05rem; }
        .pf-label { font-size: 0.72rem; font-weight: 600; color: var(--muted); margin-top: 3px; }

        @media (prefers-reduced-motion: reduce) { .dash * { transition: none !important; animation: none !important; } }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <!-- 1. Header -->
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                <div class="dash space-y-8">

                    <!-- ALERT: PENDING PAYMENTS -->
                    <?php if ($pending_payments > 0): ?>
                    <div class="dash-alert" role="status">
                        <div class="flex items-center gap-3">
                            <span class="dash-alert-ico"><ion-icon name="alert-circle-outline"></ion-icon></span>
                            <div>
                                <strong>Action required</strong>
                                <p>You have <strong><?php echo $pending_payments; ?></strong> pending crypto payment<?php echo $pending_payments === 1 ? '' : 's'; ?> waiting for approval.</p>
                            </div>
                        </div>
                        <a href="orders.php" class="dash-btn">View orders</a>
                    </div>
                    <?php endif; ?>

                    <!-- PAGE HEADER -->
                    <div>
                        <span class="chip chip-blue"><?php echo htmlspecialchars($user_role); ?> view</span>
                        <h1 class="dash-h1">Dashboard overview</h1>
                    </div>

                    <!-- STATS -->
                    <div class="stat-grid">
                        <!-- Revenue -->
                        <div class="dash-card stat">
                            <div class="stat-top">
                                <div class="min-w-0">
                                    <div class="stat-label">Revenue</div>
                                    <div class="stat-value">$<?php echo number_format($total_earnings, 2); ?></div>
                                </div>
                                <span class="stat-ico tone-blue"><ion-icon name="wallet-outline"></ion-icon></span>
                            </div>
                        </div>

                        <!-- Active Courses -->
                        <div class="dash-card stat">
                            <div class="stat-top">
                                <div class="min-w-0">
                                    <div class="stat-label">Courses</div>
                                    <div class="stat-value"><?php echo $active_courses; ?></div>
                                </div>
                                <span class="stat-ico tone-green"><ion-icon name="play-circle-outline"></ion-icon></span>
                            </div>
                            <div class="stat-sub t-green">Active now</div>
                        </div>

                        <!-- Students -->
                        <div class="dash-card stat">
                            <div class="stat-top">
                                <div class="min-w-0">
                                    <div class="stat-label">Students</div>
                                    <div class="stat-value"><?php echo $total_students; ?></div>
                                </div>
                                <span class="stat-ico tone-amber"><ion-icon name="people-outline"></ion-icon></span>
                            </div>
                            <?php if ($is_admin): ?>
                                <div class="stat-sub t-blue">+<?php echo $new_students; ?> new in 30 days</div>
                            <?php endif; ?>
                        </div>

                        <!-- Community / Badges -->
                        <div class="dash-card stat">
                            <div class="stat-top">
                                <div class="min-w-0">
                                    <div class="stat-label">Community</div>
                                    <div class="stat-value"><?php echo $total_badges; ?></div>
                                </div>
                                <span class="stat-ico tone-purple"><ion-icon name="trophy-outline"></ion-icon></span>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <span class="stat-sub" style="color: var(--purple)">Badges awarded</span>
                                <a href="badges.php" class="stat-link">Manage <ion-icon name="chevron-forward-outline"></ion-icon></a>
                            </div>
                        </div>
                    </div>

                    <!-- ═══════════════════════════════════════════════════════
                         COURSE PERFORMANCE (AJAX date-range switcher)
                    ════════════════════════════════════════════════════════ -->
                    <section id="perfSection" class="space-y-4"
                             data-filter="<?php echo htmlspecialchars($perf_filter, ENT_QUOTES); ?>"
                             data-start="<?php echo htmlspecialchars($p_start, ENT_QUOTES); ?>"
                             data-end="<?php echo htmlspecialchars($p_end, ENT_QUOTES); ?>">

                        <div class="flex flex-col md:flex-row md:items-end justify-between gap-3">
                            <div>
                                <div class="flex items-center gap-2 flex-wrap">
                                    <h2 class="dash-section-title">Course performance</h2>
                                    <span class="chip chip-blue"><?php echo htmlspecialchars($perf_scope_label); ?></span>
                                </div>
                                <p class="dash-sub">Student progress, active engagement and completion health.</p>
                            </div>
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="chip chip-green" title="Completion rate of 50% or more">Performing</span>
                                <span class="chip chip-amber" title="Everything in between">Stable</span>
                                <span class="chip chip-red" title="15% completion or less with 5+ enrolled">Critical</span>
                            </div>
                        </div>

                        <!-- Date range switcher -->
                        <div class="range-bar">
                            <span class="range-label"><ion-icon name="calendar-outline"></ion-icon> Date range</span>
                            <div class="seg seg-scroll" role="group" aria-label="Date range">
                                <?php
                                $p_filters = [
                                    'all'   => 'All time',
                                    'today' => 'Today',
                                    'week'  => 'This week',
                                    'month' => 'This month',
                                    '30'    => 'Last 30 days',
                                    'year'  => 'This year',
                                ];
                                foreach ($p_filters as $key => $label):
                                    $is_curr = ($perf_filter === (string)$key);
                                ?>
                                <a href="?perf_filter=<?php echo urlencode((string)$key); ?>"
                                   class="seg-btn js-perf<?php echo $is_curr ? ' is-active' : ''; ?>"
                                   data-filter="<?php echo htmlspecialchars((string)$key, ENT_QUOTES); ?>"
                                   <?php echo $is_curr ? 'aria-current="true"' : ''; ?>><?php echo htmlspecialchars($label); ?></a>
                                <?php endforeach; ?>

                                <button type="button" id="perfCustomBtn"
                                        class="seg-btn<?php echo ($perf_filter === 'custom') ? ' is-active' : ''; ?>"
                                        aria-expanded="<?php echo ($perf_filter === 'custom') ? 'true' : 'false'; ?>"
                                        aria-controls="perfCustom">
                                    <ion-icon name="options-outline"></ion-icon> Custom
                                </button>
                            </div>
                        </div>

                        <!-- Custom range (works with or without JS) -->
                        <div id="perfCustom" class="range-custom"<?php echo ($perf_filter === 'custom') ? '' : ' hidden'; ?>>
                            <form method="get" action="">
                                <input type="hidden" name="perf_filter" value="custom">
                                <div>
                                    <label for="perfStart">Start date</label>
                                    <input type="date" id="perfStart" name="perf_start" required min="2020-01-01"
                                           max="<?php echo htmlspecialchars($today, ENT_QUOTES); ?>"
                                           value="<?php echo htmlspecialchars($p_start, ENT_QUOTES); ?>">
                                </div>
                                <div>
                                    <label for="perfEnd">End date</label>
                                    <input type="date" id="perfEnd" name="perf_end" required min="2020-01-01"
                                           max="<?php echo htmlspecialchars($today, ENT_QUOTES); ?>"
                                           value="<?php echo htmlspecialchars($p_end, ENT_QUOTES); ?>">
                                </div>
                                <button type="submit" class="dash-btn is-accent">Apply range</button>
                            </form>
                        </div>

                        <div class="perf-meta">
                            <span>Showing <strong id="perfRangeLabel" aria-live="polite"><?php echo htmlspecialchars($perf_label); ?></strong></span>
                        </div>
                        <div class="res-progress" aria-hidden="true"></div>

                        <!-- Cards (replaced via AJAX) -->
                        <div id="perfResults">
                            <?php echo dash_render_perf($perf_courses); ?>
                        </div>
                    </section>

                    <?php if (!$is_admin && $pending_courses_count > 0): ?>
                    <div class="dash-note">
                        <ion-icon name="information-circle-outline" style="font-size:1.1rem"></ion-icon>
                        <span>You have <strong><?php echo $pending_courses_count; ?></strong> course<?php echo $pending_courses_count === 1 ? '' : 's'; ?> currently pending admin approval.</span>
                    </div>
                    <?php endif; ?>

                    <!-- GRID: Enrollments & Top Courses -->
                    <div class="grid lg:grid-cols-3 gap-6">

                        <!-- RECENT ENROLLMENTS (2 cols) -->
                        <div class="dash-card lg:col-span-2">
                            <div class="dash-head">
                                <h2 class="dash-title">Recent enrollments</h2>
                                <?php if ($is_admin): ?>
                                <a href="students.php" class="dash-link">View all students</a>
                                <?php endif; ?>
                            </div>
                            <div class="dash-body">
                                <?php if (!empty($enroll_recent_rows)): ?>
                                    <?php foreach ($enroll_recent_rows as $row):
                                        $ts       = strtotime((string)$row['enrolled_at']);
                                        $time_ago = $ts ? date("M d, g:i a", $ts) : '—';
                                    ?>
                                    <div class="d-row">
                                        <img src="<?php echo htmlspecialchars(dash_thumb($row['thumbnail'])); ?>" alt="" class="thumb" loading="lazy">
                                        <div class="flex-1 min-w-0">
                                            <div class="d-name">
                                                <?php echo htmlspecialchars($row['username']); ?>
                                                <span style="font-weight:500;color:var(--muted)">joined</span>
                                                <?php echo htmlspecialchars($row['title']); ?>
                                            </div>
                                            <div class="d-meta"><?php echo htmlspecialchars($time_ago); ?></div>
                                        </div>
                                        <span class="chip chip-blue chip-sm-up">New student</span>
                                    </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="dash-empty"><ion-icon name="person-add-outline"></ion-icon><p>No recent enrollments.</p></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- TOP COURSES (1 col) -->
                        <div class="dash-card">
                            <div class="dash-head"><h2 class="dash-title">Top courses</h2></div>
                            <div class="dash-body">
                                <?php if (!empty($top_rows)): $rank = 1; ?>
                                    <?php foreach ($top_rows as $top): ?>
                                    <div class="d-row">
                                        <span class="rank <?php echo $rank <= 3 ? 'rank-' . $rank : ''; ?>"><?php echo $rank; ?></span>
                                        <div class="flex-1 min-w-0"><div class="d-name"><?php echo htmlspecialchars($top['title']); ?></div></div>
                                        <span class="d-meta inline-flex items-center gap-1"><?php echo (int)$top['students']; ?> <ion-icon name="people-outline"></ion-icon></span>
                                    </div>
                                    <?php $rank++; endforeach; ?>
                                <?php else: ?>
                                    <div class="dash-empty"><ion-icon name="trophy-outline"></ion-icon><p>No data available.</p></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- GRID: Reviews, Leaderboard, Instructors -->
                    <div class="grid <?php echo $is_admin ? 'lg:grid-cols-3' : 'lg:grid-cols-2'; ?> gap-6">

                        <!-- LATEST REVIEWS -->
                        <div class="dash-card">
                            <div class="dash-head"><h2 class="dash-title">Latest reviews</h2></div>
                            <div class="dash-body">
                                <?php if (!empty($rev_rows)): ?>
                                    <?php foreach ($rev_rows as $rev):
                                        $rating = max(0, min(5, (float)$rev['rating']));
                                    ?>
                                    <div class="d-row" style="align-items:flex-start">
                                        <img src="<?php echo htmlspecialchars(dash_avatar($rev['avatar'])); ?>" alt="" class="av" loading="lazy">
                                        <div class="flex-1 min-w-0">
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="d-name"><?php echo htmlspecialchars($rev['username']); ?></span>
                                                <span class="stars" aria-label="Rated <?php echo $rating; ?> out of 5">
                                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                                        <ion-icon name="star" class="<?php echo ($i <= round($rating)) ? '' : 'off'; ?>"></ion-icon>
                                                    <?php endfor; ?>
                                                </span>
                                            </div>
                                            <div class="d-meta">On <?php echo htmlspecialchars($rev['title']); ?></div>
                                            <p class="clamp-2" style="font-size:.8rem;color:var(--muted);margin:.35rem 0 0">“<?php echo htmlspecialchars(dash_clean_text($rev['comment'] ?? '')); ?>”</p>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="dash-empty"><ion-icon name="chatbubble-ellipses-outline"></ion-icon><p>No reviews yet.</p></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- LEADERBOARD -->
                        <div class="dash-card">
                            <div class="dash-head"><h2 class="dash-title">Leaderboard</h2></div>
                            <div class="dash-body">
                                <?php if (!empty($leader_rows)): $lrank = 1; ?>
                                    <?php foreach ($leader_rows as $lead):
                                        // Title logic: Badge > Title Tag > Student
                                        if (!empty($lead['top_badge'])) {
                                            $badge_display = $lead['top_badge'];  $badge_class = 'chip-purple';
                                        } elseif (!empty($lead['title_tag'])) {
                                            $badge_display = $lead['title_tag'];  $badge_class = 'chip-blue';
                                        } else {
                                            $badge_display = 'Student';           $badge_class = 'chip-soft';
                                        }
                                    ?>
                                    <div class="d-row">
                                        <span class="rank <?php echo $lrank <= 3 ? 'rank-' . $lrank : ''; ?>"><?php echo $lrank; ?></span>
                                        <img src="<?php echo htmlspecialchars(dash_avatar($lead['avatar'])); ?>" alt="" class="av" loading="lazy">
                                        <div class="flex-1 min-w-0">
                                            <div class="d-name"><?php echo htmlspecialchars($lead['username']); ?></div>
                                            <span class="chip <?php echo $badge_class; ?>" style="margin-top:2px;max-width:100%;overflow:hidden;text-overflow:ellipsis"><?php echo htmlspecialchars($badge_display); ?></span>
                                        </div>
                                        <span class="chip chip-amber"><?php echo (int)$lead['reputation']; ?> rep</span>
                                    </div>
                                    <?php $lrank++; endforeach; ?>
                                <?php else: ?>
                                    <div class="dash-empty"><ion-icon name="people-outline"></ion-icon><p>No active students.</p></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- TOP INSTRUCTORS (Admin only) -->
                        <?php if ($is_admin): ?>
                        <div class="dash-card">
                            <div class="dash-head"><h2 class="dash-title">Top instructors</h2></div>
                            <div class="dash-body">
                                <?php if (!empty($inst_rows)): ?>
                                    <?php foreach ($inst_rows as $inst): ?>
                                    <div class="d-row">
                                        <img src="<?php echo htmlspecialchars(dash_avatar($inst['avatar'])); ?>" alt="" class="av" loading="lazy">
                                        <div class="flex-1 min-w-0">
                                            <div class="d-name"><?php echo htmlspecialchars($inst['username']); ?></div>
                                            <div class="d-meta"><?php echo htmlspecialchars($inst['email']); ?></div>
                                        </div>
                                        <?php $cc = (int)$inst['course_count']; ?>
                                        <span class="chip chip-soft"><?php echo $cc; ?> course<?php echo $cc === 1 ? '' : 's'; ?></span>
                                    </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="dash-empty"><ion-icon name="school-outline"></ion-icon><p>No instructors found.</p></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                    </div>

                </div>
            </div>
            
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <?php include 'includes/footer.php'; ?>

    <!-- Realtime date-range switching (progressive enhancement: links/form still work without JS) -->
    <script>
    (function () {
        var section = document.getElementById('perfSection');
        if (!section || !window.fetch || !window.URLSearchParams) return;

        var results   = document.getElementById('perfResults');
        var labelEl   = document.getElementById('perfRangeLabel');
        var form      = document.getElementById('perfCustom');
        var customBtn = document.getElementById('perfCustomBtn');
        var inStart   = document.getElementById('perfStart');
        var inEnd     = document.getElementById('perfEnd');

        var ALLOWED = ['all', 'today', 'week', 'month', '30', 'year', 'custom'];
        var ISO = /^\d{4}-\d{2}-\d{2}$/;
        var state = {
            filter: section.dataset.filter,
            start:  section.dataset.start,
            end:    section.dataset.end
        };
        var controller = null;

        function buildQuery(s, ajax) {
            var p = new URLSearchParams();
            if (s.filter !== 'all' || ajax) p.set('perf_filter', s.filter);
            if (s.filter === 'custom') {
                if (ISO.test(s.start)) p.set('perf_start', s.start);
                if (ISO.test(s.end))   p.set('perf_end', s.end);
            }
            if (ajax) p.set('ajax', 'perf');
            return p.toString();
        }
        function buildUrl(s, ajax) {
            var q = buildQuery(s, ajax);
            return window.location.pathname + (q ? '?' + q : '');
        }
        function readUrl() {
            var p = new URLSearchParams(window.location.search);
            var f = p.get('perf_filter');
            if (ALLOWED.indexOf(f) === -1) f = 'all';
            return {
                filter: f,
                start: ISO.test(p.get('perf_start') || '') ? p.get('perf_start') : state.start,
                end:   ISO.test(p.get('perf_end') || '')   ? p.get('perf_end')   : state.end
            };
        }

        function setActive() {
            section.querySelectorAll('.js-perf').forEach(function (el) {
                var on = el.dataset.filter === state.filter;
                el.classList.toggle('is-active', on);
                if (on) el.setAttribute('aria-current', 'true'); else el.removeAttribute('aria-current');
            });
            customBtn.classList.toggle('is-active', state.filter === 'custom');
        }

        function setCustomOpen(open) {
            form.hidden = !open;
            customBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        function load(next, push) {
            state = next;
            setActive();
            if (push) history.pushState(state, '', buildUrl(state, false));

            if (controller) controller.abort();
            controller = new AbortController();
            section.classList.add('is-loading');
            results.setAttribute('aria-busy', 'true');

            fetch(buildUrl(state, true), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal
            })
            .then(function (res) {
                if (res.status === 401 || res.status === 403) { window.location.href = buildUrl(state, false); throw new Error('auth'); }
                if (!res.ok) throw new Error('http ' + res.status);
                if ((res.headers.get('content-type') || '').indexOf('application/json') === -1) throw new Error('not json');
                return res.json();
            })
            .then(function (data) {
                results.innerHTML = data.html;
                labelEl.textContent = data.label;

                // use the server-normalised range (clamped / swapped / validated)
                state.start = data.start;
                state.end   = data.end;
                inStart.value = data.start;
                inEnd.value   = data.end;
                if (state.filter === 'custom') history.replaceState(state, '', buildUrl(state, false));
                setCustomOpen(state.filter === 'custom');

                section.classList.remove('is-loading');
                results.removeAttribute('aria-busy');
            })
            .catch(function (err) {
                if (err.name === 'AbortError' || err.message === 'auth') return;
                window.location.href = buildUrl(state, false); // graceful fallback: normal page load
            });
        }

        // Preset pills
        section.addEventListener('click', function (e) {
            var a = e.target.closest ? e.target.closest('a.js-perf') : null;
            if (!a || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            e.preventDefault();
            var f = a.dataset.filter;
            if (ALLOWED.indexOf(f) === -1 || f === state.filter) return;
            load({ filter: f, start: state.start, end: state.end }, true);
        });

        // Custom range toggle + submit
        customBtn.addEventListener('click', function () { setCustomOpen(form.hidden); });

        form.querySelector('form').addEventListener('submit', function (e) {
            e.preventDefault();
            var s = inStart.value, en = inEnd.value;
            if (!ISO.test(s) || !ISO.test(en)) return;
            load({ filter: 'custom', start: s, end: en }, true);
        });

        // Back / forward
        window.addEventListener('popstate', function () {
            var next = readUrl();
            setCustomOpen(next.filter === 'custom');
            load(next, false);
        });
        history.replaceState(state, '', window.location.href);
    })();
    </script>

</body>
</html>