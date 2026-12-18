<?php
// includes/recommendation_helper.php

/**
 * Smart Recommendation Engine
 * 
 * @param mysqli $conn               Database connection
 * @param int    $user_id            Logged-in student ID
 * @param int    $trigger_course_id  Specific course just finished (0 for dashboard auto-detect)
 * @param int    $limit              Number of recommendations needed (default 2)
 * @return array                     List of recommended items (courses or learning paths)
 */
function get_smart_recommendations($conn, $user_id = 0, $trigger_course_id = 0, $limit = 2) {
    $recommendations = [];
    $user_id = intval($user_id);
    $trigger_course_id = intval($trigger_course_id);
    $limit = intval($limit);

    // -------------------------------------------------------------
    // STEP 1: Determine the Trigger Course
    // -------------------------------------------------------------
    // If not provided (like on Dashboard), find student's latest completed course
    if ($trigger_course_id <= 0 && $user_id > 0) {
        $last_cert_query = $conn->query("
            SELECT course_id 
            FROM certificates 
            WHERE user_id = $user_id 
            ORDER BY issued_at DESC 
            LIMIT 1
        ");
        if ($last_cert_query && $last_cert_query->num_rows > 0) {
            $trigger_course_id = intval($last_cert_query->fetch_assoc()['course_id']);
        }
    }

    // -------------------------------------------------------------
    // STEP 2: Query the Recommendation Rules
    // -------------------------------------------------------------
    if ($trigger_course_id > 0) {
        $rule_sql = "
            SELECT r.*,
                   c.id AS c_id, c.title AS c_title, c.thumbnail AS c_thumb, c.level AS c_level, c.price AS c_price,
                   lp.id AS lp_id, lp.title AS lp_title, lp.level AS lp_level, lp.estimated_duration AS lp_duration
            FROM course_recommendation_rules r
            LEFT JOIN courses c ON r.recommended_course_id = c.id AND c.status = 'Active'
            LEFT JOIN learning_paths lp ON r.recommended_path_id = lp.id AND lp.is_active = 1
            WHERE r.trigger_course_id = $trigger_course_id
            ORDER BY r.priority_order ASC
        ";
        $rule_res = $conn->query($rule_sql);

        if ($rule_res && $rule_res->num_rows > 0) {
            while ($rule = $rule_res->fetch_assoc()) {
                if (count($recommendations) >= $limit) break;

                // Case A: Rule recommends a COURSE
                if (!empty($rule['recommended_course_id']) && !empty($rule['c_title'])) {
                    $rec_cid = intval($rule['recommended_course_id']);

                    // DEDUPLICATION: Skip if student already completed or enrolled
                    if ($user_id > 0) {
                        $already_enrolled = $conn->query("
                            SELECT id FROM enrollments 
                            WHERE user_id = $user_id AND course_id = $rec_cid
                        ")->num_rows > 0;

                        $already_certified = $conn->query("
                            SELECT id FROM certificates 
                            WHERE user_id = $user_id AND course_id = $rec_cid
                        ")->num_rows > 0;

                        if ($already_enrolled || $already_certified) {
                            continue; // Move to next priority rule
                        }
                    }

                    $recommendations[] = [
                        'type'        => 'course',
                        'id'          => $rec_cid,
                        'title'       => $rule['c_title'],
                        'thumbnail'   => $rule['c_thumb'],
                        'level'       => $rule['c_level'] ?? 'Beginner',
                        'meta'        => ($rule['c_price'] > 0) ? '$' . number_format($rule['c_price'], 2) : 'Free',
                        'badge'       => 'Recommended Next',
                        'url'         => 'course-details.php?id=' . $rec_cid
                    ];
                }

                // Case B: Rule recommends a LEARNING PATH
                elseif (!empty($rule['recommended_path_id']) && !empty($rule['lp_title'])) {
                    $rec_lpid = intval($rule['recommended_path_id']);

                    // DEDUPLICATION: Skip if student is already on this path
                    if ($user_id > 0) {
                        $current_path_id = $conn->query("
                            SELECT assigned_learning_path_id 
                            FROM users 
                            WHERE id = $user_id
                        ")->fetch_assoc()['assigned_learning_path_id'] ?? 0;

                        if (intval($current_path_id) === $rec_lpid) {
                            continue; // Already on this path
                        }
                    }

                    $recommendations[] = [
                        'type'        => 'path',
                        'id'          => $rec_lpid,
                        'title'       => $rule['lp_title'],
                        'thumbnail'   => 'assets/images/courses/img-1.jpg',
                        'level'       => $rule['lp_level'] ?? 'Career Track',
                        'meta'        => $rule['lp_duration'] ?? 'Roadmap',
                        'badge'       => 'Recommended Roadmap',
                        'url'         => 'learning-path.php?id=' . $rec_lpid
                    ];
                }
            }
        }
    }

    // -------------------------------------------------------------
    // STEP 3: Fallback Safety (Fill remaining slots)
    // -------------------------------------------------------------
    // If rules gave fewer results than $limit, backfill with popular active courses
    $needed = $limit - count($recommendations);
    if ($needed > 0) {
        $exclude_ids = [];
        foreach ($recommendations as $r) {
            if ($r['type'] === 'course') $exclude_ids[] = intval($r['id']);
        }
        if ($trigger_course_id > 0) $exclude_ids[] = $trigger_course_id;

        $exclude_sql = !empty($exclude_ids) ? "AND c.id NOT IN (" . implode(',', $exclude_ids) . ")" : "";
        
        // Also exclude courses user already enrolled in if logged in
        $user_exclude_sql = ($user_id > 0) ? "AND c.id NOT IN (SELECT course_id FROM enrollments WHERE user_id = $user_id)" : "";

        $fallback_sql = "
            SELECT c.id, c.title, c.thumbnail, c.level, c.price,
                   (SELECT COUNT(*) FROM enrollments WHERE course_id = c.id) AS enrolled_count
            FROM courses c
            WHERE c.status = 'Active' 
            $exclude_sql
            $user_exclude_sql
            ORDER BY enrolled_count DESC, c.id DESC
            LIMIT $needed
        ";
        $fallback_res = $conn->query($fallback_sql);

        // If strict exclusion returned empty (user enrolled in everything), relax user exclusion
        if ((!$fallback_res || $fallback_res->num_rows == 0) && $user_id > 0) {
            $fallback_sql = "
                SELECT c.id, c.title, c.thumbnail, c.level, c.price,
                       (SELECT COUNT(*) FROM enrollments WHERE course_id = c.id) AS enrolled_count
                FROM courses c
                WHERE c.status = 'Active' $exclude_sql
                ORDER BY enrolled_count DESC
                LIMIT $needed
            ";
            $fallback_res = $conn->query($fallback_sql);
        }

        if ($fallback_res && $fallback_res->num_rows > 0) {
            while ($fb = $fallback_res->fetch_assoc()) {
                $recommendations[] = [
                    'type'        => 'course',
                    'id'          => intval($fb['id']),
                    'title'       => $fb['title'],
                    'thumbnail'   => $fb['thumbnail'],
                    'level'       => $fb['level'] ?? 'Beginner',
                    'meta'        => ($fb['price'] > 0) ? '$' . number_format($fb['price'], 2) : 'Free',
                    'badge'       => 'Popular Course',
                    'url'         => 'course-details.php?id=' . intval($fb['id'])
                ];
            }
        }
    }

    return $recommendations;
}