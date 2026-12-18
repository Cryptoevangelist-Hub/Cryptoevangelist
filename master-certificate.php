<?php
session_start();
require_once 'db.php';

// 1. Decode the Smart URL Code
$encoded_code = $_GET['code'] ?? '';
$decoded = base64_decode($encoded_code);
$parts = explode('-', $decoded);

if (count($parts) !== 2) die("Invalid Diploma Code.");

$user_id = intval($parts[0]);
$path_id = intval($parts[1]);

// --- SECURITY: VERIFY 100% PATH COMPLETION ---
// Count required courses in this path
$req_course_count = $conn->query("SELECT COUNT(*) FROM learning_path_courses WHERE learning_path_id = $path_id AND (is_required = 1 OR is_required IS NULL)")->fetch_row()[0];

// Count how many certificates the user has for those specific required courses
$earned_certs = $conn->query("SELECT COUNT(DISTINCT course_id) FROM certificates 
                              WHERE user_id = $user_id 
                              AND course_id IN (SELECT course_id FROM learning_path_courses WHERE learning_path_id = $path_id AND (is_required = 1 OR is_required IS NULL))")->fetch_row()[0];

if ($req_course_count == 0 || $earned_certs < $req_course_count) {
    die("This Professional Diploma has not been fully earned yet. Keep learning!");
}
// ---------------------------------------------

// 2. Fetch User and Path Details
$stmt = $conn->prepare("
    SELECT u.first_name, u.last_name, u.username, lp.title as path_title 
    FROM users u 
    JOIN learning_paths lp ON lp.id = ? 
    WHERE u.id = ?
");
$stmt->bind_param("ii", $path_id, $user_id);
$stmt->execute();
$cert = $stmt->get_result()->fetch_assoc();

if (!$cert) die("Invalid Diploma Data.");

$cert['issued_at'] = date('Y-m-d H:i:s'); // Use today's date for the diploma
$code = "CEH-PRO-" . date("Y") . "-" . $user_id . $path_id; // Generate a display ID

$student_name = trim($cert['first_name'] . ' ' . $cert['last_name']);
if(empty($student_name)) $student_name = $cert['username'];

// Fetch System Settings
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while($row = $set_res->fetch_assoc()) { $settings[$row['setting_key']] = $row['setting_value']; }
$logo_path = !empty($settings['site_logo']) ? $settings['site_logo'] : 'assets/images/logo.png';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Professional Diploma - <?php echo htmlspecialchars($student_name); ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@700;900&family=Montserrat:wght@400;700;800&family=Great+Vibes&display=swap" rel="stylesheet">
    <style>
        :root {
            --diploma-navy: #0c1a3d;
            --diploma-gold: #b47b2e;
            --gold-gradient: linear-gradient(135deg, #bf953f, #fcf6ba, #b38728, #fbf5b7, #aa771c);
        }

        body { margin: 0; padding: 0; background: #334155; display: flex; justify-content: center; align-items: center; min-height: 100vh; font-family: 'Montserrat', sans-serif; }

        .paper {
            width: 1120px; height: 790px;
            background: #fff; padding: 25px;
            position: relative; box-sizing: border-box;
            box-shadow: 0 50px 100px rgba(0,0,0,0.5);
        }

        .frame {
            border: 4px solid var(--diploma-navy);
            height: 100%; width: 100%;
            box-sizing: border-box; padding: 10px;
            position: relative;
        }

        .inner-frame {
            border: 2px solid var(--diploma-gold);
            height: 100%; width: 100%;
            box-sizing: border-box; padding: 40px;
            position: relative; overflow: hidden;
            background: radial-gradient(circle, #ffffff 0%, #f9fafb 100%);
        }

        /* Diagonal Watermark */
        .watermark {
            position: absolute; top: 50%; left: 50%;
            transform: translate(-50%, -50%) rotate(-30deg);
            font-family: 'Cinzel', serif; font-size: 100px; font-weight: 900;
            color: #000; opacity: 0.03; white-space: nowrap; z-index: 1; text-transform: uppercase;
        }

        .content { position: relative; z-index: 5; text-align: center; height: 100%; display: flex; flex-direction: column; justify-content: space-between; }

        .header img { height: 60px; margin-bottom: 10px; }
        .school-name { font-weight: 800; font-size: 20px; color: var(--diploma-navy); text-transform: uppercase; letter-spacing: 5px; }

        .main-title h1 {
            font-family: 'Cinzel', serif; font-size: 64px; color: var(--diploma-navy);
            margin: 10px 0 0 0; text-transform: uppercase; letter-spacing: 8px;
            text-shadow: 2px 2px 4px rgba(0,0,0,0.1);
        }
        .main-title .sub { font-size: 14px; font-weight: 700; color: var(--diploma-gold); letter-spacing: 4px; margin-top: -5px; }

        .award-text { font-size: 16px; color: #64748b; margin-top: 30px; font-weight: 600; text-transform: uppercase; }
        
        .student-name {
            font-family: 'Cinzel', serif; font-size: 58px; color: #000;
            font-weight: 900; margin: 15px 0; text-transform: uppercase;
            border-bottom: 3px solid var(--diploma-gold); display: inline-block; padding: 0 50px 10px 50px;
        }

        .mastery-text { font-size: 18px; color: #475569; margin-top: 30px; }
        
        .path-title {
            font-size: 42px; font-weight: 800; color: var(--diploma-navy);
            margin: 15px auto; max-width: 90%; line-height: 1.1;
        }

        .id-bar {
            display: flex; justify-content: space-between; width: 85%;
            margin: 30px auto; font-size: 14px; font-weight: 800; border-top: 1px solid #e2e8f0; padding-top: 20px;
        }

        .footer { display: flex; justify-content: space-between; align-items: flex-end; }
        .footer-col { width: 33%; text-align: center; }

        /* Premium Gold Seal */
        .gold-seal {
            width: 120px; height: 120px; background: var(--gold-gradient);
            clip-path: polygon(50% 0%, 61% 35%, 98% 35%, 68% 57%, 79% 91%, 50% 70%, 21% 91%, 32% 57%, 2% 35%, 39% 35%);
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 10px 20px rgba(0,0,0,0.2);
        }
        .seal-inner {
            width: 90px; height: 90px; border-radius: 50%; border: 2px solid #aa771c;
            background: var(--gold-gradient); display: flex; flex-direction: column;
            align-items: center; justify-content: center; color: #5c4008;
            font-size: 10px; font-weight: 900; text-transform: uppercase; line-height: 1.1;
        }

        .sig-font { font-family: 'Great Vibes', cursive; font-size: 38px; color: #000; margin-bottom: -10px; }
        .sig-line { border-top: 2px solid var(--diploma-navy); margin-top: 10px; padding-top: 5px; font-weight: 800; font-size: 14px; }
        .sig-title { font-size: 11px; color: #64748b; text-transform: uppercase; }

        @media print {
            @page { size: landscape; margin: 0; }
            body { background: #fff; }
            .paper { box-shadow: none; width: 100vw; height: 100vh; padding: 0; }
            .print-btn { display: none; }
            .watermark { opacity: 0.05 !important; }
        }

        .print-btn {
            position: fixed; bottom: 30px; right: 30px;
            background: var(--diploma-navy); color: #fff; border: none;
            padding: 15px 35px; border-radius: 50px; font-weight: 800;
            cursor: pointer; z-index: 999;
        }
    </style>
</head>
<body>

    <div class="paper">
        <div class="frame">
            <div class="inner-frame">
                
                <div class="watermark">PROFESSIONAL GRADUATE</div>

                <div class="content">
                    <div class="header">
                        <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="Logo">
                        <div class="school-name">Crypto Evangelist Hub</div>
                    </div>

                    <div class="main-title">
                        <h1>PROFESSIONAL DIPLOMA</h1>
                        <div class="sub">GLOBAL INDUSTRY CREDENTIAL</div>
                    </div>

                    <div>
                        <div class="award-text">This Diploma is Proudly Awarded To</div>
                        <div class="student-name"><?php echo htmlspecialchars($student_name); ?></div>
                    </div>

                    <div>
                        <div class="mastery-text">Having successfully completed all requirements and demonstrated mastery in</div>
                        <div class="path-title"><?php echo strtoupper($cert['path_title']); ?></div>
                    </div>

                    <div class="id-bar">
                        <span>DIPLOMA ID: <span style="color:var(--diploma-navy)"><?php echo htmlspecialchars($code); ?></span></span>
                        <span>VERIFIED AT: <span style="color:var(--diploma-navy)">CRYPTOEVANGELIST.AI/VERIFY</span></span>
                    </div>

                    <div class="footer">
                        <div class="footer-col">
                            <div style="font-weight: 800; font-size: 18px; margin-bottom: 10px;">
                                <?php echo date("F d, Y", strtotime($cert['issued_at'])); ?>
                            </div>
                            <div class="sig-line">DATE OF ISSUANCE</div>
                            <div class="sig-title">Official Recognition Date</div>
                        </div>

                        <div class="footer-col" style="display: flex; justify-content: center;">
                            <div class="gold-seal">
                                <div class="seal-inner">
                                    Official<br>Path<br>Mastery
                                </div>
                            </div>
                        </div>

                        <div class="footer-col">
                            <div class="sig-font">Adeniyi Olowoporoku</div>
                            <div class="sig-line">Adeniyi Olowoporoku</div>
                            <div class="sig-title">Founder & Program Director</div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <button onclick="window.print()" class="print-btn">Download Diploma (PDF)</button>

</body>
</html>