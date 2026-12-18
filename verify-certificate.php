<?php
session_start();
require_once 'db.php';

// 1. Setup Context (Fake Login for Header to work without crashing, if needed)
// But generally, your header checks session. We just need to make sure we don't redirect.
// We define a flag to tell header/footer "This is a public page, hide sidebar"
$is_public_page = true; 

// Fetch Settings
$settings = [];
$res = $conn->query("SELECT * FROM system_settings");
while ($row = $res->fetch_assoc()) $settings[$row['setting_key']] = $row['setting_value'];
$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';

$message = "";
$result_data = null;
$is_valid = false;

// Handle Search
if (isset($_GET['code'])) {
    $code = trim($_GET['code']);
    if (!empty($code)) {
        $stmt = $conn->prepare("SELECT c.*, u.first_name, u.last_name, u.username, u.avatar, co.title as course_title 
                                FROM certificates c
                                JOIN users u ON c.user_id = u.id
                                JOIN courses co ON c.course_id = co.id
                                WHERE c.certificate_code = ?");
        $stmt->bind_param("s", $code);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($res->num_rows > 0) {
            $result_data = $res->fetch_assoc();
            $is_valid = true;
        } else {
            $message = "No record found for Certificate ID: <strong>" . htmlspecialchars($code) . "</strong>";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verify Certificate - <?php echo htmlspecialchars($site_name); ?></title>
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Custom Hero Logic */
        .verify-hero {
            background: #fff; /* Clean white base */
            min-height: 90vh; /* Full viewport height */
            display: flex;
            align-items: center;
            position: relative;
            overflow: hidden;
            padding-top: 40px;
        }
        
        /* Background Blob */
        .bg-blob {
            position: absolute;
            right: -10%;
            top: 10%;
            width: 50vw;
            height: 80vh;
            background: #fdf2f8; /* Very light pink/orange tint */
            border-radius: 50% 0 0 50%;
            z-index: 0;
            opacity: 0.6;
        }
        
        /* Input Styling */
        .verify-input {
            height: 60px;
            font-size: 1.1rem;
            border: 1px solid #e5e7eb;
            background: #f9fafb;
            border-radius: 8px 0 0 8px;
            padding-left: 25px;
            width: 100%;
            transition: all 0.3s;
        }
        .verify-input:focus { border-color: #d97706; background: #fff; outline: none; }
        
        .verify-btn {
            height: 60px;
            background: #d97706; /* Gold/Orange */
            color: white;
            font-weight: 700;
            padding: 0 40px;
            border-radius: 0 8px 8px 0;
            font-size: 1.1rem;
            transition: 0.3s;
            border: none;
            cursor: pointer;
        }
        .verify-btn:hover { background: #b45309; }

        /* Hide Sidebar Triggers */
        .header_inner .left-side .triger { display: none !important; }
    </style>
    
    <!-- Night Mode Script -->
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>
<body class="bg-white">

    <div id="wrapper" class="flex flex-col min-h-screen">
        
        <!-- SITE HEADER -->
        <?php include 'includes/header.php'; ?>

        <!-- HERO SECTION -->
        <div class="verify-hero">
            <div class="bg-blob"></div>

            <div class="container max-w-7xl mx-auto px-6 relative z-10">
                <div class="grid lg:grid-cols-2 gap-16 items-center">
                    
                    <!-- LEFT CONTENT -->
                    <div class="lg:pr-10 animate-fade">
                        <h1 class="text-5xl md:text-6xl font-extrabold text-gray-900 leading-tight mb-6">
                            Verify <span class="text-yellow-600">Student <br> Credentials</span>
                        </h1>
                        <p class="text-xl text-gray-500 mb-10 leading-relaxed font-light">
                            Enter the unique identification number found on the certificate to instantly verify individual credentials issued by <?php echo htmlspecialchars($site_name); ?>.
                        </p>
                        
                        <form action="" method="GET" class="flex shadow-2xl rounded-lg overflow-hidden max-w-lg mb-10">
                            <input type="text" name="code" class="verify-input" placeholder="Enter certificate ID..." value="<?php echo isset($_GET['code']) ? htmlspecialchars($_GET['code']) : ''; ?>" required>
                            <button type="submit" class="verify-btn">Search</button>
                        </form>

                        <!-- ERROR MESSAGE -->
                        <?php if(!empty($message)): ?>
                            <div class="bg-red-50 border-l-4 border-red-500 text-red-700 p-5 rounded shadow-sm max-w-lg">
                                <div class="flex items-center gap-3">
                                    <ion-icon name="alert-circle" class="text-2xl"></ion-icon>
                                    <span><?php echo $message; ?></span>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- SUCCESS RESULT CARD -->
                        <?php if($is_valid && $result_data): 
                            $name = trim($result_data['first_name'] . ' ' . $result_data['last_name']);
                            if(empty($name)) $name = $result_data['username'];
                            
                            $avatar = !empty($result_data['avatar']) ? $result_data['avatar'] : 'assets/images/avatars/placeholder.png';
                            if(!filter_var($avatar, FILTER_VALIDATE_URL)) $avatar = str_replace("../", "", $avatar);
                        ?>
                            <div class="bg-white rounded-xl shadow-2xl border border-gray-100 p-8 max-w-lg transform transition hover:-translate-y-1 duration-300">
                                <div class="flex items-center gap-4 mb-6 border-b border-gray-100 pb-4">
                                    <div class="bg-green-100 text-green-600 w-12 h-12 rounded-full flex items-center justify-center text-2xl shadow-sm">
                                        <ion-icon name="shield-checkmark"></ion-icon>
                                    </div>
                                    <div>
                                        <h3 class="text-xl font-bold text-gray-900">Valid Credential</h3>
                                        <p class="text-sm text-green-600 font-medium">Verified Official Record</p>
                                    </div>
                                </div>
                                
                                <div class="flex items-center gap-5 mb-6">
                                    <img src="<?php echo htmlspecialchars($avatar); ?>" class="w-16 h-16 rounded-full object-cover border-2 border-gray-200 shadow-md">
                                    <div>
                                        <div class="text-xs text-gray-400 uppercase font-bold tracking-wider mb-1">Issued To</div>
                                        <div class="text-xl font-bold text-gray-900"><?php echo htmlspecialchars($name); ?></div>
                                    </div>
                                </div>

                                <div class="bg-gray-50 rounded-lg p-4 mb-6 text-sm border border-gray-100">
                                    <div class="mb-3">
                                        <span class="block text-gray-400 text-xs uppercase font-bold">Course Completed</span>
                                        <span class="font-semibold text-gray-800 text-base"><?php echo htmlspecialchars($result_data['course_title']); ?></span>
                                    </div>
                                    <div class="flex justify-between">
                                        <div>
                                            <span class="block text-gray-400 text-xs uppercase font-bold">Issued Date</span>
                                            <span class="font-medium text-gray-700"><?php echo date("M d, Y", strtotime($result_data['issued_at'])); ?></span>
                                        </div>
                                        <div>
                                            <span class="block text-gray-400 text-xs uppercase font-bold">Cert ID</span>
                                            <span class="font-mono text-blue-600 font-medium"><?php echo htmlspecialchars($result_data['certificate_code']); ?></span>
                                        </div>
                                    </div>
                                </div>
                                
                                <a href="certificate-view.php?code=<?php echo htmlspecialchars($result_data['certificate_code']); ?>" target="_blank" class="block w-full text-center bg-gray-900 text-white font-bold py-3 rounded-lg hover:bg-gray-800 transition shadow-lg">
                                    View Digital Certificate
                                </a>
                            </div>
                        <?php endif; ?>

                    </div>

                    <!-- RIGHT IMAGE (African Professional) -->
                    <div class="hidden lg:block relative h-full">
                        <!-- Image Source: Professional African Man from Unsplash -->
                        <img src="https://images.unsplash.com/photo-1572021335469-31706a17aaef?ixlib=rb-4.0.3&auto=format&fit=crop&w=1000&q=80" 
                             class="absolute bottom-0 right-0 max-h-[85vh] object-cover z-10" 
                             style="mask-image: linear-gradient(to bottom, black 80%, transparent 100%); -webkit-mask-image: linear-gradient(to bottom, black 80%, transparent 100%);">
                        
                        <!-- Floating Decorative Elements -->
                        <div class="absolute top-20 right-20 bg-white p-4 rounded-xl shadow-xl z-20 animate-bounce" style="animation-duration: 3s;">
                             <div class="flex items-center gap-3">
                                 <div class="bg-green-100 text-green-600 w-10 h-10 rounded-full flex items-center justify-center"><ion-icon name="checkmark"></ion-icon></div>
                                 <div>
                                     <div class="text-xs text-gray-500 font-bold">Status</div>
                                     <div class="text-sm font-bold text-gray-900">Verified</div>
                                 </div>
                             </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>

        <!-- SITE FOOTER -->
        <?php include 'includes/footer.php'; ?>

    </div>
</body>
</html>