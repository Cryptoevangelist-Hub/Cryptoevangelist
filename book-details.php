<?php
session_start();
require_once 'db.php';

// 1. Security & Input Check
if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    header("Location: books.php");
    exit;
}

$book_id = intval($_GET['id']);
$user_id = $_SESSION['user_id'] ?? 0;

// 2. Fetch Book Data
$stmt = $conn->prepare("SELECT * FROM books WHERE id = ?");
$stmt->bind_param("i", $book_id);
$stmt->execute();
$book = $stmt->get_result()->fetch_assoc();

if (!$book) die("Book not found.");

// 3. Increment Views (Optional)
// $conn->query("UPDATE books SET views = views + 1 WHERE id = $book_id");

// 4. Helper Data, Dynamic Currency & SEO
$sys_res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('currency', 'currency_symbol', 'site_name')");
$sys_set = [];
if ($sys_res) {
    while ($sr = $sys_res->fetch_assoc()) {
        $sys_set[$sr['setting_key']] = $sr['setting_value'];
    }
}
$currency_code   = strtoupper($sys_set['currency'] ?? 'NGN');
$currency_symbol = $sys_set['currency_symbol'] ?? '₦';
$site_name_seo   = $sys_set['site_name'] ?? 'Crypto Evangelist Hub';

$img          = !empty($book['thumbnail']) ? str_replace("../", "", $book['thumbnail']) : "assets/images/book/book1.jpg";
$file_url     = !empty($book['file_path']) ? str_replace("../", "", $book['file_path']) : "#";
$price        = floatval($book['price'] ?? 0);
$orig_price   = floatval($book['original_price'] ?? 0);
$has_slash    = ($orig_price > $price && $orig_price > 0);
$discount_pct = $has_slash ? round((($orig_price - $price) / $orig_price) * 100) : 0;

// 5. CHECK ACCESS RIGHTS (The New Logic)
$has_access = false;

if ($price <= 0) {
    // Free Book -> Everyone has access (if logged in)
    if ($user_id > 0) $has_access = true;
} else {
    // Paid Book -> Check Purchase
    if ($user_id > 0) {
        $check = $conn->query("SELECT id FROM book_sales WHERE user_id = $user_id AND book_id = $book_id");
        if ($check->num_rows > 0) {
            $has_access = true;
        }
    }
}

// Check file existence physically
$file_exists = ($has_access && $file_url !== '#' && file_exists($file_url));
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <?php
        $protocol_seo  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $site_url      = $protocol_seo . '://' . ($_SERVER['HTTP_HOST'] ?? 'cryptoevangelist.ai');
        $canonical_url = $site_url . '/book-details?id=' . $book_id;
        $raw_book_desc = trim(strip_tags(html_entity_decode($book['description'] ?? '')));
        $seo_desc      = mb_substr(preg_replace('/\s+/', ' ', $raw_book_desc), 0, 160);
        if ($seo_desc === '') { $seo_desc = $book['title'] . ' - Digital learning resource on ' . $site_name_seo; }
        $seo_image     = $site_url . '/' . ltrim($img, '/');

        $book_schema = [
            "@context"    => "https://schema.org",
            "@type"       => ["Product", "Book"],
            "name"        => $book['title'],
            "description" => mb_substr(preg_replace('/\s+/', ' ', $raw_book_desc), 0, 500) ?: $book['title'],
            "image"       => [$seo_image],
            "sku"         => "CEH-BOOK-" . $book_id,
            "bookFormat"  => "https://schema.org/EBook",
            "category"    => $book['category'] ?: "Digital Resource",
            "author"      => ["@type" => "Organization", "name" => $site_name_seo],
            "publisher"   => ["@type" => "Organization", "name" => $site_name_seo],
            "offers"      => [
                "@type"         => "Offer",
                "url"           => $canonical_url,
                "priceCurrency" => $currency_code,
                "price"         => number_format($price, 2, '.', ''),
                "availability"  => "https://schema.org/InStock",
                "itemCondition" => "https://schema.org/NewCondition"
            ]
        ];
    ?>
    <title><?php echo htmlspecialchars($book['title']); ?> - <?php echo htmlspecialchars($site_name_seo); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="<?php echo htmlspecialchars($seo_desc); ?>">
    <link rel="canonical" href="<?php echo htmlspecialchars($canonical_url); ?>">
    <meta property="og:type" content="product">
    <meta property="og:title" content="<?php echo htmlspecialchars($book['title']); ?>">
    <meta property="og:description" content="<?php echo htmlspecialchars($seo_desc); ?>">
    <meta property="og:image" content="<?php echo htmlspecialchars($seo_image); ?>">
    <meta property="og:url" content="<?php echo htmlspecialchars($canonical_url); ?>">
    <script type="application/ld+json"><?php echo json_encode($book_schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?></script>
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        html.night-mode body { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode .bg-white { background-color: #111827 !important; color: #fff; }
        html.night-mode .text-gray-600 { color: #9ca3af; }

    /* Book Description Styling */
    .book-content p {
        margin-bottom: 1.6em; /* Adds space between paragraphs */
        line-height: 1.8;     /* Makes text easier to read */
        color: #4b5563;       /* Soft gray for readability */
    }
    .book-content ul {
        list-style-type: disc;
        padding-left: 1.5rem;
        margin-bottom: 1.5rem;
    }
    .book-content li {
        margin-bottom: 0.5rem;
    }
    .book-content strong {
        color: #111827; /* Darker black for bold text */
        font-weight: 700;
    }
    .book-content h1, .book-content h2, .book-content h3 {
        color: #1f2937;
        font-weight: 800;
        margin-top: 2rem;
        margin-bottom: 1rem;
    }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="<?php echo ($user_id > 0) ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container p-4 lg:p-10">

                <div class="lg:flex lg:space-x-10 bg-white rounded-lg shadow-sm p-6 lg:p-10 border border-gray-100">
                    
                    <!-- LEFT: Book Cover -->
                    <div class="lg:w-1/3 mb-8 lg:mb-0">
                        <div class="relative overflow-hidden rounded-lg shadow-lg">
                            <img src="<?php echo htmlspecialchars($img); ?>" alt="" class="w-full object-cover transform hover:scale-105 transition duration-500">
                        </div>
                        
                        <!-- Action Buttons -->
                        <div class="mt-6 space-y-3">
                            <?php if ($has_access): ?>
                                <!-- HAS ACCESS (Free or Purchased) -->
                                <?php if ($file_exists): ?>
                                    <a href="<?php echo htmlspecialchars($file_url); ?>" download class="block w-full bg-blue-600 text-white text-center py-3 rounded-md font-bold hover:bg-blue-700 transition shadow-md flex items-center justify-center">
                                        <ion-icon name="download-outline" class="mr-2 text-xl"></ion-icon> Download Resource
                                    </a>
                                    <a href="<?php echo htmlspecialchars($file_url); ?>" target="_blank" class="block w-full bg-gray-100 text-gray-700 text-center py-3 rounded-md font-bold hover:bg-gray-200 transition border border-gray-200">
                                        Read Online
                                    </a>
                                <?php else: ?>
                                    <button disabled class="block w-full bg-gray-300 text-gray-500 text-center py-3 rounded-md font-bold cursor-not-allowed">
                                        File Not Available
                                    </button>
                                <?php endif; ?>
                            
                            <?php else: ?>
                                <!-- NO ACCESS (Needs to Buy or Login) -->
                                <?php if ($user_id == 0): ?>
                                    <a href="login.php?return=<?php echo base64_encode($_SERVER['REQUEST_URI']); ?>" class="block w-full bg-blue-600 text-white text-center py-3 rounded-md font-bold hover:bg-blue-700">
                                        Login to Access
                                    </a>
                                <?php else: ?>
                                    <!-- Buy Button -->
                                    <a href="checkout?type=book&id=<?php echo $book_id; ?>" class="block w-full bg-green-600 text-white text-center py-3 px-4 rounded-md font-bold hover:bg-green-700 transition shadow-md flex items-center justify-center gap-2 transform hover:-translate-y-1">
                                        <ion-icon name="cart-outline" class="text-xl"></ion-icon> 
                                        <span>Buy Now - <?php echo htmlspecialchars($currency_symbol) . number_format($price, 2); ?></span>
                                        <?php if ($has_slash): ?>
                                            <del class="text-xs text-green-100 font-normal opacity-80"><?php echo htmlspecialchars($currency_symbol) . number_format($orig_price, 2); ?></del>
                                        <?php endif; ?>
                                    </a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- RIGHT: Details -->
                    <div class="lg:w-2/3">
                        <div class="flex items-center gap-3 mb-4">
                            <span class="bg-blue-100 text-blue-600 px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wider">
                                <?php echo htmlspecialchars($book['category']); ?>
                            </span>
                            <span class="text-gray-400 text-sm">
                                Added <?php echo date("F j, Y", strtotime($book['created_at'])); ?>
                            </span>
                        </div>

                        <h1 class="text-3xl lg:text-4xl font-extrabold text-gray-900 mb-6 leading-tight">
                            <?php echo htmlspecialchars($book['title']); ?>
                        </h1>
                        
                        <div class="mt-8">
    <h3 class="text-xl font-bold text-gray-900 mb-6 border-b pb-2">About this resource</h3>
    
    <!-- We removed htmlspecialchars so the TinyMCE formatting works -->
    <!-- We added the 'book-content' class to apply the CSS from Step 1 -->
    <div class="book-content text-lg">
        <?php echo $book['description']; ?>
    </div>
</div>

<!-- Price / Metadata -->
                        <div class="mt-8 border-t border-gray-100 pt-6 grid grid-cols-2 gap-4">
                            <div>
                                <span class="block text-xs font-bold text-gray-500 uppercase mb-1">Price</span>
                                <div class="flex items-baseline gap-2 flex-wrap">
                                    <span class="text-2xl font-extrabold text-gray-900">
                                        <?php echo ($price > 0) ? htmlspecialchars($currency_symbol) . number_format($price, 2) : 'Free'; ?>
                                    </span>
                                    <?php if ($has_slash): ?>
                                        <del class="text-sm text-gray-400 font-semibold"><?php echo htmlspecialchars($currency_symbol) . number_format($orig_price, 2); ?></del>
                                        <span class="text-[11px] font-bold bg-green-100 text-green-700 px-2 py-0.5 rounded-full">Save <?php echo $discount_pct; ?>%</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div>
                                <span class="block text-xs font-bold text-gray-500 uppercase mb-1">Format</span>
                                <span class="text-sm font-semibold text-gray-700">Digital Resource · Instant Access</span>
                            </div>
                        </div>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        
        <?php if($user_id > 0) include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>
</body>
</html>