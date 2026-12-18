<?php
session_start();
require_once 'db.php';

// 1. GET USERNAME
if (!isset($_GET['username'])) {
    header("Location: index.php");
    exit;
}

$target_username = $conn->real_escape_string($_GET['username']);
$viewer_id = $_SESSION['user_id'] ?? 0;
$viewer_role = $_SESSION['role'] ?? 'Guest';

// 2. FETCH USER DATA
$sql = "SELECT id, username, first_name, last_name, avatar, bio, location, role, reputation, created_at, is_public, title_tag, facebook, twitter, linkedin 
        FROM users WHERE username = '$target_username'";
$result = $conn->query($sql);

if ($result->num_rows == 0) die("User not found.");
$user = $result->fetch_assoc();
$profile_id = $user['id'];

// 3. PRIVACY CHECK
$is_owner = ($viewer_id == $profile_id);
$is_admin = ($viewer_role == 'Admin');

if ($user['is_public'] == 0 && !$is_owner && !$is_admin) {
    // Show "Private Profile" Screen
    include 'includes/header.php';
    echo '<div class="main_content"><div class="container text-center py-20">
            <div class="text-6xl mb-4">🔒</div>
            <h2 class="text-2xl font-bold">This profile is private.</h2>
            <p class="text-gray-500">The user has chosen to keep their activity hidden.</p>
          </div></div>';
    include 'includes/footer.php';
    exit;
}

// 4. FETCH STATS (Smart Caching)
// Badges
$badges_res = $conn->query("SELECT b.*, ub.awarded_at FROM user_badges ub JOIN badges b ON ub.badge_id = b.id WHERE ub.user_id = $profile_id");
$badges = [];
while($b = $badges_res->fetch_assoc()) $badges[] = $b;

// Certificates
$certs_res = $conn->query("SELECT c.certificate_code, co.title, c.issued_at FROM certificates c JOIN courses co ON c.course_id = co.id WHERE c.user_id = $profile_id ORDER BY c.issued_at DESC");
$certs = [];
while($c = $certs_res->fetch_assoc()) $certs[] = $c;

// Forum Stats
$threads_count = $conn->query("SELECT COUNT(*) FROM forum_threads WHERE user_id = $profile_id")->fetch_row()[0];
$replies_count = $conn->query("SELECT COUNT(*) FROM forum_replies WHERE user_id = $profile_id")->fetch_row()[0];

// Helpers
$full_name = trim($user['first_name'] . ' ' . $user['last_name']);
if(empty($full_name)) $full_name = $user['username'];
$avatar = !empty($user['avatar']) ? $user['avatar'] : 'assets/images/avatars/placeholder.png';
$avatar = str_replace("../", "", $avatar);
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title><?php echo htmlspecialchars($full_name); ?> - Profile</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    
    <!-- SEO & Social Cards -->
    <meta property="og:title" content="Check out <?php echo $user['username']; ?>'s Profile on Crypto Hub">
    <meta property="og:description" content="Reputation: <?php echo $user['reputation']; ?> | Badges: <?php echo count($badges); ?>">
    <meta property="og:image" content="<?php echo (isset($_SERVER['HTTPS']) ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'] . "/" . $avatar; ?>">
    
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Modern Gradient Header */
        .profile-header-bg {
            background: linear-gradient(135deg, #1e3a8a 0%, #3b82f6 100%);
            height: 220px;
        }
        .profile-avatar-wrapper {
            margin-top: -60px;
            border: 5px solid white;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }
        .rep-badge {
            background: linear-gradient(45deg, #fbbf24, #d97706);
            color: white;
            text-shadow: 0 1px 2px rgba(0,0,0,0.2);
        }
        /* Night Mode */
        html.night-mode .profile-avatar-wrapper { border-color: #1f2937; }
        html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode .text-gray-600, html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .border-gray-100 { border-color: #374151 !important; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="<?php echo ($viewer_id > 0) ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            
            <!-- HERO BACKGROUND -->
            <div class="profile-header-bg relative">
                <!-- Share Button (Top Right) -->
                <div class="absolute top-6 right-6">
                    <button onclick="copyLink()" class="bg-white bg-opacity-20 hover:bg-opacity-30 text-white px-4 py-2 rounded-full text-sm font-bold backdrop-blur-md transition flex items-center">
                        <ion-icon name="share-social" class="mr-2"></ion-icon> Share Profile
                    </button>
                </div>
            </div>

            <div class="container max-w-5xl mx-auto px-4 pb-12">
                
                <div class="flex flex-col md:flex-row gap-8">
                    
                    <!-- LEFT: User Info Card -->
                    <div class="w-full md:w-1/3 relative z-10">
                        <div class="bg-white rounded-xl shadow-md p-6 text-center -mt-16">
                            <img src="<?php echo htmlspecialchars($avatar); ?>" class="w-32 h-32 rounded-full mx-auto profile-avatar-wrapper object-cover bg-gray-100">
                            
                            <h1 class="text-2xl font-bold mt-4 text-gray-800"> <?php echo htmlspecialchars($full_name); ?> </h1>
                            <p class="text-blue-600 font-medium text-sm">@<?php echo htmlspecialchars($user['username']); ?></p>
                            
                            <div class="mt-3 inline-block px-3 py-1 bg-gray-100 rounded-full text-xs font-bold text-gray-500 uppercase tracking-wide">
                                <?php echo htmlspecialchars($user['title_tag']); ?>
                            </div>

                            <!-- Reputation Score -->
                            <div class="mt-6 flex justify-center items-center space-x-2">
                                <div class="rep-badge rounded-full px-4 py-1.5 flex items-center">
                                    <ion-icon name="diamond" class="mr-2"></ion-icon>
                                    <span class="font-bold text-lg"><?php echo number_format($user['reputation']); ?></span> <span class="text-xs ml-1 opacity-80">REP</span>
                                </div>
                            </div>

                            <!-- Bio -->
                            <div class="mt-6 text-gray-600 text-sm leading-relaxed text-left border-t pt-4">
                                <?php echo !empty($user['bio']) ? nl2br(htmlspecialchars($user['bio'])) : '<span class="italic text-gray-400">No bio provided.</span>'; ?>
                            </div>

                            <!-- Meta -->
                            <div class="mt-4 space-y-2 text-sm text-gray-500 text-left">
                                <div class="flex items-center"><ion-icon name="calendar-outline" class="mr-3 text-lg"></ion-icon> Joined <?php echo date("M Y", strtotime($user['created_at'])); ?></div>
                                <?php if(!empty($user['location'])): ?>
                                    <div class="flex items-center"><ion-icon name="location-outline" class="mr-3 text-lg"></ion-icon> <?php echo htmlspecialchars($user['location']); ?></div>
                                <?php endif; ?>
                            </div>

                            <!-- Action Buttons -->
                            <div class="mt-6 flex gap-2">
                                <?php if($viewer_id > 0 && !$is_owner): ?>
                                    <a href="messages.php?chat_id=<?php echo $profile_id; ?>" class="flex-1 bg-blue-600 text-white py-2 rounded-md font-bold hover:bg-blue-700 transition shadow-sm">
                                        Message
                                    </a>
                                <?php elseif($is_owner): ?>
                                    <a href="setting.php" class="flex-1 bg-gray-100 text-gray-700 py-2 rounded-md font-bold hover:bg-gray-200 transition">
                                        Edit Profile
                                    </a>
                                <?php else: ?>
                                    <a href="login.php" class="flex-1 bg-blue-600 text-white py-2 rounded-md font-bold hover:bg-blue-700">
                                        Login to Connect
                                    </a>
                                <?php endif; ?>
                            </div>
                            
                            <!-- Socials (Smart Link Fix) -->
                            <div class="mt-6 flex justify-center space-x-4 text-xl text-gray-400">
                                <?php 
                                    // Helper function to force HTTPS
                                    function social_link($url) {
                                        if (empty($url)) return '';
                                        if (!preg_match("~^(?:f|ht)tps?://~i", $url)) {
                                            $url = "https://" . $url;
                                        }
                                        return htmlspecialchars($url);
                                    }
                                ?>

                                <?php if(!empty($user['facebook'])): ?>
                                    <a href="<?php echo social_link($user['facebook']); ?>" target="_blank" class="hover:text-blue-600 transition"><ion-icon name="logo-facebook"></ion-icon></a>
                                <?php endif; ?>
                                
                                <?php if(!empty($user['twitter'])): ?>
                                    <a href="<?php echo social_link($user['twitter']); ?>" target="_blank" class="hover:text-blue-400 transition"><ion-icon name="logo-twitter"></ion-icon></a>
                                <?php endif; ?>
                                
                                <?php if(!empty($user['linkedin'])): ?>
                                    <a href="<?php echo social_link($user['linkedin']); ?>" target="_blank" class="hover:text-blue-700 transition"><ion-icon name="logo-linkedin"></ion-icon></a>
                                <?php endif; ?>
                            </div>

                        </div>
                    </div>

                    <!-- RIGHT: Achievements & Content -->
                    <div class="w-full md:w-2/3 mt-6">
                        
                        <!-- Badges Showcase -->
                        <div class="bg-white rounded-xl shadow-sm p-6 mb-6">
                            <h3 class="text-lg font-bold text-gray-800 mb-4 border-b pb-2 flex items-center">
                                <ion-icon name="trophy-outline" class="mr-2 text-yellow-500"></ion-icon> Badges & Achievements
                            </h3>
                            <?php if(!empty($badges)): ?>
                                <div class="grid grid-cols-3 sm:grid-cols-4 gap-4">
                                    <?php foreach($badges as $badge): 
                                        $bg = "bg-" . $badge['color'] . "-100";
                                        $txt = "text-" . $badge['color'] . "-600";
                                    ?>
                                    <div class="text-center group relative cursor-help">
                                        <div class="w-14 h-14 mx-auto rounded-full <?php echo $bg; ?> <?php echo $txt; ?> flex items-center justify-center text-2xl shadow-inner mb-2 transform group-hover:scale-110 transition">
                                            <ion-icon name="<?php echo htmlspecialchars($badge['icon']); ?>"></ion-icon>
                                        </div>
                                        <div class="text-xs font-bold text-gray-700 leading-tight"><?php echo htmlspecialchars($badge['name']); ?></div>
                                        
<!-- Tooltip -->
                                        <div class="absolute bottom-full left-1/2 transform -translate-x-1/2 mb-2 w-32 bg-gray-800 text-white text-[10px] p-2 rounded opacity-0 group-hover:opacity-100 transition pointer-events-none z-20">
                                            <?php echo htmlspecialchars($badge['description']); ?>
                                            <div class="text-gray-400 mt-1">
                                                <?php 
                                                    $earned_date = $badge['awarded_at'];
                                                    if (!empty($earned_date) && $earned_date != '0000-00-00 00:00:00') {
                                                        echo "Earned " . date("M Y", strtotime($earned_date));
                                                    } else {
                                                        echo "Achievement Unlocked";
                                                    }
                                                ?>
                                            </div>
                                        </div>
                                    </div> 
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="col-span-4 text-center py-10">
                                    <p class="text-gray-500 text-sm italic">No badges earned yet.</p>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Stats & Certs Grid -->
                        <div class="grid md:grid-cols-2 gap-6 mb-6">
                            
                            <!-- Community Stats -->
                            <div class="bg-white rounded-xl shadow-sm p-6">
                                <h3 class="text-lg font-bold text-gray-800 mb-4 flex items-center">
                                    <ion-icon name="chatbubbles-outline" class="mr-2 text-blue-500"></ion-icon> Community Stats
                                </h3>
                                <div class="flex justify-between items-center border-b border-gray-100 pb-3 mb-3">
                                    <span class="text-gray-600">Discussions Started</span>
                                    <span class="font-bold text-gray-900"><?php echo $threads_count; ?></span>
                                </div>
                                <div class="flex justify-between items-center border-b border-gray-100 pb-3 mb-3">
                                    <span class="text-gray-600">Replies Posted</span>
                                    <span class="font-bold text-gray-900"><?php echo $replies_count; ?></span>
                                </div>
                                <div class="flex justify-between items-center">
                                    <span class="text-gray-600">Reputation Level</span>
                                    <span class="font-bold text-green-600">
                                        <?php 
                                            if($user['reputation'] > 500) echo "Expert";
                                            elseif($user['reputation'] > 100) echo "Active";
                                            else echo "Beginner";
                                        ?>
                                    </span>
                                </div>
                            </div>

                            <!-- Certifications -->
                            <div class="bg-white rounded-xl shadow-sm p-6">
                                <h3 class="text-lg font-bold text-gray-800 mb-4 flex items-center">
                                    <ion-icon name="medal-outline" class="mr-2 text-green-500"></ion-icon> Certifications
                                </h3>
                                <?php if(!empty($certs)): ?>
                                    <ul class="space-y-3">
                                        <?php foreach($certs as $cert): ?>
                                        <li class="flex items-start">
                                            <ion-icon name="ribbon" class="text-yellow-500 mt-1 mr-2"></ion-icon>
                                            <div>
                                                <div class="text-sm font-bold text-gray-800"><?php echo htmlspecialchars($cert['title']); ?></div>
                                                <div class="text-xs text-gray-400">Issued <?php echo date("M Y", strtotime($cert['issued_at'])); ?></div>
                                            </div>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <p class="text-gray-500 text-sm italic">No certifications yet.</p>
                                <?php endif; ?>
                            </div>

                        </div>

                    </div>

                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php if($viewer_id > 0) include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>

    <script>
        function copyLink() {
            var dummy = document.createElement('input'),
            text = window.location.href;
            document.body.appendChild(dummy);
            dummy.value = text;
            dummy.select();
            document.execCommand('copy');
            document.body.removeChild(dummy);
            
            UIkit.notification({message: 'Profile Link Copied!', status: 'success', pos: 'top-right'});
        }
    </script>

</body>
</html>