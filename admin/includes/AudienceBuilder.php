<?php
// admin/includes/AudienceBuilder.php
// Translates JSON logic rules into secure SQL queries for the CRM.

class AudienceBuilder {
    
    /**
     * Parse JSON rules and return a secure SQL WHERE clause
     * 
     * @param string $json_rules The JSON string from the saved_audiences table
     * @param mysqli $conn The database connection for escaping strings
     * @return string The SQL WHERE clause
     */
    public static function buildQuery($json_rules, $conn) {
        $rules = json_decode($json_rules, true);
        
        // Base Rule: Always target active students by default
        $sql_parts = ["role = 'Student'", "status = 'Active'"];

        // If JSON is invalid or empty, return the base rule
        if (!$rules || !is_array($rules)) {
            return implode(' AND ', $sql_parts);
        }

        foreach ($rules as $rule) {
            $field = $rule['field'] ?? '';
            $operator = $rule['operator'] ?? '=';
            $value = $conn->real_escape_string($rule['value'] ?? '');

            // Ensure operator is safe (White-listing)
            $allowed_ops = ['=', '!=', '>', '<', '>=', '<=', 'LIKE'];
            if (!in_array($operator, $allowed_ops)) {
                $operator = '='; 
            }

            // Route the logic based on the field type
            switch ($field) {
                // 1. STANDARD DEMOGRAPHICS
                case 'country':
                case 'user_goal':
                case 'interest_area':
                case 'acquisition_source':
                    if ($operator === 'LIKE') {
                        $sql_parts[] = "$field LIKE '%$value%'";
                    } else {
                        $sql_parts[] = "$field $operator '$value'";
                    }
                    break;

                // 2. LEARNING PATHS
                case 'learning_path':
                    $sql_parts[] = "EXISTS (SELECT 1 FROM user_learning_paths WHERE user_id = users.id AND path_id = " . intval($value) . " AND status = 'Active')";
                    break;

                // 3. INACTIVITY / RETENTION
                case 'inactive_days':
                    $days = intval($value);
                    $sql_parts[] = "last_login < (NOW() - INTERVAL $days DAY)";
                    break;

                // 4. REGISTRATION DATES
                case 'registered_last_x_days':
                    $days = intval($value);
                    $sql_parts[] = "created_at >= (NOW() - INTERVAL $days DAY)";
                    break;
                case 'registered_older_than_x_days':
                    $days = intval($value);
                    $sql_parts[] = "created_at <= (NOW() - INTERVAL $days DAY)";
                    break;

                // 5. COURSE BEHAVIOR (Complex Subqueries)
                case 'course_started':
                    $cid = intval($value);
                    $sql_parts[] = "EXISTS (SELECT 1 FROM enrollments WHERE user_id = users.id AND course_id = $cid)";
                    break;

                case 'course_not_started':
                    $cid = intval($value);
                    $sql_parts[] = "NOT EXISTS (SELECT 1 FROM enrollments WHERE user_id = users.id AND course_id = $cid)";
                    break;

                case 'course_completed':
                    $cid = intval($value);
                    $sql_parts[] = "EXISTS (SELECT 1 FROM certificates WHERE user_id = users.id AND course_id = $cid)";
                    break;

                case 'course_abandoned':
                    // Abandoned = Enrolled, but no certificate, AND haven't logged in for 14 days
                    $cid = intval($value);
                    $sql_parts[] = "EXISTS (SELECT 1 FROM enrollments WHERE user_id = users.id AND course_id = $cid) 
                                    AND NOT EXISTS (SELECT 1 FROM certificates WHERE user_id = users.id AND course_id = $cid) 
                                    AND last_login < (NOW() - INTERVAL 14 DAY)";
                    break;

                // 6. GLOBAL CERTIFICATION
                case 'has_certificate':
                    if (strtolower($value) === 'yes') {
                        $sql_parts[] = "EXISTS (SELECT 1 FROM certificates WHERE user_id = users.id)";
                    } elseif (strtolower($value) === 'no') {
                        $sql_parts[] = "NOT EXISTS (SELECT 1 FROM certificates WHERE user_id = users.id)";
                    }
                    break;
            }
        }

        // Combine all rules with AND
        return implode(' AND ', $sql_parts);
    }
}
?>