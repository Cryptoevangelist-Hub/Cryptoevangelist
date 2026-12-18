<?php
// admin/includes/WorkflowEngine.php
// Manages user states and dynamic exit criteria for multi-step automations.

class WorkflowEngine {

    /**
     * Evaluates if a user has met the goal of the workflow and should be removed early.
     * 
     * @param int $user_id
     * @param string $trigger_type (e.g., 'course_started', 'inactivity')
     * @param int $trigger_target_id (e.g., Course ID)
     * @param mysqli $conn
     * @return bool True if they should exit, False if they should continue
     */
    public static function shouldExitEarly($user_id, $trigger_type, $trigger_target_id, $conn) {
        
        switch ($trigger_type) {
            
            case 'course_not_started':
                // GOAL: Get them to start the course.
                // EXIT IF: They have an enrollment record for this course.
                $stmt = $conn->prepare("SELECT id FROM enrollments WHERE user_id = ? AND course_id = ?");
                $stmt->bind_param("ii", $user_id, $trigger_target_id);
                $stmt->execute();
                if ($stmt->get_result()->num_rows > 0) return true; // Goal achieved, exit!
                break;

            case 'course_started':
                // GOAL: Get them to finish the course.
                // EXIT IF: They have generated a certificate for this course.
                $stmt = $conn->prepare("SELECT id FROM certificates WHERE user_id = ? AND course_id = ?");
                $stmt->bind_param("ii", $user_id, $trigger_target_id);
                $stmt->execute();
                if ($stmt->get_result()->num_rows > 0) return true; // Goal achieved, exit!
                break;

            case 'inactivity':
                // GOAL: Get them to log back in.
                // EXIT IF: Their last_login is within the last 24 hours.
                $stmt = $conn->prepare("SELECT id FROM users WHERE id = ? AND last_login > (NOW() - INTERVAL 1 DAY)");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                if ($stmt->get_result()->num_rows > 0) return true; // Goal achieved, exit!
                break;

            case 'user_registered':
            case 'course_completed':
                // These are linear workflows (e.g., Welcome Sequences or Upsell Sequences).
                // There is no specific "Early Exit" goal for these, they just play out until the end.
                return false; 
                break;
        }

        // If no criteria matched, do not exit early
        return false; 
    }

    /**
     * Adds a user to a workflow (Starts them at Step 1)
     */
    public static function enrollUserInWorkflow($user_id, $workflow_id, $conn) {
        // Find Step 1 of this workflow
        $step_res = $conn->query("SELECT id, delay_value, delay_unit FROM workflow_steps WHERE workflow_id = $workflow_id ORDER BY step_order ASC LIMIT 1");
        
        if ($step_res && $step_res->num_rows > 0) {
            $step = $step_res->fetch_assoc();
            $step_id = $step['id'];
            
           // Calculate when Step 1 should fire
            $safe_unit = rtrim(strtoupper($step['delay_unit']), 'S');
            $delay_sql = "DATE_ADD(NOW(), INTERVAL {$step['delay_value']} $safe_unit)";

            // Insert into tracking state table (Ignore if they are already in it)
            $conn->query("INSERT IGNORE INTO user_workflow_states (user_id, workflow_id, current_step_id, status, next_action_time) 
                          VALUES ($user_id, $workflow_id, $step_id, 'active', $delay_sql)");
        }
    }
}
?>