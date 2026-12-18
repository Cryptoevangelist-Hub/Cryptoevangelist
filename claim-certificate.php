<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id']) || !isset($_GET['id'])) {
    header("Location: student-dashboard.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$course_id = intval($_GET['id']);

// 1. Verify 100% Completion (Ensuring they didn't skip lessons)
$tot_l = $conn->query("SELECT COUNT(*) FROM lessons WHERE course_id = $course_id")->fetch_row()[0];
// Use IS NOT NULL to avoid the heartbeat tracking bug
$comp_l = $conn->query("SELECT COUNT(DISTINCT lesson_id) FROM course_progress WHERE course_id = $course_id AND user_id = $user_id AND completed_at IS NOT NULL")->fetch_row()[0];

if ($tot_l == 0 || $comp_l < $tot_l) {
    die("You must complete all lessons before claiming your certificate.");
}

// 2. CHECK REVIEW STATUS (The Tollgate)
$rev_check = $conn->query("SELECT id FROM reviews WHERE user_id = $user_id AND course_id = $course_id");
$has_reviewed = ($rev_check->num_rows > 0);

// 3. PROCESS REVIEW SUBMISSION
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_review']) && !$has_reviewed) {
    $rating = intval($_POST['rating']);
    $helpfulness = $conn->real_escape_string($_POST['helpfulness'] ?? '');
    $comment = $conn->real_escape_string($_POST['comment'] ?? '');
    $suggestions = $conn->real_escape_string($_POST['suggestions'] ?? '');

    // Insert the expanded review
    $stmt = $conn->prepare("INSERT INTO reviews (user_id, course_id, rating, helpfulness, comment, suggestions, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param("iiisss", $user_id, $course_id, $rating, $helpfulness, $comment, $suggestions);
    $stmt->execute();

    $has_reviewed = true; // Unlock the certificate generation
}

// 4. GENERATE CERTIFICATE (Only if reviewed!)
if ($has_reviewed) {
    $check_cert = $conn->query("SELECT id FROM certificates WHERE user_id = $user_id AND course_id = $course_id");
    
    if ($check_cert->num_rows == 0) {
        // Generate Unique Code
        $code = "CEH-" . date("Y") . "-" . strtoupper(substr(md5(uniqid()), 0, 6));
        
        $stmt = $conn->prepare("INSERT INTO certificates (user_id, course_id, certificate_code) VALUES (?, ?, ?)");
        $stmt->bind_param("iis", $user_id, $course_id, $code);
        $stmt->execute();
        
        // --- SEND CONGRATULATIONS EMAIL ---
        require_once 'includes/send_mail.php';
        
        $set_res = $conn->query("SELECT setting_key, setting_value FROM system_settings");
        $s_set = [];
        while($r = $set_res->fetch_assoc()) $s_set[$r['setting_key']] = $r['setting_value'];
        
        $u_info = $conn->query("SELECT email, first_name, username FROM users WHERE id = $user_id")->fetch_assoc();
        $student_email = $u_info['email'];
        $student_name = !empty($u_info['first_name']) ? $u_info['first_name'] : $u_info['username'];
        $c_info = $conn->query("SELECT title FROM courses WHERE id = $course_id")->fetch_assoc();
        
        $c_subj = $s_set['email_cert_subject'] ?? 'Certificate Earned: {course_title}';
        $c_body = $s_set['email_cert_body'] ?? 'Congratulations on completing {course_title}!';
        $site_url = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://$_SERVER[HTTP_HOST]";
        $cert_link = $site_url . "/certificate-view.php?code=" . $code;
        
        $tags = [
            '{student_name}' => $student_name,
            '{course_title}' => $c_info['title'],
            '{site_name}' => $s_set['site_name'] ?? 'Crypto Hub',
            '{cert_link}' => $cert_link
        ];
        
        $c_subj = str_replace(array_keys($tags), array_values($tags), $c_subj);
        $raw_body = str_replace(array_keys($tags), array_values($tags), $c_body);
        $site_name_display = $s_set['site_name'] ?? 'Crypto Evangelist Hub';
        
        $beautiful_html = "
        <div style='background-color: #f3f4f6; padding: 40px 20px; font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif;'>
            <div style='max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px rgba(0,0,0,0.05);'>
                <div style='background-color: #0f1115; border-bottom: 4px solid #2dd4bf; padding: 30px; text-align: center;'>
                    <h1 style='color: #ffffff; margin: 0; font-size: 24px; letter-spacing: 1px;'>$site_name_display</h1>
                    <p style='color: #2dd4bf; font-size: 14px; margin: 5px 0 0 0; text-transform: uppercase; font-weight: bold;'>Certificate Earned 🏆</p>
                </div>
                <div style='padding: 40px 30px; color: #374151; font-size: 16px; line-height: 1.6;'>
                    $raw_body
                    <div style='text-align: center; margin-top: 45px; margin-bottom: 20px;'>
                        <a href='$cert_link' style='background: linear-gradient(135deg, #2563eb, #4f46e5); color: #ffffff; padding: 15px 35px; text-decoration: none; border-radius: 8px; font-weight: bold; font-size: 16px; display: inline-block;'>View & Download Certificate</a>
                    </div>
                </div>
            </div>
        </div>";
        
        send_system_email($student_email, $c_subj, $beautiful_html);
    }
    
    // --- DYNAMIC RETURN ROUTE ---
    if (isset($_GET['return_code']) && !empty($_GET['return_code'])) {
        // If they came from an old certificate link, send them straight back to it!
        $return_code = preg_replace('/[^a-zA-Z0-9-]/', '', $_GET['return_code']); // Sanitize
        header("Location: certificate-view.php?code=" . $return_code);
        exit;
    } else {
        // Standard flow: Redirect back to dashboard to trigger the Confetti + Modal!
        header("Location: student-dashboard.php");
        exit;
    }
}

// 5. IF NO REVIEW, RENDER THE UI
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Leave a Review - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/icons.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; color: #0f172a; }
        .glass-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 1rem; box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.05); }
        
        /* Progress Bar Styles */
        .step-circle { width: 24px; height: 24px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 800; z-index: 10; }
        .step-completed { background: #10b981; color: white; }
        .step-active { background: #2563eb; color: white; box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.1); }
        .step-locked { background: #f1f5f9; color: #94a3b8; border: 2px solid #e2e8f0; }
        .step-line { flex: 1; height: 2px; background: #e2e8f0; margin: 0 15px; }

        /* Night Mode Support */
        html.night-mode body { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .glass-card { background-color: #111318 !important; border-color: #1f2937 !important; }
        html.night-mode .step-locked { background-color: #1f2937; border-color: #374151; color: #6b7280; }
        html.night-mode .step-line { background-color: #1f2937; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }</script>
</head>
<body class="min-h-screen py-10 px-4">

    <div class="max-w-3xl mx-auto">
        
        <!-- Header -->
        <div class="text-center mb-10">
            <h1 class="text-3xl font-black text-gray-900 tracking-tight mb-2">You've Completed the Course! 🎉</h1>
            <p class="text-sm text-gray-500 font-medium">Before you claim your certificate, please help us by reviewing your learning experience.</p>
        </div>

        <!-- 3-Step Progress Bar -->
        <div class="flex items-center justify-between mb-10 px-4 md:px-12">
            
            <div class="flex items-center gap-2">
                <div class="step-circle step-completed"><ion-icon name="checkmark"></ion-icon></div>
                <span class="text-xs font-bold text-gray-700 dark:text-gray-300 hidden md:block">Course Completed</span>
            </div>
            
            <div class="step-line bg-green-500"></div> <!-- Green line leading to active -->
            
            <div class="flex items-center gap-2">
                <div class="step-circle step-active">2</div>
                <span class="text-xs font-bold text-blue-600 hidden md:block">Leave a Review</span>
            </div>
            
            <div class="step-line"></div> <!-- Gray line leading to locked -->
            
            <div class="flex items-center gap-2">
                <div class="step-circle step-locked">3</div>
                <span class="text-xs font-bold text-gray-400 hidden md:block">Claim Certificate</span>
            </div>

        </div>

        <!-- Form Wrapper -->
        <form method="POST" id="reviewForm" class="glass-card p-6 md:p-10">
            
            <!-- Information Box -->
            <div class="bg-blue-50 dark:bg-blue-900/10 border border-blue-100 dark:border-blue-900/30 rounded-xl p-4 flex items-start gap-4 mb-8">
                <div class="w-10 h-10 bg-white dark:bg-[#0f1115] text-blue-600 rounded-full flex items-center justify-center text-xl flex-shrink-0 shadow-sm border border-blue-100 dark:border-blue-800">
                    <ion-icon name="chatbubbles-outline"></ion-icon>
                </div>
                <div>
                    <h4 class="font-bold text-gray-900 dark:text-white text-sm">We value your feedback</h4>
                    <p class="text-xs text-gray-600 dark:text-gray-400 mt-1 leading-relaxed">Your feedback helps us improve our courses and create better learning experiences for thousands of learners like you.</p>
                </div>
            </div>

            <!-- 1. Star Rating -->
            <div class="mb-8">
                <label class="block font-bold text-gray-900 dark:text-white mb-2 text-sm">1. How would you rate this course overall? <span class="text-red-500">*</span></label>
                <div class="flex items-center gap-2" id="star-container">
                    <?php for($i=1; $i<=5; $i++): ?>
                    <label class="cursor-pointer">
                        <input type="radio" name="rating" value="<?php echo $i; ?>" class="hidden peer" required>
                        <ion-icon name="star-outline" class="text-3xl text-gray-300 dark:text-gray-600 transition star-icon" data-index="<?php echo $i-1; ?>"></ion-icon>
                    </label>
                    <?php endfor; ?>
                </div>
                <p class="text-[10px] text-gray-400 mt-1 font-medium">Click a star to rate</p>
            </div>

            <!-- 2. Helpfulness Cards -->
            <div class="mb-8">
                <label class="block font-bold text-gray-900 dark:text-white mb-3 text-sm">2. How much did this course help you? <span class="text-red-500">*</span></label>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    
                    <label class="cursor-pointer relative" onclick="selectHelpfulness('alot')">
                        <!-- Hidden radio button using sr-only instead of hidden for better mobile accessibility -->
                        <input type="radio" name="helpfulness" id="radio-alot" value="A lot" class="sr-only" required>
                        <div id="card-alot" class="help-card border border-gray-200 dark:border-gray-700 bg-white dark:bg-[#0f1115] rounded-xl p-4 flex items-center gap-3 transition hover:shadow-md">
                            <div class="text-3xl opacity-80" id="emoji-alot">🤩</div>
                            <div>
                                <h4 class="font-bold text-gray-900 dark:text-white text-sm">A lot</h4>
                                <p class="text-[10px] text-gray-500 font-medium">It was very helpful</p>
                            </div>
                        </div>
                    </label>

                    <label class="cursor-pointer relative" onclick="selectHelpfulness('somewhat')">
                        <input type="radio" name="helpfulness" id="radio-somewhat" value="Somewhat" class="sr-only" required>
                        <div id="card-somewhat" class="help-card border border-gray-200 dark:border-gray-700 bg-white dark:bg-[#0f1115] rounded-xl p-4 flex items-center gap-3 transition hover:shadow-md">
                            <div class="text-3xl opacity-80" id="emoji-somewhat">🙂</div>
                            <div>
                                <h4 class="font-bold text-gray-900 dark:text-white text-sm">Somewhat</h4>
                                <p class="text-[10px] text-gray-500 font-medium">It was okay</p>
                            </div>
                        </div>
                    </label>

                    <label class="cursor-pointer relative" onclick="selectHelpfulness('notmuch')">
                        <input type="radio" name="helpfulness" id="radio-notmuch" value="Not much" class="sr-only" required>
                        <div id="card-notmuch" class="help-card border border-gray-200 dark:border-gray-700 bg-white dark:bg-[#0f1115] rounded-xl p-4 flex items-center gap-3 transition hover:shadow-md">
                            <div class="text-3xl opacity-80" id="emoji-notmuch">😕</div>
                            <div>
                                <h4 class="font-bold text-gray-900 dark:text-white text-sm">Not much</h4>
                                <p class="text-[10px] text-gray-500 font-medium">It didn't help me</p>
                            </div>
                        </div>
                    </label>

                </div>
            </div>

            <!-- 3. Liked Most Textarea -->
            <div class="mb-8">
                <label class="block font-bold text-gray-900 dark:text-white mb-2 text-sm">3. What did you like most about this course? <span class="text-gray-400 font-normal text-xs">(Optional)</span></label>
                <div class="relative">
                    <textarea name="comment" id="commentBox" rows="3" maxlength="500" class="w-full border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-[#0f1115] rounded-xl p-4 text-sm outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 transition dark:text-white resize-none" placeholder="Share what you enjoyed the most..." onkeyup="updateCharCount('commentBox', 'count1')"></textarea>
                    <span id="count1" class="absolute bottom-3 right-4 text-[10px] text-gray-400 font-bold bg-gray-50 dark:bg-[#0f1115] px-1">0/500</span>
                </div>
            </div>

            <!-- 4. Suggestions Textarea -->
            <div class="mb-8">
                <label class="block font-bold text-gray-900 dark:text-white mb-2 text-sm">4. Any suggestions to improve this course? <span class="text-gray-400 font-normal text-xs">(Optional)</span></label>
                <div class="relative">
                    <textarea name="suggestions" id="suggestionsBox" rows="3" maxlength="500" class="w-full border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-[#0f1115] rounded-xl p-4 text-sm outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 transition dark:text-white resize-none" placeholder="Share your suggestions or what could be better..." onkeyup="updateCharCount('suggestionsBox', 'count2')"></textarea>
                    <span id="count2" class="absolute bottom-3 right-4 text-[10px] text-gray-400 font-bold bg-gray-50 dark:bg-[#0f1115] px-1">0/500</span>
                </div>
            </div>

            <!-- Footer Note -->
            <div class="bg-blue-50 dark:bg-blue-900/10 rounded-xl p-4 flex items-start md:items-center gap-3 mb-6 border border-blue-100 dark:border-blue-900/30">
                <ion-icon name="bulb-outline" class="text-blue-500 text-2xl flex-shrink-0 mt-0.5 md:mt-0"></ion-icon>
                <p class="text-xs text-gray-600 dark:text-gray-400 font-medium">Your feedback helps us keep these courses free and improve the learning experience for others.</p>
            </div>

            <!-- Submit Button (Mandatory) -->
            <div class="text-center mt-8">
                <button type="submit" name="submit_review" class="w-full md:w-auto px-12 py-3.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-black text-sm shadow-lg shadow-blue-500/30 transition transform hover:-translate-y-1 flex items-center justify-center gap-2 mx-auto">
                    Submit Review & Claim Certificate <ion-icon name="ribbon-outline" class="text-lg"></ion-icon>
                </button>
                <p class="text-[10px] text-gray-400 mt-4 font-bold flex items-center justify-center gap-1">
                    <ion-icon name="lock-closed-outline"></ion-icon> Your certificate will be unlocked after you submit your review.
                </p>
            </div>
            
        </form>

    </div>
	<!-- Form Interactivity Logic -->
    <script>
        // Star Rating Logic
        const stars = document.querySelectorAll('.star-icon');
        const radios = document.querySelectorAll('input[name="rating"]');

        function fillStars(activeIndex) {
            stars.forEach((star, index) => {
                if (index <= activeIndex) {
                    star.setAttribute('name', 'star');
                    star.classList.add('text-yellow-400');
                    star.classList.remove('text-gray-300', 'dark:text-gray-600');
                } else {
                    star.setAttribute('name', 'star-outline');
                    star.classList.remove('text-yellow-400');
                    star.classList.add('text-gray-300', 'dark:text-gray-600');
                }
            });
        }

        // Hover Effect
        stars.forEach(star => {
            star.addEventListener('mouseover', (e) => {
                const index = parseInt(e.target.getAttribute('data-index'));
                fillStars(index);
            });
            
            // Revert to checked state on mouse leave
            star.addEventListener('mouseleave', () => {
                let checkedIndex = -1;
                radios.forEach((radio, i) => { if (radio.checked) checkedIndex = i; });
                fillStars(checkedIndex);
            });
            
            // Set state on click
            star.addEventListener('click', (e) => {
                const index = parseInt(e.target.getAttribute('data-index'));
                radios[index].checked = true;
                fillStars(index);
            });
        });

        // Live Character Counter Logic
        function updateCharCount(fieldId, countId) {
            const field = document.getElementById(fieldId);
            const count = document.getElementById(countId);
            count.innerText = field.value.length + "/500";
        }
		
		// Helpfulness Cards Logic
        function selectHelpfulness(type) {
            // 1. Reset all cards to their default gray state
            document.querySelectorAll('.help-card').forEach(card => {
                card.className = "help-card border border-gray-200 dark:border-gray-700 bg-white dark:bg-[#0f1115] rounded-xl p-4 flex items-center gap-3 transition hover:shadow-md";
            });
            document.querySelectorAll('.help-card .text-3xl').forEach(emoji => {
                emoji.classList.replace('opacity-100', 'opacity-80');
            });

            // 2. Select the clicked elements
            let activeCard = document.getElementById('card-' + type);
            let activeEmoji = document.getElementById('emoji-' + type);
            
            // 3. Highlight the clicked card with its unique color
            activeEmoji.classList.replace('opacity-80', 'opacity-100');

            if (type === 'alot') {
                activeCard.className = "help-card border-green-500 bg-green-50 dark:bg-green-500/10 rounded-xl p-4 flex items-center gap-3 transition shadow-sm";
                document.getElementById('radio-alot').checked = true;
            } else if (type === 'somewhat') {
                activeCard.className = "help-card border-yellow-500 bg-yellow-50 dark:bg-yellow-500/10 rounded-xl p-4 flex items-center gap-3 transition shadow-sm";
                document.getElementById('radio-somewhat').checked = true;
            } else if (type === 'notmuch') {
                activeCard.className = "help-card border-red-500 bg-red-50 dark:bg-red-500/10 rounded-xl p-4 flex items-center gap-3 transition shadow-sm";
                document.getElementById('radio-notmuch').checked = true;
            }
        }
    </script>

    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>