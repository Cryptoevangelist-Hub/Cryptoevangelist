<?php
session_start();
require_once 'db.php';

$code = $_GET['code'] ?? '';

// 1. Fetch Certificate Details
// Added c.user_id and c.course_id to the query so we can verify ownership
$stmt = $conn->prepare("SELECT c.user_id, c.course_id, c.issued_at, u.first_name, u.last_name, u.username, co.title as course_title, lp.title as path_title 
                        FROM certificates c 
                        JOIN users u ON c.user_id = u.id 
                        JOIN courses co ON c.course_id = co.id
                        LEFT JOIN learning_paths lp ON u.assigned_learning_path_id = lp.id
                        WHERE c.certificate_code = ?");
$stmt->bind_param("s", $code);
$stmt->execute();
$cert = $stmt->get_result()->fetch_assoc();

if (!$cert) die("Invalid Diploma Code.");

// --- ALUMNI INTERCEPTOR LOGIC ---
if (isset($_SESSION['user_id']) && $_SESSION['user_id'] == $cert['user_id']) {
    $owner_id = $cert['user_id'];
    $cert_course_id = $cert['course_id'];
    
    // Check if the owner has left a review for this course
    $rev_chk = $conn->query("SELECT id FROM reviews WHERE user_id = $owner_id AND course_id = $cert_course_id");
    
    if ($rev_chk && $rev_chk->num_rows == 0) {
        // No review found! Redirect to claim page and pass a return code
        header("Location: claim-certificate.php?id=$cert_course_id&return_code=$code");
        exit;
    }
}
// --------------------------------

$student_name = trim($cert['first_name'] . ' ' . $cert['last_name']);
if(empty($student_name)) $student_name = $cert['username'];

// --- PHASE B: FETCH SMART RECOMMENDATIONS ---
$course_id = $cert['course_id'];
$recommendations = [];

$rec_sql = "
    SELECT r.recommended_course_id, r.recommended_path_id,
           c.title as c_title, c.thumbnail as c_thumb, c.level as c_level, c.category as c_category,
           p.title as p_title, p.thumbnail as p_thumb, p.level as p_level
    FROM course_recommendation_rules r
    LEFT JOIN courses c ON r.recommended_course_id = c.id
    LEFT JOIN learning_paths p ON r.recommended_path_id = p.id
    WHERE r.trigger_course_id = $course_id 
    ORDER BY r.priority_order ASC LIMIT 3
";
$rec_res = $conn->query($rec_sql);

if ($rec_res && $rec_res->num_rows > 0) {
    while ($rule = $rec_res->fetch_assoc()) {
        if (!empty($rule['recommended_course_id']) && $rule['c_title']) {
            $recommendations[] = [
                'is_path' => false,
                'title' => $rule['c_title'],
                'thumbnail' => $rule['c_thumb'],
                'level' => $rule['c_level'],
                'category' => $rule['c_category'],
                'url' => "course-details.php?id=" . $rule['recommended_course_id']
            ];
        } elseif (!empty($rule['recommended_path_id']) && $rule['p_title']) {
            $recommendations[] = [
                'is_path' => true,
                'title' => $rule['p_title'],
                'thumbnail' => $rule['p_thumb'] ?? 'assets/images/paths/placeholder.png',
                'level' => $rule['p_level'],
                'category' => 'Roadmap',
                'url' => "all-paths.php?join_id=" . $rule['recommended_path_id']
            ];
        }
    }
}
// --------------------------------------------

// 2. Fetch System Settings
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
$logo_path = !empty($settings['site_logo']) ? $settings['site_logo'] : 'assets/images/logo.png';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Certificate - <?php echo htmlspecialchars($student_name); ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@700;800;900&family=Montserrat:wght@400;500;600;700;800&family=Great+Vibes&display=swap" rel="stylesheet">
    <style>
        :root {
            --brand-blue: #1e3a8a;
            --brand-orange: #d97706;
            --text-black: #000000;
            --text-grey: #6b7280;
            --gold-gradient: linear-gradient(135deg, #bf953f, #fcf6ba, #b38728, #fbf5b7, #aa771c);
        }

        body {
            margin: 0; padding: 40px 20px;
            background: #d1d5db;
            font-family: 'Montserrat', sans-serif;
            display: flex; flex-direction: column; align-items: center;
            min-height: 100vh;
        }

        .cert-container {
            width: 1120px; 
            height: 790px;
            background: #fff;
            padding: 20px;
            position: relative;
            box-sizing: border-box;
            box-shadow: 0 50px 100px rgba(0,0,0,0.3);
        }

        .outer-border {
            border: 2px solid #334155;
            height: 100%; width: 100%;
            box-sizing: border-box;
            padding: 40px;
            position: relative;
            background: #fff;
            overflow: hidden;
        }

        /* Diagonal Watermark */
        .watermark-bg {
            position: absolute;
            top: 50%; left: 50%;
            transform: translate(-50%, -50%) rotate(-30deg);
            width: 150%;
            text-align: center;
            z-index: 1;
            pointer-events: none;
            font-family: 'Cinzel', serif;
            font-size: 110px;
            font-weight: 900;
            color: #000;
            opacity: 0.03;
            letter-spacing: 12px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .content {
            position: relative;
            z-index: 5;
            height: 100%;
            display: flex; flex-direction: column;
            justify-content: space-between;
            text-align: center;
        }

        .logo-box img { height: 55px; margin-bottom: 5px; }
        .site-name-header { font-weight: 800; font-size: 22px; color: var(--text-black); margin-bottom: 25px; }

        h1 {
            font-family: 'Cinzel', serif;
            font-size: 52px;
            color: var(--brand-blue);
            margin: 0;
            text-transform: uppercase;
            letter-spacing: 4px;
        }

        .subtitle {
            font-size: 11px;
            font-weight: 700;
            color: #9ca3af;
            text-transform: uppercase;
            letter-spacing: 3px;
            margin: 15px 0;
        }

        .student-name {
            font-family: 'Cinzel', serif;
            font-size: 56px;
            color: var(--text-black);
            font-weight: 900;
            margin: 10px 0;
            text-transform: uppercase;
        }

        .course-meta { font-size: 13px; color: var(--text-grey); margin-top: 25px; font-weight: 600; }
        
        .course-title {
            font-size: 34px;
            font-weight: 800;
            color: var(--brand-orange);
            margin: 10px auto;
            max-width: 90%;
            line-height: 1.2;
        }

        .compliance {
            font-size: 11px;
            color: var(--text-grey);
            max-width: 650px;
            margin: 0 auto;
            line-height: 1.6;
            font-weight: 500;
        }

        /* Middle Identity Row */
        .id-row {
            display: flex;
            justify-content: space-between;
            width: 80%;
            margin: 30px auto;
            font-size: 14px;
            font-weight: 700;
            color: var(--text-black);
        }

        /* Footer Grid */
        .footer-grid {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 10px;
        }

        .footer-block { width: 33%; text-align: center; }

        .line { border-top: 2px solid var(--text-black); margin-bottom: 8px; width: 100%; }
        .label-main { font-size: 14px; font-weight: 800; color: var(--text-black); }
        .label-sub { font-size: 11px; color: var(--text-grey); margin-top: 2px; }

        /* GOLD BOLD SEAL (Star-burst Shape) */
        .seal-wrapper {
            display: flex; justify-content: center; align-items: center; position: relative;
        }
        
        .seal-star {
            background: var(--gold-gradient);
            width: 110px; height: 110px;
            position: relative;
            text-align: center;
            display: flex; align-items: center; justify-content: center;
            /* Creates the jagged edge star effect */
            clip-path: polygon(50% 0%, 61% 35%, 98% 35%, 68% 57%, 79% 91%, 50% 70%, 21% 91%, 32% 57%, 2% 35%, 39% 35%);
            box-shadow: 0 5px 15px rgba(184, 134, 11, 0.4);
        }

        /* Circular text inside the jagged seal */
        .seal-circle {
            width: 85px; height: 85px;
            border-radius: 50%;
            border: 2px solid #aa771c;
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            background: var(--gold-gradient);
            color: #5c4008;
            font-size: 9px;
            font-weight: 900;
            text-transform: uppercase;
            line-height: 1.1;
            text-shadow: 0.5px 0.5px 0px rgba(255,255,255,0.5);
        }

        .signature-script {
            font-family: 'Great Vibes', cursive;
            font-size: 34px;
            color: var(--text-black);
            margin-bottom: -8px;
        }

        /* PRINT SETTINGS */
        @media print {
            @page { size: landscape; margin: 0; }
            body { background: #fff; margin: 0; display: block; padding: 0; }
            .cert-container { 
                box-shadow: none; width: 100vw; height: 100vh; padding: 0; margin: 0;
            }
            .print-btn, .no-print { display: none !important; } /* Hides recommendations from printer */
            .watermark-bg { opacity: 0.04 !important; }
            .seal-star { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>

    <div class="cert-container">
        <div class="outer-border">
            
            <div class="watermark-bg">CRYPTO EVANGELIST</div>

            <div class="content">
                
                <!-- 1. Header -->
                <div class="logo-box">
                    <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="Logo">
                    <div class="site-name-header">Crypto Evangelist Hub</div>
                </div>

                <!-- 2. Main Title -->
                <div>
                    <h1>CERTIFICATE OF COMPLETION</h1>
                    <div class="subtitle">THIS CERTIFICATE IS PROUDLY PRESENTED TO</div>
                    <div class="student-name"><?php echo htmlspecialchars($student_name); ?></div>
                </div>

                <!-- 3. Course Details -->
                <div>
                        <div style="font-size: 14px; color: #64748b; font-weight: 600; text-transform: uppercase; margin-bottom: 15px;">
                            For successfully completing the comprehensive course
                        </div>
                        
                        <!-- THE MISSING COURSE TITLE -->
                        <div style="font-family: 'Montserrat', sans-serif; font-size: 32px; font-weight: 900; color: #0c1a3d; margin: 15px auto; text-transform: uppercase; max-width: 90%; line-height: 1.2;">
                            <?php echo htmlspecialchars($cert['course_title']); ?>
                        </div>

                        <div style="font-size: 12px; color: #475569; margin-top: 15px; max-width: 80%; margin-left: auto; margin-right: auto; line-height: 1.5;">
                            This document certifies that the student has met all the requirements, completed all lessons, and demonstrated proficiency in the subject matter.
                        </div>
                    </div>

                <!-- 4. Identifiers -->
                <div class="id-row">
                    <span>Certificate ID: <b><?php echo htmlspecialchars($code); ?></b></span>
                    <span>Verify at: <b>cryptoevangelist.ai/verify-certificate</b></span>
                </div>

                <!-- 5. Footer -->
                <div class="footer-grid">
                    <!-- Date -->
                    <div class="footer-block">
                        <div style="font-weight: 800; font-size: 16px; margin-bottom: 12px;">
                            <?php echo date("F j, Y", strtotime($cert['issued_at'])); ?>
                        </div>
                        <div class="line"></div>
                        <div class="label-main">Date Issued</div>
                    </div>

                    <!-- Gold Star Seal -->
                    <div class="footer-block seal-wrapper">
                        <div class="seal-star">
                            <div class="seal-circle">
                                Crypto<br>Evangelist<br>Verified
                            </div>
                        </div>
                    </div>

                    <!-- Signature -->
                    <div class="footer-block">
                        <div class="signature-script">Adeniyi Olowoporoku</div>
                        <div class="line"></div>
                        <div class="label-main">Adeniyi Olowoporoku</div>
                        <div class="label-sub">Founder & Program Director</div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <button onclick="window.print()" class="print-btn">Download PDF / Print</button>

    <!-- SMART RECOMMENDATION ENGINE (Hidden on print) -->
    <?php if (!empty($recommendations)): ?>
    <div class="no-print mt-16 w-full max-w-[1120px] font-sans">
        <div class="flex justify-between items-end mb-6">
            <div>
                <h3 class="text-2xl font-black text-white tracking-tight">Keep Building Your Momentum 🚀</h3>
                <p class="text-gray-300 mt-1">Based on this certificate, we highly recommend your next step:</p>
            </div>
            <a href="courses.php" class="text-white hover:text-blue-300 font-bold text-sm transition hidden md:block">Explore all &rarr;</a>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <?php foreach($recommendations as $rec): 
                $thumb = !empty($rec['thumbnail']) ? str_replace("../", "", $rec['thumbnail']) : "assets/images/courses/img-1.jpg";
                $is_path = $rec['is_path'];
            ?>
            <a href="<?php echo htmlspecialchars($rec['url']); ?>" class="bg-white rounded-2xl p-4 flex flex-col group hover:shadow-2xl hover:-translate-y-2 transition duration-300 relative overflow-hidden">
                
                <div class="w-full h-40 rounded-xl overflow-hidden relative mb-4 bg-gray-100">
                    <?php if($is_path): ?>
                        <div class="absolute inset-0 bg-purple-900/40 backdrop-blur-[1px] flex items-center justify-center z-10">
                            <ion-icon name="map" class="text-white text-3xl drop-shadow-md"></ion-icon>
                        </div>
                    <?php endif; ?>
                    <img src="<?php echo htmlspecialchars($thumb); ?>" class="w-full h-full object-cover group-hover:scale-105 transition duration-500">
                </div>
                
                <div class="flex-1 flex flex-col">
                    <div class="text-[10px] font-black <?php echo $is_path ? 'text-purple-600' : 'text-blue-600'; ?> uppercase tracking-widest mb-1.5">
                        <?php echo htmlspecialchars($rec['category']); ?>
                    </div>
                    <h4 class="font-bold text-gray-900 text-base leading-tight mb-3 line-clamp-2">
                        <?php echo htmlspecialchars($rec['title']); ?>
                    </h4>
                    <div class="mt-auto pt-3 border-t border-gray-100 flex justify-between items-center">
                        <span class="text-[11px] font-bold text-green-600"><?php echo htmlspecialchars($rec['level']); ?></span>
                        <span class="text-xs font-bold text-blue-600 flex items-center group-hover:underline">Start <ion-icon name="arrow-forward" class="ml-1"></ion-icon></span>
                    </div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <!-- ------------------------------------------- -->

    <!-- Load Ionicons for the UI -->
    <script type="module" src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.esm.js"></script>
    <script nomodule src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>

</body>
</html>