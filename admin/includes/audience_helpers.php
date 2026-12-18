<?php
// Shared audience logic: used by campaign_builder.php (count/export) and process_campaign.php (send)

// SQL fragments for "has / doesn't have a phone number"
const PHONE_PRESENT = "(phone_number IS NOT NULL AND TRIM(phone_number) <> '')";
const PHONE_MISSING = "(phone_number IS NULL OR TRIM(phone_number) = '')";

/**
 * Turns a phone number as typed by a user into WhatsApp international format (digits only).
 * 0803 123 4567 -> 2348031234567 | +234 803 123 4567 -> 2348031234567 | 8031234567 -> 2348031234567
 */
function normalize_phone($raw, $cc = '234') {
    $d = preg_replace('/\D+/', '', (string)$raw);
    if ($d === '') return '';
    if (strpos($d, '00') === 0) {                       // 00234...
        $d = substr($d, 2);
    } elseif (strpos($d, '0') === 0) {                  // 0803...
        $d = $cc . substr($d, 1);
    } elseif (strlen($d) === 10) {                      // 803... (no leading zero)
        $d = $cc . $d;
    }
    if (strpos($d, $cc . '0') === 0) {                  // 2340803... (stray zero after country code)
        $d = $cc . substr($d, strlen($cc) + 1);
    }
    return $d;
}

/**
 * SMART QUERY BUILDER (used by the live counter, the email blast and the CSV export)
 */
function build_audience_query($params, $conn) {
    // Base rule: Only active students
    $where = "role = 'Student' AND status = 'Active'";

    // Onboarding data
    if (!empty($params['goal']))     $where .= " AND user_goal = '" . $conn->real_escape_string($params['goal']) . "'";
    if (!empty($params['path']))     $where .= " AND assigned_learning_path_id = " . intval($params['path']);
    if (!empty($params['interest'])) $where .= " AND interest_area = '" . $conn->real_escape_string($params['interest']) . "'";

    // Inactivity / win-back
    if (!empty($params['inactive'])) {
        if ($params['inactive'] === 'never') {
            $where .= " AND last_login IS NULL";
        } else {
            $days = intval($params['inactive']);
            if ($days > 0) $where .= " AND last_login < (NOW() - INTERVAL $days DAY)";
        }
    }

    // Registration date range (swap if the admin picked them backwards)
    $rs = $params['reg_start'] ?? '';
    $re = $params['reg_end'] ?? '';
    if ($rs && $re && $rs > $re) { [$rs, $re] = [$re, $rs]; }
    if ($rs && $re) {
        $where .= " AND created_at BETWEEN '" . $conn->real_escape_string($rs) . " 00:00:00' AND '" . $conn->real_escape_string($re) . " 23:59:59'";
    } elseif ($rs) {
        $where .= " AND created_at >= '" . $conn->real_escape_string($rs) . " 00:00:00'";
    } elseif ($re) {
        $where .= " AND created_at <= '" . $conn->real_escape_string($re) . " 23:59:59'";
    }

    // Course progress. course_id = "any" means ANY course on the platform.
    if (!empty($params['course_id'])) {
        $c_status = !empty($params['course_status']) ? $params['course_status'] : 'started';
        $any      = ($params['course_id'] === 'any');
        $cid      = $any ? 0 : intval($params['course_id']);

        // Scoped sub-conditions
        $enrolled = $any
            ? "EXISTS (SELECT 1 FROM enrollments e WHERE e.user_id = users.id)"
            : "EXISTS (SELECT 1 FROM enrollments e WHERE e.user_id = users.id AND e.course_id = $cid)";
        $certified = $any
            ? "EXISTS (SELECT 1 FROM certificates c WHERE c.user_id = users.id)"
            : "EXISTS (SELECT 1 FROM certificates c WHERE c.user_id = users.id AND c.course_id = $cid)";
        // Enrolled in at least one course (or the chosen course) that is NOT yet certified
        $unfinished = $any
            ? "EXISTS (SELECT 1 FROM enrollments e WHERE e.user_id = users.id
                       AND NOT EXISTS (SELECT 1 FROM certificates c WHERE c.user_id = e.user_id AND c.course_id = e.course_id))"
            : "($enrolled AND NOT $certified)";

        switch ($c_status) {
            case 'started':     $where .= " AND $enrolled"; break;
            case 'in_progress': $where .= " AND $unfinished"; break;
            case 'not_started': $where .= " AND NOT $enrolled"; break;
            case 'completed':   $where .= " AND $certified"; break;
            case 'abandoned':   $where .= " AND $unfinished AND last_login < (NOW() - INTERVAL 14 DAY)"; break;
        }
    }

    // Has ANY certificate (alumni)
    if (!empty($params['is_certified'])) {
        if ($params['is_certified'] === 'yes') {
            $where .= " AND EXISTS (SELECT 1 FROM certificates WHERE user_id = users.id)";
        } elseif ($params['is_certified'] === 'no') {
            $where .= " AND NOT EXISTS (SELECT 1 FROM certificates WHERE user_id = users.id)";
        }
    }

    // Contact reach (WhatsApp readiness)
    if (!empty($params['reach'])) {
        if ($params['reach'] === 'phone')    $where .= " AND " . PHONE_PRESENT;
        if ($params['reach'] === 'no_phone') $where .= " AND " . PHONE_MISSING;
    }

    return $where;
}