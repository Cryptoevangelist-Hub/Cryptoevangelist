<?php
session_start();
require_once 'db.php';

// AJAX mode (category tabs + pagination): ?ajax=1 returns JSON only.
$is_ajax = (isset($_GET['ajax']) && $_GET['ajax'] === '1');
if ($is_ajax) {
    ob_start(); // swallow stray output from includes so the JSON stays clean
}

// =========================================================================
// HELPERS (prefixed art_ so they can't clash with your includes)
// =========================================================================

/** Run a prepared SELECT and return all rows (empty array + log on failure). */
function art_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('[articles] prepare failed: ' . $conn->error);
            return [];
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            error_log('[articles] execute failed: ' . $stmt->error);
            $stmt->close();
            return [];
        }
        $res = $stmt->get_result();
        $stmt->close();
        return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    } catch (Throwable $e) {
        error_log('[articles] query error: ' . $e->getMessage());
        return [];
    }
}

/** Slug if available, fallback to ID (same rule as before). */
function art_read_link(array $row): string {
    return !empty($row['slug'])
        ? '/news/' . rawurlencode($row['slug'])
        : '/article-read.php?id=' . (int)$row['id'];
}

/** Plain-text version of the stored article HTML. */
function art_plain($html): string {
    $text = strip_tags(html_entity_decode((string)$html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return trim(preg_replace('/\s+/u', ' ', $text));
}

function art_excerpt(string $plain, int $len = 220): string {
    if (mb_strlen($plain) > $len) {
        $plain = rtrim(mb_substr($plain, 0, $len)) . '…';
    }
    return $plain;
}

/** URL for a list state (category + page) – used for no-JS fallback links. */
function art_list_url(string $cat = 'All', int $page = 1): string {
    $q = [];
    if ($cat !== 'All') { $q['category'] = $cat; }
    if ($page > 1)      { $q['page'] = $page; }
    return 'articles.php' . (!empty($q) ? '?' . http_build_query($q) : '');
}

function art_e($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/** Renders the article cards (first load AND AJAX). */
function art_render_articles(array $rows, bool $logged_in): string {
    ob_start();
    if (!empty($rows)):
        foreach ($rows as $row):
            $aid  = (int)$row['id'];
            $img  = !empty($row['image']) ? $row['image'] : 'assets/images/blog/blog-1.jpg';
            $img  = str_replace('../', '', $img);
            $link = art_read_link($row);
            $cat  = (string)($row['category'] ?? '');

            $plain   = art_plain($row['content'] ?? '');
            $words   = count(preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY));
            $minutes = max(1, (int)ceil($words / 220));
            $ts      = strtotime((string)($row['created_at'] ?? ''));
            $source  = trim((string)($row['source_name'] ?? ''));

            $liked      = ((int)$row['user_liked'] > 0);
            $bookmarked = ((int)$row['user_bookmarked'] > 0);
    ?>
    <article class="art-card">
        <a href="<?php echo art_e($link); ?>" class="art-thumb" tabindex="-1" aria-hidden="true">
            <img src="<?php echo art_e($img); ?>" alt="" loading="lazy"
                 onerror="this.onerror=null;this.src='assets/images/blog/blog-1.jpg';">
        </a>

        <div class="art-main">
            <div class="art-top">
                <?php if ($cat !== ''): ?>
                <a href="<?php echo art_e(art_list_url($cat)); ?>" class="art-cat js-filter" data-cat="<?php echo art_e($cat); ?>"><?php echo art_e($cat); ?></a>
                <?php endif; ?>
                <?php if ($words > 0): ?><span class="art-read"><?php echo $minutes; ?> min read</span><?php endif; ?>
            </div>

            <h3 class="art-title"><a href="<?php echo art_e($link); ?>"><?php echo art_e($row['title']); ?></a></h3>
            <p class="art-excerpt"><?php echo art_e(art_excerpt($plain)); ?></p>

            <div class="art-foot">
                <div class="art-meta">
                    <?php if ($ts): ?><span><?php echo art_e(date('M j, Y', $ts)); ?></span><?php endif; ?>
                    <?php if ($ts && $source !== ''): ?><span class="dot">•</span><?php endif; ?>
                    <?php if ($source !== ''): ?><span class="art-source"><?php echo art_e($source); ?></span><?php endif; ?>
                </div>

                <div class="art-actions">
                    <button type="button" class="act js-act<?php echo $liked ? ' is-on' : ''; ?>"
                            data-action="like" data-id="<?php echo $aid; ?>"
                            aria-pressed="<?php echo $liked ? 'true' : 'false'; ?>" aria-label="Like">
                        <ion-icon name="<?php echo $liked ? 'thumbs-up' : 'thumbs-up-outline'; ?>"></ion-icon>
                        <span class="count"><?php echo (int)$row['like_count']; ?></span>
                    </button>

                    <span class="act is-static" title="Comments">
                        <ion-icon name="chatbubble-ellipses-outline"></ion-icon>
                        <span><?php echo (int)$row['comment_count']; ?></span>
                    </span>

                    <button type="button" class="act act-bm js-act<?php echo $bookmarked ? ' is-on' : ''; ?>"
                            data-action="bookmark" data-id="<?php echo $aid; ?>"
                            aria-pressed="<?php echo $bookmarked ? 'true' : 'false'; ?>" aria-label="Bookmark">
                        <ion-icon name="<?php echo $bookmarked ? 'bookmark' : 'bookmark-outline'; ?>"></ion-icon>
                    </button>
                </div>
            </div>
        </div>
    </article>
    <?php
        endforeach;
    else: ?>
        <div class="art-empty">
            <ion-icon name="newspaper-outline"></ion-icon>
            <p class="art-empty-title">No articles found</p>
            <p class="art-empty-text">There's nothing in this category yet.</p>
            <a href="articles.php" class="art-empty-btn js-filter" data-cat="All">View all articles</a>
        </div>
    <?php endif;
    return ob_get_clean();
}

/** Prev / current / Next controls. Empty string when there is only one page. */
function art_render_pager(int $page, bool $has_next, string $cat): string {
    if ($page <= 1 && !$has_next) { return ''; }
    ob_start(); ?>
    <nav class="art-pager" aria-label="Pagination">
        <?php if ($page > 1): ?>
            <a href="<?php echo art_e(art_list_url($cat, $page - 1)); ?>" class="pg js-page" data-page="<?php echo $page - 1; ?>">
                <ion-icon name="chevron-back-outline"></ion-icon> Prev
            </a>
        <?php endif; ?>
        <span class="pg-current">Page <?php echo $page; ?></span>
        <?php if ($has_next): ?>
            <a href="<?php echo art_e(art_list_url($cat, $page + 1)); ?>" class="pg js-page" data-page="<?php echo $page + 1; ?>">
                Next <ion-icon name="chevron-forward-outline"></ion-icon>
            </a>
        <?php endif; ?>
    </nav>
    <?php
    return ob_get_clean();
}

// =========================================================================
// 1. Check Login Status (Do not redirect, just check)
// =========================================================================
$is_logged_in = isset($_SESSION['user_id']);
$user_id = $is_logged_in ? (int)$_SESSION['user_id'] : 0; // Default to 0 if guest

// =========================================================================
// 2. Fetch User Data (Only if logged in, and not needed for AJAX)
// =========================================================================
$user_avatar = "assets/images/avatars/placeholder.png";
$username = "Guest";

if ($is_logged_in && !$is_ajax) {
    $u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
    $u_stmt->bind_param("i", $user_id);
    $u_stmt->execute();
    $current_user = $u_stmt->get_result()->fetch_assoc();
    if ($current_user) {
        $user_avatar = !empty($current_user['avatar']) ? $current_user['avatar'] : "assets/images/avatars/placeholder.png";
        $username = $current_user['username'];
    }
}

// =========================================================================
// 3. Category filter + pagination (validated)
// =========================================================================
$filter_category = (isset($_GET['category']) && is_string($_GET['category']) && trim($_GET['category']) !== '')
    ? trim($_GET['category'])
    : 'All';

$limit  = 5;
$page   = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$page   = max(1, min($page, 100000));
$offset = ($page - 1) * $limit;

// =========================================================================
// 4. Main query – ONE statement instead of 5+ queries per article.
//    Counts and the current user's like/bookmark state come back with each row.
//    We ask for limit+1 rows so we know if a "Next" page really exists.
// =========================================================================
$params = [$user_id, $user_id];
$types  = 'ii';
$where  = '';
if ($filter_category !== 'All') {
    $where    = 'WHERE a.category = ?';
    $params[] = $filter_category;
    $types   .= 's';
}
$params[] = $offset;
$params[] = $limit + 1;
$types   .= 'ii';

$sql = "SELECT a.*,
            (SELECT COUNT(*) FROM article_comments c WHERE c.article_id = a.id) AS comment_count,
            (SELECT COUNT(*) FROM article_likes l WHERE l.article_id = a.id) AS like_count,
            (SELECT COUNT(*) FROM article_likes ul WHERE ul.article_id = a.id AND ul.user_id = ?) AS user_liked,
            (SELECT COUNT(*) FROM article_bookmarks ub WHERE ub.article_id = a.id AND ub.user_id = ?) AS user_bookmarked
        FROM articles a
        $where
        ORDER BY a.created_at DESC
        LIMIT ?, ?";

$articles = art_rows($conn, $sql, $types, $params);
$has_next = count($articles) > $limit;
if ($has_next) {
    $articles = array_slice($articles, 0, $limit);
}

$feed_title = ($filter_category === 'All') ? 'Latest articles' : $filter_category;

// AJAX: return only the feed + pager
if ($is_ajax) {
    $payload = json_encode([
        'html'     => art_render_articles($articles, $is_logged_in),
        'pager'    => art_render_pager($page, $has_next, $filter_category),
        'title'    => $feed_title,
        'category' => $filter_category,
        'page'     => $page,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP);

    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($payload === false) {
        http_response_code(500);
        echo json_encode(['error' => 'encode_failed']);
    } else {
        echo $payload;
    }
    exit;
}

// =========================================================================
// 5. Top 3 categories for the tabs
// =========================================================================
$categories = art_rows($conn,
    "SELECT category, COUNT(*) as count 
     FROM articles 
     GROUP BY category 
     ORDER BY count DESC 
     LIMIT 3");

// 6. Recent posts (sidebar)
$recent_posts = art_rows($conn, "SELECT id, title, slug, created_at FROM articles ORDER BY created_at DESC LIMIT 5");

// 7. Hot topics
$hot_topics = art_rows($conn, "SELECT category, COUNT(*) as usage_count FROM articles GROUP BY category ORDER BY usage_count DESC LIMIT 4");
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>News &amp; Articles - Crypto Evangelist Hub</title>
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

    <script>
        if (localStorage.getItem('gmtNightMode')) {
            document.documentElement.className += ' night-mode';
        }
    </script>

    <style>
        /* ---------- Tokens (light + night) ---------- */
        .art-page {
            --ink: #0f172a;
            --muted: #64748b;
            --faint: #94a3b8;
            --line: #e5e9f0;
            --line-strong: #cbd5e1;
            --surface: #ffffff;
            --soft: #f1f5f9;
            --accent: #2563eb;
            --accent-soft: rgba(37, 99, 235, 0.10);
            --amber: #d97706;
            --shadow: 0 10px 28px -14px rgba(15, 23, 42, 0.28);
            font-family: 'Plus Jakarta Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            color: var(--ink);
        }
        html.night-mode .art-page {
            --ink: #f1f5f9;
            --muted: #94a3b8;
            --faint: #64748b;
            --line: #26334a;
            --line-strong: #3b4b66;
            --surface: #151f33;
            --soft: #1c2840;
            --accent: #60a5fa;
            --accent-soft: rgba(96, 165, 250, 0.16);
            --amber: #fbbf24;
            --shadow: 0 10px 28px -14px rgba(0, 0, 0, 0.7);
        }
        html.night-mode body { background-color: #0b1220 !important; color: #f1f5f9 !important; }

        .art-page a { text-decoration: none; }
        .art-page ion-icon { flex-shrink: 0; }
        .art-page :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

        /* ---------- Layout ---------- */
        .art-layout { display: grid; gap: 2rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
        @media (min-width: 1024px) { .art-layout.has-side { grid-template-columns: minmax(0, 1fr) 300px; } }
        .art-side { display: grid; gap: 1.25rem; }
        @media (min-width: 1024px) { .art-side { position: sticky; top: 96px; } }

        /* ---------- Header + tabs ---------- */
        .art-heading { font-size: clamp(1.6rem, 1.2rem + 1.4vw, 2.1rem); font-weight: 800; letter-spacing: -0.025em; line-height: 1.15; margin: 0; color: var(--ink); }
        .art-sub { color: var(--muted); font-size: 0.925rem; margin-top: 0.4rem; max-width: 52ch; }

        .art-tabs { display: flex; gap: 0.5rem; overflow-x: auto; padding: 2px; margin: 1.25rem -2px 0; scrollbar-width: none; -ms-overflow-style: none; }
        .art-tabs::-webkit-scrollbar { display: none; }
        @media (min-width: 640px) { .art-tabs { flex-wrap: wrap; overflow: visible; } }
        .art-tab {
            display: inline-flex; align-items: center; white-space: nowrap;
            padding: 0.45rem 1rem; border-radius: 9999px;
            font-size: 0.82rem; font-weight: 600;
            color: var(--muted); border: 1px solid var(--line); background: transparent;
            transition: background-color .18s, color .18s, border-color .18s;
        }
        .art-tab:hover { color: var(--ink); border-color: var(--line-strong); background: var(--soft); }
        .art-tab.is-active { background: var(--ink); border-color: var(--ink); color: var(--surface); }

        .art-feed-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 1.5rem 0 0; }
        .art-feed-title { font-size: 1.05rem; font-weight: 700; letter-spacing: -0.01em; margin: 0; color: var(--ink); }
        .art-progress { height: 2px; background: var(--line); border-radius: 2px; overflow: hidden; position: relative; margin: 0.75rem 0 1.25rem; }
        .art-progress::after { content: ""; position: absolute; inset: 0 auto 0 0; width: 35%; background: var(--accent); border-radius: 2px; opacity: 0; transform: translateX(-100%); }
        .art-page.is-loading .art-progress::after { opacity: 1; animation: artSlide .9s ease-in-out infinite; }
        @keyframes artSlide { to { transform: translateX(300%); } }
        #artFeed { scroll-margin-top: 90px; transition: opacity .15s ease; }
        .art-page.is-loading #artFeed { opacity: .45; pointer-events: none; }

        /* ---------- Article cards ---------- */
        .art-list { display: grid; gap: 1rem; }
        .art-card {
            display: flex; flex-direction: column; gap: 1rem;
            padding: 0.85rem;
            background: var(--surface); border: 1px solid var(--line); border-radius: 14px;
            transition: border-color .2s, box-shadow .2s;
        }
        .art-card:hover { border-color: var(--line-strong); box-shadow: var(--shadow); }
        @media (min-width: 640px) { .art-card { flex-direction: row; gap: 1.25rem; padding: 1rem; } }

        .art-thumb { display: block; position: relative; overflow: hidden; border-radius: 10px; background: var(--soft); aspect-ratio: 16 / 10; flex-shrink: 0; }
        @media (min-width: 640px) { .art-thumb { width: 38%; max-width: 280px; align-self: flex-start; } }
        .art-thumb img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; transition: transform .5s ease; }
        .art-card:hover .art-thumb img { transform: scale(1.04); }

        .art-main { flex: 1; min-width: 0; display: flex; flex-direction: column; }
        .art-top { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 0.5rem; }
        .art-cat { display: inline-flex; padding: 0.18rem 0.65rem; border-radius: 9999px; font-size: 0.72rem; font-weight: 700; background: var(--accent-soft); color: var(--accent) !important; }
        .art-cat:hover { filter: brightness(0.95); }
        .art-read { font-size: 0.75rem; font-weight: 500; color: var(--faint); }

        .art-title { font-size: 1.12rem; font-weight: 700; letter-spacing: -0.015em; line-height: 1.35; margin: 0 0 0.4rem; }
        .art-title a { color: var(--ink) !important; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; transition: color .18s; }
        .art-card:hover .art-title a { color: var(--accent) !important; }
        .art-excerpt { font-size: 0.875rem; line-height: 1.6; color: var(--muted); margin: 0; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

        .art-foot { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-top: auto; padding-top: 0.85rem; }
        .art-meta { display: flex; align-items: center; gap: 8px; font-size: 0.78rem; color: var(--faint); min-width: 0; }
        .art-meta .dot { opacity: .6; }
        .art-source { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 14ch; }

        .art-actions { display: flex; align-items: center; gap: 4px; }
        .act {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 0.35rem 0.6rem; border-radius: 9999px; border: 0;
            font-family: inherit; font-size: 0.78rem; font-weight: 600;
            color: var(--muted); background: transparent; cursor: pointer;
            transition: background-color .15s, color .15s, transform .1s;
        }
        .act ion-icon { font-size: 1.1rem; }
        button.act:hover { background: var(--soft); color: var(--ink); }
        button.act:active { transform: scale(.94); }
        button.act:disabled { opacity: .6; cursor: default; }
        .act.is-static { cursor: default; }
        .act.is-on { color: var(--accent); }
        .act.act-bm.is-on { color: var(--amber); }

        /* ---------- Empty + pager ---------- */
        .art-empty { text-align: center; padding: 3.5rem 1.5rem; border: 1px dashed var(--line-strong); border-radius: 14px; color: var(--muted); }
        .art-empty ion-icon { font-size: 2.1rem; color: var(--faint); }
        .art-empty-title { font-size: 1rem; font-weight: 700; color: var(--ink); margin: 0.5rem 0 0.2rem; }
        .art-empty-text { font-size: 0.85rem; margin: 0; }
        .art-empty-btn { display: inline-block; margin-top: 1rem; padding: 0.5rem 1.1rem; border-radius: 9999px; font-size: 0.82rem; font-weight: 600; background: var(--ink); color: var(--surface) !important; }

        .art-pager { display: flex; align-items: center; justify-content: center; gap: 8px; margin-top: 1.75rem; }
        .pg { display: inline-flex; align-items: center; gap: 4px; padding: 0.5rem 1rem; border-radius: 9999px; font-size: 0.82rem; font-weight: 600; color: var(--ink) !important; border: 1px solid var(--line); background: var(--surface); transition: border-color .18s, background-color .18s; }
        .pg:hover { border-color: var(--line-strong); background: var(--soft); }
        .pg-current { font-size: 0.82rem; font-weight: 600; color: var(--muted); padding: 0 0.5rem; }

        /* ---------- Sidebar widgets ---------- */
        .side-card { background: var(--surface); border: 1px solid var(--line); border-radius: 14px; padding: 1.1rem 1.15rem; }
        .side-title { font-size: 0.95rem; font-weight: 700; letter-spacing: -0.01em; margin: 0 0 0.6rem; color: var(--ink); }
        .recent-item { display: block; padding: 0.7rem 0; }
        .recent-item + .recent-item { border-top: 1px solid var(--line); }
        .recent-item:first-child { padding-top: 0.2rem; }
        .recent-title { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; font-size: 0.86rem; font-weight: 600; line-height: 1.4; color: var(--ink); transition: color .18s; }
        .recent-item:hover .recent-title { color: var(--accent); }
        .recent-date { font-size: 0.75rem; color: var(--faint); margin-top: 0.2rem; }
        .topic-chip { display: inline-flex; align-items: center; gap: 6px; padding: 0.35rem 0.8rem; border-radius: 9999px; font-size: 0.78rem; font-weight: 600; color: var(--muted) !important; background: var(--soft); transition: background-color .18s, color .18s; }
        .topic-chip:hover { color: var(--ink) !important; background: var(--line); }
        .topic-chip small { font-size: 0.7rem; font-weight: 600; color: var(--faint); }

        /* ---------- Toast ---------- */
        .art-toast { position: fixed; left: 50%; bottom: calc(84px + env(safe-area-inset-bottom, 0px)); transform: translate(-50%, 12px); background: #0f172a; color: #fff; font-family: 'Plus Jakarta Sans', sans-serif; font-size: 0.82rem; font-weight: 600; padding: 0.6rem 1rem; border-radius: 10px; opacity: 0; pointer-events: none; transition: opacity .2s, transform .2s; z-index: 1000; }
        .art-toast.is-show { opacity: 1; transform: translate(-50%, 0); }
        @media (min-width: 1024px) { .art-toast { bottom: 28px; } }

        @media (prefers-reduced-motion: reduce) { .art-page * { transition: none !important; animation: none !important; } }
    </style>
</head>

<body>

    <!-- If not logged in, we remove 'is-verticle' class so content is full width -->
    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : ''; ?>">

        <!-- 1. Header Include -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <div id="artPage" class="art-page"
                     data-category="<?php echo art_e($filter_category); ?>"
                     data-page="<?php echo $page; ?>"
                     data-logged-in="<?php echo $is_logged_in ? '1' : '0'; ?>">

                    <div class="art-layout has-side">

                        <!-- LEFT COLUMN (Articles Feed) -->
                        <div class="min-w-0">

                            <!-- Header -->
                            <div>
                                <h1 class="art-heading">Earn &amp; Grow</h1>
                                <p class="art-sub">News, guides and ideas to help you earn, learn and stay ahead in Web3.</p>
                            </div>

                            <!-- Dynamic Categories (Top 3 only) -->
                            <nav class="art-tabs" aria-label="Filter by category">
                                <a href="articles.php"
                                   class="art-tab js-filter js-tab<?php echo ($filter_category === 'All') ? ' is-active' : ''; ?>"
                                   data-cat="All">All</a>
                                <?php foreach ($categories as $cat):
                                    $raw_c_name = (string)$cat['category'];
                                    if ($raw_c_name === '') { continue; }
                                ?>
                                <a href="<?php echo art_e(art_list_url($raw_c_name)); ?>"
                                   class="art-tab js-filter js-tab<?php echo ($filter_category === $raw_c_name) ? ' is-active' : ''; ?>"
                                   data-cat="<?php echo art_e($raw_c_name); ?>"><?php echo art_e($raw_c_name); ?></a>
                                <?php endforeach; ?>
                            </nav>

                            <div class="art-feed-head">
                                <h2 class="art-feed-title" id="artTitle" aria-live="polite"><?php echo art_e($feed_title); ?></h2>
                            </div>
                            <div class="art-progress" aria-hidden="true"></div>

                            <!-- Articles (replaced via AJAX) -->
                            <div id="artFeed">
                                <div class="art-list" id="artList"><?php echo art_render_articles($articles, $is_logged_in); ?></div>
                                <div id="artPager"><?php echo art_render_pager($page, $has_next, $filter_category); ?></div>
                            </div>

                        </div>

                        <!-- RIGHT COLUMN (Sticky Sidebar) -->
                        <aside class="art-side">

                            <!-- Recent Posts -->
                            <div class="side-card">
                                <h3 class="side-title">Recently posted</h3>
                                <?php if (!empty($recent_posts)): ?>
                                    <?php foreach ($recent_posts as $recent):
                                        $rts = strtotime((string)$recent['created_at']);
                                    ?>
                                    <a href="<?php echo art_e(art_read_link($recent)); ?>" class="recent-item">
                                        <span class="recent-title"><?php echo art_e($recent['title']); ?></span>
                                        <?php if ($rts): ?><div class="recent-date"><?php echo art_e(date('M j, Y', $rts)); ?></div><?php endif; ?>
                                    </a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <p class="recent-date">No posts yet.</p>
                                <?php endif; ?>
                            </div>

                            <!-- Hot Topics -->
                            <div class="side-card">
                                <h3 class="side-title">Hot topics</h3>
                                <div class="flex flex-wrap gap-2">
                                    <?php
                                    $has_topics = false;
                                    foreach ($hot_topics as $topic):
                                        $t_name = (string)$topic['category'];
                                        if ($t_name === '') { continue; }
                                        $has_topics = true;
                                    ?>
                                    <a href="<?php echo art_e(art_list_url($t_name)); ?>" class="topic-chip js-filter" data-cat="<?php echo art_e($t_name); ?>">
                                        <?php echo art_e($t_name); ?> <small><?php echo (int)$topic['usage_count']; ?></small>
                                    </a>
                                    <?php endforeach; ?>
                                    <?php if (!$has_topics): ?>
                                        <p class="recent-date">No topics trending yet.</p>
                                    <?php endif; ?>
                                </div>
                            </div>

                        </aside>
                    </div>
                </div>

            </div>

            <!-- 2. Footer Content Include -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- 3. Sidebar Include (Will auto-hide for guests) -->
        <?php include 'includes/sidebar.php'; ?>

    </div>

    <div class="art-toast" id="artToast" role="status" aria-live="polite"></div>
 
    <!-- 4. Footer Scripts Include -->
    <?php include 'includes/footer.php'; ?>
    
    <script>
    (function () {
        var page = document.getElementById('artPage');
        if (!page) return;

        var loggedIn = page.dataset.loggedIn === '1';
        var feed     = document.getElementById('artFeed');
        var listEl   = document.getElementById('artList');
        var pagerEl  = document.getElementById('artPager');
        var titleEl  = document.getElementById('artTitle');
        var toastEl  = document.getElementById('artToast');
        var toastTimer = null;

        function toast(msg) {
            toastEl.textContent = msg;
            toastEl.classList.add('is-show');
            clearTimeout(toastTimer);
            toastTimer = setTimeout(function () { toastEl.classList.remove('is-show'); }, 2600);
        }

        /* ───────── Like / Bookmark (same endpoint + payload as before) ───────── */
        document.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.js-act') : null;
            if (!btn) return;
            e.preventDefault();

            if (!loggedIn) { window.location.href = 'login.php'; return; }

            var id = parseInt(btn.dataset.id, 10);
            if (!id || btn.disabled) return;
            var isLike = btn.dataset.action === 'like';

            var fd = new FormData();
            fd.append('action', isLike ? 'toggle_like' : 'toggle_bookmark');
            fd.append('article_id', id);

            btn.disabled = true;
            fetch('includes/ajax_actions', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data || data.status !== 'success') {
                        toast((data && data.msg) ? data.msg : 'Action failed. Please try again.');
                        return;
                    }
                    var on   = isLike ? !!data.liked : !!data.bookmarked;
                    var icon = btn.querySelector('ion-icon');
                    if (isLike) {
                        icon.setAttribute('name', on ? 'thumbs-up' : 'thumbs-up-outline');
                        var c = btn.querySelector('.count');
                        if (c && typeof data.count !== 'undefined') c.textContent = data.count;
                    } else {
                        icon.setAttribute('name', on ? 'bookmark' : 'bookmark-outline');
                    }
                    btn.classList.toggle('is-on', on);
                    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
                })
                .catch(function () { toast('Something went wrong. Please try again.'); })
                .then(function () { btn.disabled = false; });
        });

        /* ───────── Category tabs + pagination without reloads ───────── */
        if (!window.fetch || !window.URLSearchParams) return;

        var state = { category: page.dataset.category, page: parseInt(page.dataset.page, 10) || 1 };
        var controller = null;

        function buildUrl(s, ajax) {
            var p = new URLSearchParams();
            if (s.category !== 'All') p.set('category', s.category);
            if (s.page > 1) p.set('page', s.page);
            if (ajax) p.set('ajax', '1');
            var q = p.toString();
            return window.location.pathname + (q ? '?' + q : '');
        }
        function readUrl() {
            var p = new URLSearchParams(window.location.search);
            var pg = parseInt(p.get('page'), 10);
            return { category: (p.get('category') || 'All').trim() || 'All', page: pg > 0 ? pg : 1 };
        }
        function setActive() {
            document.querySelectorAll('.js-tab').forEach(function (el) {
                var on = el.dataset.cat === state.category;
                el.classList.toggle('is-active', on);
                if (on) el.setAttribute('aria-current', 'true'); else el.removeAttribute('aria-current');
            });
        }

        function load(next, push) {
            state = next;
            setActive();
            if (push) history.pushState(state, '', buildUrl(state, false));

            if (controller) controller.abort();
            controller = new AbortController();
            page.classList.add('is-loading');
            feed.setAttribute('aria-busy', 'true');

            var r = feed.getBoundingClientRect();
            if (r.top < 0 || r.top > window.innerHeight - 120) feed.scrollIntoView({ behavior: 'smooth', block: 'start' });

            fetch(buildUrl(state, true), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal
            })
            .then(function (res) {
                if (!res.ok) throw new Error('http ' + res.status);
                if ((res.headers.get('content-type') || '').indexOf('application/json') === -1) throw new Error('not json');
                return res.json();
            })
            .then(function (data) {
                listEl.innerHTML  = data.html;
                pagerEl.innerHTML = data.pager;
                titleEl.textContent = data.title;
                page.classList.remove('is-loading');
                feed.removeAttribute('aria-busy');
            })
            .catch(function (err) {
                if (err.name === 'AbortError') return;
                window.location.href = buildUrl(state, false); // graceful fallback: normal page load
            });
        }

        document.addEventListener('click', function (e) {
            if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            var a = e.target.closest ? e.target.closest('a.js-filter, a.js-page') : null;
            if (!a) return;
            e.preventDefault();

            var next;
            if (a.classList.contains('js-page')) {
                var pg = parseInt(a.dataset.page, 10);
                if (!pg || pg < 1) return;
                next = { category: state.category, page: pg };
            } else {
                next = { category: a.dataset.cat || 'All', page: 1 };
                if (next.category === state.category && state.page === 1) return;
            }
            load(next, true);
        });

        window.addEventListener('popstate', function () { load(readUrl(), false); });
        history.replaceState(state, '', window.location.href);
    })();
    </script>
 
</body>
</html>