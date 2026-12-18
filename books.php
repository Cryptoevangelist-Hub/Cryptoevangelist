<?php
session_start();
require_once 'db.php';

// AJAX requests (category / access filter changes) ask for ?ajax=1 and get JSON back
$is_ajax = isset($_GET['ajax']);

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    if ($is_ajax) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'unauthenticated']);
        exit;
    }
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// Fetch Dynamic Store Currency Symbol
$sym_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_res ? ($sym_res->fetch_assoc()['setting_value'] ?? '₦') : '₦';

// 2. Fetch User Data
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
$user_avatar = !empty($current_user['avatar']) ? $current_user['avatar'] : "assets/images/avatars/placeholder.png";

// 3. Fetch Categories
$cat_sql = "SELECT DISTINCT category FROM books WHERE category IS NOT NULL AND category != '' ORDER BY category ASC";
$cat_result = $conn->query($cat_sql);
$categories = [];
while ($c = $cat_result->fetch_assoc()) {
    $categories[] = $c['category'];
}

// ---------------------------------------------------------------------------
// Helpers (defined up here so the AJAX branch below can use them)
// ---------------------------------------------------------------------------

// Preserve URL query params when toggling filters
function buildFilterUrl($cat = null, $acc = null) {
    global $category_filter, $access_filter;
    $c = ($cat !== null) ? $cat : $category_filter;
    $a = ($acc !== null) ? $acc : $access_filter;

    $query = [];
    if ($c !== 'All') $query['category'] = $c;
    if ($a !== 'all') $query['access'] = $a;

    return 'books.php' . (!empty($query) ? '?' . http_build_query($query) : '');
}

// One resource card (used by the main grid and the "Recommended" slider)
function renderResourceCard(array $book, bool $compact = false): string {
    global $currency_symbol;
    $sym        = $currency_symbol ?: '₦';
    $img        = !empty($book['thumbnail']) ? str_replace("../", "", $book['thumbnail']) : "";
    $price      = floatval($book['price'] ?? 0);
    $orig_price = floatval($book['original_price'] ?? 0);
    $has_slash  = ($orig_price > $price && $orig_price > 0);
    $cat        = !empty($book['category']) ? $book['category'] : 'General';

    ob_start(); ?>
    <a href="book-details.php?id=<?php echo (int)$book['id']; ?>" class="res-card<?php echo $compact ? ' is-compact' : ''; ?>">
        <div class="res-cover">
            <?php if ($img): ?>
                <img src="<?php echo htmlspecialchars($img); ?>"
                     alt="<?php echo htmlspecialchars($book['title']); ?>"
                     loading="lazy">
            <?php else: ?>
                <span class="res-placeholder"><ion-icon name="document-text-outline"></ion-icon></span>
            <?php endif; ?>
        </div>

        <div class="res-body">
            <div class="res-cat-row">
                <span class="res-cat"><?php echo htmlspecialchars($cat); ?></span>
                <?php if ($price > 0): ?>
                    <span class="res-badge"><ion-icon name="lock-closed"></ion-icon>Premium</span>
                <?php endif; ?>
            </div>
            <h3 class="res-title"><?php echo htmlspecialchars($book['title']); ?></h3>
        </div>

        <div class="res-foot">
            <div class="res-price-wrap">
                <span class="res-price<?php echo $price <= 0 ? ' is-free' : ''; ?>">
                    <?php echo ($price <= 0) ? 'Free' : htmlspecialchars($sym) . number_format($price, 2); ?>
                </span>
                <?php if ($has_slash): ?>
                    <del class="res-price-old"><?php echo htmlspecialchars($sym) . number_format($orig_price, 2); ?></del>
                <?php endif; ?>
            </div>
            <span class="res-go"><ion-icon name="arrow-forward-outline"></ion-icon></span>
        </div>
    </a>
    <?php
    return ob_get_clean();
}

// The results region (grid or empty state). Returned as a string so it can be
// rendered inline on first load AND sent back as JSON for AJAX updates.
function renderResultsHtml(array $books): string {
    ob_start();
    if (!empty($books)): ?>
        <div class="res-grid">
            <?php foreach ($books as $book) echo renderResourceCard($book); ?>
        </div>
    <?php else: ?>
        <div class="res-empty">
            <ion-icon name="folder-open-outline"></ion-icon>
            <p class="res-empty-title">No resources match these filters</p>
            <p class="res-empty-text">Try a different category or price, or start over.</p>
            <a href="books.php" class="js-filter res-empty-btn" data-cat="All" data-acc="all">Clear filters</a>
        </div>
    <?php endif;
    return ob_get_clean();
}

function resourceCountLabel(int $n): string {
    return $n . ' ' . ($n === 1 ? 'resource' : 'resources');
}

// 4. Filters (Category & Access)
$category_filter = isset($_GET['category']) ? trim($_GET['category']) : 'All';
$access_filter   = isset($_GET['access']) ? strtolower(trim($_GET['access'])) : 'all';

// Build Query Securely
$where_clauses = ["status = 'Active'"];
$params = [];
$types  = "";

// Category filter
if ($category_filter !== 'All' && !empty($category_filter)) {
    $where_clauses[] = "category = ?";
    $params[] = $category_filter;
    $types .= "s";
}

// Access filter (Free vs Premium)
if ($access_filter === 'free') {
    $where_clauses[] = "(price = 0 OR price IS NULL)";
} elseif ($access_filter === 'premium') {
    $where_clauses[] = "price > 0";
}

$where_sql = "WHERE " . implode(" AND ", $where_clauses);
$books_sql = "SELECT * FROM books $where_sql ORDER BY created_at DESC";

$stmt = $conn->prepare($books_sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$books_result = $stmt->get_result();

$all_books = [];
while ($b = $books_result->fetch_assoc()) {
    $all_books[] = $b;
}

// AJAX: return only the results region + count, skip the rest of the page
if ($is_ajax) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'html'        => renderResultsHtml($all_books),
        'count'       => count($all_books),
        'count_label' => resourceCountLabel(count($all_books)),
    ]);
    exit;
}

// 5. Fetch Random Books (For "Recommended for You" Slider)
$rec_sql = "SELECT * FROM books WHERE status = 'Active' ORDER BY RAND() LIMIT 8";
$rec_res = $conn->query($rec_sql);
$random_books = [];
if ($rec_res) {
    while ($r = $rec_res->fetch_assoc()) {
        $random_books[] = $r;
    }
}

// 6. Fetch Latest Uploads (For Sidebar)
$latest_sql = "SELECT * FROM books WHERE status = 'Active' ORDER BY created_at DESC LIMIT 5";
$latest_res = $conn->query($latest_sql);
$latest_books = [];
while ($row = $latest_res->fetch_assoc()) {
    $latest_books[] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Learning Resources - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- Night Mode -->
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>

    <style>
        /* ---------- Design tokens (light + night) ---------- */
        .res-page {
            --ink: #0f172a;
            --muted: #64748b;
            --faint: #94a3b8;
            --line: #e5e9f0;
            --line-strong: #cbd5e1;
            --surface: #ffffff;
            --soft: #f1f5f9;
            --accent: #2563eb;
            --free: #15803d;
            --prem-bg: rgba(15, 23, 42, 0.82);
            --prem-fg: #ffffff;
            --shadow: 0 10px 28px -14px rgba(15, 23, 42, 0.28);
            font-family: 'Plus Jakarta Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            color: var(--ink);
        }
        html.night-mode .res-page {
            --ink: #f1f5f9;
            --muted: #94a3b8;
            --faint: #64748b;
            --line: #26334a;
            --line-strong: #3b4b66;
            --surface: #151f33;
            --soft: #1c2840;
            --accent: #60a5fa;
            --free: #4ade80;
            --prem-bg: rgba(241, 245, 249, 0.9);
            --prem-fg: #0f172a;
            --shadow: 0 10px 28px -14px rgba(0, 0, 0, 0.7);
        }
        html.night-mode body { background-color: #0b1220 !important; color: #f1f5f9 !important; }

        .res-page a { text-decoration: none; }
        .res-page ion-icon { flex-shrink: 0; }
        .res-page :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

        /* ---------- Page header ---------- */
        .res-heading {
            font-size: clamp(1.6rem, 1.2rem + 1.4vw, 2.1rem);
            font-weight: 800;
            letter-spacing: -0.025em;
            line-height: 1.15;
            color: var(--ink);
            margin: 0;
        }
        .res-sub { color: var(--muted); font-size: 0.925rem; margin-top: 0.4rem; max-width: 46ch; }

        /* ---------- Category pills ---------- */
        .pill-row {
            display: flex;
            gap: 0.5rem;
            overflow-x: auto;
            position: relative;
            padding: 2px;
            margin: -2px;
            scrollbar-width: none;
            -ms-overflow-style: none;
        }
        .pill-row::-webkit-scrollbar { display: none; }
        @media (min-width: 640px) { .pill-row { flex-wrap: wrap; overflow: visible; } }

        .pill {
            display: inline-flex;
            align-items: center;
            white-space: nowrap;
            padding: 0.45rem 1rem;
            border-radius: 9999px;
            font-size: 0.82rem;
            font-weight: 600;
            color: var(--muted);
            background: transparent;
            border: 1px solid var(--line);
            transition: background-color .18s, color .18s, border-color .18s;
        }
        .pill:hover { color: var(--ink); border-color: var(--line-strong); background: var(--soft); }
        .pill.is-active { background: var(--ink); border-color: var(--ink); color: var(--surface); }

        /* ---------- Access segmented control ---------- */
        .seg {
            display: inline-flex;
            padding: 3px;
            gap: 2px;
            background: var(--soft);
            border-radius: 9999px;
        }
        .seg-btn {
            padding: 0.38rem 0.95rem;
            border-radius: 9999px;
            font-size: 0.8rem;
            font-weight: 600;
            color: var(--muted);
            transition: background-color .18s, color .18s, box-shadow .18s;
        }
        .seg-btn:hover { color: var(--ink); }
        .seg-btn.is-active {
            background: var(--surface);
            color: var(--ink);
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.12), 0 0 0 1px var(--line);
        }

        .res-count { font-size: 0.82rem; font-weight: 500; color: var(--muted); font-variant-numeric: tabular-nums; }

        /* ---------- Loading feedback ---------- */
        .res-progress { height: 2px; background: var(--line); border-radius: 2px; overflow: hidden; position: relative; margin-top: 1rem; }
        .res-progress::after {
            content: "";
            position: absolute; inset: 0 auto 0 0;
            width: 35%;
            background: var(--accent);
            border-radius: 2px;
            opacity: 0;
            transform: translateX(-100%);
        }
        .res-page.is-loading .res-progress::after { opacity: 1; animation: resSlide 0.9s ease-in-out infinite; }
        @keyframes resSlide { to { transform: translateX(300%); } }

        .res-results { transition: opacity .15s ease; scroll-margin-top: 90px; }
        .res-page.is-loading .res-results { opacity: .45; pointer-events: none; }

        /* ---------- Grid + cards ---------- */
        .res-grid { display: grid; gap: 1rem; grid-template-columns: 1fr; }
        @media (min-width: 560px) { .res-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (min-width: 1280px) { .res-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }

        .res-card {
            display: flex;
            flex-direction: column;
            height: 100%;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 14px;
            overflow: hidden;
            color: inherit;
            transition: border-color .2s, box-shadow .2s;
        }
        .res-card:hover { border-color: var(--line-strong); box-shadow: var(--shadow); }

        .res-cover {
            position: relative;
            aspect-ratio: 16 / 10;
            background: var(--soft);
            display: flex; align-items: center; justify-content: center;
            overflow: hidden;
        }
        .res-card.is-compact .res-cover { aspect-ratio: 4 / 3; }
        .res-cover img { width: 100%; height: 100%; object-fit: cover; transition: transform .5s ease; }
        .res-card:hover .res-cover img { transform: scale(1.03); }
        .res-placeholder { font-size: 1.9rem; color: var(--faint); display: flex; }

        .res-cat-row {
            display: flex; align-items: center; justify-content: space-between; gap: 0.5rem;
            margin-bottom: 0.35rem;
        }
        .res-badge {
            display: inline-flex; align-items: center; gap: 0.28rem;
            padding: 0.18rem 0.55rem;
            border-radius: 9999px;
            font-size: 0.68rem; font-weight: 700;
            background: var(--soft); color: var(--ink);
            border: 1px solid var(--line);
            flex-shrink: 0;
        }
        .res-badge ion-icon { font-size: 0.68rem; }

        .res-body { flex: 1; padding: 0.95rem 1rem 0.5rem; }
        .res-cat { display: block; font-size: 0.75rem; font-weight: 600; color: var(--muted); min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .res-title {
            font-size: 0.97rem; font-weight: 700; line-height: 1.35; letter-spacing: -0.01em;
            color: var(--ink); margin: 0;
            display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
            transition: color .18s;
        }
        .res-card:hover .res-title { color: var(--accent); }
        .res-card.is-compact .res-title { font-size: 0.88rem; }
        .res-card.is-compact .res-body { padding: 0.8rem 0.85rem 0.4rem; }

        .res-foot {
            display: flex; align-items: center; justify-content: space-between;
            padding: 0.6rem 1rem 0.9rem;
        }
        .res-price-wrap { display: flex; align-items: baseline; gap: 0.45rem; flex-wrap: wrap; }
        .res-price { font-size: 0.92rem; font-weight: 800; color: var(--ink); font-variant-numeric: tabular-nums; }
        .res-price.is-free { color: var(--free); }
        .res-price-old { font-size: 0.78rem; font-weight: 600; color: var(--faint); text-decoration: line-through; font-variant-numeric: tabular-nums; }
        .res-go {
            width: 28px; height: 28px; border-radius: 9999px;
            display: flex; align-items: center; justify-content: center;
            color: var(--muted); background: var(--soft);
            transition: background-color .18s, color .18s, transform .18s;
        }
        .res-card:hover .res-go { background: var(--ink); color: var(--surface); transform: translateX(2px); }

        /* ---------- Empty state ---------- */
        .res-empty {
            text-align: center;
            padding: 3.5rem 1.5rem;
            border: 1px dashed var(--line-strong);
            border-radius: 14px;
            color: var(--muted);
        }
        .res-empty ion-icon { font-size: 2.1rem; color: var(--faint); }
        .res-empty-title { font-size: 1rem; font-weight: 700; color: var(--ink); margin: 0.5rem 0 0.2rem; }
        .res-empty-text { font-size: 0.85rem; margin: 0; }
        .res-empty-btn {
            display: inline-block; margin-top: 1rem;
            padding: 0.5rem 1.1rem; border-radius: 9999px;
            font-size: 0.82rem; font-weight: 600;
            background: var(--ink); color: var(--surface) !important;
        }

        /* ---------- Section headings ---------- */
        .res-section-title { font-size: 1.05rem; font-weight: 700; letter-spacing: -0.01em; color: var(--ink); margin: 0; }
        .res-section-sub { font-size: 0.8rem; color: var(--muted); margin: 0.15rem 0 0; }

        /* ---------- Slider ---------- */
        .res-slider .uk-slider-container { padding: 4px 0 14px; }
        .res-slider .uk-slider-items > li { display: flex; }
        .res-slider .uk-slider-items > li > .res-card { width: 100%; }
        .slider-nav-btn {
            position: absolute; top: 42%; transform: translateY(-50%); z-index: 10;
            width: 36px; height: 36px;
            display: flex; align-items: center; justify-content: center;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 9999px;
            box-shadow: var(--shadow);
            color: var(--ink);
            transition: border-color .18s, background-color .18s;
        }
        .slider-nav-btn:hover { border-color: var(--line-strong); background: var(--soft); }
        .slider-nav-btn.is-prev { left: -14px; }
        .slider-nav-btn.is-next { right: -14px; }

        /* ---------- Sidebar ---------- */
        .side-panel {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 1.15rem;
        }
        .side-title { font-size: 0.95rem; font-weight: 700; color: var(--ink); margin: 0 0 0.85rem; letter-spacing: -0.01em; }

        .latest-item {
            display: flex; align-items: center; gap: 0.75rem;
            padding: 0.5rem; margin: 0 -0.5rem;
            border-radius: 10px;
            color: inherit;
            transition: background-color .18s;
        }
        .latest-item:hover { background: var(--soft); }
        .latest-thumb {
            width: 46px; height: 56px; border-radius: 8px; flex-shrink: 0; overflow: hidden;
            background: var(--soft); border: 1px solid var(--line);
            display: flex; align-items: center; justify-content: center; color: var(--faint);
        }
        .latest-thumb img { width: 100%; height: 100%; object-fit: cover; }
        .latest-title { font-size: 0.85rem; font-weight: 600; line-height: 1.3; color: var(--ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .latest-item:hover .latest-title { color: var(--accent); }
        .latest-meta { font-size: 0.75rem; color: var(--muted); margin-top: 0.1rem; }
        .latest-price { font-size: 0.78rem; font-weight: 700; color: var(--ink); margin-top: 0.15rem; }
        .latest-price.is-free { color: var(--free); }

        .chip {
            display: inline-flex; align-items: center;
            padding: 0.3rem 0.75rem;
            border-radius: 9999px;
            font-size: 0.78rem; font-weight: 600;
            color: var(--muted); background: var(--soft);
            transition: background-color .18s, color .18s;
        }
        .chip:hover { color: var(--ink); background: var(--line); }
        .chip.is-active { background: var(--ink); color: var(--surface); }

        @media (prefers-reduced-motion: reduce) {
            .res-page * { transition: none !important; animation: none !important; }
        }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">

    <div id="wrapper" class="is-verticle">

        <?php include 'includes/header.php'; ?>
 
        <div class="main_content py-8">
            <div class="container max-w-7xl mx-auto px-4 sm:px-6">

                <div id="resPage" class="res-page lg:flex lg:space-x-8"
                     data-category="<?php echo htmlspecialchars($category_filter, ENT_QUOTES); ?>"
                     data-access="<?php echo htmlspecialchars($access_filter, ENT_QUOTES); ?>">
                    
                    <!-- LEFT COLUMN: MAIN RESOURCE DIRECTORY -->
                    <div class="lg:w-8/12 flex-1 min-w-0"> 
                        
                        <!-- Page header -->
                        <div class="pb-6">
                            <h1 class="res-heading">Learning Resources</h1>
                            <p class="res-sub">Guides, templates, cheat sheets and practical tools for your crypto journey.</p>
                        </div>

                        <!-- Category filter -->
                        <nav class="pill-row" id="catRow" aria-label="Filter by category">
                            <a href="<?php echo buildFilterUrl('All'); ?>"
                               class="pill js-filter js-cat<?php echo ($category_filter === 'All') ? ' is-active' : ''; ?>"
                               data-cat="All"
                               <?php echo ($category_filter === 'All') ? 'aria-current="true"' : ''; ?>>All</a>
                            <?php foreach($categories as $cat): $isCatActive = ($category_filter === $cat); ?>
                                <a href="<?php echo buildFilterUrl($cat); ?>"
                                   class="pill js-filter js-cat<?php echo $isCatActive ? ' is-active' : ''; ?>"
                                   data-cat="<?php echo htmlspecialchars($cat, ENT_QUOTES); ?>"
                                   <?php echo $isCatActive ? 'aria-current="true"' : ''; ?>><?php echo htmlspecialchars($cat); ?></a>
                            <?php endforeach; ?>
                        </nav>

                        <!-- Access filter + count -->
                        <div class="flex items-center justify-between flex-wrap gap-3 mt-5">
                            <div class="seg" role="group" aria-label="Filter by price">
                                <a href="<?php echo buildFilterUrl(null, 'all'); ?>"
                                   class="seg-btn js-filter js-acc<?php echo ($access_filter === 'all') ? ' is-active' : ''; ?>"
                                   data-acc="all">Any price</a>
                                <a href="<?php echo buildFilterUrl(null, 'free'); ?>"
                                   class="seg-btn js-filter js-acc<?php echo ($access_filter === 'free') ? ' is-active' : ''; ?>"
                                   data-acc="free">Free</a>
                                <a href="<?php echo buildFilterUrl(null, 'premium'); ?>"
                                   class="seg-btn js-filter js-acc<?php echo ($access_filter === 'premium') ? ' is-active' : ''; ?>"
                                   data-acc="premium">Premium</a>
                            </div>
                            <span class="res-count" id="resCount" aria-live="polite"><?php echo resourceCountLabel(count($all_books)); ?></span>
                        </div>

                        <div class="res-progress" aria-hidden="true"></div>

                        <!-- Resources (replaced via AJAX) -->
                        <div class="res-results mt-6" id="resResults">
                            <?php echo renderResultsHtml($all_books); ?>
                        </div>

                        <!-- RECOMMENDED FOR YOU -->
                        <?php if (!empty($random_books)): ?>
                        <div class="mt-14">
                            <div class="flex items-end justify-between mb-4">
                                <div>
                                    <h2 class="res-section-title">Recommended for you</h2>
                                    <p class="res-section-sub">A few picks from the catalogue</p>
                                </div>
                            </div>

                            <div class="relative res-slider" uk-slider="finite: true">
                                <div class="uk-slider-container">
                                    <ul class="uk-slider-items uk-child-width-1-3@m uk-child-width-1-2@s uk-grid-small uk-grid">
                                        <?php foreach($random_books as $rbook): ?>
                                        <li><?php echo renderResourceCard($rbook, true); ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                <!-- Slider Controls -->
                                <a class="slider-nav-btn is-prev" href="#" uk-slider-item="previous" aria-label="Previous">
                                    <ion-icon name="chevron-back-outline"></ion-icon>
                                </a>
                                <a class="slider-nav-btn is-next" href="#" uk-slider-item="next" aria-label="Next">
                                    <ion-icon name="chevron-forward-outline"></ion-icon>
                                </a>
                            </div>
                        </div>
                        <?php endif; ?>

                    </div>
                    
                    <!-- RIGHT COLUMN: SIDEBAR -->
                    <div class="lg:w-4/12 w-full mt-10 lg:mt-0 space-y-5">

                        <!-- Latest Uploads Widget -->
                        <div class="side-panel">
                            <h2 class="side-title">Latest uploads</h2>

                            <div>
                                <?php if (!empty($latest_books)): ?>
                                    <?php foreach($latest_books as $lb): 
                                        $lb_img = !empty($lb['thumbnail']) ? str_replace("../", "", $lb['thumbnail']) : "";
                                        $lb_free = ($lb['price'] <= 0);
                                    ?>
                                    <a href="book-details.php?id=<?php echo (int)$lb['id']; ?>" class="latest-item">
                                        <div class="latest-thumb">
                                            <?php if ($lb_img): ?>
                                                <img src="<?php echo htmlspecialchars($lb_img); ?>" alt="" loading="lazy">
                                            <?php else: ?>
                                                <ion-icon name="document-text-outline" style="font-size:1.25rem"></ion-icon>
                                            <?php endif; ?>
                                        </div>

                                        <div class="flex-1 min-w-0"> 
                                            <div class="latest-title"><?php echo htmlspecialchars($lb['title']); ?></div> 
                                            <div class="latest-meta"><?php echo htmlspecialchars($lb['category'] ?? 'General'); ?></div>
                                            <div class="latest-price<?php echo $lb_free ? ' is-free' : ''; ?>">
                                                <?php echo $lb_free ? 'Free' : htmlspecialchars($currency_symbol) . number_format($lb['price'], 2); ?>
                                            </div>
                                        </div>
                                    </a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="latest-meta">No uploads yet.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Explore Topics Widget -->
                        <div class="side-panel">
                            <h2 class="side-title">Explore topics</h2>
                            <div class="flex flex-wrap gap-1.5">
                                <a href="books.php"
                                   class="chip js-filter js-cat<?php echo ($category_filter === 'All') ? ' is-active' : ''; ?>"
                                   data-cat="All" data-acc="all">All</a>
                                <?php foreach($categories as $cat): ?>
                                    <a href="<?php echo buildFilterUrl($cat); ?>"
                                       class="chip js-filter js-cat<?php echo ($category_filter === $cat) ? ' is-active' : ''; ?>"
                                       data-cat="<?php echo htmlspecialchars($cat, ENT_QUOTES); ?>"><?php echo htmlspecialchars($cat); ?></a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        
                    </div>
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <?php include 'includes/sidebar.php'; ?>

    </div>
 
    <?php include 'includes/footer.php'; ?>

    <!-- Realtime filtering (progressive enhancement: links still work without JS) -->
    <script>
    (function () {
        var page    = document.getElementById('resPage');
        var results = document.getElementById('resResults');
        var countEl = document.getElementById('resCount');
        var catRow  = document.getElementById('catRow');
        if (!page || !results || !window.fetch || !window.URLSearchParams) return;

        var state = { category: page.dataset.category, access: page.dataset.access };
        var controller = null;

        function buildUrl(s, ajax) {
            var p = new URLSearchParams();
            if (s.category !== 'All') p.set('category', s.category);
            if (s.access !== 'all')   p.set('access', s.access);
            if (ajax) p.set('ajax', '1');
            var q = p.toString();
            // use the page's own path so pretty URLs (/books) are preserved
            return window.location.pathname + (q ? '?' + q : '');
        }

        function readUrl() {
            var p = new URLSearchParams(window.location.search);
            return {
                category: (p.get('category') || 'All').trim() || 'All',
                access:   (p.get('access') || 'all').trim().toLowerCase() || 'all'
            };
        }

        function setActive() {
            document.querySelectorAll('.js-cat').forEach(function (el) {
                var on = el.dataset.cat === state.category;
                el.classList.toggle('is-active', on);
                if (on) el.setAttribute('aria-current', 'true'); else el.removeAttribute('aria-current');
            });
            document.querySelectorAll('.js-acc').forEach(function (el) {
                var on = el.dataset.acc === state.access;
                el.classList.toggle('is-active', on);
                if (on) el.setAttribute('aria-current', 'true'); else el.removeAttribute('aria-current');
            });

            // keep the active pill visible in the horizontally scrolling row (mobile)
            var active = catRow && catRow.querySelector('.js-cat.is-active');
            if (active && catRow.scrollWidth > catRow.clientWidth) {
                catRow.scrollTo({
                    left: active.offsetLeft - (catRow.clientWidth - active.offsetWidth) / 2,
                    behavior: 'smooth'
                });
            }
        }

        function load(next, push) {
            state = next;
            setActive();
            if (push) history.pushState(state, '', buildUrl(state, false));

            if (controller) controller.abort();
            controller = new AbortController();
            page.classList.add('is-loading');
            results.setAttribute('aria-busy', 'true');

            // bring results into view if the click came from the sidebar / far down the page
            var top = results.getBoundingClientRect().top;
            if (top < 0 || top > window.innerHeight - 120) {
                results.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }

            fetch(buildUrl(state, true), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal
            })
            .then(function (res) {
                if (res.status === 401) { window.location.href = 'login.php'; throw new Error('auth'); }
                if (!res.ok) throw new Error('http ' + res.status);
                return res.json();
            })
            .then(function (data) {
                results.innerHTML = data.html;
                countEl.textContent = data.count_label;
                page.classList.remove('is-loading');
                results.removeAttribute('aria-busy');
            })
            .catch(function (err) {
                if (err.name === 'AbortError' || err.message === 'auth') return;
                // anything else: fall back to a normal page load
                window.location.href = buildUrl(state, false);
            });
        }

        document.addEventListener('click', function (e) {
            var a = e.target.closest ? e.target.closest('a.js-filter') : null;
            if (!a || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            e.preventDefault();

            var next = {
                category: a.dataset.cat !== undefined ? a.dataset.cat : state.category,
                access:   a.dataset.acc !== undefined ? a.dataset.acc : state.access
            };
            if (next.category === state.category && next.access === state.access) return;
            load(next, true);
        });

        // Back / forward buttons
        window.addEventListener('popstate', function () { load(readUrl(), false); });
        history.replaceState(state, '', window.location.href);
    })();
    </script>
 
</body>
</html>