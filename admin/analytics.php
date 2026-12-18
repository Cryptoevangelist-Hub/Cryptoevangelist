<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

/* =========================================================================
   0. SECURITY (runs FIRST – previously the CSV exports ran before the
      permission check, so anyone could download them without logging in)
   ========================================================================= */
if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['Admin', 'Instructor'], true)) {
    header("Location: dashboard.php");
    exit;
}


  date_default_timezone_set('Africa/Lagos');

const LBL_DIRECT = 'Direct Signup';
const LBL_BROWSE = 'Browsing Only (No Course Started)';

/* =========================================================================
   HELPERS
   ========================================================================= */

/** Safe HTML escape (null-safe, PHP 8.1+ deprecation-safe) */
function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Safe JSON for inline <script> */
function jsj($v): string {
    return json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/** Crash-proof: run a query and return all rows (empty array on any error) */
function db_rows($conn, string $sql): array {
    $rows = [];
    try {
        $res = $conn->query($sql);
        if ($res instanceof mysqli_result) {
            while ($r = $res->fetch_assoc()) $rows[] = $r;
            $res->free();
        }
    } catch (Throwable $e) {
        // error_log("Analytics Query Error: " . $e->getMessage());
    }
    return $rows;
}

/** Crash-proof: first column of first row, or $default */
function db_val($conn, string $sql, $default = null) {
    try {
        $res = $conn->query($sql);
        if ($res instanceof mysqli_result) {
            $row = $res->fetch_row();
            $res->free();
            if ($row && $row[0] !== null) return $row[0];
        }
    } catch (Throwable $e) {
        // error_log("Analytics Query Error: " . $e->getMessage());
    }
    return $default;
}

/** Crash-proof numeric count (returns 0 on failure) */
function get_count($conn, string $sql) {
    $v = db_val($conn, $sql, 0);
    return is_numeric($v) ? $v + 0 : 0;
}

/** Validate a Y-m-d string, return it or null */
function valid_date($v): ?string {
    if (!is_string($v) || $v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
}

/**
 * Unified Date Logic Helper
 * Every date that leaves this function is validated (no SQL injection possible),
 * start <= end, and end is never in the future.
 */
function get_analytics_date_range(array $params): array {
    $today  = date('Y-m-d');
    $filter = $params['filter'] ?? '30';
    if (!is_string($filter) || !in_array($filter, ['7', '30', '90', 'year', 'custom'], true)) $filter = '30';

    $end = $today;
    switch ($filter) {
        case '7':    $start = date('Y-m-d', strtotime('-7 days'));   break;
        case '90':   $start = date('Y-m-d', strtotime('-90 days'));  break;
        case 'year': $start = date('Y-m-d', strtotime('-1 year'));   break;
        case 'custom':
            $start = valid_date($params['start'] ?? null) ?: date('Y-m-d', strtotime('-30 days'));
            $end   = valid_date($params['end'] ?? null) ?: $today;
            break;
        case '30':
        default:
            $start = date('Y-m-d', strtotime('-30 days'));
            break;
    }
    if ($end > $today) $end = $today;
    if ($start > $end) { $tmp = $start; $start = $end; $end = $tmp; }

    $labels = ['7' => 'Last 7 Days', '30' => 'Last 30 Days', '90' => 'Last 3 Months', 'year' => 'Last 1 Year'];
    $label  = ($filter === 'custom')
        ? date('M j, Y', strtotime($start)) . ' – ' . date('M j, Y', strtotime($end))
        : $labels[$filter];
    $diff = (new DateTime($start))->diff(new DateTime($end))->days;

    return [
        'start'      => $start,
        'end'        => $end,
        'filter'     => $filter,
        'days_diff'  => $diff,
        'days_count' => $diff + 1,   // inclusive number of days
        'label'      => $label,
    ];
}

/** CSV helpers (UTF-8 BOM for Excel, formula-injection protection) */
function csv_cell($v) {
    if (is_string($v) && $v !== '' && !is_numeric($v) && strpbrk($v[0], "=+-@\t\r") !== false) return "'" . $v;
    return $v;
}
function csv_put($out, array $row): void {
    fputcsv($out, array_map('csv_cell', $row), ',', '"', '\\');
}
function csv_start(string $filename) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    return $out;
}

/** Rate colour helper */
function rate_cls($v, $hi, $mid): string {
    return ($v >= $hi) ? 'text-green-400' : (($v >= $mid) ? 'text-yellow-400' : 'text-red-400');
}

/** Query-string builder that PRESERVES filter / custom dates / search / sort (pagination used to lose them) */
function qs(array $over = []): string {
    global $filter, $start_date, $end_date, $c_q_raw, $c_sort, $hub_sort;
    $p = ['filter' => $filter];
    if ($filter === 'custom') { $p['start'] = $start_date; $p['end'] = $end_date; }
    if ($c_q_raw !== '') $p['c_q'] = $c_q_raw;
    $p['c_sort']   = $c_sort;
    $p['hub_sort'] = $hub_sort;
    foreach ($over as $k => $v) { if ($v === null) unset($p[$k]); else $p[$k] = $v; }
    return '?' . http_build_query($p);
}

/** Clean stored review text (literal "\r\n" sequences + slashes) */
function clean_review_text($t): string {
    $t = str_replace(['\\r\\n', '\\n', '\\r'], "\n", (string)$t);
    return stripslashes($t);
}

/** Active students SQL (UNION of two index-friendly selects instead of a slow LEFT JOIN ... OR) */
function active_students_sql(string $from, ?string $to = null): string {
    $lc = "u.last_login >= '$from'"      . ($to ? " AND u.last_login < '$to'" : '');
    $cp = "cp.completed_at >= '$from'"   . ($to ? " AND cp.completed_at < '$to'" : '');
    return "SELECT COUNT(*) FROM (
                SELECT u.id AS uid FROM users u WHERE u.role = 'Student' AND $lc
                UNION
                SELECT cp.user_id AS uid FROM course_progress cp JOIN users u ON u.id = cp.user_id WHERE u.role = 'Student' AND $cp
            ) active_set";
}

/**
 * COHORT ENGINE – one lifecycle map for every student who registered in the period.
 * Everything that talks about "signups -> started -> completed -> certificate"
 * (acquisition, hubs, funnel, insights, CSV) reads from this one array, so the numbers always agree.
 */
function build_cohort($conn, string $ds, string $de): array {
    $cohort = [];
    $rows = db_rows($conn, "
        SELECT id,
               COALESCE(NULLIF(acquisition_source, ''), '" . LBL_DIRECT . "') AS source,
               COALESCE(NULLIF(acquisition_detail, ''), 'General')            AS detail,
               COALESCE(acquisition_detail, '')                               AS detail_raw
        FROM users
        WHERE role = 'Student' AND created_at BETWEEN '$ds' AND '$de'");
    foreach ($rows as $r) {
        $cohort[(int)$r['id']] = [
            'source' => $r['source'], 'detail' => $r['detail'], 'detail_raw' => trim($r['detail_raw']),
            'started' => 0, 'completed' => 0, 'certs' => 0, 'course' => LBL_BROWSE,
        ];
    }
    if (!$cohort) return $cohort;

    // A. Started + primary course (the course the learner did the MOST lessons in – previously MAX(title), i.e. alphabetical)
    $rows = db_rows($conn, "
        SELECT cp.user_id, c.title, COUNT(*) AS n, MAX(cp.completed_at) AS last_at
        FROM course_progress cp
        JOIN users u   ON u.id = cp.user_id
        JOIN courses c ON c.id = cp.course_id
        WHERE u.role = 'Student'
          AND u.created_at   BETWEEN '$ds' AND '$de'
          AND cp.completed_at BETWEEN '$ds' AND '$de'
        GROUP BY cp.user_id, cp.course_id, c.title
        ORDER BY cp.user_id, n ASC, last_at ASC");
    foreach ($rows as $p) {
        $uid = (int)$p['user_id'];
        if (!isset($cohort[$uid])) continue;
        $cohort[$uid]['started'] = 1;
        if (!empty($p['title'])) $cohort[$uid]['course'] = $p['title']; // later rows = more lessons -> wins
    }

    // B. Completed: 100% of lessons OR a certificate (grandfathered)
    $rows = db_rows($conn, "
        SELECT DISTINCT user_id FROM (
            SELECT cp.user_id
            FROM course_progress cp
            JOIN users u ON u.id = cp.user_id
            JOIN (SELECT course_id, COUNT(id) AS total_lessons FROM lessons GROUP BY course_id) lc ON cp.course_id = lc.course_id
            WHERE u.role = 'Student'
              AND u.created_at    BETWEEN '$ds' AND '$de'
              AND cp.completed_at BETWEEN '$ds' AND '$de'
            GROUP BY cp.user_id, cp.course_id, lc.total_lessons
            HAVING COUNT(DISTINCT cp.lesson_id) >= lc.total_lessons
            UNION
            SELECT cert.user_id
            FROM certificates cert
            JOIN users u ON u.id = cert.user_id
            WHERE u.role = 'Student'
              AND u.created_at   BETWEEN '$ds' AND '$de'
              AND cert.issued_at BETWEEN '$ds' AND '$de'
        ) combined_completed");
    foreach ($rows as $r) { $uid = (int)$r['user_id']; if (isset($cohort[$uid])) $cohort[$uid]['completed'] = 1; }

    // C. Certificates
    $rows = db_rows($conn, "
        SELECT DISTINCT cert.user_id
        FROM certificates cert
        JOIN users u ON u.id = cert.user_id
        WHERE u.role = 'Student'
          AND u.created_at   BETWEEN '$ds' AND '$de'
          AND cert.issued_at BETWEEN '$ds' AND '$de'");
    foreach ($rows as $r) { $uid = (int)$r['user_id']; if (isset($cohort[$uid])) $cohort[$uid]['certs'] = 1; }

    // Logical integrity: anyone who completed / got a certificate must have started
    // (prevents impossible rates such as 150% completion)
    foreach ($cohort as $uid => $u) {
        if ($u['completed'] || $u['certs']) { $cohort[$uid]['started'] = 1; $cohort[$uid]['completed'] = 1; }
    }
    return $cohort;
}

/**
 * COURSE STATS – ONE set-based query for ALL courses (was ~13 correlated sub-queries per course,
 * with a full UNION ALL of course_progress + quiz_attempts materialised for every single course row).
 */
function fetch_course_stats($conn, string $ds, string $de): array {
    $sql = "
        SELECT c.id, c.title,
            COALESCE(en.n, 0)      AS enrolled,
            COALESCE(ac.n, 0)      AS active_learners,
            COALESCE(ce.n, 0)      AS certified,
            COALESCE(qz.total, 0)  AS quiz_total,
            COALESCE(qz.passed, 0) AS quiz_passed,
            qz.avg_score           AS quiz_avg,
            COALESCE(wt.secs, 0)   AS total_seconds_watched,
            COALESCE(rv.cnt, 0)    AS review_count,
            rv.avg_rating          AS avg_rating,
            COALESCE(rv.h_alot, 0) AS help_alot,
            COALESCE(rv.h_some, 0) AS help_somewhat,
            COALESCE(rv.h_not, 0)  AS help_notmuch
        FROM courses c
        LEFT JOIN (SELECT course_id, COUNT(*) AS n FROM enrollments
                   WHERE enrolled_at BETWEEN '$ds' AND '$de' GROUP BY course_id) en ON en.course_id = c.id
        LEFT JOIN (SELECT course_id, COUNT(DISTINCT user_id) AS n FROM (
                       SELECT user_id, course_id FROM course_progress WHERE completed_at BETWEEN '$ds' AND '$de'
                       UNION
                       SELECT qa.user_id, l.course_id FROM quiz_attempts qa JOIN lessons l ON qa.lesson_id = l.id
                       WHERE qa.created_at BETWEEN '$ds' AND '$de'
                   ) act GROUP BY course_id) ac ON ac.course_id = c.id
        LEFT JOIN (SELECT course_id, COUNT(*) AS n FROM certificates
                   WHERE issued_at BETWEEN '$ds' AND '$de' GROUP BY course_id) ce ON ce.course_id = c.id
        LEFT JOIN (SELECT l.course_id, COUNT(*) AS total, SUM(qa.passed = 1) AS passed, AVG(qa.score) AS avg_score
                   FROM quiz_attempts qa JOIN lessons l ON qa.lesson_id = l.id
                   WHERE qa.created_at BETWEEN '$ds' AND '$de' GROUP BY l.course_id) qz ON qz.course_id = c.id
        LEFT JOIN (SELECT course_id, SUM(time_watched) AS secs FROM course_progress
                   WHERE completed_at BETWEEN '$ds' AND '$de' GROUP BY course_id) wt ON wt.course_id = c.id
        LEFT JOIN (SELECT course_id, COUNT(*) AS cnt, AVG(rating) AS avg_rating,
                          SUM(helpfulness = 'A lot') AS h_alot, SUM(helpfulness = 'Somewhat') AS h_some, SUM(helpfulness = 'Not much') AS h_not
                   FROM reviews WHERE created_at BETWEEN '$ds' AND '$de' GROUP BY course_id) rv ON rv.course_id = c.id
        ORDER BY c.title ASC";

    $out = [];
    foreach (db_rows($conn, $sql) as $c) {
        foreach (['id', 'enrolled', 'active_learners', 'certified', 'quiz_total', 'quiz_passed', 'review_count', 'help_alot', 'help_somewhat', 'help_notmuch'] as $k) $c[$k] = (int)$c[$k];
        $c['total_seconds_watched'] = (float)$c['total_seconds_watched'];
        $c['quiz_avg']   = ($c['quiz_avg'] !== null) ? (float)$c['quiz_avg'] : null;
        $c['avg_rating'] = ($c['avg_rating'] !== null) ? (float)$c['avg_rating'] : 0;

        // Completion rate (capped: certs can be issued to people who were active before the window)
        $c['completion_rate'] = ($c['active_learners'] > 0) ? min(100, round(($c['certified'] / $c['active_learners']) * 100, 1)) : 0;
        $c['quiz_pass_rate']  = ($c['quiz_total'] > 0) ? round(($c['quiz_passed'] / $c['quiz_total']) * 100, 1) : 0;

        // Avg time per active learner (real heartbeat data)
        if ($c['active_learners'] > 0 && $c['total_seconds_watched'] > 0) {
            $avg_seconds = $c['total_seconds_watched'] / $c['active_learners'];
            $avg_mins = (int)round($avg_seconds / 60);
            if ($avg_mins === 0)      $c['avg_time_display'] = max(1, (int)round($avg_seconds)) . 's';
            elseif ($avg_mins >= 60)  $c['avg_time_display'] = floor($avg_mins / 60) . 'h ' . ($avg_mins % 60) . 'm';
            else                      $c['avg_time_display'] = $avg_mins . 'm';
        } else {
            $c['avg_time_display'] = '--';
        }

        // Health label
        if ($c['completion_rate'] >= 70)                              $c['status_label'] = 'Performing';
        elseif ($c['completion_rate'] < 40 && $c['enrolled'] > 5)     $c['status_label'] = 'Critical';
        else                                                          $c['status_label'] = 'Stable';

        $c['avg_rating_display'] = ($c['review_count'] > 0) ? round($c['avg_rating'], 1) : 0;
        $c['recent_reviews'] = [];
        $out[] = $c;
    }
    return $out;
}

/**
 * PATH JOURNEYS – fully set-based (was 6+ queries PER learning path, including a correlated
 * sub-query per student). Also fixes: velocity now averages GRADUATES only (it used every enrolled
 * student that held any certificate), and negative drop-offs are clamped to 0.
 */
function fetch_path_journeys($conn, string $ds, string $de): array {
    $paths = db_rows($conn, "SELECT id, title FROM learning_paths WHERE is_active = 1");
    if (!$paths) return [];

    $enrolled = [];
    foreach (db_rows($conn, "SELECT path_id, COUNT(DISTINCT user_id) AS n FROM user_learning_paths WHERE enrolled_at BETWEEN '$ds' AND '$de' GROUP BY path_id") as $r)
        $enrolled[(int)$r['path_id']] = (int)$r['n'];

    $stages_by = []; $req_by = [];
    foreach (db_rows($conn, "SELECT lpc.learning_path_id AS pid, lpc.course_id, lpc.stage_title, c.title, lpc.is_required
                             FROM learning_path_courses lpc JOIN courses c ON lpc.course_id = c.id
                             ORDER BY lpc.learning_path_id, lpc.order_number ASC") as $r) {
        $pid = (int)$r['pid'];
        $stages_by[$pid][] = $r;
        if ($r['is_required'] === null || (int)$r['is_required'] === 1) $req_by[$pid][(int)$r['course_id']] = true;
    }

    // Students who passed each stage (certificate in that course) – from the enrolled cohort
    $passed_by = [];
    foreach (db_rows($conn, "SELECT ulp.path_id, ct.course_id, COUNT(DISTINCT ct.user_id) AS n
                             FROM user_learning_paths ulp
                             JOIN learning_path_courses lpc ON lpc.learning_path_id = ulp.path_id
                             JOIN certificates ct ON ct.user_id = ulp.user_id AND ct.course_id = lpc.course_id
                             WHERE ulp.enrolled_at BETWEEN '$ds' AND '$de'
                             GROUP BY ulp.path_id, ct.course_id") as $r)
        $passed_by[(int)$r['path_id']][(int)$r['course_id']] = (int)$r['n'];

    // Graduates + velocity (required courses only)
    $grad_users = []; $vel_sum = []; $grad_cnt = [];
    foreach (db_rows($conn, "SELECT ulp.path_id, ulp.user_id, COUNT(DISTINCT ct.course_id) AS n,
                                    TIMESTAMPDIFF(DAY, MIN(ulp.enrolled_at), MAX(ct.issued_at)) AS days
                             FROM user_learning_paths ulp
                             JOIN learning_path_courses lpc ON lpc.learning_path_id = ulp.path_id AND (lpc.is_required = 1 OR lpc.is_required IS NULL)
                             JOIN certificates ct ON ct.user_id = ulp.user_id AND ct.course_id = lpc.course_id
                             WHERE ulp.enrolled_at BETWEEN '$ds' AND '$de'
                             GROUP BY ulp.path_id, ulp.user_id") as $r) {
        $pid = (int)$r['path_id'];
        $need = isset($req_by[$pid]) ? count($req_by[$pid]) : 0;
        if ($need > 0 && (int)$r['n'] >= $need) {
            $grad_users[$pid][(int)$r['user_id']] = true;
            $vel_sum[$pid] = ($vel_sum[$pid] ?? 0) + max(0, (int)$r['days']);
            $grad_cnt[$pid] = ($grad_cnt[$pid] ?? 0) + 1;
        }
    }

    // Started (any lesson in any path course)
    $started_users = [];
    foreach (db_rows($conn, "SELECT DISTINCT ulp.path_id, ulp.user_id
                             FROM user_learning_paths ulp
                             JOIN learning_path_courses lpc ON lpc.learning_path_id = ulp.path_id
                             JOIN course_progress cp ON cp.user_id = ulp.user_id AND cp.course_id = lpc.course_id
                             WHERE ulp.enrolled_at BETWEEN '$ds' AND '$de'") as $r)
        $started_users[(int)$r['path_id']][(int)$r['user_id']] = true;

    // Enrolled students + acquisition info
    $src_rows = [];
    foreach (db_rows($conn, "SELECT DISTINCT ulp.path_id, u.id AS uid,
                                    COALESCE(NULLIF(u.acquisition_source, ''), '" . LBL_DIRECT . "') AS src,
                                    COALESCE(NULLIF(u.acquisition_detail, ''), 'General') AS det
                             FROM user_learning_paths ulp JOIN users u ON u.id = ulp.user_id
                             WHERE ulp.enrolled_at BETWEEN '$ds' AND '$de'") as $r)
        $src_rows[(int)$r['path_id']][] = $r;

    $journeys = [];
    foreach ($paths as $p) {
        $pid = (int)$p['id'];
        $enr = $enrolled[$pid] ?? 0;
        $req_count = isset($req_by[$pid]) ? count($req_by[$pid]) : 0;

        $stages = []; $prev_passed = $enr;
        foreach ($stages_by[$pid] ?? [] as $st) {
            $passed = $passed_by[$pid][(int)$st['course_id']] ?? 0;
            $st['passed'] = $passed;
            $st['drop_rate_from_start'] = ($enr > 0) ? max(0, round((($enr - $passed) / $enr) * 100)) : 0;
            $st['drop_rate_step']       = ($prev_passed > 0) ? max(0, round((($prev_passed - $passed) / $prev_passed) * 100)) : 0;
            $stages[] = $st;
            $prev_passed = $passed;
        }

        $graduates = $grad_cnt[$pid] ?? 0;
        $velocity  = ($graduates > 0) ? (int)round(($vel_sum[$pid] ?? 0) / $graduates) : 0;

        // Acquisition deep dive (source -> detail)
        $map = [];
        foreach ($src_rows[$pid] ?? [] as $r) {
            $uid = (int)$r['uid']; $s = $r['src']; $d = $r['det'];
            $st_flag = isset($started_users[$pid][$uid]) ? 1 : 0;
            $co_flag = isset($grad_users[$pid][$uid]) ? 1 : 0;
            if (!isset($map[$s])) $map[$s] = ['source' => $s, 'students' => 0, 'started' => 0, 'completed' => 0, '_d' => []];
            if (!isset($map[$s]['_d'][$d])) $map[$s]['_d'][$d] = ['source' => $s, 'detail' => $d, 'students' => 0, 'started' => 0, 'completed' => 0];
            foreach ([&$map[$s], &$map[$s]['_d'][$d]] as &$ref) { $ref['students']++; $ref['started'] += $st_flag; $ref['completed'] += $co_flag; }
            unset($ref);
        }
        $sources = [];
        foreach ($map as $s) {
            $details = array_values($s['_d']);
            foreach ($details as &$d) {
                $d['activation_rate'] = ($d['students'] > 0) ? round(($d['started'] / $d['students']) * 100, 1) : 0;
                $d['completion_rate'] = ($d['students'] > 0) ? round(($d['completed'] / $d['students']) * 100, 1) : 0;
            }
            unset($d);
            usort($details, function ($a, $b) { return $b['students'] <=> $a['students']; });
            unset($s['_d']);
            $s['details'] = $details;
            $s['activation_rate'] = ($s['students'] > 0) ? round(($s['started'] / $s['students']) * 100, 1) : 0;
            $s['completion_rate'] = ($s['students'] > 0) ? round(($s['completed'] / $s['students']) * 100, 1) : 0;
            $sources[] = $s;
        }
        usort($sources, function ($a, $b) { return $b['students'] <=> $a['students']; });

        $p['enrolled']         = $enr;
        $p['graduates']        = $graduates;
        $p['completion_rate']  = ($enr > 0) ? round(($graduates / $enr) * 100, 1) : 0;
        $p['velocity_days']    = $velocity;
        $p['stages']           = $stages;
        $p['req_course_count'] = $req_count;
        $p['sources']          = $sources;
        $journeys[] = $p;
    }
    usort($journeys, function ($a, $b) { return $b['enrolled'] <=> $a['enrolled']; });
    return $journeys;
}

/* =========================================================================
   DATE RANGE + REQUEST PARAMS (all validated / whitelisted)
   ========================================================================= */
$range      = get_analytics_date_range($_GET);
$start_date = $range['start'];
$end_date   = $range['end'];
$filter     = $range['filter'];
$days_diff  = $range['days_diff'];
$days_count = $range['days_count'];
$period_label = $range['label'];                                   // "Last 30 Days" / "Jan 1, 2026 – Jan 31, 2026"
$period_short = ($filter === 'custom') ? 'Custom Range' : (($filter === 'year') ? '1 Year' : (($filter === '90') ? '3 Months' : $filter . ' Days'));

// Both bounds are validated dates, so they are safe to interpolate
$ds = "$start_date 00:00:00";
$de = "$end_date 23:59:59";

$c_q_raw  = (isset($_GET['c_q']) && is_string($_GET['c_q'])) ? trim($_GET['c_q']) : '';
$c_sort   = (isset($_GET['c_sort']) && in_array($_GET['c_sort'], ['enrolled', 'active', 'completion', 'quiz'], true)) ? $_GET['c_sort'] : 'enrolled';
$hub_sort = (isset($_GET['hub_sort']) && in_array($_GET['hub_sort'], ['students', 'started', 'completed', 'certificates'], true)) ? $_GET['hub_sort'] : 'students';
$c_page   = max(1, (int)($_GET['c_page'] ?? 1));

/* =========================================================================
   EXPORT HANDLERS (after the security check; each only computes what it needs)
   ========================================================================= */
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $out = csv_start("analytics_report_{$filter}_" . date('Y-m-d') . ".csv");
    $cohort = build_cohort($conn, $ds, $de);

    csv_put($out, ['--- EXECUTIVE SUMMARY (' . $start_date . ' to ' . $end_date . ') ---']);
    csv_put($out, ['Metric', 'Value']);
    csv_put($out, ['New Students', count($cohort)]);
    csv_put($out, ['Active Learners', get_count($conn, "SELECT COUNT(DISTINCT user_id) FROM course_progress WHERE completed_at BETWEEN '$ds' AND '$de'")]);
    csv_put($out, ['Certificates Issued', get_count($conn, "SELECT COUNT(*) FROM certificates WHERE issued_at BETWEEN '$ds' AND '$de'")]);
    csv_put($out, []);

    csv_put($out, ['--- ACQUISITION SOURCES (cohort lifecycle) ---']);
    csv_put($out, ['Source', 'Detail', 'Students', 'Started', 'Completed', 'Certificates', 'Activation %', 'Completion %']);
    $agg = [];
    foreach ($cohort as $u) {
        $k = $u['source'] . "\x1F" . $u['detail'];
        if (!isset($agg[$k])) $agg[$k] = ['s' => $u['source'], 'd' => $u['detail'], 'n' => 0, 'st' => 0, 'co' => 0, 'ce' => 0];
        $agg[$k]['n']++; $agg[$k]['st'] += $u['started']; $agg[$k]['co'] += $u['completed']; $agg[$k]['ce'] += $u['certs'];
    }
    uasort($agg, function ($a, $b) { return $b['n'] <=> $a['n']; });
    foreach ($agg as $a) {
        csv_put($out, [$a['s'], $a['d'], $a['n'], $a['st'], $a['co'], $a['ce'],
            ($a['n'] > 0 ? round($a['st'] / $a['n'] * 100, 1) : 0),
            ($a['st'] > 0 ? round($a['co'] / $a['st'] * 100, 1) : 0)]);
    }
    fclose($out); exit;
}

if (isset($_GET['export']) && $_GET['export'] === 'certs') {
    $out = csv_start("verification_logs_" . date('Y-m-d') . ".csv");
    csv_put($out, ['Certificate ID', 'Student Name', 'Course', 'Source', 'Date Issued']);
    $rows = db_rows($conn, "
        SELECT c.certificate_code,
               COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))), ''), u.username) AS student_name,
               co.title, u.acquisition_source, c.issued_at
        FROM certificates c
        JOIN users u    ON c.user_id = u.id
        JOIN courses co ON c.course_id = co.id
        WHERE c.issued_at BETWEEN '$ds' AND '$de'
        ORDER BY c.issued_at DESC");
    foreach ($rows as $r) csv_put($out, array_values($r));
    fclose($out); exit;
}

if (isset($_GET['export_journeys'])) {
    $out = csv_start('roadmap_funnel_report_' . date('Y-m-d') . '.csv');
    csv_put($out, ['Roadmap Title', 'Total Enrolled', 'Graduates', 'Completion Rate (%)', 'Avg Velocity (Days)', 'Critical Bottleneck', 'Top Referral Source', 'Top Source Activation (%)', 'Top Source Completion (%)']);
    foreach (fetch_path_journeys($conn, $ds, $de) as $pj) {
        $worst_stage = 'None'; $worst_drop = 0;
        foreach ($pj['stages'] as $st) {
            if ($st['drop_rate_step'] > $worst_drop) { $worst_drop = $st['drop_rate_step']; $worst_stage = $st['title'] . ' (-' . $worst_drop . '%)'; }
        }
        $top_source = 'None'; $top_act = 0; $top_comp = 0;
        if (!empty($pj['sources'])) { $t = $pj['sources'][0]; $top_source = $t['source']; $top_act = $t['activation_rate']; $top_comp = $t['completion_rate']; }
        csv_put($out, [$pj['title'], $pj['enrolled'], $pj['graduates'], $pj['completion_rate'], $pj['velocity_days'], $worst_stage, $top_source, $top_act, $top_comp]);
    }
    fclose($out); exit;
}

if (isset($_GET['export_courses'])) {
    $out = csv_start('course_performance_report_' . date('Y-m-d') . '.csv');
    csv_put($out, ['Course Title', 'Enrolled', 'Active Learners', 'Completion Rate (%)', 'Avg Watch Time', 'Quiz Pass Rate (%)', 'Certificates', 'Avg Star Rating', 'Total Reviews']);
    foreach (fetch_course_stats($conn, $ds, $de) as $cm) {   // ALL courses (not just the visible page)
        csv_put($out, [$cm['title'], $cm['enrolled'], $cm['active_learners'], $cm['completion_rate'], $cm['avg_time_display'], $cm['quiz_pass_rate'], $cm['certified'], $cm['avg_rating_display'], $cm['review_count']]);
    }
    fclose($out); exit;
}

/* =========================================================================
   2. SETTINGS
   ========================================================================= */
$settings = [];
foreach (db_rows($conn, "SELECT setting_key, setting_value FROM system_settings") as $row) $settings[$row['setting_key']] = $row['setting_value'];
$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
$site_logo = !empty($settings['site_logo']) ? $settings['site_logo'] : '../assets/images/logo.png';
if (!filter_var($site_logo, FILTER_VALIDATE_URL) && strpos($site_logo, '../') === false) $site_logo = "../" . $site_logo;
$favicon = "../assets/images/favicon.png";

/* =========================================================================
   4. EXECUTIVE OVERVIEW (decoupled from the date filter)
   ========================================================================= */
$exec_total_students = get_count($conn, "SELECT COUNT(*) FROM users WHERE role = 'Student'");
$exec_total_courses  = get_count($conn, "SELECT COUNT(*) FROM courses");
$exec_total_certs    = get_count($conn, "SELECT COUNT(*) FROM certificates");

$rolling_7_start  = date('Y-m-d H:i:s', strtotime('-7 days'));
$rolling_14_start = date('Y-m-d H:i:s', strtotime('-14 days'));
$rolling_30_start = date('Y-m-d H:i:s', strtotime('-30 days'));
$rolling_60_start = date('Y-m-d H:i:s', strtotime('-60 days'));

$exec_active_7      = get_count($conn, active_students_sql($rolling_7_start));
$exec_active_7_prev = get_count($conn, active_students_sql($rolling_14_start, $rolling_7_start));
$trend_active_7     = ($exec_active_7_prev > 0) ? round((($exec_active_7 - $exec_active_7_prev) / $exec_active_7_prev) * 100, 1) : 0;

$exec_new_30      = get_count($conn, "SELECT COUNT(*) FROM users WHERE role = 'Student' AND created_at >= '$rolling_30_start'");
$exec_new_30_prev = get_count($conn, "SELECT COUNT(*) FROM users WHERE role = 'Student' AND created_at >= '$rolling_60_start' AND created_at < '$rolling_30_start'");
$trend_new_30     = ($exec_new_30_prev > 0) ? round((($exec_new_30 - $exec_new_30_prev) / $exec_new_30_prev) * 100, 1) : 0;

$exec_certs_30  = get_count($conn, "SELECT COUNT(*) FROM certificates WHERE issued_at >= '$rolling_30_start'");
$exec_active_30 = get_count($conn, active_students_sql($rolling_30_start));
$exec_comp_rate = ($exec_active_30 > 0) ? min(100, round(($exec_certs_30 / $exec_active_30) * 100, 1)) : 0;

/* =========================================================================
   COHORT (single source of truth for acquisition / hubs / funnel / insights)
   ========================================================================= */
$cohort_users = build_cohort($conn, $ds, $de);

/* =========================================================================
   5. TIMELINE CHART ENGINE
   Rebuilt: week keys now match between MySQL (YEARWEEK mode 3 = ISO) and PHP (ISO year + week);
   month stepping no longer overflows (Mar 31 - 1 month used to give Mar 3).
   ========================================================================= */
$t_group_mode = ($days_diff <= 45) ? 'day' : (($days_diff <= 180) ? 'week' : 'month');
$t_expr = function (string $col) use ($t_group_mode): string {
    if ($t_group_mode === 'month') return "DATE_FORMAT($col, '%Y-%m')";
    if ($t_group_mode === 'week')  return "YEARWEEK($col, 3)";
    return "DATE_FORMAT($col, '%Y-%m-%d')";
};

$t_raw_new = $t_raw_active = $t_raw_comp = [];
foreach (db_rows($conn, "SELECT " . $t_expr('created_at') . " AS period, COUNT(*) AS c FROM users WHERE role='Student' AND created_at BETWEEN '$ds' AND '$de' GROUP BY period") as $r) $t_raw_new[(string)$r['period']] = (int)$r['c'];
foreach (db_rows($conn, "SELECT " . $t_expr('completed_at') . " AS period, COUNT(DISTINCT user_id) AS c FROM course_progress WHERE completed_at BETWEEN '$ds' AND '$de' GROUP BY period") as $r) $t_raw_active[(string)$r['period']] = (int)$r['c'];
foreach (db_rows($conn, "SELECT " . $t_expr('completed_at') . " AS period, COUNT(id) AS c FROM course_progress WHERE completed_at BETWEEN '$ds' AND '$de' GROUP BY period") as $r) $t_raw_comp[(string)$r['period']] = (int)$r['c'];

$timeline_labels = $timeline_new_students = $timeline_active_users = $timeline_completions = [];
$cur = new DateTime($start_date);
$end_dt = new DateTime($end_date);
if ($t_group_mode === 'month')      { $cur->modify('first day of this month'); $step = '+1 month'; }
elseif ($t_group_mode === 'week')   { $cur->modify('monday this week');        $step = '+1 week'; }
else                                { $step = '+1 day'; }
for ($guard = 0; $cur <= $end_dt && $guard < 800; $guard++) {
    if ($t_group_mode === 'month')     { $key = $cur->format('Y-m');                                   $lbl = $cur->format('M Y'); }
    elseif ($t_group_mode === 'week')  { $key = $cur->format('o') . sprintf('%02d', (int)$cur->format('W')); $lbl = $cur->format('M d'); }
    else                               { $key = $cur->format('Y-m-d');                                 $lbl = $cur->format('M d'); }
    $timeline_labels[]       = $lbl;
    $timeline_new_students[] = $t_raw_new[$key]    ?? 0;
    $timeline_active_users[] = $t_raw_active[$key] ?? 0;
    $timeline_completions[]  = $t_raw_comp[$key]   ?? 0;
    $cur->modify($step);
}

/* =========================================================================
   ENGAGEMENT BASE NUMBERS (one scan instead of ~8 separate ones)
   ========================================================================= */
$eng_row = db_rows($conn, "SELECT COUNT(*) AS lessons, COUNT(DISTINCT user_id) AS users, COALESCE(SUM(time_watched),0) AS secs
                           FROM course_progress WHERE completed_at BETWEEN '$ds' AND '$de'")[0] ?? ['lessons' => 0, 'users' => 0, 'secs' => 0];
$total_lessons_comp    = (int)$eng_row['lessons'];
$active_users_period   = (int)$eng_row['users'];
$total_seconds_watched = (float)$eng_row['secs'];

/* =========================================================================
   ACQUISITION (from cohort – no extra queries, no row-multiplying JOINs)
   ========================================================================= */
$acq_total         = count($cohort_users);
$acq_period_active = 0;
$src_stats = [];
foreach ($cohort_users as $u) {
    $acq_period_active += $u['started'];
    $s = $u['source'];
    if (!isset($src_stats[$s])) $src_stats[$s] = ['c' => 0, 'active' => 0];
    $src_stats[$s]['c']++;
    $src_stats[$s]['active'] += $u['started'];
}
$acq_activation_rate = ($acq_total > 0) ? round(($acq_period_active / $acq_total) * 100, 1) : 0;

// Best performing channel: >= 5 signups preferred, fallback = best overall
$best_perf_channel = 'N/A'; $best_perf_rate = 0;
$cand = [];
foreach ($src_stats as $name => $s) $cand[] = ['name' => $name, 'n' => $s['c'], 'rate' => $s['c'] > 0 ? $s['active'] / $s['c'] * 100 : 0];
$pick = array_filter($cand, function ($x) { return $x['n'] >= 5; });
if (!$pick) $pick = $cand;
usort($pick, function ($a, $b) { return ($b['rate'] <=> $a['rate']) ?: ($b['n'] <=> $a['n']); });
if ($pick) { $best_perf_channel = $pick[0]['name']; $best_perf_rate = round($pick[0]['rate'], 1); }

uasort($src_stats, function ($a, $b) { return $b['c'] <=> $a['c']; });
$acq_list = array_slice($src_stats, 0, 7, true);

// Colours (named sources keep their colour; unknown ones get distinct fallback colours instead of all being indigo)
$color_map = [
    'Campus'    => ['hex' => '#2dd4bf', 'bg' => 'bg-teal-400'],
    'NYSC'      => ['hex' => '#fbbf24', 'bg' => 'bg-yellow-400'],
    'Community' => ['hex' => '#a855f7', 'bg' => 'bg-purple-500'],
    'Telegram'  => ['hex' => '#3b82f6', 'bg' => 'bg-blue-500'],
    'Twitter'   => ['hex' => '#ec4899', 'bg' => 'bg-pink-500'],
    'Referral'  => ['hex' => '#22c55e', 'bg' => 'bg-green-500'],
    'Search'    => ['hex' => '#9ca3af', 'bg' => 'bg-gray-400'],
];
$fallback_colors = [
    ['hex' => '#6366f1', 'bg' => 'bg-indigo-500'], ['hex' => '#f97316', 'bg' => 'bg-orange-500'],
    ['hex' => '#06b6d4', 'bg' => 'bg-cyan-500'],   ['hex' => '#ef4444', 'bg' => 'bg-red-500'],
    ['hex' => '#84cc16', 'bg' => 'bg-lime-500'],   ['hex' => '#14b8a6', 'bg' => 'bg-teal-500'],
];
$chart_labels = $chart_data = $chart_colors = [];
$acq_rows = []; $fb_i = 0;
foreach ($acq_list as $name => $s) {
    $first = explode(' ', (string)$name)[0];
    if (isset($color_map[$name]))       $col = $color_map[$name];
    elseif (isset($color_map[$first]))  $col = $color_map[$first];
    else                                $col = $fallback_colors[$fb_i++ % count($fallback_colors)];
    $chart_labels[] = $name; $chart_data[] = $s['c']; $chart_colors[] = $col['hex'];
    $acq_rows[] = [
        'name' => $name, 'count' => $s['c'], 'bg' => $col['bg'],
        'pct_total'  => ($acq_total > 0) ? round(($s['c'] / $acq_total) * 100) : 0,
        'pct_active' => ($s['c'] > 0) ? round(($s['active'] / $s['c']) * 100) : 0,
    ];
}

/* =========================================================================
   GOALS & INTERESTS (EXISTS sub-queries instead of two row-multiplying LEFT JOINs)
   ========================================================================= */
$goal_analytics = []; $total_goal_students = 0;
foreach (db_rows($conn, "
    SELECT COALESCE(NULLIF(user_goal, ''), 'Not Specified') AS goal,
           COUNT(id) AS total_students,
           COUNT(DISTINCT CASE WHEN assigned_learning_path_id > 0 THEN id END) AS path_assigned_count
    FROM users
    WHERE role = 'Student' AND created_at BETWEEN '$ds' AND '$de'
      AND user_goal IS NOT NULL AND user_goal != ''
    GROUP BY goal ORDER BY total_students DESC") as $r) {
    $total_goal_students += (int)$r['total_students'];
    $goal_analytics[] = $r;
}

$interest_analytics = [];
foreach (db_rows($conn, "
    SELECT COALESCE(NULLIF(u.interest_area, ''), 'General / Unselected') AS interest,
           u.user_goal,
           COUNT(*) AS total_students,
           SUM(EXISTS(SELECT 1 FROM course_progress cp WHERE cp.user_id = u.id AND cp.completed_at BETWEEN '$ds' AND '$de')) AS started_students,
           SUM(EXISTS(SELECT 1 FROM certificates crt   WHERE crt.user_id = u.id AND crt.issued_at   BETWEEN '$ds' AND '$de')) AS certified_students
    FROM users u
    WHERE u.role = 'Student' AND u.created_at BETWEEN '$ds' AND '$de'
      AND u.interest_area IS NOT NULL AND u.interest_area != ''
    GROUP BY u.interest_area, u.user_goal
    ORDER BY total_students DESC
    LIMIT 10") as $r) {
    $tot = (int)$r['total_students']; $sta = (int)$r['started_students']; $crt = (int)$r['certified_students'];
    $act_rate = ($tot > 0) ? round(($sta / $tot) * 100, 1) : 0;
    $r['activation_rate'] = $act_rate;
    $r['dropoff_rate']    = max(0, round(100 - $act_rate, 1));
    $r['completion_rate'] = ($sta > 0) ? min(100, round(($crt / $sta) * 100, 1)) : 0;
    $interest_analytics[] = $r;
}

/* =========================================================================
   6. REFERRAL HUB + LOCATION HUB (aggregated from the cohort)
   ========================================================================= */
$hub_data = []; $source_hub_data = [];
foreach ($cohort_users as $u) {
    $src = $u['source'];
    $child_key = !empty($u['course']) ? $u['course'] : LBL_BROWSE;
    $det = $u['detail'];

    if (!isset($hub_data[$src])) $hub_data[$src] = ['students' => 0, 'started' => 0, 'completed' => 0, 'certificates' => 0, 'children' => []];
    if (!isset($hub_data[$src]['children'][$child_key])) $hub_data[$src]['children'][$child_key] = ['students' => 0, 'started' => 0, 'completed' => 0, 'certificates' => 0];
    foreach ([&$hub_data[$src], &$hub_data[$src]['children'][$child_key]] as &$ref) {
        $ref['students']++; $ref['started'] += $u['started']; $ref['completed'] += $u['completed']; $ref['certificates'] += $u['certs'];
    }
    unset($ref);

    if (!isset($source_hub_data[$src])) $source_hub_data[$src] = ['students' => 0, 'started' => 0, 'completed' => 0, 'certs' => 0, 'locations' => []];
    if (!isset($source_hub_data[$src]['locations'][$det])) $source_hub_data[$src]['locations'][$det] = ['students' => 0, 'started' => 0, 'completed' => 0, 'certs' => 0];
    foreach ([&$source_hub_data[$src], &$source_hub_data[$src]['locations'][$det]] as &$ref) {
        $ref['students']++; $ref['started'] += $u['started']; $ref['completed'] += $u['completed']; $ref['certs'] += $u['certs'];
    }
    unset($ref);
}
uasort($hub_data, function ($a, $b) use ($hub_sort) { return ($b[$hub_sort] ?? 0) <=> ($a[$hub_sort] ?? 0); });
foreach ($hub_data as $src => $p_data) {
    uasort($hub_data[$src]['children'], function ($a, $b) use ($hub_sort) { return ($b[$hub_sort] ?? 0) <=> ($a[$hub_sort] ?? 0); });
}
uasort($source_hub_data, function ($a, $b) { return $b['students'] <=> $a['students']; });
foreach ($source_hub_data as $src => $d) uasort($source_hub_data[$src]['locations'], function ($a, $b) { return $b['students'] <=> $a['students']; });

/* =========================================================================
   7. COURSE PERFORMANCE (one query for all courses; search / sort / pagination in PHP)
   Insights & alerts now use ALL courses – previously they silently depended on the
   current search / page / sort of the table.
   ========================================================================= */
$all_courses = fetch_course_stats($conn, $ds, $de);

$total_courses       = $exec_total_courses;
$period_enrollments  = get_count($conn, "SELECT COUNT(*) FROM enrollments WHERE enrolled_at BETWEEN '$ds' AND '$de'");
$period_certs        = get_count($conn, "SELECT COUNT(*) FROM certificates WHERE issued_at BETWEEN '$ds' AND '$de'");
$global_avg_completion = ($period_enrollments > 0) ? min(100, round(($period_certs / $period_enrollments) * 100, 1)) : 0;

// Courses needing review: >= 5 enrollments AND (certificate rate < 20% OR quiz average < 50)
$courses_needing_review = 0;
foreach ($all_courses as $c) {
    if ($c['enrolled'] >= 5 && ((($c['certified'] / $c['enrolled']) * 100) < 20 || ($c['quiz_avg'] !== null && $c['quiz_avg'] < 50))) $courses_needing_review++;
}

// Top 3 champions
$top_champions = array_filter($all_courses, function ($c) { return $c['enrolled'] > 0; });
usort($top_champions, function ($a, $b) { return ($b['enrolled'] <=> $a['enrolled']) ?: strcasecmp($a['title'], $b['title']); });
$top_champions = array_slice($top_champions, 0, 3);

// Search + sort + paginate
$c_limit = 10;
$filtered = ($c_q_raw === '') ? $all_courses : array_values(array_filter($all_courses, function ($c) use ($c_q_raw) { return stripos($c['title'], $c_q_raw) !== false; }));
usort($filtered, function ($a, $b) use ($c_sort) {
    switch ($c_sort) {
        case 'active':     return ($b['active_learners'] <=> $a['active_learners']) ?: ($b['enrolled'] <=> $a['enrolled']);
        case 'completion': return ($b['completion_rate'] <=> $a['completion_rate']) ?: ($b['enrolled'] <=> $a['enrolled']);
        case 'quiz':       return ($b['quiz_pass_rate'] <=> $a['quiz_pass_rate'])   ?: ($b['enrolled'] <=> $a['enrolled']);
        default:           return ($b['enrolled'] <=> $a['enrolled']) ?: strcasecmp($a['title'], $b['title']);
    }
});
$c_total_rows  = count($filtered);
$c_total_pages = max(1, (int)ceil($c_total_rows / $c_limit));
$c_page        = min($c_page, $c_total_pages);
$course_metrics = array_slice($filtered, ($c_page - 1) * $c_limit, $c_limit);

// Written reviews – only for the 10 visible courses that have any
foreach ($course_metrics as $i => $c) {
    if ($c['review_count'] > 0) {
        $course_metrics[$i]['recent_reviews'] = db_rows($conn, "
            SELECT r.rating, r.helpfulness, r.comment, r.suggestions, u.username, u.avatar
            FROM reviews r JOIN users u ON r.user_id = u.id
            WHERE r.course_id = " . (int)$c['id'] . " AND r.created_at BETWEEN '$ds' AND '$de'
            ORDER BY r.created_at DESC LIMIT 5");
    }
}

/* =========================================================================
   8. ENGAGEMENT METRICS & FUNNEL
   ========================================================================= */
$avg_lessons = ($active_users_period > 0) ? round($total_lessons_comp / $active_users_period, 1) : 0;

$q_row = db_rows($conn, "SELECT COUNT(DISTINCT user_id) AS att, COUNT(DISTINCT CASE WHEN passed = 1 THEN user_id END) AS pas
                         FROM quiz_attempts WHERE created_at BETWEEN '$ds' AND '$de'")[0] ?? ['att' => 0, 'pas' => 0];
$quiz_attempters = (int)$q_row['att']; $quiz_passers = (int)$q_row['pas'];
$quiz_att_rate  = ($active_users_period > 0) ? min(100, round(($quiz_attempters / $active_users_period) * 100, 1)) : 0;
$quiz_pass_rate = ($quiz_attempters > 0) ? round(($quiz_passers / $quiz_attempters) * 100, 1) : 0;

$avg_seconds_per_user = ($active_users_period > 0) ? ($total_seconds_watched / $active_users_period) : 0;
$avg_mins_session = (int)round($avg_seconds_per_user / 60);
if ($avg_seconds_per_user > 0 && $avg_mins_session === 0) $avg_session_display = round($avg_seconds_per_user) . ' sec';
elseif ($avg_mins_session >= 60)                           $avg_session_display = floor($avg_mins_session / 60) . 'h ' . ($avg_mins_session % 60) . 'm';
else                                                       $avg_session_display = $avg_mins_session . ' min';

// Repeat users + highly engaged in ONE pass
$engagement_threshold = max(3, (int)ceil($days_diff / 3));
$rep_row = db_rows($conn, "
    SELECT COALESCE(SUM(t.d >= 2), 0) AS repeaters, COALESCE(SUM(t.cnt >= $engagement_threshold), 0) AS engaged
    FROM (SELECT user_id, COUNT(*) AS cnt, COUNT(DISTINCT DATE(completed_at)) AS d
          FROM course_progress WHERE completed_at BETWEEN '$ds' AND '$de' GROUP BY user_id) t")[0] ?? ['repeaters' => 0, 'engaged' => 0];
$repeat_logins  = (int)$rep_row['repeaters'];
$highly_engaged = (int)$rep_row['engaged'];
$returning_users = $repeat_logins;
$return_rate = ($active_users_period > 0) ? round(($returning_users / $active_users_period) * 100, 1) : 0;

// Funnel (Strict Cohort Waterfall) – steps 1,2,5,6 come straight from the cohort
$f_signup = $acq_total;
$f_lesson = $acq_period_active;
$f_completed = 0; $f_cert = 0;
foreach ($cohort_users as $u) { $f_completed += $u['completed']; $f_cert += $u['certs']; }
$fq = db_rows($conn, "
    SELECT COUNT(DISTINCT qa.user_id) AS att, COUNT(DISTINCT CASE WHEN qa.passed = 1 THEN qa.user_id END) AS pas
    FROM quiz_attempts qa JOIN users u ON qa.user_id = u.id
    WHERE u.role = 'Student' AND u.created_at BETWEEN '$ds' AND '$de' AND qa.created_at BETWEEN '$ds' AND '$de'")[0] ?? ['att' => 0, 'pas' => 0];
$f_quiz_att  = (int)$fq['att'];
$f_quiz_pass = (int)$fq['pas'];

// Drop-offs (clamped: not every learner takes quizzes, so later steps can exceed earlier ones)
$drop = function ($a, $b) { return ($a > 0) ? max(0, round((($a - $b) / $a) * 100, 1)) : 0; };
$drop_1_2 = $drop($f_signup, $f_lesson);
$drop_2_3 = $drop($f_lesson, $f_quiz_att);
$drop_3_4 = $drop($f_quiz_att, $f_quiz_pass);
$drop_4_5 = $drop($f_quiz_pass, $f_completed);
$drop_5_6 = $drop($f_completed, $f_cert);
$wid = function ($v) use ($f_signup) { return ($f_signup > 0) ? min(100, round(($v / $f_signup) * 100)) : 0; };
$w_lesson = $wid($f_lesson); $w_quiz_att = $wid($f_quiz_att); $w_quiz_pass = $wid($f_quiz_pass); $w_comp = $wid($f_completed); $w_cert = $wid($f_cert);

/* =========================================================================
   9. RETENTION & COMMUNITY
   ========================================================================= */
// Re-engaged: first activity in the period came >= 30 days after their last activity before it (single scan)
$reengaged_users = get_count($conn, "
    SELECT COUNT(*) FROM (
        SELECT user_id FROM course_progress
        GROUP BY user_id
        HAVING SUM(completed_at BETWEEN '$ds' AND '$de') > 0
           AND MIN(CASE WHEN completed_at BETWEEN '$ds' AND '$de' THEN completed_at END)
               >= DATE_ADD(MAX(CASE WHEN completed_at < '$ds' THEN completed_at END), INTERVAL 30 DAY)
    ) re_users");
$stacking = get_count($conn, "SELECT COUNT(*) FROM (SELECT user_id FROM enrollments GROUP BY user_id HAVING COUNT(DISTINCT course_id) >= 2) stacked_users");
$risk_cut = date('Y-m-d H:i:s', strtotime('-14 days'));
$at_risk  = get_count($conn, "SELECT COUNT(id) FROM users WHERE role = 'Student' AND last_login IS NOT NULL AND last_login < '$risk_cut'");

/* =========================================================================
   CERTIFICATION & OUTCOMES
   ========================================================================= */
$cert_total_lifetime = $exec_total_certs;
$lifetime_cert_rate  = ($exec_total_students > 0) ? round(($cert_total_lifetime / $exec_total_students) * 100, 1) : 0;

$current_month_start    = date('Y-m-01 00:00:00');
$cert_last_month_start  = date('Y-m-01 00:00:00', strtotime('first day of last month'));
$cert_month      = get_count($conn, "SELECT COUNT(*) FROM certificates WHERE issued_at >= '$current_month_start'");
$cert_last_month = get_count($conn, "SELECT COUNT(*) FROM certificates WHERE issued_at >= '$cert_last_month_start' AND issued_at < '$current_month_start'");
$trend_cert_month = ($cert_last_month > 0) ? round((($cert_month - $cert_last_month) / $cert_last_month) * 100, 1) : 0;

$cert_period = $period_certs;

// Global completions in period: every (student, course) whose LAST lesson was completed inside the period
$global_completions_period = get_count($conn, "
    SELECT COUNT(*) FROM (
        SELECT cp.user_id, cp.course_id
        FROM course_progress cp
        JOIN (SELECT course_id, COUNT(id) AS total_lessons FROM lessons GROUP BY course_id) lc ON cp.course_id = lc.course_id
        WHERE cp.completed_at IS NOT NULL
        GROUP BY cp.user_id, cp.course_id, lc.total_lessons
        HAVING COUNT(DISTINCT cp.lesson_id) >= lc.total_lessons
           AND MAX(cp.completed_at) BETWEEN '$ds' AND '$de'
    ) global_comps");
// Certs issued ÷ platform-wide completions (same population on both sides; capped at 100)
$period_cert_rate = ($global_completions_period > 0) ? min(100, round(($cert_period / $global_completions_period) * 100, 1)) : 0;

$avg_cert_days_raw = db_val($conn, "
    SELECT AVG(TIMESTAMPDIFF(DAY, u.created_at, c.issued_at))
    FROM certificates c JOIN users u ON c.user_id = u.id
    WHERE c.issued_at BETWEEN '$ds' AND '$de'");
if ($avg_cert_days_raw === null) $time_to_cert_display = '--';
else { $d = (int)round(max(0, (float)$avg_cert_days_raw)); $time_to_cert_display = ($d === 0) ? '< 1 day' : $d . ' days'; }

$verify_reqs = get_count($conn, "SELECT COUNT(*) FROM certificate_verifications WHERE verified_at BETWEEN '$ds' AND '$de'");

$cert_sources = [];
foreach (db_rows($conn, "
    SELECT COALESCE(NULLIF(u.acquisition_source, ''), '" . LBL_DIRECT . "') AS source, COUNT(*) AS c
    FROM certificates cert JOIN users u ON cert.user_id = u.id
    WHERE cert.issued_at BETWEEN '$ds' AND '$de'
    GROUP BY source ORDER BY c DESC LIMIT 4") as $r) {
    $r['percent'] = ($cert_period > 0) ? round(($r['c'] / $cert_period) * 100) : 0;
    $cert_sources[] = $r;
}
$cert_courses = [];
foreach (db_rows($conn, "
    SELECT c.title, COUNT(*) AS c
    FROM certificates cert JOIN courses c ON cert.course_id = c.id
    WHERE cert.issued_at BETWEEN '$ds' AND '$de'
    GROUP BY c.id, c.title ORDER BY c DESC LIMIT 4") as $r) {
    $r['percent'] = ($cert_period > 0) ? round(($r['c'] / $cert_period) * 100) : 0;
    $cert_courses[] = $r;
}
$recent_certs = db_rows($conn, "
    SELECT cert.certificate_code, u.first_name, u.last_name, u.username, c.title, u.acquisition_source, u.acquisition_detail, cert.issued_at
    FROM certificates cert
    JOIN users u   ON cert.user_id = u.id
    JOIN courses c ON cert.course_id = c.id
    WHERE cert.issued_at BETWEEN '$ds' AND '$de'
    ORDER BY cert.issued_at DESC LIMIT 5");

/* =========================================================================
   10. INTELLIGENT INSIGHTS
   ========================================================================= */
$direct_names = [LBL_DIRECT, 'Direct / Unknown', 'General', ''];

// Card 1: top performing channel (activation) – from cohort, >= 3 students, excludes direct signups
$coh = [];
foreach ($cohort_users as $u) {
    if (in_array($u['source'], $direct_names, true)) continue;
    $nm = ($u['detail_raw'] !== '') ? $u['detail_raw'] : $u['source'];
    if (!isset($coh[$nm])) $coh[$nm] = ['n' => 0, 's' => 0];
    $coh[$nm]['n']++; $coh[$nm]['s'] += $u['started'];
}
$top_performer = ['name' => 'Not enough data', 'rate' => 0, 'valid' => false];
$best = null;
foreach ($coh as $nm => $x) {
    if ($x['n'] < 3) continue;
    $rate = $x['s'] / $x['n'] * 100;
    if ($best === null || $rate > $best['rate'] || ($rate == $best['rate'] && $x['n'] > $best['n'])) $best = ['name' => $nm, 'rate' => $rate, 'n' => $x['n']];
}
if ($best && $best['rate'] > 0) $top_performer = ['name' => $best['name'], 'rate' => round($best['rate'], 1), 'valid' => true];

// Card 2: needs attention (lowest completion, >= 3 enrolled, < 30%) – from ALL courses
$attention_course = ['name' => 'All stable', 'rate' => 0, 'valid' => false];
$lowest_comp = 101;
foreach ($all_courses as $cm) {
    if ($cm['enrolled'] >= 3 && $cm['completion_rate'] < $lowest_comp && $cm['completion_rate'] < 30) {
        $lowest_comp = $cm['completion_rate'];
        $attention_course = ['name' => $cm['title'], 'rate' => $cm['completion_rate'], 'valid' => true];
    }
}

// Card 3: most certificates by cohort
$top_cert_cohort = ['name' => 'No certs issued', 'count' => 0, 'valid' => false];
$tcc = db_rows($conn, "
    SELECT COALESCE(NULLIF(u.acquisition_detail, ''), u.acquisition_source) AS cohort_name, COUNT(c.id) AS cert_count
    FROM certificates c JOIN users u ON c.user_id = u.id
    WHERE c.issued_at BETWEEN '$ds' AND '$de'
      AND u.acquisition_source NOT IN ('', '" . LBL_DIRECT . "', 'Direct / Unknown', 'General')
    GROUP BY cohort_name ORDER BY cert_count DESC LIMIT 1")[0] ?? null;
if ($tcc && $tcc['cert_count'] > 0) $top_cert_cohort = ['name' => $tcc['cohort_name'], 'count' => (int)$tcc['cert_count'], 'valid' => true];

// Insight text array (all dynamic names are escaped)
$insights_data = [];
if ($top_performer['valid']) {
    $insights_data[] = ['icon' => 'trending-up', 'color' => 'green', 'title' => 'Top Performing Channel',
        'text' => "<strong>" . h($top_performer['name']) . "</strong> achieved a <strong>{$top_performer['rate']}%</strong> activation rate this period, making it your highest-converting acquisition channel."];
} else {
    $insights_data[] = ['icon' => 'analytics', 'color' => 'cyan', 'title' => 'Channel Performance',
        'text' => "Not enough cohort volume in this specific timeframe to determine a statistical top performer."];
}
if ($attention_course['valid']) {
    $insights_data[] = ['icon' => 'warning', 'color' => 'yellow', 'title' => 'Attention Needed',
        'text' => "<strong>" . h($attention_course['name']) . "</strong> has a critically low completion rate of <strong>{$attention_course['rate']}%</strong>. Consider reviewing the lesson difficulty or sending an engagement email."];
} else {
    $insights_data[] = ['icon' => 'checkmark-done', 'color' => 'green', 'title' => 'Healthy Course Engagement',
        'text' => "All active courses are currently maintaining healthy completion rates above your critical threshold."];
}
$target_students   = 3000;
$milestone_percent = ($target_students > 0) ? round(($exec_total_students / $target_students) * 100, 1) : 0;
$milestone_remaining = max(0, $target_students - $exec_total_students);
$insights_data[] = ['icon' => 'flag', 'color' => 'purple', 'title' => 'Growth Milestone',
    'text' => "You're at <strong>{$milestone_percent}%</strong> of your " . number_format($target_students) . " learner milestone (lifetime registrations). " . ($milestone_remaining > 0 ? "<strong>" . number_format($milestone_remaining) . "</strong> more students needed." : "Target smashed!")];

$ew = db_rows($conn, "
    SELECT COALESCE(NULLIF(u.acquisition_detail, ''), u.acquisition_source) AS cohort_name,
           COUNT(qa.id) AS attempts,
           (SUM(CASE WHEN qa.passed = 1 THEN 1 ELSE 0 END) / COUNT(qa.id) * 100) AS pass_rate
    FROM quiz_attempts qa JOIN users u ON qa.user_id = u.id
    WHERE qa.created_at BETWEEN '$ds' AND '$de'
      AND u.acquisition_source NOT IN ('', '" . LBL_DIRECT . "', 'Direct / Unknown', 'General')
    GROUP BY cohort_name HAVING attempts >= 3
    ORDER BY pass_rate DESC, attempts DESC LIMIT 1")[0] ?? null;
if ($ew && $ew['pass_rate'] > 0) {
    $insights_data[] = ['icon' => 'star', 'color' => 'blue', 'title' => 'Engagement Win',
        'text' => "The <strong>" . h($ew['cohort_name']) . "</strong> cohort has an outstanding quiz pass rate of <strong>" . round($ew['pass_rate'], 1) . "%</strong>. Consider replicating their onboarding or study approach."];
}

/* =========================================================================
   11. RECOMMENDED ACTIONS
   ========================================================================= */
$action_alerts = [];

$worst_action_course = null; $worst_comp_rate = 15;
foreach ($all_courses as $cm) {
    if ($cm['enrolled'] >= 5 && $cm['completion_rate'] < $worst_comp_rate) { $worst_comp_rate = $cm['completion_rate']; $worst_action_course = $cm; }
}
if ($worst_action_course) {
    $action_alerts[] = ['color' => 'red', 'icon' => 'warning-outline',
        'text' => "Review <strong>" . h($worst_action_course['title']) . "</strong> course — completion rate is critically low at <strong>{$worst_action_course['completion_rate']}%</strong>. Consider reviewing lesson difficulty or length."];
}

$bad_cohort = null;
foreach ($hub_data as $src => $data) {
    foreach ($data['children'] as $child_name => $c_data) {
        if ($child_name === LBL_BROWSE || $c_data['students'] < 5) continue;
        $c_act_rate  = ($c_data['started'] / $c_data['students']) * 100;
        $c_comp_rate = ($c_data['started'] > 0) ? ($c_data['completed'] / $c_data['started']) * 100 : 0;
        if ($c_act_rate >= 50 && $c_comp_rate < 10) { $bad_cohort = (string)$child_name; break 2; }
    }
}
if ($bad_cohort !== null) {
    $display_cohort = ($bad_cohort === '' || $bad_cohort === 'General') ? 'recent cohort' : $bad_cohort;
    $action_alerts[] = ['color' => 'orange', 'icon' => 'people-circle-outline',
        'text' => "Follow up with <strong>" . h($display_cohort) . "</strong> users — strong initial start (high activation), but heavy drop-off before completion."];
}
if ($quiz_att_rate > 0 && $quiz_att_rate < 30) {
    $action_alerts[] = ['color' => 'yellow', 'icon' => 'help-circle-outline',
        'text' => "Low quiz attempt rate (<strong>{$quiz_att_rate}%</strong>) — consider improving quiz placement or adding email reminders."];
}
if ($top_performer['valid'] && $top_performer['rate'] >= 75) {
    $action_alerts[] = ['color' => 'teal', 'icon' => 'rocket-outline',
        'text' => "<strong>" . h($top_performer['name']) . "</strong> channel shows exceptionally high activation (<strong>{$top_performer['rate']}%</strong>) — consider reallocating budget or marketing effort to scale this channel."];
}
$alert_styles = [
    'red'    => ['bg-red-900/10',    'border-red-500/20',    'bg-red-500/20',    'text-red-400'],
    'orange' => ['bg-orange-900/10', 'border-orange-500/20', 'bg-orange-500/20', 'text-orange-400'],
    'yellow' => ['bg-yellow-900/10', 'border-yellow-500/20', 'bg-yellow-500/20', 'text-yellow-400'],
    'teal'   => ['bg-teal-900/10',   'border-teal-500/20',   'bg-teal-500/20',   'text-teal-400'],
];
$ins_styles = [
    'green'  => ['bg-green-500',  'text-green-400',  'hover:bg-green-500/5'],
    'yellow' => ['bg-yellow-500', 'text-yellow-400', 'hover:bg-yellow-500/5'],
    'purple' => ['bg-purple-500', 'text-purple-400', 'hover:bg-purple-500/5'],
    'blue'   => ['bg-blue-500',   'text-blue-400',   'hover:bg-blue-500/5'],
    'cyan'   => ['bg-cyan-500',   'text-cyan-400',   'hover:bg-cyan-500/5'],
];

/* =========================================================================
   12. PATH JOURNEYS
   ========================================================================= */
$path_journeys = fetch_path_journeys($conn, $ds, $de);

$pj_most_popular = $path_journeys[0] ?? null;
if ($pj_most_popular && $pj_most_popular['enrolled'] == 0) $pj_most_popular = null;
$pj_highest_comp = null; $pj_fastest = null; $max_c = -1; $min_v = 999999;
foreach ($path_journeys as $pj) {
    if ($pj['enrolled'] >= 5 && $pj['completion_rate'] > $max_c) { $max_c = $pj['completion_rate']; $pj_highest_comp = $pj; }
    if ($pj['graduates'] >= 3 && $pj['velocity_days'] > 0 && $pj['velocity_days'] < $min_v) { $min_v = $pj['velocity_days']; $pj_fastest = $pj; }
}

$path_alerts = [];
foreach ($path_journeys as $pj) {
    if ($pj['enrolled'] >= 5) {
        if ($pj['completion_rate'] < 15) {
            $path_alerts[] = ['type' => 'critical',
                'text' => "<strong>" . h($pj['title']) . "</strong> has a critically low completion rate ({$pj['completion_rate']}%). Consider launching a win-back email campaign."];
        }
        foreach ($pj['stages'] as $st) {
            if ($st['drop_rate_step'] >= 25) {
                $path_alerts[] = ['type' => 'warning',
                    'text' => "Bottleneck detected in <strong>" . h($pj['title']) . "</strong> at stage: <em>" . h($st['title']) . "</em> (-{$st['drop_rate_step']}% drop). Review the difficulty of this course."];
            }
        }
    }
}
foreach ($all_courses as $cm) {
    if ($cm['review_count'] >= 3 && $cm['avg_rating_display'] > 0 && $cm['avg_rating_display'] <= 3.5) {
        $path_alerts[] = ['type' => 'warning',
            'text' => "Course <strong>" . h($cm['title']) . "</strong> has a low average rating (⭐ {$cm['avg_rating_display']}). Check the expanded feedback dashboard to see student suggestions."];
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Analytics Dashboard - <?php echo h($site_name); ?></title>
    <link href="<?php echo h($favicon); ?>" rel="icon">

    <!-- Faster third-party connections -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://unpkg.com" crossorigin>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        body { background-color: #0f1115; color: #e5e7eb; font-family: 'Inter', sans-serif; }

        .sidebar { background-color: #0f1115; border-right: 1px solid #1f2937; width: 260px; height: 100vh; position: fixed; top: 0; left: 0; padding: 20px; z-index: 50; overflow-y: auto; }
        .sidebar-link { display: flex; align-items: center; padding: 12px 15px; color: #9ca3af; border-radius: 8px; transition: 0.2s; margin-bottom: 5px; font-size: 0.9rem; font-weight: 500; }
        .sidebar-link:hover, .sidebar-link.active { background-color: #111827; color: #2dd4bf; }
        .sidebar-link ion-icon { font-size: 1.25rem; margin-right: 12px; }

        .main-content { margin-left: 260px; padding: 30px; min-height: 100vh; }
        html { scroll-behavior: smooth; }
        section[id], div[id].scroll-target { scroll-margin-top: 90px; }

        .kpi-card { background-color: #111318; border: 1px solid #1f2937; border-radius: 12px; padding: 20px; position: relative; overflow: hidden; transition: border-color 0.2s; }
        .kpi-card:hover { border-color: #374151; }

        .text-muted { color: #9ca3af; }
        .text-highlight { color: #fff; }
        .chart-container { background-color: #111318; border: 1px solid #1f2937; border-radius: 12px; padding: 20px; margin-top: 24px; min-height: 300px; }

        .hub-table th { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: #9ca3af; font-weight: 600; padding: 16px; border-bottom: 1px solid #1f2937; background: #111318; }
        .hub-table td { padding: 16px; border-bottom: 1px solid #1f2937; vertical-align: middle; color: #d1d5db; font-size: 0.875rem; }
        .hub-table tr:last-child td { border-bottom: none; }
        .hub-table tr:hover { background-color: #16181d; }

        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-track { background: #0f1115; }
        ::-webkit-scrollbar-thumb { background: #374151; border-radius: 4px; }

        @media(max-width: 1024px) {
            .sidebar { display: none; }
            .main-content { margin-left: 0; padding: 18px; }
            .sticky-filter-bar { margin-left: -18px !important; margin-right: -18px !important; padding-left: 18px !important; padding-right: 18px !important; }
        }

        @media print {
            @page { size: landscape; margin: 0.5cm; }
            body { background-color: white !important; color: black !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .sidebar, .main-header-actions { display: none !important; }
            .main-content { margin-left: 0 !important; padding: 0 !important; }
            .kpi-card, .chart-container, .bg-\[\#111318\] { background-color: white !important; border: 1px solid #ddd !important; color: black !important; box-shadow: none !important; }
            .text-white { color: black !important; }
            .text-muted { color: #666 !important; }
            .grid { display: block; }
            .kpi-card { display: inline-block; width: 30%; margin: 1%; vertical-align: top; }
            .chart-container { page-break-inside: avoid; margin-bottom: 20px; }
        }

        /* Smart Sticky Header */
        .sticky-filter-bar { position: sticky; top: 0; z-index: 100; margin-top: -30px; padding: 15px 30px; margin-left: -30px; margin-right: -30px; transition: all 0.3s ease; border-bottom: 1px solid transparent; }
        .sticky-filter-bar.scrolled { background: rgba(15, 17, 21, 0.85); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px); border-bottom: 1px solid rgba(255, 255, 255, 0.1); box-shadow: 0 10px 30px -10px rgba(0, 0, 0, 0.5); padding-top: 10px; padding-bottom: 10px; }
        #customDateRange { z-index: 110; }
        ion-icon { display: inline-block; }
    </style>
</head>
<body>

    <!-- 1. SIDEBAR -->
    <div class="sidebar">
        <div class="flex items-center gap-3 px-2 mb-10">
            <img src="<?php echo h($site_logo); ?>" class="w-8 h-8 object-contain" alt="" loading="lazy">
            <div>
                <h1 class="font-bold text-white text-sm leading-tight"><?php echo h($site_name); ?></h1>
                <p class="text-[10px] text-teal-400 font-mono tracking-wide uppercase">Admin Hub</p>
            </div>
        </div>

        <nav>
            <div class="text-[10px] font-bold text-gray-600 uppercase mb-3 px-3 tracking-widest">Analytics</div>
            <a href="#overview" class="sidebar-link active" onclick="setActive(this)"><ion-icon name="grid-outline"></ion-icon> Overview</a>
            <a href="#acquisition" class="sidebar-link" onclick="setActive(this)"><ion-icon name="people-outline"></ion-icon> Acquisition</a>
            <a href="#goals-intelligence" class="sidebar-link" onclick="setActive(this)"><ion-icon name="git-network-outline"></ion-icon> Goals &amp; Interests</a>
            <a href="#referral-hub" class="sidebar-link" onclick="setActive(this)"><ion-icon name="share-social-outline"></ion-icon> Referral Hub</a>
            <a href="#courses" class="sidebar-link" onclick="setActive(this)"><ion-icon name="book-outline"></ion-icon> Course Perf.</a>
            <a href="#engagement" class="sidebar-link" onclick="setActive(this)"><ion-icon name="pulse-outline"></ion-icon> Engagement</a>
            <a href="#certifications" class="sidebar-link" onclick="setActive(this)"><ion-icon name="ribbon-outline"></ion-icon> Certifications</a>
            <a href="#path-journeys" class="sidebar-link" onclick="setActive(this)"><ion-icon name="git-merge-outline"></ion-icon> Path Journeys</a>
            <a href="#insights" class="sidebar-link" onclick="setActive(this)"><ion-icon name="flash-outline"></ion-icon> Insights</a>

            <div class="mt-8 text-[10px] font-bold text-gray-600 uppercase mb-3 px-3 tracking-widest">Platform</div>
            <a href="dashboard.php" class="sidebar-link"><ion-icon name="home-outline"></ion-icon> Main Dashboard</a>
            <a href="courses.php" class="sidebar-link"><ion-icon name="book-outline"></ion-icon> Courses</a>
            <a href="students.php" class="sidebar-link"><ion-icon name="people-circle-outline"></ion-icon> Users</a>
            <a href="setting.php" class="sidebar-link"><ion-icon name="settings-outline"></ion-icon> Settings</a>
        </nav>
    </div>

    <!-- 2. MAIN CONTENT -->
    <div class="main-content">

        <!-- SMART STICKY HEADER -->
        <div class="sticky-filter-bar" id="topFilterBar">
            <div class="flex justify-between items-center">
                <div>
                    <h2 class="text-xl md:text-2xl font-bold text-white">Analytics Dashboard</h2>
                    <div class="flex items-center gap-2 mt-0.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-green-500 animate-pulse"></span>
                        <p class="text-[10px] md:text-xs text-muted">Live Data • <?php echo date("l, j F"); ?> • <span class="text-teal-400"><?php echo h($period_label); ?></span></p>
                    </div>
                </div>

                <div class="flex gap-2 md:gap-3 main-header-actions">
                    <form method="GET" id="filterForm" class="flex items-center gap-2 header-filters relative">
                        <input type="hidden" name="c_sort" value="<?php echo h($c_sort); ?>">
                        <input type="hidden" name="hub_sort" value="<?php echo h($hub_sort); ?>">
                        <?php if ($c_q_raw !== ''): ?><input type="hidden" name="c_q" value="<?php echo h($c_q_raw); ?>"><?php endif; ?>

                        <!-- CUSTOM DATE RANGE PILL -->
                        <div id="customDateRange" class="<?php echo ($filter == 'custom') ? 'flex' : 'hidden'; ?> items-center gap-2 bg-[#111318] border border-[#1f2937] p-1.5 rounded-xl absolute top-14 right-0 z-50 shadow-2xl">
                            <input type="date" name="start" value="<?php echo h($start_date); ?>" max="<?php echo date('Y-m-d'); ?>" class="bg-[#0f1115] text-white text-[10px] border border-gray-700 rounded-md px-2 py-1 outline-none">
                            <span class="text-gray-500 text-xs">to</span>
                            <input type="date" name="end" value="<?php echo h($end_date); ?>" max="<?php echo date('Y-m-d'); ?>" class="bg-[#0f1115] text-white text-[10px] border border-gray-700 rounded-md px-2 py-1 outline-none">
                            <button type="submit" class="bg-teal-600 hover:bg-teal-500 text-white text-[10px] px-3 py-1 rounded-md font-bold transition">Apply</button>
                        </div>

                        <div class="relative">
                            <select name="filter" id="filterSelect" onchange="handleFilterChange(this)" class="bg-[#111318] border border-[#1f2937] text-white text-xs md:text-sm rounded-lg pl-3 pr-8 py-2 md:py-2.5 focus:border-teal-500 appearance-none cursor-pointer shadow-sm">
                                <option value="7" <?php if ($filter == '7') echo 'selected'; ?>>Last 7 Days</option>
                                <option value="30" <?php if ($filter == '30') echo 'selected'; ?>>Last 30 Days</option>
                                <option value="90" <?php if ($filter == '90') echo 'selected'; ?>>Last 3 Months</option>
                                <option value="year" <?php if ($filter == 'year') echo 'selected'; ?>>Last 1 Year</option>
                                <option value="custom" <?php if ($filter == 'custom') echo 'selected'; ?>>Custom Range...</option>
                            </select>
                            <ion-icon name="calendar-outline" class="absolute right-2.5 top-2.5 md:top-3 text-gray-400 pointer-events-none"></ion-icon>
                        </div>

                        <button type="button" onclick="window.print()" class="bg-[#111318] border border-[#1f2937] text-gray-400 p-2 md:p-2.5 rounded-lg hover:text-white transition" title="Print / Save PDF">
                            <ion-icon name="print-outline" class="text-lg"></ion-icon>
                        </button>

                        <a href="<?php echo h(qs(['export' => 'csv'])); ?>" class="bg-teal-500 text-black px-4 py-2 md:py-2.5 rounded-lg text-xs md:text-sm font-bold hover:bg-teal-400 flex items-center gap-2 shadow-lg transition">
                            <ion-icon name="download-outline"></ion-icon> <span class="hidden sm:inline">Export</span>
                        </a>
                    </form>
                </div>
            </div>
        </div>

        <!-- SECTION 1: EXECUTIVE OVERVIEW -->
        <div id="overview" class="pt-4 mb-8">
            <div class="flex justify-between items-end mb-6">
                <div>
                    <h3 class="text-2xl font-bold text-white tracking-wide">Executive Summary</h3>
                    <p class="text-sm text-gray-400 mt-1">High-level platform metrics independent of date filters.</p>
                </div>
            </div>

            <h4 class="text-xs font-bold text-gray-500 uppercase tracking-widest mb-4 border-b border-[#1f2937] pb-2">Platform Scale (Lifetime)</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-10">
                <div class="kpi-card group hover:border-teal-500/50 transition duration-300">
                    <div class="flex justify-between items-start mb-3">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-teal-400"><ion-icon name="people" class="text-xl"></ion-icon></div>
                        <span class="text-[10px] font-bold text-gray-500 uppercase tracking-widest bg-gray-800/50 px-2 py-1 rounded">All Time</span>
                    </div>
                    <div class="text-4xl font-extrabold text-white mb-1"><?php echo number_format($exec_total_students); ?></div>
                    <div class="text-sm font-medium text-gray-400">Total Registered Students</div>
                </div>
                <div class="kpi-card group hover:border-blue-500/50 transition duration-300">
                    <div class="flex justify-between items-start mb-3">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-blue-400"><ion-icon name="library" class="text-xl"></ion-icon></div>
                        <span class="text-[10px] font-bold text-gray-500 uppercase tracking-widest bg-gray-800/50 px-2 py-1 rounded">All Time</span>
                    </div>
                    <div class="text-4xl font-extrabold text-white mb-1"><?php echo number_format($exec_total_courses); ?></div>
                    <div class="text-sm font-medium text-gray-400">Total Courses</div>
                </div>
                <div class="kpi-card group hover:border-yellow-500/50 transition duration-300">
                    <div class="flex justify-between items-start mb-3">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-yellow-400"><ion-icon name="ribbon" class="text-xl"></ion-icon></div>
                        <span class="text-[10px] font-bold text-gray-500 uppercase tracking-widest bg-gray-800/50 px-2 py-1 rounded">All Time</span>
                    </div>
                    <div class="text-4xl font-extrabold text-white mb-1"><?php echo number_format($exec_total_certs); ?></div>
                    <div class="text-sm font-medium text-gray-400">Certificates Issued (Lifetime)</div>
                </div>
            </div>

            <h4 class="text-xs font-bold text-gray-500 uppercase tracking-widest mb-4 border-b border-[#1f2937] pb-2">Platform Health (Rolling Windows)</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div class="kpi-card group hover:border-orange-500/50 transition duration-300">
                    <div class="flex justify-between items-start mb-3">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-orange-400"><ion-icon name="pulse" class="text-xl"></ion-icon></div>
                        <span class="text-[10px] font-bold px-2 py-1 rounded flex items-center gap-1 <?php echo ($trend_active_7 >= 0) ? 'text-green-400 bg-green-500/10' : 'text-red-400 bg-red-500/10'; ?>">
                            <ion-icon name="<?php echo ($trend_active_7 >= 0) ? 'trending-up' : 'trending-down'; ?>"></ion-icon> <?php echo abs($trend_active_7); ?>%
                        </span>
                    </div>
                    <div class="text-3xl font-extrabold text-white mb-1"><?php echo number_format($exec_active_7); ?></div>
                    <div class="text-sm font-medium text-white">Active Students</div>
                    <div class="text-[10px] text-gray-500 mt-1 uppercase tracking-wide">Activity in Last 7 Days</div>
                </div>

                <div class="kpi-card group hover:border-teal-500/50 transition duration-300">
                    <div class="flex justify-between items-start mb-3">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-teal-400"><ion-icon name="person-add" class="text-xl"></ion-icon></div>
                        <span class="text-[10px] font-bold px-2 py-1 rounded flex items-center gap-1 <?php echo ($trend_new_30 >= 0) ? 'text-green-400 bg-green-500/10' : 'text-red-400 bg-red-500/10'; ?>">
                            <ion-icon name="<?php echo ($trend_new_30 >= 0) ? 'trending-up' : 'trending-down'; ?>"></ion-icon> <?php echo abs($trend_new_30); ?>%
                        </span>
                    </div>
                    <div class="text-3xl font-extrabold text-white mb-1"><?php echo number_format($exec_new_30); ?></div>
                    <div class="text-sm font-medium text-white">New Signups</div>
                    <div class="text-[10px] text-gray-500 mt-1 uppercase tracking-wide">Last 30 Days</div>
                </div>

                <div class="kpi-card group hover:border-green-500/50 transition duration-300">
                    <div class="flex justify-between items-start mb-3">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-green-400"><ion-icon name="checkmark-done-circle" class="text-xl"></ion-icon></div>
                    </div>
                    <div class="text-3xl font-extrabold text-white mb-1"><?php echo $exec_comp_rate; ?>%</div>
                    <div class="text-sm font-medium text-white">Course Completion Rate</div>
                    <div class="text-[10px] text-gray-500 mt-1 uppercase tracking-wide">Last 30 Days (Certs ÷ Active Users)</div>
                </div>
            </div>
        </div>

        <!-- SECTION 2: TIME-SERIES CHARTS -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
            <div class="bg-[#111318] border border-[#1f2937] rounded-xl p-6">
                <div class="flex items-center gap-3 mb-6">
                    <div class="p-2 bg-gray-800 rounded-lg text-teal-400"><ion-icon name="trending-up" class="text-xl"></ion-icon></div>
                    <div>
                        <h4 class="text-base font-bold text-white">Growth Trends</h4>
                        <p class="text-xs text-gray-500">New students vs active users over time (grouped by <?php echo $t_group_mode; ?>).</p>
                    </div>
                </div>
                <div class="grid grid-cols-3 gap-4 mb-8">
                    <div class="bg-[#0f1115] p-3 rounded-lg border border-[#1f2937]">
                        <div class="flex items-center gap-2 text-[10px] font-bold text-teal-400 uppercase mb-1"><span class="w-1.5 h-1.5 rounded-full bg-teal-400"></span> New Students</div>
                        <div class="text-xl font-black text-white"><?php echo number_format(array_sum($timeline_new_students)); ?></div>
                    </div>
                    <div class="bg-[#0f1115] p-3 rounded-lg border border-[#1f2937]">
                        <div class="flex items-center gap-2 text-[10px] font-bold text-blue-400 uppercase mb-1"><span class="w-1.5 h-1.5 rounded-full bg-blue-400"></span> Active Users</div>
                        <div class="text-xl font-black text-white"><?php echo number_format($active_users_period); ?></div>
                    </div>
                    <div class="bg-[#0f1115] p-3 rounded-lg border border-[#1f2937]">
                        <div class="flex items-center gap-2 text-[10px] font-bold text-purple-400 uppercase mb-1"><span class="w-1.5 h-1.5 rounded-full bg-purple-400"></span> Lessons Done</div>
                        <div class="text-xl font-black text-white"><?php echo number_format(array_sum($timeline_completions)); ?></div>
                    </div>
                </div>
                <div class="relative w-full h-[280px]"><canvas id="growthChart"></canvas></div>
            </div>

            <div class="bg-[#111318] border border-[#1f2937] rounded-xl p-6">
                <div class="flex items-center gap-3 mb-6">
                    <div class="p-2 bg-gray-800 rounded-lg text-yellow-400"><ion-icon name="school" class="text-xl"></ion-icon></div>
                    <div>
                        <h4 class="text-base font-bold text-white">Lesson Completions</h4>
                        <p class="text-xs text-gray-500">Total of lessons completed per <?php echo $t_group_mode; ?>.</p>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-4 mb-8">
                    <div class="bg-[#0f1115] p-3 rounded-lg border border-[#1f2937]">
                        <div class="text-[10px] font-bold text-gray-500 uppercase mb-1">Total Completions</div>
                        <div class="text-xl font-black text-yellow-400"><?php echo number_format(array_sum($timeline_completions)); ?></div>
                    </div>
                    <div class="bg-[#0f1115] p-3 rounded-lg border border-[#1f2937]">
                        <div class="text-[10px] font-bold text-gray-500 uppercase mb-1">Average Per Day</div>
                        <div class="text-xl font-black text-white"><?php echo round(array_sum($timeline_completions) / max(1, $days_count), 2); ?></div>
                    </div>
                </div>
                <div class="relative w-full h-[280px]"><canvas id="completionChart"></canvas></div>
            </div>
        </div>

        <!-- SECTION: ACQUISITION ANALYTICS -->
        <div id="acquisition" class="mt-8 pt-4">
            <div class="flex justify-between items-end mb-6">
                <div>
                    <h3 class="text-xl font-bold text-white tracking-wide">Student Acquisition Analytics</h3>
                    <p class="text-sm text-gray-400 mt-1">Track where students are coming from based on: <strong class="text-teal-400"><?php echo h($period_label); ?></strong>.</p>
                </div>
            </div>

            <div class="bg-[#111318] border border-[#1f2937] rounded-xl p-6 lg:p-8 mb-6">
                <h4 class="text-base font-bold text-white mb-8">Student Acquisition Sources</h4>
                <div class="grid grid-cols-1 xl:grid-cols-5 gap-8 items-center">
                    <div class="xl:col-span-2 relative h-[300px] w-full flex items-center justify-center">
                        <canvas id="sourceChart"></canvas>
                    </div>

                    <div class="xl:col-span-3 space-y-2">
                        <?php if (!empty($acq_rows)): foreach ($acq_rows as $ar): ?>
                        <div class="flex items-center justify-between py-3 border-b border-[#1f2937] last:border-0 hover:bg-[#16181d] px-2 rounded transition">
                            <div class="flex items-center gap-3 w-5/12">
                                <span class="w-2.5 h-2.5 rounded-full <?php echo $ar['bg']; ?>"></span>
                                <span class="text-sm text-gray-200 font-medium truncate"><?php echo h($ar['name']); ?></span>
                            </div>
                            <div class="text-sm font-bold text-white w-2/12 text-right"><?php echo number_format($ar['count']); ?></div>
                            <div class="text-sm font-bold text-white w-2/12 text-right"><?php echo $ar['pct_total']; ?>%</div>
                            <div class="w-3/12 text-right">
                                <div class="inline-flex flex-col items-end">
                                    <span class="text-xs font-bold text-teal-400"><?php echo $ar['pct_active']; ?>%</span>
                                    <span class="text-[10px] text-teal-500/70 font-medium uppercase tracking-wide">active</span>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; else: ?>
                            <div class="text-center text-gray-500 text-sm py-10">No data found for this period.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <h4 class="text-xs font-bold text-gray-500 uppercase mt-8 mb-4 tracking-wider">Acquisition Performance (<?php echo h($period_label); ?>)</h4>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-teal-500/30 transition">
                    <div class="flex justify-between items-start mb-4">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-teal-400"><ion-icon name="person-add-outline" class="text-xl"></ion-icon></div>
                    </div>
                    <div class="text-3xl font-bold text-white mb-1"><?php echo number_format($acq_total); ?></div>
                    <div class="text-sm text-gray-300 font-medium">New Users (Selected Period)</div>
                    <div class="text-[10px] text-gray-500 mt-1 uppercase tracking-wide">Total signups in timeframe</div>
                </div>

                <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-blue-500/30 transition">
                    <div class="flex justify-between items-start mb-4">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-blue-400"><ion-icon name="play-circle-outline" class="text-xl"></ion-icon></div>
                    </div>
                    <div class="text-3xl font-bold text-white mb-1"><?php echo number_format($acq_period_active); ?></div>
                    <div class="text-sm text-gray-300 font-medium">Activated Users</div>
                    <div class="text-[10px] text-gray-500 mt-1 uppercase tracking-wide">Started at least 1 lesson</div>
                </div>

                <div class="bg-gradient-to-b from-[#111318] to-[#1f2937]/50 border border-[#1f2937] p-5 rounded-xl hover:border-purple-500/30 transition relative overflow-hidden">
                    <ion-icon name="flash" class="absolute -right-4 -bottom-4 text-7xl text-purple-500 opacity-5"></ion-icon>
                    <div class="flex justify-between items-start mb-4 relative z-10">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-purple-400"><ion-icon name="flash-outline" class="text-xl"></ion-icon></div>
                    </div>
                    <div class="text-3xl font-bold text-white mb-1 relative z-10"><?php echo $acq_activation_rate; ?>%</div>
                    <div class="text-sm text-gray-300 font-medium relative z-10">Activation Rate</div>
                    <div class="text-[10px] text-purple-400/80 font-bold mt-1 uppercase tracking-wide relative z-10">Signups → Learners</div>
                </div>

                <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-yellow-500/30 transition">
                    <div class="flex justify-between items-start mb-4">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-yellow-400"><ion-icon name="trophy-outline" class="text-xl"></ion-icon></div>
                        <span class="bg-green-500/10 text-green-400 text-[10px] font-bold px-2 py-1 rounded uppercase tracking-wide"><?php echo $best_perf_rate; ?>% Rate</span>
                    </div>
                    <div class="text-2xl font-bold text-white mb-1 truncate" title="<?php echo h($best_perf_channel); ?>"><?php echo h($best_perf_channel); ?></div>
                    <div class="text-sm text-gray-300 font-medium">Best Performing Channel</div>
                    <div class="text-[10px] text-gray-500 mt-1 uppercase tracking-wide">Highest activation conversion</div>
                </div>
            </div>
        </div>

        <!-- SECTION: GOALS & INTERESTS INTELLIGENCE -->
        <div id="goals-intelligence" class="mt-12 pt-4">
            <div class="flex justify-between items-end mb-6">
                <div>
                    <h3 class="text-xl font-bold text-white tracking-wide flex items-center gap-2">
                        <ion-icon name="git-network-outline" class="text-teal-400"></ion-icon> Goals &amp; Interests Intelligence
                    </h3>
                    <p class="text-sm text-gray-400 mt-1">Understand what students came to achieve and which specializations have the highest drop-off for: <strong class="text-teal-400"><?php echo h($period_label); ?></strong>.</p>
                </div>
                <a href="onboarding-manager.php" class="bg-[#111318] border border-[#1f2937] text-gray-300 text-xs font-bold px-3 py-2 rounded-lg hover:text-white transition flex items-center gap-1.5 shadow-sm">
                    <ion-icon name="options-outline"></ion-icon> Manage Rules
                </a>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
                <!-- LEFT: GOALS -->
                <div class="lg:col-span-5 bg-[#111318] border border-[#1f2937] rounded-xl p-6 flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between mb-6">
                            <h4 class="text-sm font-bold text-white uppercase tracking-wider flex items-center gap-2"><ion-icon name="flag-outline" class="text-blue-400"></ion-icon> Top Student Goals</h4>
                            <span class="text-[10px] font-black uppercase tracking-widest text-gray-400 bg-[#16181d] px-2.5 py-1 rounded-md border border-[#1f2937]"><?php echo number_format($total_goal_students); ?> responses</span>
                        </div>
                        <div class="space-y-5">
                            <?php if (!empty($goal_analytics)): foreach ($goal_analytics as $ga):
                                $pct = ($total_goal_students > 0) ? round(($ga['total_students'] / $total_goal_students) * 100, 1) : 0; ?>
                            <div>
                                <div class="flex justify-between items-center text-xs mb-1.5">
                                    <span class="font-semibold text-gray-200 truncate pr-3" title="<?php echo h($ga['goal']); ?>"><?php echo h($ga['goal']); ?></span>
                                    <div class="flex items-center gap-2 flex-shrink-0">
                                        <span class="font-black text-white"><?php echo number_format($ga['total_students']); ?></span>
                                        <span class="text-[10px] text-gray-500 font-bold w-10 text-right"><?php echo $pct; ?>%</span>
                                    </div>
                                </div>
                                <div class="w-full bg-[#16181d] h-2 rounded-full overflow-hidden border border-[#1f2937]">
                                    <div class="bg-gradient-to-r from-blue-500 to-teal-400 h-full rounded-full transition-all duration-500" style="width: <?php echo $pct; ?>%"></div>
                                </div>
                            </div>
                            <?php endforeach; else: ?>
                                <div class="py-12 text-center text-gray-500 text-xs italic">No goal responses recorded in this timeframe.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="mt-8 pt-4 border-t border-[#1f2937] flex items-center justify-between text-[11px] text-gray-500">
                        <span>Insight: Data from Onboarding Step 1</span>
                        <span class="text-teal-400 font-bold">100% Normalized</span>
                    </div>
                </div>

                <!-- RIGHT: INTERESTS -->
                <div class="lg:col-span-7 bg-[#111318] border border-[#1f2937] rounded-xl overflow-hidden flex flex-col">
                    <div class="p-6 border-b border-[#1f2937] flex items-center justify-between bg-[#111318]">
                        <div>
                            <h4 class="text-sm font-bold text-white uppercase tracking-wider flex items-center gap-2"><ion-icon name="analytics-outline" class="text-purple-400"></ion-icon> Specialization Drop-Off &amp; Activation</h4>
                            <p class="text-[11px] text-gray-400 mt-1">Comparing initial interest to actual course starts.</p>
                        </div>
                        <div class="flex items-center gap-2 text-[10px] uppercase font-bold text-gray-500"><span class="w-2 h-2 rounded-full bg-red-400"></span> High Drop-off (&gt;60%)</div>
                    </div>
                    <div class="overflow-x-auto flex-1">
                        <table class="w-full text-left text-xs">
                            <thead>
                                <tr class="bg-[#16181d] border-b border-[#1f2937] text-gray-400 text-[10px] font-black uppercase tracking-wider">
                                    <th class="p-4">Interest Area</th>
                                    <th class="p-4 text-center">Students</th>
                                    <th class="p-4 text-center">Started</th>
                                    <th class="p-4 text-center">Activation %</th>
                                    <th class="p-4 text-right">Drop-off %</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#1f2937]">
                                <?php if (!empty($interest_analytics)): foreach ($interest_analytics as $ia):
                                    $is_high_dropoff = ($ia['dropoff_rate'] >= 60);
                                    $drop_color = $is_high_dropoff ? 'text-red-400 font-black' : 'text-gray-400';
                                    $act_color  = rate_cls($ia['activation_rate'], 60, 30); ?>
                                <tr class="hover:bg-[#16181d] transition">
                                    <td class="p-4">
                                        <div class="font-bold text-gray-200"><?php echo h($ia['interest']); ?></div>
                                        <div class="text-[10px] text-gray-500 truncate mt-0.5" title="<?php echo h($ia['user_goal']); ?>"><?php echo h($ia['user_goal']); ?></div>
                                    </td>
                                    <td class="p-4 text-center font-bold text-white"><?php echo number_format($ia['total_students']); ?></td>
                                    <td class="p-4 text-center font-bold text-teal-400"><?php echo number_format($ia['started_students']); ?></td>
                                    <td class="p-4 text-center font-bold <?php echo $act_color; ?>"><?php echo $ia['activation_rate']; ?>%</td>
                                    <td class="p-4 text-right <?php echo $drop_color; ?>">
                                        <div class="inline-flex items-center gap-1">
                                            <?php if ($is_high_dropoff): ?><ion-icon name="alert-circle" class="text-red-400 text-sm"></ion-icon><?php endif; ?>
                                            <span><?php echo $ia['dropoff_rate']; ?>%</span>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; else: ?>
                                <tr><td colspan="5" class="p-12 text-center text-gray-500 italic text-xs">No interest activity recorded in this period.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="p-4 bg-[#0f1115] border-t border-[#1f2937] text-[11px] text-gray-500 flex justify-between items-center">
                        <span>Drop-off = Students who chose an interest but never began a lesson</span>
                        <span class="text-purple-400 font-bold">Top 10 Ranked</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- SECTION: REFERRAL & ACQUISITION PERFORMANCE HUB -->
        <div id="referral-hub" class="mt-12 pt-4">
            <div class="flex flex-col md:flex-row justify-between md:items-end mb-6 gap-4">
                <div>
                    <h3 class="text-xl font-bold text-white tracking-wide">Referral &amp; Acquisition Performance Hub</h3>
                    <p class="text-sm text-gray-400 mt-1">Click rows to expand. Tracking cohort lifecycle from: <strong class="text-teal-400"><?php echo h($period_label); ?></strong>.</p>
                </div>
                <div class="flex gap-2">
                    <!-- Sort dropdown (pure JS – the old one relied on UIkit CSS that was never loaded) -->
                    <div class="relative">
                        <button type="button" onclick="toggleSortMenu(event)" class="bg-[#111318] border border-[#1f2937] text-gray-300 text-xs font-bold px-4 py-2.5 rounded-lg hover:text-white transition flex items-center gap-2 cursor-pointer">
                            Sort: <?php echo h(ucfirst($hub_sort)); ?> <ion-icon name="chevron-down-outline"></ion-icon>
                        </button>
                        <div id="hubSortMenu" class="hidden absolute right-0 mt-2 bg-[#111318] border border-[#1f2937] rounded-lg p-2 w-48 shadow-2xl z-50">
                            <div class="text-[10px] font-bold text-gray-600 uppercase px-3 py-1 tracking-widest border-b border-[#1f2937] mb-1">Select Metric</div>
                            <?php foreach (['students' => ['Students', 'people-outline'], 'started' => ['Started', 'play-outline'], 'completed' => ['Completed', 'checkmark-done-outline'], 'certificates' => ['Certificates', 'ribbon-outline']] as $k => $meta): ?>
                            <a href="<?php echo h(qs(['hub_sort' => $k])); ?>#referral-hub"
                               class="flex items-center justify-between px-3 py-2 rounded transition text-sm <?php echo ($hub_sort == $k) ? 'text-teal-400 bg-[#1f2937]' : 'text-gray-400 hover:text-white hover:bg-[#1f2937]'; ?>">
                                <?php echo $meta[0]; ?> <ion-icon name="<?php echo $meta[1]; ?>"></ion-icon>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <a href="<?php echo h(qs(['export' => 'csv'])); ?>" class="bg-[#111318] border border-[#1f2937] text-gray-300 text-xs font-bold px-3 py-2 rounded-lg hover:text-white transition flex items-center gap-2">
                        <ion-icon name="download-outline"></ion-icon> Export
                    </a>
                </div>
            </div>

            <!-- REFERRAL HUB TABLE (expands by COURSE) -->
            <div class="bg-[#111318] border border-[#1f2937] rounded-xl overflow-hidden shadow-lg mb-6">
                <div class="overflow-x-auto"><div class="min-w-[760px]">
                <div class="grid grid-cols-12 gap-4 p-4 border-b border-[#1f2937] bg-[#16181d] text-[10px] font-bold text-gray-500 uppercase tracking-wider">
                    <div class="col-span-4 pl-2">Source / Course</div>
                    <div class="col-span-1 text-center">Students</div>
                    <div class="col-span-1 text-center">Started</div>
                    <div class="col-span-1 text-center">Completed</div>
                    <div class="col-span-1 text-center">Certificates</div>
                    <div class="col-span-2 text-right pr-4">Activation %</div>
                    <div class="col-span-2 text-right pr-2">Completion %</div>
                </div>
                <div class="divide-y divide-[#1f2937]">
                    <?php if (empty($hub_data)): ?>
                        <div class="p-8 text-center text-gray-500 text-sm">No acquisition data found for this period.</div>
                    <?php else:
                        $row_id = 0;
                        foreach ($hub_data as $source_name => $data):
                            $row_id++;
                            $p_act_rate  = ($data['students'] > 0) ? round(($data['started'] / $data['students']) * 100, 1) : 0;
                            $p_comp_rate = ($data['started'] > 0) ? round(($data['completed'] / $data['started']) * 100, 1) : 0;
                            $act_color  = rate_cls($p_act_rate, 70, 40);
                            $comp_color = rate_cls($p_comp_rate, 50, 20);
                            $icon_color = 'text-blue-400';
                            if (strpos($source_name, 'Campus') !== false) $icon_color = 'text-teal-400';
                            if (strpos($source_name, 'NYSC') !== false)   $icon_color = 'text-yellow-400';
                    ?>
                    <div class="group bg-[#111318] hover:bg-[#16181d] transition">
                        <div class="grid grid-cols-12 gap-4 p-4 items-center cursor-pointer" onclick="toggleHubRow('row-<?php echo $row_id; ?>', this)">
                            <div class="col-span-4 flex items-center gap-3">
                                <ion-icon name="chevron-forward" class="text-gray-500 transition-transform duration-200"></ion-icon>
                                <span class="w-2 h-2 rounded-full bg-current <?php echo $icon_color; ?>"></span>
                                <span class="text-sm font-bold text-white truncate"><?php echo h($source_name); ?></span>
                            </div>
                            <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['students']); ?></div>
                            <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['started']); ?></div>
                            <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['completed']); ?></div>
                            <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['certificates']); ?></div>
                            <div class="col-span-2 text-right pr-4 text-sm font-bold <?php echo $act_color; ?>"><?php echo $p_act_rate; ?>%</div>
                            <div class="col-span-2 text-right pr-2 text-sm font-bold <?php echo $comp_color; ?>"><?php echo $p_comp_rate; ?>%</div>
                        </div>

                        <div id="row-<?php echo $row_id; ?>" style="display: none;" class="bg-[#0f1115] border-t border-[#1f2937]">
                            <?php if (empty($data['children'])): ?>
                                <div class="p-4 text-center text-xs text-gray-500">No detailed breakdown available for this source.</div>
                            <?php else: foreach ($data['children'] as $child_name => $child):
                                $c_act_rate  = ($child['students'] > 0) ? round(($child['started'] / $child['students']) * 100, 1) : 0;
                                $c_comp_rate = ($child['started'] > 0) ? round(($child['completed'] / $child['started']) * 100, 1) : 0; ?>
                            <div class="grid grid-cols-12 gap-4 p-3 pl-10 items-center border-b border-[#1f2937] last:border-0 hover:bg-[#16181d] transition">
                                <div class="col-span-4 text-sm text-gray-400 pl-4 border-l-2 border-[#1f2937] truncate" title="<?php echo h($child_name); ?>"><?php echo h($child_name); ?></div>
                                <div class="col-span-1 text-center text-xs text-gray-500"><?php echo number_format($child['students']); ?></div>
                                <div class="col-span-1 text-center text-xs text-gray-500"><?php echo number_format($child['started']); ?></div>
                                <div class="col-span-1 text-center text-xs text-gray-500"><?php echo number_format($child['completed']); ?></div>
                                <div class="col-span-1 text-center text-xs text-white"><?php echo number_format($child['certificates']); ?></div>
                                <div class="col-span-2 text-right pr-4 text-xs font-bold <?php echo rate_cls($c_act_rate, 70, 40); ?>"><?php echo $c_act_rate; ?>%</div>
                                <div class="col-span-2 text-right pr-2 text-xs font-bold <?php echo rate_cls($c_comp_rate, 50, 20); ?>"><?php echo $c_comp_rate; ?>%</div>
                            </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
                </div></div>
            </div>

            <!-- ACQUISITION & LOCATION HUB (expands by Campus / Event / Channel detail) -->
            <div id="location-hub" class="mt-12">
                <div class="flex justify-between items-end mb-6">
                    <div>
                        <h3 class="text-xl font-bold text-white tracking-wide">Acquisition &amp; Location Performance Hub</h3>
                        <p class="text-sm text-gray-400 mt-1">Expanding these rows shows specific <strong>Campus, Event, or Channel details</strong>.</p>
                    </div>
                </div>
                <div class="bg-[#111318] border border-[#1f2937] rounded-xl overflow-hidden shadow-lg mb-6">
                    <div class="overflow-x-auto"><div class="min-w-[760px]">
                    <div class="grid grid-cols-12 gap-4 p-4 border-b border-[#1f2937] bg-[#16181d] text-[10px] font-bold text-gray-500 uppercase tracking-wider">
                        <div class="col-span-4 pl-2">Source / Specific Detail</div>
                        <div class="col-span-1 text-center">Students</div>
                        <div class="col-span-1 text-center">Started</div>
                        <div class="col-span-1 text-center">Completed</div>
                        <div class="col-span-1 text-center">Certificates</div>
                        <div class="col-span-2 text-right pr-4">Activation %</div>
                        <div class="col-span-2 text-right pr-2">Completion %</div>
                    </div>
                    <div class="divide-y divide-[#1f2937]">
                        <?php if (empty($source_hub_data)): ?>
                            <div class="p-8 text-center text-gray-500 text-sm">No acquisition data found for this period.</div>
                        <?php else:
                            $loc_row_id = 0;
                            foreach ($source_hub_data as $source_name => $data):
                                $loc_row_id++;
                                $p_act_rate  = ($data['students'] > 0) ? round(($data['started'] / $data['students']) * 100, 1) : 0;
                                $p_comp_rate = ($data['started'] > 0) ? round(($data['completed'] / $data['started']) * 100, 1) : 0; ?>
                        <div class="group bg-[#111318] hover:bg-[#16181d] transition">
                            <div class="grid grid-cols-12 gap-4 p-4 items-center cursor-pointer" onclick="toggleHubRow('loc-row-<?php echo $loc_row_id; ?>', this)">
                                <div class="col-span-4 flex items-center gap-3">
                                    <ion-icon name="chevron-forward" class="text-gray-500 transition-transform duration-200"></ion-icon>
                                    <span class="text-sm font-bold text-white truncate"><?php echo h($source_name); ?></span>
                                </div>
                                <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['students']); ?></div>
                                <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['started']); ?></div>
                                <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['completed']); ?></div>
                                <div class="col-span-1 text-center text-sm font-bold text-white"><?php echo number_format($data['certs']); ?></div>
                                <div class="col-span-2 text-right pr-4 text-sm font-bold text-teal-400"><?php echo $p_act_rate; ?>%</div>
                                <div class="col-span-2 text-right pr-2 text-sm font-bold text-purple-400"><?php echo $p_comp_rate; ?>%</div>
                            </div>
                            <div id="loc-row-<?php echo $loc_row_id; ?>" style="display: none;" class="bg-[#0f1115] border-t border-[#1f2937]">
                                <?php foreach ($data['locations'] as $loc_name => $loc):
                                    $c_act_rate  = ($loc['students'] > 0) ? round(($loc['started'] / $loc['students']) * 100, 1) : 0;
                                    $c_comp_rate = ($loc['started'] > 0) ? round(($loc['completed'] / $loc['started']) * 100, 1) : 0; ?>
                                <div class="grid grid-cols-12 gap-4 p-3 pl-10 items-center border-b border-[#1f2937] last:border-0 hover:bg-[#16181d] transition">
                                    <div class="col-span-4 text-sm text-gray-400 pl-4 border-l-2 border-[#1f2937] truncate"><?php echo h($loc_name); ?></div>
                                    <div class="col-span-1 text-center text-xs text-gray-500"><?php echo number_format($loc['students']); ?></div>
                                    <div class="col-span-1 text-center text-xs text-gray-500"><?php echo number_format($loc['started']); ?></div>
                                    <div class="col-span-1 text-center text-xs text-gray-500"><?php echo number_format($loc['completed']); ?></div>
                                    <div class="col-span-1 text-center text-xs text-white"><?php echo number_format($loc['certs']); ?></div>
                                    <div class="col-span-2 text-right pr-4 text-xs font-bold text-teal-500/70"><?php echo $c_act_rate; ?>%</div>
                                    <div class="col-span-2 text-right pr-2 text-xs font-bold text-purple-500/70"><?php echo $c_comp_rate; ?>%</div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endforeach; endif; ?>
                    </div>
                    </div></div>
                </div>
            </div>

            <!-- BOTTOM INSIGHT CARDS (the duplicated, conflicting first set was removed) -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div class="border border-[#1f2937] p-5 rounded-xl <?php echo $top_performer['valid'] ? 'bg-gradient-to-br from-[#111318] to-teal-900/10' : 'bg-[#111318]'; ?>">
                    <div class="text-xs font-bold text-green-400 uppercase mb-2">Top Performer</div>
                    <div class="text-lg font-bold <?php echo $top_performer['valid'] ? 'text-white' : 'text-gray-500'; ?> truncate" title="<?php echo h($top_performer['name']); ?>"><?php echo h($top_performer['name']); ?></div>
                    <div class="text-xs text-gray-400 mt-1"><?php echo $top_performer['valid'] ? "{$top_performer['rate']}% activation rate" : "Insufficient cohort data"; ?></div>
                </div>
                <div class="border border-[#1f2937] p-5 rounded-xl <?php echo $attention_course['valid'] ? 'bg-gradient-to-br from-[#111318] to-orange-900/10' : 'bg-[#111318]'; ?>">
                    <div class="text-xs font-bold text-orange-400 uppercase mb-2">Needs Attention</div>
                    <div class="text-lg font-bold <?php echo $attention_course['valid'] ? 'text-white' : 'text-gray-500'; ?> truncate" title="<?php echo h($attention_course['name']); ?>"><?php echo h($attention_course['name']); ?></div>
                    <div class="text-xs text-gray-400 mt-1"><?php echo $attention_course['valid'] ? "{$attention_course['rate']}% completion rate" : "All courses stable"; ?></div>
                </div>
                <div class="border border-[#1f2937] p-5 rounded-xl <?php echo $top_cert_cohort['valid'] ? 'bg-gradient-to-br from-[#111318] to-blue-900/10' : 'bg-[#111318]'; ?>">
                    <div class="text-xs font-bold text-blue-400 uppercase mb-2">Most Certificates</div>
                    <div class="text-lg font-bold <?php echo $top_cert_cohort['valid'] ? 'text-white' : 'text-gray-500'; ?> truncate" title="<?php echo h($top_cert_cohort['name']); ?>"><?php echo h($top_cert_cohort['name']); ?></div>
                    <div class="text-xs text-gray-400 mt-1"><?php echo $top_cert_cohort['valid'] ? number_format($top_cert_cohort['count']) . " certificates issued" : "No certificates issued in period"; ?></div>
                </div>
            </div>
        </div>

        <!-- SECTION: COURSE PERFORMANCE -->
        <div id="courses" class="mt-12 pt-4">
            <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
                <div>
                    <h3 class="text-xl font-bold text-white tracking-wide">Course Performance</h3>
                    <p class="text-sm text-gray-400 mt-1">Period: <strong class="text-teal-400"><?php echo h($period_label); ?></strong></p>
                </div>

                <div class="w-full md:w-auto flex flex-col md:flex-row items-center gap-3">
                    <form method="GET" class="w-full md:w-auto flex flex-col md:flex-row items-center gap-3">
                        <input type="hidden" name="filter" value="<?php echo h($filter); ?>">
                        <input type="hidden" name="hub_sort" value="<?php echo h($hub_sort); ?>">
                        <?php if ($filter == 'custom'): ?>
                            <input type="hidden" name="start" value="<?php echo h($start_date); ?>">
                            <input type="hidden" name="end" value="<?php echo h($end_date); ?>">
                        <?php endif; ?>

                        <div class="relative w-full md:w-auto">
                            <select name="c_sort" onchange="this.form.submit()" class="bg-[#111318] border border-[#1f2937] text-gray-300 text-xs font-bold pl-3 pr-8 py-2.5 rounded-lg hover:text-white transition focus:outline-none focus:border-teal-500 cursor-pointer appearance-none shadow-sm w-full">
                                <option value="enrolled" <?php echo ($c_sort == 'enrolled') ? 'selected' : ''; ?>>Sort: Enrolled</option>
                                <option value="active" <?php echo ($c_sort == 'active') ? 'selected' : ''; ?>>Sort: Active</option>
                                <option value="completion" <?php echo ($c_sort == 'completion') ? 'selected' : ''; ?>>Sort: Completion Rate</option>
                                <option value="quiz" <?php echo ($c_sort == 'quiz') ? 'selected' : ''; ?>>Sort: Quiz Pass Rate</option>
                            </select>
                            <ion-icon name="chevron-down" class="absolute right-2.5 top-2.5 text-gray-500 pointer-events-none"></ion-icon>
                        </div>

                        <div class="relative w-full md:w-64 flex gap-2">
                            <div class="relative flex-1">
                                <ion-icon name="search-outline" class="absolute left-3 top-2.5 text-gray-500"></ion-icon>
                                <input type="text" name="c_q" value="<?php echo h($c_q_raw); ?>" placeholder="Search all courses..."
                                       class="bg-[#111318] border border-[#1f2937] text-white text-xs rounded-lg pl-9 pr-4 py-2.5 w-full focus:border-teal-500 outline-none transition">
                            </div>
                            <button type="submit" class="bg-[#1f2937] text-white px-4 py-2.5 rounded-lg text-xs font-bold hover:bg-gray-700 transition">Search</button>
                        </div>
                    </form>

                    <a href="<?php echo h(qs(['export_courses' => 1])); ?>" class="bg-[#111318] border border-[#1f2937] text-gray-300 text-xs font-bold px-3 py-2.5 rounded-lg hover:text-white transition flex items-center gap-2 shadow-sm">
                        <ion-icon name="download-outline" class="text-sm"></ion-icon> Export
                    </a>
                </div>
            </div>

            <!-- PORTFOLIO SUMMARY -->
            <div class="grid grid-cols-1 xl:grid-cols-4 gap-6 mb-10 mt-8">
                <div class="xl:col-span-1">
                    <h4 class="text-[10px] font-bold text-gray-500 uppercase mb-3 tracking-widest">Platform Scale (Static)</h4>
                    <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl h-full flex flex-col justify-center relative overflow-hidden">
                        <ion-icon name="library" class="absolute -right-4 -bottom-4 text-7xl text-blue-500 opacity-5"></ion-icon>
                        <div class="text-xs text-gray-500 uppercase font-bold mb-2 flex items-center gap-2"><span class="w-2 h-2 rounded-full bg-blue-500"></span> Total Courses</div>
                        <div class="text-4xl font-extrabold text-white mb-1"><?php echo number_format($total_courses); ?></div>
                        <div class="text-[10px] text-gray-500 uppercase tracking-wide">Lifetime Inventory</div>
                    </div>
                </div>

                <div class="xl:col-span-3">
                    <h4 class="text-[10px] font-bold text-gray-500 uppercase mb-3 tracking-widest flex items-center gap-2">
                        <ion-icon name="calendar-outline"></ion-icon> Period Performance (<?php echo h($period_short); ?>)
                    </h4>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 h-full">
                        <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl hover:border-teal-500/30 transition">
                            <div class="text-xs text-gray-400 uppercase font-bold mb-2">Total Enrollments</div>
                            <div class="text-4xl font-bold text-white mb-1"><?php echo number_format($period_enrollments); ?></div>
                            <div class="text-[10px] text-teal-400 font-bold uppercase tracking-wide">In Selected Period</div>
                        </div>
                        <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl hover:border-teal-500/30 transition">
                            <div class="text-xs text-gray-400 uppercase font-bold mb-2">Avg Completion Rate</div>
                            <div class="text-4xl font-bold text-white mb-1"><?php echo $global_avg_completion; ?>%</div>
                            <div class="text-[10px] text-gray-500 uppercase tracking-wide">Certs ÷ Enrollments</div>
                        </div>
                        <div class="bg-gradient-to-b from-[#111318] to-red-900/10 border border-[#1f2937] p-6 rounded-xl relative overflow-hidden group hover:border-red-500/50 transition">
                            <div class="absolute right-0 top-0 p-4 opacity-10 text-6xl text-red-500 group-hover:scale-110 transition-transform duration-300"><ion-icon name="warning"></ion-icon></div>
                            <div class="text-xs text-red-400 uppercase font-bold mb-2 flex items-center gap-1"><ion-icon name="alert-circle-outline"></ion-icon> Action Required</div>
                            <div class="text-4xl font-bold text-red-400 mb-1"><?php echo $courses_needing_review; ?></div>
                            <div class="text-[10px] text-red-500/80 font-bold uppercase tracking-wide">Courses Failing Thresholds</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TOP 3 CHAMPIONS -->
            <?php if (!empty($top_champions)): ?>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-10">
                <?php
                $rank_icons = ['🏆', '🥈', '🥉'];
                $rank_colors = ['from-teal-500/20', 'from-blue-500/20', 'from-purple-500/20'];
                foreach ($top_champions as $index => $champ): ?>
                <div class="bg-gradient-to-br <?php echo $rank_colors[$index]; ?> to-[#111318] border border-[#1f2937] p-6 rounded-2xl relative overflow-hidden group">
                    <div class="absolute -right-2 -bottom-2 text-7xl opacity-10 group-hover:scale-110 transition-transform duration-500"><?php echo $rank_icons[$index]; ?></div>
                    <div class="text-[10px] font-bold text-gray-500 uppercase mb-2 tracking-widest">Global Rank #<?php echo $index + 1; ?></div>
                    <h4 class="text-white font-bold text-lg mb-4 truncate pr-10"><?php echo h($champ['title']); ?></h4>
                    <div class="flex items-end gap-2">
                        <span class="text-3xl font-extrabold text-white leading-none"><?php echo number_format($champ['enrolled']); ?></span>
                        <span class="text-xs text-gray-500 mb-1">Total Enrolled</span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- MAIN PERFORMANCE LIST -->
            <div class="bg-[#111318] border border-[#1f2937] rounded-xl p-6 lg:p-8 shadow-2xl">
                <div class="flex justify-between items-center mb-6">
                    <h4 class="text-base font-bold text-white">Performance Metrics</h4>
                    <div class="flex gap-2 text-[10px] font-bold uppercase">
                        <span class="bg-green-500/10 text-green-400 px-2 py-1 rounded border border-green-500/20">Performing</span>
                        <span class="bg-red-500/10 text-red-400 px-2 py-1 rounded border border-red-500/20">Critical</span>
                        <span class="bg-yellow-500/10 text-yellow-400 px-2 py-1 rounded border border-yellow-500/20">Stable</span>
                    </div>
                </div>

                <div class="space-y-4">
                    <?php if (empty($course_metrics)): ?>
                        <div class="py-20 text-center">
                            <ion-icon name="search-outline" class="text-5xl text-gray-700 mb-4"></ion-icon>
                            <p class="text-gray-500">No courses found matching "<?php echo h($c_q_raw); ?>"</p>
                            <a href="<?php echo h(qs(['c_q' => null, 'c_page' => null])); ?>#courses" class="text-teal-400 text-sm mt-2 inline-block">Clear search</a>
                        </div>
                    <?php else: foreach ($course_metrics as $cm):
                        $status_color = 'text-yellow-400'; $status_bg = 'bg-yellow-500/10 border-yellow-500/20'; $icon = 'book-outline';
                        if ($cm['status_label'] == 'Performing') { $status_color = 'text-green-400'; $status_bg = 'bg-green-500/10 border-green-500/20'; $icon = 'trending-up'; }
                        elseif ($cm['status_label'] == 'Critical') { $status_color = 'text-red-400'; $status_bg = 'bg-red-500/10 border-red-500/20'; $icon = 'alert-circle'; }
                    ?>
                    <div class="bg-[#0f1115] border border-[#1f2937] p-5 rounded-xl transition hover:border-gray-500 group cursor-pointer" onclick="toggleCourseReview('course-review-<?php echo $cm['id']; ?>', this)">
                        <div class="flex items-start justify-between mb-6">
                            <div class="flex items-start gap-4">
                                <div class="w-10 h-10 rounded-lg flex items-center justify-center text-lg border <?php echo $status_bg . ' ' . $status_color; ?>"><ion-icon name="<?php echo $icon; ?>"></ion-icon></div>
                                <div>
                                    <h4 class="text-white font-bold text-sm group-hover:text-teal-400 transition flex items-center gap-2">
                                        <ion-icon name="chevron-forward" class="text-gray-600 group-hover:text-teal-400 transition-transform duration-200 review-icon"></ion-icon>
                                        <?php echo h($cm['title']); ?>
                                    </h4>
                                    <div class="flex items-center gap-2 mt-1">
                                        <span class="text-[10px] font-bold uppercase tracking-wide inline-block px-2 py-0.5 rounded <?php echo $status_bg . ' ' . $status_color; ?>"><?php echo $cm['status_label']; ?></span>
                                        <span class="text-[10px] font-black uppercase tracking-widest bg-yellow-500/10 text-yellow-500 border border-yellow-500/20 px-2 py-0.5 rounded flex items-center gap-1">
                                            <ion-icon name="star"></ion-icon> <?php echo $cm['avg_rating_display']; ?> (<?php echo $cm['review_count']; ?>)
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div class="hidden md:block text-right">
                                <div class="text-xs text-gray-500 mb-1 uppercase font-bold tracking-tighter">Health Score</div>
                                <div class="w-32 bg-gray-800 h-1.5 rounded-full overflow-hidden">
                                    <div class="h-full <?php echo ($cm['completion_rate'] > 50) ? 'bg-teal-500' : 'bg-orange-500'; ?>" style="width: <?php echo $cm['completion_rate']; ?>%"></div>
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-6 text-sm">
                            <div class="border-r border-gray-800/50"><div class="flex items-center gap-2 text-white font-bold text-lg"><ion-icon name="people-outline" class="text-gray-500"></ion-icon> <?php echo number_format($cm['enrolled']); ?></div><div class="text-[10px] text-gray-500 uppercase font-bold mt-1">Enrolled</div></div>
                            <div class="border-r border-gray-800/50"><div class="flex items-center gap-2 text-white font-bold text-lg"><ion-icon name="pulse-outline" class="text-gray-500"></ion-icon> <?php echo number_format($cm['active_learners']); ?></div><div class="text-[10px] text-gray-500 uppercase font-bold mt-1">Active</div></div>
                            <div class="border-r border-gray-800/50"><div class="flex items-center gap-2 text-white font-bold text-lg"><ion-icon name="checkmark-circle-outline" class="text-gray-500"></ion-icon> <?php echo $cm['completion_rate']; ?>%</div><div class="text-[10px] text-gray-500 uppercase font-bold mt-1">Completion</div></div>
                            <div class="border-r border-gray-800/50"><div class="flex items-center gap-2 text-white font-bold text-lg"><ion-icon name="time-outline" class="text-gray-500"></ion-icon> <?php echo h($cm['avg_time_display']); ?></div><div class="text-[10px] text-gray-500 uppercase font-bold mt-1">Avg. Time</div></div>
                            <div class="border-r border-gray-800/50"><div class="flex items-center gap-2 text-white font-bold text-lg"><ion-icon name="help-circle-outline" class="text-gray-500"></ion-icon> <?php echo $cm['quiz_pass_rate']; ?>%</div><div class="text-[10px] text-gray-500 uppercase font-bold mt-1">Quiz Pass</div></div>
                            <div><div class="flex items-center gap-2 text-yellow-400 font-bold text-lg"><ion-icon name="ribbon-outline"></ion-icon> <?php echo number_format($cm['certified']); ?></div><div class="text-[10px] text-gray-500 uppercase font-bold mt-1">Certificates</div></div>
                        </div>

                        <!-- EXPANDABLE REVIEW DASHBOARD -->
                        <div id="course-review-<?php echo $cm['id']; ?>" style="display: none;" class="mt-6 pt-6 border-t border-[#1f2937] cursor-default" onclick="event.stopPropagation()">
                            <?php if ($cm['review_count'] == 0): ?>
                                <div class="text-center py-6 text-gray-500 text-xs italic">No reviews submitted for this course in the selected timeframe.</div>
                            <?php else:
                                $tot_help = $cm['help_alot'] + $cm['help_somewhat'] + $cm['help_notmuch'];
                                $pct_alot = $tot_help > 0 ? round(($cm['help_alot'] / $tot_help) * 100) : 0;
                                $pct_some = $tot_help > 0 ? round(($cm['help_somewhat'] / $tot_help) * 100) : 0;
                                $pct_not  = $tot_help > 0 ? round(($cm['help_notmuch'] / $tot_help) * 100) : 0; ?>
                            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                                <div class="lg:col-span-1 bg-[#16181d] border border-[#1f2937] p-5 rounded-xl">
                                    <h5 class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-5 flex items-center gap-2"><ion-icon name="bar-chart" class="text-blue-500 text-sm"></ion-icon> Course Helpfulness</h5>
                                    <div class="space-y-4">
                                        <div>
                                            <div class="flex justify-between text-xs font-bold mb-1"><span class="text-gray-300 flex items-center gap-1">🤩 A lot</span><span class="text-white"><?php echo $pct_alot; ?>%</span></div>
                                            <div class="w-full bg-[#1f2937] h-2 rounded-full overflow-hidden"><div class="h-full bg-green-500 rounded-full transition-all" style="width: <?php echo $pct_alot; ?>%;"></div></div>
                                        </div>
                                        <div>
                                            <div class="flex justify-between text-xs font-bold mb-1"><span class="text-gray-300 flex items-center gap-1">🙂 Somewhat</span><span class="text-white"><?php echo $pct_some; ?>%</span></div>
                                            <div class="w-full bg-[#1f2937] h-2 rounded-full overflow-hidden"><div class="h-full bg-yellow-500 rounded-full transition-all" style="width: <?php echo $pct_some; ?>%;"></div></div>
                                        </div>
                                        <div>
                                            <div class="flex justify-between text-xs font-bold mb-1"><span class="text-gray-300 flex items-center gap-1">😕 Not much</span><span class="text-white"><?php echo $pct_not; ?>%</span></div>
                                            <div class="w-full bg-[#1f2937] h-2 rounded-full overflow-hidden"><div class="h-full bg-red-500 rounded-full transition-all" style="width: <?php echo $pct_not; ?>%;"></div></div>
                                        </div>
                                    </div>
                                </div>

                                <div class="lg:col-span-2 bg-[#16181d] border border-[#1f2937] p-5 rounded-xl">
                                    <h5 class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-4 flex items-center gap-2"><ion-icon name="chatbubbles" class="text-teal-500 text-sm"></ion-icon> Recent Student Feedback</h5>
                                    <div class="space-y-4 max-h-48 overflow-y-auto pr-2" style="scrollbar-width: thin;">
                                        <?php foreach ($cm['recent_reviews'] as $rev):
                                            $rev_av = !empty($rev['avatar']) ? str_replace('../', '', $rev['avatar']) : 'assets/images/avatars/placeholder.png';
                                            if (strpos($rev_av, 'assets') === 0) $rev_av = "../" . $rev_av; ?>
                                        <div class="bg-[#1f2937] p-4 rounded-lg flex items-start gap-4">
                                            <img src="<?php echo h($rev_av); ?>" class="w-8 h-8 rounded-full border border-gray-600 shrink-0 object-cover" alt="" loading="lazy">
                                            <div class="flex-1 min-w-0">
                                                <div class="flex items-center justify-between mb-1">
                                                    <span class="text-xs font-bold text-gray-200"><?php echo h($rev['username']); ?></span>
                                                    <span class="text-[10px] text-yellow-500 font-black flex items-center gap-0.5"><ion-icon name="star"></ion-icon> <?php echo h($rev['rating']); ?></span>
                                                </div>
                                                <?php if (!empty($rev['comment'])): ?>
                                                <div class="text-xs text-gray-400 leading-relaxed mb-2">
                                                    <span class="font-bold text-gray-300 block mb-0.5">Liked Most:</span>
                                                    "<?php echo nl2br(h(clean_review_text($rev['comment']))); ?>"
                                                </div>
                                                <?php endif; ?>
                                                <?php if (!empty($rev['suggestions'])): ?>
                                                <div class="text-xs text-orange-200 leading-relaxed bg-orange-500/10 p-2.5 rounded border border-orange-500/20">
                                                    <span class="font-bold text-orange-400 block mb-0.5">Suggestion:</span>
                                                    "<?php echo nl2br(h(clean_review_text($rev['suggestions']))); ?>"
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; endif; ?>
                </div>

                <!-- PAGINATION -->
                <?php if ($c_total_pages > 1): ?>
                <div class="mt-10 flex flex-col md:flex-row justify-between items-center gap-4 border-t border-[#1f2937] pt-6">
                    <p class="text-xs text-gray-500 font-medium">Showing page <span class="text-white"><?php echo $c_page; ?></span> of <span class="text-white"><?php echo $c_total_pages; ?></span> (<?php echo $c_total_rows; ?> courses)</p>
                    <div class="flex items-center gap-1">
                        <?php if ($c_page > 1): ?>
                            <a href="<?php echo h(qs(['c_page' => $c_page - 1])); ?>#courses" class="p-2 bg-[#1f2937] rounded-lg hover:bg-teal-500 hover:text-black text-white transition flex items-center"><ion-icon name="chevron-back"></ion-icon></a>
                        <?php endif; ?>
                        <?php for ($i = max(1, $c_page - 2); $i <= min($c_total_pages, $c_page + 2); $i++): ?>
                            <a href="<?php echo h(qs(['c_page' => $i])); ?>#courses" class="px-4 py-2 rounded-lg text-xs font-bold transition <?php echo ($i == $c_page) ? 'bg-teal-500 text-black shadow-lg shadow-teal-500/20' : 'bg-[#1f2937] text-gray-400 hover:text-white'; ?>"><?php echo $i; ?></a>
                        <?php endfor; ?>
                        <?php if ($c_page < $c_total_pages): ?>
                            <a href="<?php echo h(qs(['c_page' => $c_page + 1])); ?>#courses" class="p-2 bg-[#1f2937] rounded-lg hover:bg-teal-500 hover:text-black text-white transition flex items-center"><ion-icon name="chevron-forward"></ion-icon></a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- SECTION 4: LEARNING ENGAGEMENT METRICS -->
        <div id="engagement" class="mt-12 pt-4">
            <div class="flex justify-between items-end mb-6">
                <div>
                    <h3 class="text-xl font-bold text-white tracking-wide">Learning Engagement Metrics</h3>
                    <p class="text-sm text-gray-400 mt-1">Analyzing user behavior and drop-off points for: <strong class="text-teal-400"><?php echo h($period_label); ?></strong>.</p>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div class="bg-[#111318] border border-[#1f2937] p-6 lg:p-8 rounded-xl shadow-lg">
                    <h4 class="text-base font-bold text-white mb-6">Behavioral Metrics</h4>
                    <div class="space-y-4">
                        <div class="flex justify-between items-center bg-[#16181d] p-4 rounded-lg border border-[#1f2937] hover:border-gray-600 transition group">
                            <div><span class="block text-sm font-bold text-gray-300 group-hover:text-white transition">Avg Lessons per Student</span><span class="block text-[10px] text-gray-500 uppercase tracking-widest mt-1">Lessons ÷ Active Learners</span></div>
                            <div class="text-xl font-bold text-white"><?php echo $avg_lessons; ?></div>
                        </div>
                        <div class="flex justify-between items-center bg-[#16181d] p-4 rounded-lg border border-[#1f2937] hover:border-gray-600 transition group">
                            <div><span class="block text-sm font-bold text-gray-300 group-hover:text-white transition">Quiz Attempt Rate</span><span class="block text-[10px] text-gray-500 uppercase tracking-widest mt-1">Attempters ÷ Active Learners</span></div>
                            <div class="text-xl font-bold text-white"><?php echo $quiz_att_rate; ?>%</div>
                        </div>
                        <div class="flex justify-between items-center bg-[#16181d] p-4 rounded-lg border border-[#1f2937] hover:border-gray-600 transition group">
                            <div><span class="block text-sm font-bold text-gray-300 group-hover:text-white transition">Quiz Pass Rate</span><span class="block text-[10px] text-purple-400 font-bold uppercase tracking-widest mt-1">Passed ÷ Attempted</span></div>
                            <div class="text-xl font-bold text-purple-400"><?php echo $quiz_pass_rate; ?>%</div>
                        </div>
                        <div class="flex justify-between items-center bg-[#16181d] p-4 rounded-lg border border-[#1f2937] hover:border-teal-500/50 transition group relative overflow-hidden">
                            <ion-icon name="time" class="absolute -right-2 -bottom-4 text-6xl text-teal-500 opacity-5"></ion-icon>
                            <div class="relative z-10"><span class="block text-sm font-bold text-gray-300 group-hover:text-white transition">Avg Watch Time / Learner</span><span class="block text-[10px] text-teal-400 font-bold uppercase tracking-widest mt-1">Actual Tracked Watch Time</span></div>
                            <div class="text-xl font-bold text-teal-400 relative z-10"><?php echo h($avg_session_display); ?></div>
                        </div>
                        <div class="flex justify-between items-center bg-[#16181d] p-4 rounded-lg border border-[#1f2937] hover:border-gray-600 transition group">
                            <div><span class="block text-sm font-bold text-gray-300 group-hover:text-white transition">Return Rate</span><span class="block text-[10px] text-gray-500 uppercase tracking-widest mt-1">Active on &gt;1 day ÷ Total Active</span></div>
                            <div class="text-xl font-bold text-white"><?php echo $return_rate; ?>%</div>
                        </div>
                    </div>
                </div>

                <div class="bg-[#111318] border border-[#1f2937] p-6 lg:p-8 rounded-xl shadow-lg">
                    <h4 class="text-base font-bold text-white mb-6">Learning Funnel (Strict Cohort)</h4>
                    <div class="space-y-5">
                        <div>
                            <div class="flex justify-between items-end mb-1"><span class="text-sm font-bold text-white">1. Signup</span><span class="text-sm font-bold text-white"><?php echo number_format($f_signup); ?> <span class="text-[10px] text-gray-500 font-normal uppercase ml-1">Base Cohort</span></span></div>
                            <div class="h-6 w-full bg-teal-500/20 rounded-r-lg border border-teal-500/50"><div class="h-full w-full bg-teal-500 rounded-r-lg shadow-[0_0_10px_rgba(45,212,191,0.2)]"></div></div>
                        </div>
                        <div class="text-right text-[11px] text-red-400 font-bold -mt-2 mb-2">-<?php echo $drop_1_2; ?>% drop from Signup</div>

                        <div>
                            <div class="flex justify-between items-end mb-1"><span class="text-sm font-bold text-white">2. Started Lesson</span><span class="text-sm font-bold text-white"><?php echo number_format($f_lesson); ?> <span class="text-[10px] text-gray-500 font-normal ml-1">(<?php echo $w_lesson; ?>%)</span></span></div>
                            <div class="h-6 w-full bg-teal-500/10 rounded-r-lg border border-teal-500/30"><div class="h-full bg-teal-500 rounded-r-lg shadow-[0_0_10px_rgba(45,212,191,0.2)] transition-all" style="width: <?php echo max(5, $w_lesson); ?>%"></div></div>
                        </div>
                        <div class="text-right text-[11px] text-red-400 font-bold -mt-2 mb-2">-<?php echo $drop_2_3; ?>% drop from First Lesson</div>

                        <div>
                            <div class="flex justify-between items-end mb-1"><span class="text-sm font-bold text-white">3. Quiz Attempt</span><span class="text-sm font-bold text-white"><?php echo number_format($f_quiz_att); ?> <span class="text-[10px] text-gray-500 font-normal ml-1">(<?php echo $w_quiz_att; ?>%)</span></span></div>
                            <div class="h-6 w-full bg-teal-500/10 rounded-r-lg border border-teal-500/30"><div class="h-full bg-teal-500 rounded-r-lg shadow-[0_0_10px_rgba(45,212,191,0.2)] transition-all" style="width: <?php echo max(5, $w_quiz_att); ?>%"></div></div>
                        </div>
                        <div class="text-right text-[11px] text-red-400 font-bold -mt-2 mb-2">-<?php echo $drop_3_4; ?>% drop from Attempt</div>

                        <div>
                            <div class="flex justify-between items-end mb-1"><span class="text-sm font-bold text-white">4. Quiz Passed</span><span class="text-sm font-bold text-white"><?php echo number_format($f_quiz_pass); ?> <span class="text-[10px] text-gray-500 font-normal ml-1">(<?php echo $w_quiz_pass; ?>%)</span></span></div>
                            <div class="h-6 w-full bg-teal-500/10 rounded-r-lg border border-teal-500/30"><div class="h-full bg-teal-500 rounded-r-lg shadow-[0_0_10px_rgba(45,212,191,0.2)] transition-all" style="width: <?php echo max(2, $w_quiz_pass); ?>%"></div></div>
                        </div>
                        <div class="text-right text-[11px] text-red-400 font-bold -mt-2 mb-2">-<?php echo $drop_4_5; ?>% drop from Pass</div>

                        <div>
                            <div class="flex justify-between items-end mb-1"><span class="text-sm font-bold text-white">5. Course Completed</span><span class="text-sm font-bold text-white"><?php echo number_format($f_completed); ?> <span class="text-[10px] text-gray-500 font-normal ml-1">(<?php echo $w_comp; ?>%)</span></span></div>
                            <div class="h-6 w-full bg-teal-500/10 rounded-r-lg border border-teal-500/30"><div class="h-full bg-teal-500 rounded-r-lg shadow-[0_0_10px_rgba(45,212,191,0.2)] transition-all" style="width: <?php echo max(1, $w_comp); ?>%"></div></div>
                        </div>
                        <div class="text-right text-[11px] text-red-400 font-bold -mt-2 mb-2">-<?php echo $drop_5_6; ?>% drop from Completion</div>

                        <div>
                            <div class="flex justify-between items-end mb-1"><span class="text-sm font-bold text-white">6. Certificate Claimed</span><span class="text-sm font-bold text-white"><?php echo number_format($f_cert); ?> <span class="text-[10px] text-gray-500 font-normal ml-1">(<?php echo $w_cert; ?>%)</span></span></div>
                            <div class="h-6 w-full bg-yellow-500/10 rounded-r-lg border border-yellow-500/30"><div class="h-full bg-yellow-500 rounded-r-lg shadow-[0_0_10px_rgba(234,179,8,0.2)] transition-all" style="width: <?php echo max(1, $w_cert); ?>%"></div></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RETENTION & COMMUNITY SIGNALS -->
            <div class="mt-12 pt-4">
                <div class="flex justify-between items-end mb-6">
                    <div>
                        <h3 class="text-xl font-bold text-white tracking-wide">Retention &amp; Community Health</h3>
                        <p class="text-sm text-gray-400 mt-1">A hybrid view of current engagement, lifetime loyalty, and real-time churn risk.</p>
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4">
                    <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-teal-500/30 transition relative group">
                        <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-teal-400 bg-teal-500/10 px-2 py-1 rounded border border-teal-500/20">Dynamic</span></div>
                        <div class="text-xs text-gray-400 font-medium mb-1">Repeat Logins</div>
                        <div class="text-3xl font-bold text-white mb-2"><?php echo number_format($repeat_logins); ?></div>
                        <div class="text-[10px] text-gray-500 uppercase tracking-wide flex items-center gap-1"><ion-icon name="calendar-outline" class="text-teal-400"></ion-icon> 2+ active days in period</div>
                    </div>
                    <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-blue-500/30 transition relative group">
                        <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-blue-400 bg-blue-500/10 px-2 py-1 rounded border border-blue-500/20">Adaptive</span></div>
                        <div class="text-xs text-gray-400 font-medium mb-1">Highly Engaged</div>
                        <div class="text-3xl font-bold text-white mb-2"><?php echo number_format($highly_engaged); ?></div>
                        <div class="text-[10px] text-gray-500 uppercase tracking-wide flex items-center gap-1"><ion-icon name="flash-outline" class="text-blue-400"></ion-icon> <?php echo $engagement_threshold; ?>+ actions in period</div>
                    </div>
                    <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-purple-500/30 transition relative group">
                        <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-purple-400 bg-purple-500/10 px-2 py-1 rounded border border-purple-500/20">Dynamic</span></div>
                        <div class="text-xs text-gray-400 font-medium mb-1">Re-Engaged</div>
                        <div class="text-3xl font-bold text-white mb-2"><?php echo number_format($reengaged_users); ?></div>
                        <div class="text-[10px] text-gray-500 uppercase tracking-wide flex items-center gap-1"><ion-icon name="sync-outline" class="text-purple-400"></ion-icon> Returned after 30+ days</div>
                    </div>
                    <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-indigo-500/30 transition relative group">
                        <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-gray-400 bg-gray-500/10 px-2 py-1 rounded border border-gray-500/20">Lifetime</span></div>
                        <div class="text-xs text-gray-400 font-medium mb-1">Course Stacking</div>
                        <div class="text-3xl font-bold text-white mb-2"><?php echo number_format($stacking); ?></div>
                        <div class="text-[10px] text-gray-500 uppercase tracking-wide flex items-center gap-1"><ion-icon name="layers-outline" class="text-indigo-400"></ion-icon> 2+ courses ever</div>
                    </div>
                    <div class="bg-[#111318] border border-[#1f2937] p-5 rounded-xl hover:border-red-500/50 transition relative overflow-hidden group">
                        <ion-icon name="warning" class="absolute -right-2 -bottom-2 text-6xl text-red-500 opacity-5 group-hover:scale-110 transition-transform"></ion-icon>
                        <div class="absolute top-4 right-4 z-10"><span class="text-[9px] font-bold uppercase tracking-widest text-red-400 bg-red-500/10 px-2 py-1 rounded border border-red-500/20">Real-Time</span></div>
                        <div class="text-xs text-gray-400 font-medium mb-1 relative z-10">At-Risk Students</div>
                        <div class="text-3xl font-bold text-red-400 mb-2 relative z-10"><?php echo number_format($at_risk); ?></div>
                        <div class="text-[10px] text-gray-500 uppercase tracking-wide flex items-center gap-1 relative z-10"><ion-icon name="alert-circle-outline" class="text-red-400"></ion-icon> Inactive for 14+ days</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- SECTION 5: CERTIFICATION & OUTCOMES -->
        <div id="certifications" class="mt-12 pt-4">
            <div class="flex flex-col md:flex-row justify-between md:items-end mb-6 gap-4">
                <div>
                    <h3 class="text-xl font-bold text-white tracking-wide">Certification &amp; Outcomes (ROI)</h3>
                    <p class="text-sm text-gray-400 mt-1">Measuring the final impact of your educational platform.</p>
                </div>
                <a href="<?php echo h(qs(['export' => 'certs'])); ?>" class="bg-[#111318] border border-[#1f2937] text-gray-300 text-xs font-bold px-4 py-2.5 rounded-lg hover:border-teal-500/50 hover:text-white transition flex items-center gap-2 shadow-sm w-fit">
                    <ion-icon name="download-outline"></ion-icon> Export Verification Logs
                </a>
            </div>

            <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-widest mb-3 border-b border-[#1f2937] pb-2">Platform Benchmarks</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                <div class="bg-[#0f1115] border border-[#1f2937] p-6 rounded-xl relative group">
                    <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-gray-400 bg-gray-800/50 px-2 py-1 rounded">Lifetime</span></div>
                    <div class="p-2.5 bg-[#1f2937] text-yellow-500 rounded-lg w-fit mb-4"><ion-icon name="ribbon" class="text-xl"></ion-icon></div>
                    <div class="text-3xl font-bold text-white mb-1"><?php echo number_format($cert_total_lifetime); ?></div>
                    <div class="text-sm text-gray-400 font-medium">Total Certificates Issued</div>
                </div>
                <div class="bg-[#0f1115] border border-[#1f2937] p-6 rounded-xl relative group">
                    <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-gray-400 bg-gray-800/50 px-2 py-1 rounded">Lifetime</span></div>
                    <div class="p-2.5 bg-[#1f2937] text-yellow-500 rounded-lg w-fit mb-4"><ion-icon name="analytics" class="text-xl"></ion-icon></div>
                    <div class="text-3xl font-bold text-white mb-1"><?php echo $lifetime_cert_rate; ?>%</div>
                    <div class="text-sm text-gray-400 font-medium">Lifetime Certification Rate</div>
                    <div class="text-[10px] text-gray-500 mt-1 uppercase">Certs ÷ Total Registered Users</div>
                </div>
                <div class="bg-[#0f1115] border border-[#1f2937] p-6 rounded-xl relative group">
                    <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-blue-400 bg-blue-500/10 px-2 py-1 rounded border border-blue-500/20">Calendar Month</span></div>
                    <div class="p-2.5 bg-[#1f2937] text-blue-400 rounded-lg w-fit mb-4"><ion-icon name="calendar" class="text-xl"></ion-icon></div>
                    <div class="flex items-end gap-3 mb-1">
                        <div class="text-3xl font-bold text-white"><?php echo number_format($cert_month); ?></div>
                        <div class="text-[11px] font-bold mb-1 <?php echo ($trend_cert_month >= 0) ? 'text-green-400' : 'text-red-400'; ?>"><?php echo ($trend_cert_month >= 0) ? '↑' : '↓'; ?> <?php echo abs($trend_cert_month); ?>% vs last month</div>
                    </div>
                    <div class="text-sm text-gray-400 font-medium">Issued This Month</div>
                </div>
            </div>

            <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-widest mb-3 border-b border-[#1f2937] pb-2">Period Performance (<?php echo h($period_short); ?>)</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                <div class="bg-gradient-to-br from-[#111318] to-teal-900/10 border border-[#1f2937] p-6 rounded-xl relative hover:border-teal-500/30 transition">
                    <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-teal-400 bg-teal-500/10 px-2 py-1 rounded border border-teal-500/20">Dynamic</span></div>
                    <div class="text-xs text-teal-400 font-bold uppercase mb-2">Conversion to Certified</div>
                    <div class="text-4xl font-extrabold text-white mb-2"><?php echo $period_cert_rate; ?>%</div>
                    <div class="text-sm text-gray-300 font-medium">Period Certification Rate</div>
                    <div class="text-[10px] text-gray-500 uppercase mt-1">Certs Issued ÷ Course Completions (<?php echo number_format($global_completions_period); ?>)</div>
                </div>
                <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl relative hover:border-purple-500/30 transition">
                    <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-purple-400 bg-purple-500/10 px-2 py-1 rounded border border-purple-500/20">Dynamic</span></div>
                    <div class="text-xs text-purple-400 font-bold uppercase mb-2">Platform Velocity</div>
                    <div class="text-4xl font-extrabold text-white mb-2"><?php echo h($time_to_cert_display); ?></div>
                    <div class="text-sm text-gray-300 font-medium">Avg. Time to Certification</div>
                    <div class="text-[10px] text-gray-500 uppercase mt-1">From Signup to Graduation</div>
                </div>
                <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl relative hover:border-gray-500/30 transition">
                    <div class="absolute top-4 right-4"><span class="text-[9px] font-bold uppercase tracking-widest text-gray-400 bg-gray-500/10 px-2 py-1 rounded border border-gray-500/20">Dynamic</span></div>
                    <div class="text-xs text-gray-400 font-bold uppercase mb-2">Employer Interest</div>
                    <div class="text-4xl font-extrabold text-white mb-2"><?php echo number_format($verify_reqs); ?></div>
                    <div class="text-sm text-gray-300 font-medium">Verification Requests</div>
                    <div class="text-[10px] text-gray-500 uppercase mt-1">During selected period</div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
                <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl">
                    <h4 class="text-sm font-bold text-white mb-6 flex items-center gap-2"><ion-icon name="people-outline" class="text-teal-400"></ion-icon> Certifications by Source</h4>
                    <?php if (empty($cert_sources)): ?>
                        <div class="text-center py-6 text-gray-500 text-sm">No certificates issued in this period.</div>
                    <?php else: ?>
                        <div class="space-y-5">
                            <?php foreach ($cert_sources as $src): ?>
                            <div>
                                <div class="flex justify-between text-xs text-gray-300 mb-1.5 font-bold">
                                    <span><?php echo h($src['source']); ?></span>
                                    <span class="text-white"><?php echo number_format($src['c']); ?> <span class="text-[10px] text-gray-500 font-normal ml-1">(<?php echo $src['percent']; ?>%)</span></span>
                                </div>
                                <div class="w-full bg-[#1f2937] h-1.5 rounded-full overflow-hidden"><div class="bg-teal-500 h-full rounded-full" style="width: <?php echo $src['percent']; ?>%"></div></div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl">
                    <h4 class="text-sm font-bold text-white mb-6 flex items-center gap-2"><ion-icon name="book-outline" class="text-teal-400"></ion-icon> Top Certified Courses</h4>
                    <?php if (empty($cert_courses)): ?>
                        <div class="text-center py-6 text-gray-500 text-sm">No certificates issued in this period.</div>
                    <?php else: ?>
                        <div class="space-y-4">
                            <?php $rank = 1; foreach ($cert_courses as $cc):
                                $medal = ($rank == 1) ? '🏆' : (($rank == 2) ? '🥈' : (($rank == 3) ? '🥉' : '')); ?>
                            <div class="flex justify-between items-center bg-[#16181d] p-3 rounded-lg border border-[#1f2937] hover:border-gray-600 transition">
                                <div class="flex items-center gap-3">
                                    <span class="text-lg w-6 text-center"><?php echo $medal; ?></span>
                                    <span class="text-sm text-white font-bold truncate max-w-[200px] md:max-w-[250px]" title="<?php echo h($cc['title']); ?>"><?php echo h($cc['title']); ?></span>
                                </div>
                                <div class="flex items-end flex-col">
                                    <span class="text-sm font-extrabold text-white"><?php echo number_format($cc['c']); ?></span>
                                    <span class="text-[10px] text-teal-400 font-bold"><?php echo $cc['percent']; ?>% of total</span>
                                </div>
                            </div>
                            <?php $rank++; endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="bg-[#111318] border border-[#1f2937] rounded-xl overflow-hidden shadow-lg mb-8">
                <div class="flex justify-between items-center p-5 border-b border-[#1f2937]">
                    <h4 class="text-sm font-bold text-white">Recent Certificates Issued (Filtered)</h4>
                    <a href="verify-certificates.php" class="text-xs text-teal-400 font-bold hover:text-teal-300 flex items-center gap-1 transition">Verify Center <ion-icon name="arrow-forward"></ion-icon></a>
                </div>
                <div class="overflow-x-auto w-full">
                    <table class="w-full text-left text-xs whitespace-nowrap min-w-[700px]">
                        <thead>
                            <tr class="text-gray-500 border-b border-[#1f2937] bg-[#16181d]">
                                <th class="p-4 font-semibold uppercase tracking-wider">Certificate ID</th>
                                <th class="p-4 font-semibold uppercase tracking-wider">Student Name</th>
                                <th class="p-4 font-semibold uppercase tracking-wider">Course</th>
                                <th class="p-4 font-semibold uppercase tracking-wider">Source</th>
                                <th class="p-4 font-semibold uppercase tracking-wider text-right">Date Issued</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#1f2937]">
                            <?php if (!empty($recent_certs)): foreach ($recent_certs as $row):
                                $name = !empty($row['first_name']) ? trim($row['first_name'] . ' ' . $row['last_name']) : $row['username'];
                                $campus = !empty($row['acquisition_detail']) ? $row['acquisition_detail'] : (!empty($row['acquisition_source']) ? $row['acquisition_source'] : 'Direct'); ?>
                            <tr class="hover:bg-[#1f2937]/50 transition group">
                                <td class="p-4 font-mono text-teal-500 font-medium">#<?php echo h($row['certificate_code']); ?></td>
                                <td class="p-4 font-bold text-white"><?php echo h($name); ?></td>
                                <td class="p-4 text-gray-300 truncate max-w-[200px]" title="<?php echo h($row['title']); ?>"><?php echo h($row['title']); ?></td>
                                <td class="p-4"><span class="bg-[#1f2937] text-gray-300 px-2 py-1 rounded text-[10px] uppercase font-bold border border-gray-700"><?php echo h($campus); ?></span></td>
                                <td class="p-4 text-right text-gray-400"><?php echo date("M d, Y", strtotime($row['issued_at'])); ?></td>
                            </tr>
                            <?php endforeach; else: ?>
                            <tr><td colspan="5" class="p-8 text-center text-gray-500">No certificates generated in this timeframe.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- SECTION: PATH JOURNEYS -->
        <div id="path-journeys" class="mt-12 pt-4 mb-8">
            <div class="flex justify-between items-end mb-6">
                <div>
                    <h3 class="text-xl font-bold text-white tracking-wide">Path Journeys &amp; Funnels</h3>
                    <p class="text-sm text-gray-400 mt-1">Track cohort movement, velocity, and drop-offs for: <strong class="text-teal-400"><?php echo h($period_label); ?></strong>.</p>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl hover:border-blue-500/30 transition">
                    <div class="flex justify-between items-start mb-2">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-blue-400"><ion-icon name="people" class="text-xl"></ion-icon></div>
                        <span class="text-[9px] font-bold text-gray-500 uppercase tracking-widest bg-[#0f1115] px-2 py-1 rounded border border-[#1f2937]">Most Popular</span>
                    </div>
                    <div class="text-lg font-bold text-white truncate mt-2" title="<?php echo $pj_most_popular ? h($pj_most_popular['title']) : 'N/A'; ?>"><?php echo $pj_most_popular ? h($pj_most_popular['title']) : 'No Data'; ?></div>
                    <div class="text-xs text-blue-400 mt-1 font-bold"><?php echo $pj_most_popular ? number_format($pj_most_popular['enrolled']) . " enrollments" : "-"; ?></div>
                </div>
                <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl hover:border-green-500/30 transition">
                    <div class="flex justify-between items-start mb-2">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-green-400"><ion-icon name="trophy" class="text-xl"></ion-icon></div>
                        <span class="text-[9px] font-bold text-gray-500 uppercase tracking-widest bg-[#0f1115] px-2 py-1 rounded border border-[#1f2937]">&ge; 5 Enrolled</span>
                    </div>
                    <div class="text-lg font-bold text-white truncate mt-2" title="<?php echo $pj_highest_comp ? h($pj_highest_comp['title']) : 'N/A'; ?>"><?php echo $pj_highest_comp ? h($pj_highest_comp['title']) : 'Not enough data'; ?></div>
                    <div class="text-xs text-green-400 mt-1 font-bold"><?php echo $pj_highest_comp ? $pj_highest_comp['completion_rate'] . "% completed" : "-"; ?></div>
                </div>
                <div class="bg-[#111318] border border-[#1f2937] p-6 rounded-xl hover:border-purple-500/30 transition">
                    <div class="flex justify-between items-start mb-2">
                        <div class="p-2.5 bg-[#1f2937] rounded-lg text-purple-400"><ion-icon name="flash" class="text-xl"></ion-icon></div>
                        <span class="text-[9px] font-bold text-gray-500 uppercase tracking-widest bg-[#0f1115] px-2 py-1 rounded border border-[#1f2937]">&ge; 3 Grads</span>
                    </div>
                    <div class="text-lg font-bold text-white truncate mt-2" title="<?php echo $pj_fastest ? h($pj_fastest['title']) : 'N/A'; ?>"><?php echo $pj_fastest ? h($pj_fastest['title']) : 'Not enough data'; ?></div>
                    <div class="text-xs text-purple-400 mt-1 font-bold"><?php echo $pj_fastest ? "Avg. " . $pj_fastest['velocity_days'] . " days" : "-"; ?></div>
                </div>
            </div>

            <div class="bg-[#111318] border border-[#1f2937] rounded-xl overflow-hidden shadow-lg mb-6">
                <div class="p-5 border-b border-[#1f2937] bg-[#16181d] flex justify-between items-center">
                    <h4 class="text-sm font-bold text-white uppercase tracking-wider">Roadmap Performance Breakdown</h4>
                    <span class="text-xs text-gray-500">Click a row to view funnel drop-offs &amp; acquisition</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left whitespace-nowrap hub-table">
                        <thead>
                            <tr>
                                <th class="w-1/3">Learning Path</th>
                                <th class="text-center">Enrolled</th>
                                <th class="text-center">Graduates</th>
                                <th class="text-center">Avg. Time</th>
                                <th class="text-right">Completion %</th>
                                <th class="text-right pr-6">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#1f2937]">
                            <?php if (empty($path_journeys)): ?>
                                <tr><td colspan="6" class="p-8 text-center text-gray-500">No learning paths found.</td></tr>
                            <?php else: foreach ($path_journeys as $idx => $pj):
                                if ($pj['enrolled'] < 3)                   { $status = "Low Data";  $stat_cls = "bg-gray-800 text-gray-400 border-gray-700"; }
                                elseif ($pj['completion_rate'] >= 50)      { $status = "Healthy";   $stat_cls = "bg-green-500/10 text-green-400 border-green-500/20"; }
                                elseif ($pj['completion_rate'] < 15)       { $status = "Critical";  $stat_cls = "bg-red-500/10 text-red-400 border-red-500/20"; }
                                else                                       { $status = "Stable";    $stat_cls = "bg-yellow-500/10 text-yellow-400 border-yellow-500/20"; }
                            ?>
                            <tr class="hover:bg-[#16181d] transition group cursor-pointer border-b border-[#1f2937]" onclick="togglePathFunnel('path-funnel-<?php echo $idx; ?>', this)">
                                <td class="font-bold text-white text-sm">
                                    <div class="flex items-center gap-3">
                                        <ion-icon name="chevron-forward" class="text-gray-600 group-hover:text-teal-400 transition-transform duration-200 funnel-icon"></ion-icon>
                                        <span class="truncate max-w-[250px]"><?php echo h($pj['title']); ?></span>
                                    </div>
                                </td>
                                <td class="text-center text-gray-300 font-bold"><?php echo number_format($pj['enrolled']); ?></td>
                                <td class="text-center text-teal-400 font-bold"><?php echo number_format($pj['graduates']); ?></td>
                                <td class="text-center text-gray-400 text-xs"><?php echo ($pj['velocity_days'] > 0) ? $pj['velocity_days'] . " days" : "--"; ?></td>
                                <td class="text-right text-gray-300 font-bold"><?php echo $pj['completion_rate']; ?>%</td>
                                <td class="text-right pr-6"><span class="text-[9px] uppercase font-bold tracking-widest px-2 py-1 rounded border <?php echo $stat_cls; ?>"><?php echo $status; ?></span></td>
                            </tr>

                            <tr id="path-funnel-<?php echo $idx; ?>" style="display: none;" class="bg-[#0f1115] border-b border-[#1f2937] cursor-default" onclick="event.stopPropagation()">
                                <td colspan="6" class="p-6 lg:p-8 whitespace-normal">
                                    <div class="grid grid-cols-1 xl:grid-cols-2 gap-10">
                                        <!-- LEFT: funnel -->
                                        <div>
                                            <h5 class="text-[10px] font-black text-gray-500 uppercase tracking-widest mb-6 flex items-center gap-2"><ion-icon name="filter" class="text-blue-500 text-sm"></ion-icon> Cohort Drop-off Funnel</h5>
                                            <div class="space-y-4">
                                                <div class="relative">
                                                    <div class="flex justify-between text-xs mb-1"><span class="font-bold text-blue-400">Total Enrolled Cohort</span><span class="font-bold text-white"><?php echo number_format($pj['enrolled']); ?> Students</span></div>
                                                    <div class="w-full bg-[#1f2937] h-6 rounded-md overflow-hidden relative"><div class="h-full bg-blue-600/30 border border-blue-500/50 rounded-md" style="width: 100%;"></div></div>
                                                </div>
                                                <?php if (empty($pj['stages'])): ?>
                                                    <div class="text-xs text-gray-500 italic py-2">No stages defined for this roadmap.</div>
                                                <?php else: foreach ($pj['stages'] as $st):
                                                    $width_pct = ($pj['enrolled'] > 0) ? min(100, round(($st['passed'] / $pj['enrolled']) * 100)) : 0;
                                                    $is_bottleneck = ($st['drop_rate_step'] >= 20); ?>
                                                <div class="relative pl-4 border-l-2 border-[#1f2937] ml-2">
                                                    <div class="flex justify-between text-xs mb-1">
                                                        <span class="font-medium text-gray-300 truncate pr-4"><strong class="text-gray-500 mr-1"><?php echo h($st['stage_title']); ?>:</strong> <?php echo h($st['title']); ?></span>
                                                        <div class="flex items-center gap-3">
                                                            <?php if ($is_bottleneck): ?>
                                                            <span class="text-[9px] font-bold text-red-400 bg-red-500/10 px-1.5 py-0.5 rounded flex items-center gap-1"><ion-icon name="warning"></ion-icon> -<?php echo $st['drop_rate_step']; ?>% drop</span>
                                                            <?php endif; ?>
                                                            <span class="font-bold text-white"><?php echo number_format($st['passed']); ?> Passed</span>
                                                        </div>
                                                    </div>
                                                    <div class="w-full bg-[#1f2937] h-6 rounded-md overflow-hidden relative">
                                                        <div class="h-full bg-teal-500 rounded-md transition-all duration-500" style="width: <?php echo $width_pct; ?>%;"></div>
                                                        <span class="absolute right-2 top-1 text-[10px] font-bold text-white/50"><?php echo $width_pct; ?>% retained</span>
                                                    </div>
                                                </div>
                                                <?php endforeach; endif; ?>
                                            </div>
                                        </div>

                                        <!-- RIGHT: acquisition -->
                                        <div>
                                            <h5 class="text-[10px] font-black text-gray-500 uppercase tracking-widest mb-6 flex items-center gap-2"><ion-icon name="pie-chart" class="text-purple-500 text-sm"></ion-icon> Acquisition Performance Hub</h5>
                                            <div class="bg-[#111318] border border-[#1f2937] rounded-xl overflow-hidden shadow-lg">
                                                <div class="overflow-x-auto">
                                                    <table class="w-full text-left text-xs whitespace-nowrap">
                                                        <thead>
                                                            <tr class="text-[8px] font-black text-gray-500 uppercase tracking-widest border-b border-[#1f2937] bg-[#16181d]">
                                                                <th class="p-4">Source</th>
                                                                <th class="p-4 text-center">Students</th>
                                                                <th class="p-4 text-center">Started</th>
                                                                <th class="p-4 text-center">Completed</th>
                                                                <th class="p-4 text-right">Activation %</th>
                                                                <th class="p-4 text-right pr-6">Completion %</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="divide-y divide-[#1f2937]">
                                                            <?php if (empty($pj['sources'])): ?>
                                                                <tr><td colspan="6" class="p-6 text-center text-gray-500 italic">No acquisition data found.</td></tr>
                                                            <?php else: foreach ($pj['sources'] as $s_idx => $src):
                                                                $src_id = "src-" . $idx . "-" . $s_idx; ?>
                                                            <tr class="hover:bg-[#16181d] transition cursor-pointer group" onclick="toggleSourceDetails('<?php echo $src_id; ?>', this, event)">
                                                                <td class="p-4 font-bold text-gray-300">
                                                                    <span class="flex items-center gap-2"><ion-icon name="chevron-forward" class="text-gray-600 group-hover:text-teal-400 transition-transform duration-200 src-icon"></ion-icon> <?php echo h($src['source']); ?></span>
                                                                </td>
                                                                <td class="p-4 text-center font-bold text-white"><?php echo number_format($src['students']); ?></td>
                                                                <td class="p-4 text-center font-bold text-white"><?php echo number_format($src['started']); ?></td>
                                                                <td class="p-4 text-center font-bold text-white"><?php echo number_format($src['completed']); ?></td>
                                                                <td class="p-4 text-right font-black text-teal-400"><?php echo $src['activation_rate']; ?>%</td>
                                                                <td class="p-4 text-right font-black text-purple-400 pr-6"><?php echo $src['completion_rate']; ?>%</td>
                                                            </tr>
                                                            <?php foreach ($src['details'] as $det): ?>
                                                            <tr class="bg-[#0b0f19] hidden child-of-<?php echo $src_id; ?>">
                                                                <td class="p-3 pl-10 text-xs font-medium text-gray-400 border-l-2 border-[#1f2937]"><?php echo h($det['detail']); ?></td>
                                                                <td class="p-3 text-center text-xs text-gray-500"><?php echo number_format($det['students']); ?></td>
                                                                <td class="p-3 text-center text-xs text-gray-500"><?php echo number_format($det['started']); ?></td>
                                                                <td class="p-3 text-center text-xs text-gray-500"><?php echo number_format($det['completed']); ?></td>
                                                                <td class="p-3 text-right text-xs font-bold text-teal-500/70"><?php echo $det['activation_rate']; ?>%</td>
                                                                <td class="p-3 text-right text-xs font-bold text-purple-500/70 pr-6"><?php echo $det['completion_rate']; ?>%</td>
                                                            </tr>
                                                            <?php endforeach; endforeach; endif; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ALERTS & EXPORT -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-10">
                <div class="md:col-span-2 bg-[#111318] border border-[#1f2937] rounded-xl p-6 shadow-lg">
                    <h4 class="text-sm font-bold text-white uppercase tracking-wider mb-5 flex items-center gap-2"><ion-icon name="bulb" class="text-yellow-500 text-xl"></ion-icon> AI-Driven Recommendations</h4>
                    <div class="space-y-3 max-h-48 overflow-y-auto pr-2" style="scrollbar-width: thin;">
                        <?php if (empty($path_alerts)): ?>
                            <div class="bg-green-500/10 border border-green-500/20 text-green-400 p-4 rounded-xl flex items-start gap-3 text-sm">
                                <ion-icon name="checkmark-circle" class="text-xl shrink-0 mt-0.5"></ion-icon>
                                <span>All roadmaps are performing healthily. No critical bottlenecks detected for this cohort period.</span>
                            </div>
                        <?php else: foreach ($path_alerts as $alert):
                            $bg = ($alert['type'] == 'critical') ? 'bg-red-500/10 border-red-500/20 text-red-400' : 'bg-orange-500/10 border-orange-500/20 text-orange-400';
                            $aicon = ($alert['type'] == 'critical') ? 'alert-circle' : 'warning'; ?>
                            <div class="border <?php echo $bg; ?> p-4 rounded-xl flex items-start gap-3 text-sm transition hover:opacity-80">
                                <ion-icon name="<?php echo $aicon; ?>" class="text-xl shrink-0 mt-0.5"></ion-icon>
                                <span class="leading-relaxed"><?php echo $alert['text']; ?></span>
                            </div>
                        <?php endforeach; endif; ?>
                    </div>
                </div>

                <div class="md:col-span-1 bg-[#111318] border border-[#1f2937] rounded-xl p-6 shadow-lg flex flex-col justify-center">
                    <div class="text-center mb-6">
                        <div class="w-16 h-16 bg-blue-500/10 text-blue-500 rounded-full flex items-center justify-center text-3xl mx-auto mb-4"><ion-icon name="cloud-download"></ion-icon></div>
                        <h4 class="text-white font-bold text-base">Export Funnel Data</h4>
                        <p class="text-xs text-gray-400 mt-1.5">Download this exact cohort report as a CSV for offline analysis.</p>
                    </div>
                    <a href="<?php echo h(qs(['export_journeys' => 1])); ?>" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-3.5 rounded-xl transition flex items-center justify-center gap-2 shadow-lg shadow-blue-500/20">
                        <ion-icon name="download-outline" class="text-lg"></ion-icon> Download Report
                    </a>
                </div>
            </div>
        </div>

        <!-- SECTION: OPERATIONAL INSIGHTS -->
        <div id="insights" class="mt-8 mb-10 pt-4">
            <div class="bg-[#111318] border border-[#1f2937] rounded-xl p-6 lg:p-8">
                <div class="flex justify-between items-start mb-6">
                    <h3 class="text-lg font-bold text-white flex items-center gap-2"><ion-icon name="flash" class="text-teal-400"></ion-icon> Operational Insights</h3>
                    <span class="text-xs text-gray-500"><?php echo h($period_label); ?></span>
                </div>

                <div class="space-y-4">
                    <?php foreach ($insights_data as $ins):
                        $sty = $ins_styles[$ins['color']] ?? $ins_styles['cyan']; ?>
                    <div class="relative bg-[#0f1115] border border-[#1f2937] rounded-lg p-5 pl-6 group transition <?php echo $sty[2]; ?>">
                        <div class="absolute left-0 top-2 bottom-2 w-1 <?php echo $sty[0]; ?> rounded-r-full"></div>
                        <div class="flex items-start gap-3">
                            <ion-icon name="<?php echo h($ins['icon']); ?>" class="text-xl mt-0.5 <?php echo $sty[1]; ?>"></ion-icon>
                            <div>
                                <h4 class="text-sm font-bold text-white mb-1"><?php echo h($ins['title']); ?></h4>
                                <p class="text-sm text-gray-400 leading-relaxed"><?php echo $ins['text']; ?></p>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- PERIOD SUMMARY -->
                <div class="mt-8 pt-6 border-t border-[#1f2937]">
                    <h4 class="text-sm font-bold text-white mb-6">Period Summary <span class="text-[10px] text-gray-500 font-normal ml-2 uppercase tracking-wide border border-gray-700 px-2 py-1 rounded"><?php echo h($period_short); ?></span></h4>
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-4 text-center">
                        <div class="bg-[#0f1115] p-4 rounded-xl border border-[#1f2937]/50 hover:border-green-500/30 transition">
                            <div class="text-2xl font-extrabold text-green-400 mb-1"><?php echo number_format($acq_total); ?></div>
                            <div class="text-xs text-gray-400 font-medium">New Students</div>
                            <div class="text-[9px] text-gray-600 mt-1 uppercase">Registered in period</div>
                        </div>
                        <div class="bg-[#0f1115] p-4 rounded-xl border border-[#1f2937]/50 hover:border-blue-500/30 transition">
                            <div class="text-2xl font-extrabold text-blue-400 mb-1"><?php echo number_format($active_users_period); ?></div>
                            <div class="text-xs text-gray-400 font-medium">Active Learners</div>
                            <div class="text-[9px] text-gray-600 mt-1 uppercase">Engaged in period</div>
                        </div>
                        <div class="bg-[#0f1115] p-4 rounded-xl border border-[#1f2937]/50 hover:border-purple-500/30 transition">
                            <div class="text-2xl font-extrabold text-purple-400 mb-1"><?php echo number_format($global_completions_period); ?></div>
                            <div class="text-xs text-gray-400 font-medium">Completions</div>
                            <div class="text-[9px] text-gray-600 mt-1 uppercase">Courses finished globally</div>
                        </div>
                        <div class="bg-[#0f1115] p-4 rounded-xl border border-[#1f2937]/50 hover:border-yellow-500/30 transition">
                            <div class="text-2xl font-extrabold text-yellow-400 mb-1"><?php echo number_format($cert_period); ?></div>
                            <div class="text-xs text-gray-400 font-medium">Certificates</div>
                            <div class="text-[9px] text-gray-600 mt-1 uppercase">Issued in period</div>
                        </div>
                    </div>
                </div>

                <!-- RECOMMENDED ACTIONS -->
                <div class="mt-8">
                    <h4 class="text-sm font-bold text-white mb-4">Recommended Actions</h4>
                    <div class="space-y-3">
                        <?php if (empty($action_alerts)): ?>
                            <div class="flex items-start gap-3 bg-green-900/10 border border-green-500/20 p-4 rounded-lg">
                                <div class="p-1.5 bg-green-500/20 rounded-md text-green-400 mt-0.5"><ion-icon name="checkmark-done" class="text-lg"></ion-icon></div>
                                <div>
                                    <span class="block text-sm font-bold text-green-400">All Systems Healthy</span>
                                    <span class="block text-sm text-gray-400 mt-1">All core metrics are performing at or above target thresholds for this period. No immediate action required.</span>
                                </div>
                            </div>
                        <?php else: foreach ($action_alerts as $alert):
                            $as = $alert_styles[$alert['color']] ?? $alert_styles['yellow']; ?>
                            <div class="flex items-start gap-3 <?php echo $as[0]; ?> border <?php echo $as[1]; ?> p-4 rounded-lg transition hover:bg-[#16181d]">
                                <div class="p-1.5 <?php echo $as[2]; ?> rounded-md <?php echo $as[3]; ?> mt-0.5 shadow-sm"><ion-icon name="<?php echo h($alert['icon']); ?>" class="text-lg"></ion-icon></div>
                                <span class="text-sm text-gray-300 leading-relaxed pt-1"><?php echo $alert['text']; ?></span>
                            </div>
                        <?php endforeach; endif; ?>
                    </div>
                </div>
            </div>
        </div>

    </div><!-- /.main-content -->

    <!-- Scripts (versions pinned, icon bundle is the modern ESM build, UIkit removed – it was only used by a dropdown that never had its CSS) -->
    <script type="module" src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.esm.js"></script>
    <script nomodule src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>

    <script>
        function setActive(el) {
            document.querySelectorAll('.sidebar-link').forEach(a => a.classList.remove('active'));
            el.classList.add('active');
        }

        document.addEventListener('DOMContentLoaded', function () {
            if (typeof Chart === 'undefined') return;
            Chart.defaults.color = '#6b7280';

            const axisOpts = {
                x: { ticks: { color: '#6b7280', maxTicksLimit: 8 }, grid: { display: false } },
                y: { ticks: { color: '#6b7280', precision: 0 }, grid: { color: '#1f2937' }, beginAtZero: true }
            };
            const labels = <?php echo jsj($timeline_labels); ?>;

            // 1. GROWTH TRENDS
            const g = document.getElementById('growthChart');
            if (g) new Chart(g.getContext('2d'), {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [
                        { label: 'New Students', data: <?php echo jsj($timeline_new_students); ?>, borderColor: '#2dd4bf', backgroundColor: 'transparent', tension: 0.4, pointRadius: 2 },
                        { label: 'Active Users', data: <?php echo jsj($timeline_active_users); ?>, borderColor: '#3b82f6', backgroundColor: 'transparent', tension: 0.4, pointRadius: 2 },
                        { label: 'Lessons Completed', data: <?php echo jsj($timeline_completions); ?>, borderColor: '#a855f7', backgroundColor: 'transparent', tension: 0.4, pointRadius: 2 }
                    ]
                },
                options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false }, plugins: { legend: { display: false } }, scales: axisOpts }
            });

            // 2. LESSON COMPLETIONS
            const c = document.getElementById('completionChart');
            if (c) new Chart(c.getContext('2d'), {
                type: 'bar',
                data: { labels: labels, datasets: [{ label: 'Lessons Completed', data: <?php echo jsj($timeline_completions); ?>, backgroundColor: '#fbbf24', borderRadius: 4 }] },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: axisOpts }
            });

            // 3. ACQUISITION DONUT
            const s = document.getElementById('sourceChart');
            if (s) new Chart(s.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: <?php echo jsj($chart_labels); ?>,
                    datasets: [{ data: <?php echo jsj($chart_data); ?>, backgroundColor: <?php echo jsj($chart_colors); ?>, borderWidth: 0, hoverOffset: 4 }]
                },
                options: {
                    responsive: true, maintainAspectRatio: false, cutout: '65%',
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: '#111318', titleColor: '#fff', bodyColor: '#e5e7eb', borderColor: '#374151', borderWidth: 1, padding: 12,
                            callbacks: {
                                label: function (ctx) {
                                    const total = ctx.dataset.data.reduce((a, b) => a + b, 0);
                                    const pct = total ? Math.round((ctx.raw / total) * 100) : 0;
                                    return (ctx.label || '') + ': ' + ctx.raw + ' (' + pct + '%)';
                                }
                            }
                        }
                    }
                }
            });
        });

        // Generic expandable hub rows
        function toggleHubRow(rowId, headerEl) {
            const content = document.getElementById(rowId);
            const icon = headerEl.querySelector('ion-icon[name*="chevron"]');
            const open = (content.style.display === 'none' || content.style.display === '');
            content.style.display = open ? 'block' : 'none';
            if (icon) icon.style.transform = open ? 'rotate(90deg)' : 'rotate(0deg)';
        }

        // Hub sort dropdown
        function toggleSortMenu(e) {
            e.stopPropagation();
            document.getElementById('hubSortMenu').classList.toggle('hidden');
        }
        document.addEventListener('click', function () {
            const m = document.getElementById('hubSortMenu');
            if (m) m.classList.add('hidden');
        });

        // Custom date toggle
        function handleFilterChange(select) {
            const box = document.getElementById('customDateRange');
            if (select.value === 'custom') {
                box.classList.remove('hidden');
                box.classList.add('flex');
            } else {
                box.classList.add('hidden');
                document.getElementById('filterForm').submit();
            }
        }

        // Smart header scroll observer
        const filterBar = document.getElementById('topFilterBar');
        window.addEventListener('scroll', function () {
            if (window.scrollY > 20) filterBar.classList.add('scrolled');
            else filterBar.classList.remove('scrolled');
        }, { passive: true });

        // Path funnel toggle
        function togglePathFunnel(rowId, headerEl) {
            const content = document.getElementById(rowId);
            const icon = headerEl.querySelector('.funnel-icon');
            const open = (content.style.display === 'none' || content.style.display === '');
            content.style.display = open ? 'table-row' : 'none';
            if (icon) icon.style.transform = open ? 'rotate(90deg)' : 'rotate(0deg)';
            headerEl.classList.toggle('bg-[#16181d]', open);
        }

        // Nested source details toggle
        function toggleSourceDetails(srcId, rowEl, event) {
            event.stopPropagation();
            const icon = rowEl.querySelector('.src-icon');
            const children = document.querySelectorAll('.child-of-' + srcId);
            if (!children.length) return;
            const opening = children[0].classList.contains('hidden');
            children.forEach(ch => ch.classList.toggle('hidden', !opening));
            if (icon) icon.style.transform = opening ? 'rotate(90deg)' : 'rotate(0deg)';
            rowEl.classList.toggle('bg-[#16181d]', opening);
        }

        // Course review toggle
        function toggleCourseReview(rowId, cardEl) {
            const content = document.getElementById(rowId);
            const icon = cardEl.querySelector('.review-icon');
            const open = (content.style.display === 'none' || content.style.display === '');
            content.style.display = open ? 'block' : 'none';
            if (icon) icon.style.transform = open ? 'rotate(90deg)' : 'rotate(0deg)';
            cardEl.classList.toggle('border-gray-500', open);
        }
    </script>
</body>
</html>