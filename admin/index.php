<?php
// admin/index.php
// This file exists solely to catch people typing /admin/ 

require_once '../db.php'; 
// The 'Watchdog' code inside db.php will automatically:
// 1. Kick Guests to Login
// 2. Kick Students to Student Dashboard
// 3. Allow Admins to pass through

// If we are still here, we are an Admin. Go to Dashboard.
header("Location: dashboard.php");
exit;
?>