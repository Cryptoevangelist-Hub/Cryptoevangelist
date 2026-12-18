<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// 1. SECURITY: Admin Only
if ($_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

// 2. TIME FILTER LOGIC
$days = isset($_GET['days']) ? intval($_GET['days']) : 30;
$date_filter = "created_at >= (NOW() - INTERVAL $days DAY)";

// 3. CORE METRICS ENGINE (Phase 16 - Part 1)
$metrics_sql = "
    SELECT 
        COUNT(*) as total_attempts,
        COALESCE(SUM(CASE WHEN status IN ('sent', 'delivered', 'read') THEN 1 ELSE 0 END), 0) as total_delivered,
        COALESCE(SUM(CASE WHEN opened_at IS NOT NULL THEN 1 ELSE 0 END), 0) as total_opened,
        COALESCE(SUM(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END), 0) as total_clicked,
        COALESCE(SUM(CASE WHEN status IN ('failed', 'bounced') THEN 1 ELSE 0 END), 0) as total_failed,
        COALESCE(SUM(CASE WHEN channel = 'whatsapp' THEN 1 ELSE 0 END), 0) as wa_total,
        COALESCE(SUM(CASE WHEN channel = 'email' THEN 1 ELSE 0 END), 0) as email_total
    FROM communication_logs
    WHERE $date_filter
";
$metrics = $conn->query($metrics_sql)->fetch_assoc() ?: [];
foreach (['total_attempts', 'total_delivered', 'total_opened', 'total_clicked', 'total_failed', 'wa_total', 'email_total'] as $mk) {
    $metrics[$mk] = (int)($metrics[$mk] ?? 0);
}

// Prevent division by zero errors
$total_attempts  = max($metrics['total_attempts'], 1);
$total_delivered = max($metrics['total_delivered'], 1);
$total_opened    = max($metrics['total_opened'], 1);

// Calculate True Rates
$delivery_rate = round(($metrics['total_delivered'] / $total_attempts) * 100, 1);
$open_rate = round(($metrics['total_opened'] / $total_delivered) * 100, 1);
$click_to_open_rate = round(($metrics['total_clicked'] / $total_opened) * 100, 1); // CTOR: Clicks divided by Opens
$failure_rate = round(($metrics['total_failed'] / $total_attempts) * 100, 1);

// 4. CAMPAIGN CONVERSION ENGINE (Phase 16 - Part 2)
// Calculates performance per campaign, strictly enforcing post-open/click enrollments
$campaign_sql = "
    SELECT 
        c.id, c.name, c.channel, c.status, c.created_at as launch_date,
        COUNT(cl.id) as total_sent,
        COALESCE(SUM(CASE WHEN cl.opened_at IS NOT NULL THEN 1 ELSE 0 END), 0) as total_opened,
        COALESCE(SUM(CASE WHEN cl.clicked_at IS NOT NULL THEN 1 ELSE 0 END), 0) as total_clicked,
        (
            SELECT COUNT(DISTINCT e.user_id) 
            FROM enrollments e 
            JOIN communication_logs cl_conv ON e.user_id = cl_conv.user_id
            WHERE cl_conv.campaign_id = c.id 
              AND (cl_conv.opened_at IS NOT NULL OR cl_conv.clicked_at IS NOT NULL)
              AND e.enrolled_at >= COALESCE(cl_conv.clicked_at, cl_conv.opened_at) 
              AND e.enrolled_at <= DATE_ADD(COALESCE(cl_conv.clicked_at, cl_conv.opened_at), INTERVAL 24 HOUR)
        ) as conversions
    FROM campaigns c
    LEFT JOIN communication_logs cl ON c.id = cl.campaign_id
    WHERE c.created_at >= (NOW() - INTERVAL $days DAY) AND c.status != 'draft'
    GROUP BY c.id
    ORDER BY c.created_at DESC
";
$campaign_stats = $conn->query($campaign_sql);
// 5. SUBSCRIBER HEALTH METRICS (Phase A - Part 3)
// Calculates the total audience size, 30-day activity, and unsubscribe rates.
$sub_sql = "
    SELECT 
        COUNT(*) as total_subs,
        COALESCE(SUM(CASE WHEN status = 'Active' AND last_login >= (NOW() - INTERVAL 30 DAY) THEN 1 ELSE 0 END), 0) as active_subs,
        COALESCE(SUM(CASE WHEN last_login < (NOW() - INTERVAL 30 DAY) OR last_login IS NULL THEN 1 ELSE 0 END), 0) as inactive_subs,
        COALESCE(SUM(CASE WHEN marketing_email_opt_in = 0 THEN 1 ELSE 0 END), 0) as unsubscribed
    FROM users 
    WHERE role = 'Student'
";
$sub_metrics = $conn->query($sub_sql)->fetch_assoc() ?: [];
foreach (['total_subs', 'active_subs', 'inactive_subs', 'unsubscribed'] as $sk) {
    $sub_metrics[$sk] = (int)($sub_metrics[$sk] ?? 0);
}

$total_subs = max($sub_metrics['total_subs'], 1); // Prevent division by zero
$unsub_rate = round(($sub_metrics['unsubscribed'] / $total_subs) * 100, 1);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Communications Hub - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        body { font-family: 'Inter', sans-serif; }
        .panel-card { background: #ffffff; border-radius: 1.5rem; border: 1px solid #f3f4f6; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); transition: 0.3s; }
        
        /* Circular Mini Gauge */
        .mini-gauge { position: relative; width: 60px; height: 60px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        .mini-gauge::after { content: ""; position: absolute; width: 48px; height: 48px; background: #fff; border-radius: 50%; }

        /* Night Mode Support */
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .panel-card { background-color: #111318 !important; border-color: #1f2937 !important; box-shadow: none; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-800 { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .mini-gauge::after { background: #111318 !important; }
        html.night-mode select { background-color: #0f1115 !important; border-color: #374151 !important; color: white !important; }
    </style>
    <script>if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }</script>
</head>
<body class="bg-gray-50">

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container max-w-7xl mx-auto p-4 md:p-8">
                
                <!-- HEADER & FILTERS -->
                <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-8 gap-4">
                    <div>
                        <h2 class="text-2xl md:text-3xl font-black text-gray-900 tracking-tight flex items-center gap-2">
                            <ion-icon name="analytics" class="text-blue-600"></ion-icon> Communications Hub
                        </h2>
                        <p class="text-sm text-gray-500 mt-1">Track Omnichannel campaign delivery, engagement, and ROI.</p>
                    </div>
                    
                    <form method="GET" class="flex items-center gap-2">
                        <span class="text-xs font-bold text-gray-400 uppercase tracking-widest">Timeframe:</span>
                        <select name="days" onchange="this.form.submit()" class="border border-gray-200 rounded-lg px-4 py-2 text-sm font-bold bg-white text-gray-700 outline-none cursor-pointer shadow-sm">
                            <option value="7" <?php echo $days == 7 ? 'selected' : ''; ?>>Last 7 Days</option>
                            <option value="30" <?php echo $days == 30 ? 'selected' : ''; ?>>Last 30 Days</option>
                            <option value="90" <?php echo $days == 90 ? 'selected' : ''; ?>>Last 90 Days</option>
                            <option value="365" <?php echo $days == 365 ? 'selected' : ''; ?>>Last 1 Year</option>
                        </select>
                    </form>
                </div>
				
				<!-- AUDIENCE HEALTH CARDS (Phase A - Part 3) -->
                <h3 class="text-sm font-bold text-gray-900 dark:text-white uppercase tracking-wider mb-4 border-b border-gray-100 dark:border-gray-800 pb-2">
                    Subscriber Health
                </h3>
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-10">
                    
                    <!-- Total Subscribers -->
                    <div class="panel-card p-5 bg-gradient-to-br from-white to-gray-50 dark:from-[#111318] dark:to-[#0f1115]">
                        <div class="flex items-center gap-3 mb-2">
                            <div class="w-8 h-8 rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-500/10 dark:text-blue-400 flex items-center justify-center text-lg shrink-0"><ion-icon name="people"></ion-icon></div>
                            <span class="text-[10px] font-black text-gray-400 uppercase tracking-widest">Total Base</span>
                        </div>
                        <div class="text-2xl font-black text-gray-900 dark:text-white"><?php echo number_format($sub_metrics['total_subs']); ?></div>
                    </div>

                    <!-- Active Subscribers -->
                    <div class="panel-card p-5 bg-gradient-to-br from-white to-gray-50 dark:from-[#111318] dark:to-[#0f1115]">
                        <div class="flex items-center gap-3 mb-2">
                            <div class="w-8 h-8 rounded-lg bg-green-50 text-green-600 dark:bg-green-500/10 dark:text-green-400 flex items-center justify-center text-lg shrink-0"><ion-icon name="pulse"></ion-icon></div>
                            <span class="text-[10px] font-black text-gray-400 uppercase tracking-widest">Active (30D)</span>
                        </div>
                        <div class="text-2xl font-black text-green-600 dark:text-green-400"><?php echo number_format($sub_metrics['active_subs']); ?></div>
                    </div>

                    <!-- Inactive Subscribers -->
                    <div class="panel-card p-5 bg-gradient-to-br from-white to-gray-50 dark:from-[#111318] dark:to-[#0f1115]">
                        <div class="flex items-center gap-3 mb-2">
                            <div class="w-8 h-8 rounded-lg bg-orange-50 text-orange-600 dark:bg-orange-500/10 dark:text-orange-400 flex items-center justify-center text-lg shrink-0"><ion-icon name="bed"></ion-icon></div>
                            <span class="text-[10px] font-black text-gray-400 uppercase tracking-widest">Inactive</span>
                        </div>
                        <div class="text-2xl font-black text-orange-500 dark:text-orange-400"><?php echo number_format($sub_metrics['inactive_subs']); ?></div>
                    </div>

                    <!-- Unsubscribe Rate -->
                    <div class="panel-card p-5 bg-gradient-to-br from-white to-gray-50 dark:from-[#111318] dark:to-[#0f1115] relative overflow-hidden group">
                        <div class="flex items-center gap-3 mb-2">
                            <div class="w-8 h-8 rounded-lg bg-red-50 text-red-500 dark:bg-red-500/10 dark:text-red-400 flex items-center justify-center text-lg shrink-0"><ion-icon name="exit"></ion-icon></div>
                            <span class="text-[10px] font-black text-gray-400 uppercase tracking-widest">Unsub Rate</span>
                        </div>
                        <div class="text-2xl font-black <?php echo ($unsub_rate > 2) ? 'text-red-500' : 'text-gray-900 dark:text-white'; ?>"><?php echo $unsub_rate; ?>%</div>
                        <div class="absolute right-4 bottom-4 opacity-0 group-hover:opacity-100 transition-opacity">
                            <span class="text-[9px] font-bold text-gray-400"><?php echo number_format($sub_metrics['unsubscribed']); ?> opted out</span>
                        </div>
                    </div>

                </div>

                <h3 class="text-sm font-bold text-gray-900 dark:text-white uppercase tracking-wider mb-4 border-b border-gray-100 dark:border-gray-800 pb-2 mt-8">
                    Campaign Engagement
                </h3>

                <!-- 1. HIGH-LEVEL METRICS CARDS -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6 mb-10">
                    
                    <!-- Volume Card -->
                    <div class="panel-card p-6 flex flex-col justify-between">
                        <div class="flex justify-between items-start mb-4">
                            <div class="w-10 h-10 bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-400 rounded-xl flex items-center justify-center text-xl"><ion-icon name="send"></ion-icon></div>
                            <div class="text-right">
                                <div class="text-2xl font-black text-gray-900"><?php echo number_format($metrics['total_attempts']); ?></div>
                                <div class="text-[10px] font-bold text-gray-400 uppercase tracking-widest mt-0.5">Messages Sent</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-4 text-xs font-bold text-gray-500 border-t border-gray-100 dark:border-gray-800 pt-3">
                            <span class="flex items-center gap-1 text-blue-500"><ion-icon name="mail"></ion-icon> <?php echo number_format($metrics['email_total']); ?></span>
                            <span class="flex items-center gap-1 text-green-500"><ion-icon name="logo-whatsapp"></ion-icon> <?php echo number_format($metrics['wa_total']); ?></span>
                        </div>
                    </div>

                    <!-- Delivery Rate -->
                    <div class="panel-card p-6 flex items-center justify-between">
                        <div>
                            <div class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Delivery Rate</div>
                            <div class="text-2xl font-black text-gray-900"><?php echo $delivery_rate; ?>%</div>
                            <div class="text-xs font-bold text-gray-500 mt-2"><?php echo number_format($metrics['total_delivered']); ?> delivered successfully</div>
                        </div>
                        <div class="mini-gauge" style="background: conic-gradient(#10b981 <?php echo ($delivery_rate/100)*360; ?>deg, #f1f5f9 0deg);">
                            <div class="relative z-10 text-green-500 text-lg"><ion-icon name="checkmark-done"></ion-icon></div>
                        </div>
                    </div>

                    <!-- Open Rate -->
                    <div class="panel-card p-6 flex items-center justify-between">
                        <div>
                            <div class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Open Rate</div>
                            <div class="text-2xl font-black text-gray-900"><?php echo $open_rate; ?>%</div>
                            <div class="text-xs font-bold text-gray-500 mt-2"><?php echo number_format($metrics['total_opened']); ?> unique opens</div>
                        </div>
                        <div class="mini-gauge" style="background: conic-gradient(#3b82f6 <?php echo ($open_rate/100)*360; ?>deg, #f1f5f9 0deg);">
                            <div class="relative z-10 text-blue-500 text-lg"><ion-icon name="eye"></ion-icon></div>
                        </div>
                    </div>

                    <!-- Click-to-Open Rate -->
                    <div class="panel-card p-6 flex items-center justify-between">
                        <div>
                            <div class="text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1">Click-to-Open Rate</div>
                            <div class="text-2xl font-black text-gray-900"><?php echo $click_to_open_rate; ?>%</div>
                            <div class="text-xs font-bold text-gray-500 mt-2"><?php echo number_format($metrics['total_clicked']); ?> link clicks</div>
                        </div>
                        <div class="mini-gauge" style="background: conic-gradient(#8b5cf6 <?php echo ($click_to_open_rate/100)*360; ?>deg, #f1f5f9 0deg);">
                            <div class="relative z-10 text-purple-500 text-lg"><ion-icon name="finger-print"></ion-icon></div>
                        </div>
                    </div>

                </div>

                <!-- CAMPAIGN CONVERSIONS TABLE -->
                <div class="panel-card p-6 overflow-hidden">
                    <div class="flex justify-between items-center border-b border-gray-100 dark:border-gray-800 pb-4 mb-4">
                        <h3 class="text-lg font-bold text-gray-900 dark:text-white flex items-center gap-2">
                            <ion-icon name="rocket" class="text-yellow-500"></ion-icon> Campaign Conversions (24h Window)
                        </h3>
                        <span class="text-xs text-gray-500">Measures course enrollments within 24h of send time</span>
                    </div>
                    
                    <div class="overflow-x-auto">
                        <table class="w-full text-left whitespace-nowrap">
                            <thead>
                                <tr class="text-[10px] font-black text-gray-400 uppercase tracking-widest border-b border-gray-100 dark:border-gray-800">
                                    <th class="pb-3">Campaign Name</th>
                                    <th class="pb-3 text-center">Channel</th>
                                    <th class="pb-3 text-center">Sent</th>
                                    <th class="pb-3 text-center">Open Rate</th>
                                    <th class="pb-3 text-center">Click Rate</th>
                                    <th class="pb-3 text-right pr-4">Conversions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-50 dark:divide-gray-800/50">
                                <?php if ($campaign_stats && $campaign_stats->num_rows > 0): ?>
                                    <?php while ($camp = $campaign_stats->fetch_assoc()): 
                                        // Calculate Rates safely
                                        $sent = max($camp['total_sent'], 1);
                                        $open_rt = round(($camp['total_opened'] / $sent) * 100, 1);
                                        $click_rt = round(($camp['total_clicked'] / $sent) * 100, 1);
                                        
                                        // Styling
                                        $is_wa = ($camp['channel'] === 'whatsapp');
                                        $chan_icon = $is_wa ? 'logo-whatsapp' : 'mail';
                                        $chan_color = $is_wa ? 'text-green-500 bg-green-50 dark:bg-green-500/10' : 'text-blue-500 bg-blue-50 dark:bg-blue-500/10';
                                        
                                        // Conversion Badge
                                        $conv = (int)($camp['conversions'] ?? 0);
                                        $conv_badge = ($conv > 0) ? "bg-green-500 text-white shadow-md shadow-green-500/20" : "bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400";
                                    ?>
                                    <tr class="hover:bg-gray-50 dark:hover:bg-[#16181d] transition group">
                                        <td class="py-4 font-bold text-gray-900 dark:text-white text-sm">
                                            <div class="line-clamp-1 max-w-[250px]"><?php echo htmlspecialchars($camp['name']); ?></div>
                                            <div class="text-[9px] text-gray-400 mt-1 uppercase tracking-widest"><?php echo date("M d, Y h:i A", strtotime($camp['launch_date'])); ?></div>
                                        </td>
                                        <td class="py-4 text-center">
                                            <span class="w-8 h-8 rounded-lg flex items-center justify-center mx-auto text-lg <?php echo $chan_color; ?>">
                                                <ion-icon name="<?php echo $chan_icon; ?>"></ion-icon>
                                            </span>
                                        </td>
                                        <td class="py-4 text-center font-bold text-gray-700 dark:text-gray-300"><?php echo number_format($camp['total_sent']); ?></td>
                                        <td class="py-4 text-center">
                                            <span class="text-sm font-bold text-gray-900 dark:text-white"><?php echo $open_rt; ?>%</span>
                                        </td>
                                        <td class="py-4 text-center">
                                            <span class="text-sm font-bold text-gray-900 dark:text-white"><?php echo $click_rt; ?>%</span>
                                        </td>
                                        <td class="py-4 text-right pr-4">
                                            <span class="px-3 py-1.5 rounded-lg text-xs font-black <?php echo $conv_badge; ?>">
                                                <?php echo number_format($conv); ?> Enrolled
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="py-10 text-center text-gray-500 text-sm">
                                            No campaigns sent in the selected timeframe.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>