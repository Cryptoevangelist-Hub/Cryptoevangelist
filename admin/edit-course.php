<?php
session_start();
require_once '../db.php';

/* ------------------------------------------------------------------
 * 1. AUTH
 * ------------------------------------------------------------------ */
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$user_id   = (int) $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Instructor';
$is_admin  = ($user_role === 'Admin');

if (!isset($_GET['id']) || !ctype_digit((string) $_GET['id'])) {
    header("Location: courses.php");
    exit;
}
$course_id = (int) $_GET['id'];

/* ------------------------------------------------------------------
 * 2. HELPERS
 * ------------------------------------------------------------------ */
function e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Minimal HTML sanitiser for TinyMCE output (use HTMLPurifier if you can install it: it is stronger).
function clean_html(string $html): string {
    $html = trim($html);
    if ($html === '') return '';
    $allowed = ['p','br','strong','b','em','i','u','ul','ol','li','a','h2','h3','h4','blockquote','span','code','pre'];
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?><div id="root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);
    foreach (iterator_to_array($xpath->query('//*[@id="root"]//*')) as $node) {
        if (!$node->parentNode) continue;
        if (!in_array(strtolower($node->nodeName), $allowed, true)) {
            if (in_array(strtolower($node->nodeName), ['script','style','iframe','object','embed','form','svg','math'], true)) {
                $node->parentNode->removeChild($node);
            } else { // unwrap unknown tags, keep text
                while ($node->firstChild) $node->parentNode->insertBefore($node->firstChild, $node);
                $node->parentNode->removeChild($node);
            }
            continue;
        }
        foreach (iterator_to_array($node->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            $keep = ($node->nodeName === 'a' && $name === 'href');
            if ($keep && !preg_match('#^(https?://|mailto:|/)#i', trim($attr->nodeValue))) $keep = false;
            if (!$keep) $node->removeAttribute($attr->nodeName);
        }
        if ($node->nodeName === 'a') {
            $node->setAttribute('rel', 'noopener noreferrer nofollow');
            $node->setAttribute('target', '_blank');
        }
    }
    $root = $dom->getElementById('root');
    $out = '';
    foreach ($root->childNodes as $child) $out .= $dom->saveHTML($child);
    return $out;
}

/** Validates + stores an uploaded thumbnail. Returns [path|null, error|null] */
function save_thumbnail(array $file): array {
    if ($file['error'] === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return [null, in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'Image is larger than the server upload limit.' : 'Image upload failed (code ' . $file['error'] . ').'];
    }
    if ($file['size'] > 2 * 1024 * 1024) return [null, 'Thumbnail must be 2 MB or smaller.'];

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $map  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($map[$mime]) || @getimagesize($file['tmp_name']) === false) {
        return [null, 'Thumbnail must be a JPG, PNG or WebP image.'];
    }

    $dir = __DIR__ . '/../assets/images/courses/';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) return [null, 'Could not create upload folder.'];

    $name = bin2hex(random_bytes(16)) . '.' . $map[$mime];   // never trust the client filename
    if (!move_uploaded_file($file['tmp_name'], $dir . $name)) return [null, 'Could not save the uploaded image.'];
    return ['assets/images/courses/' . $name, null];
}

/* ------------------------------------------------------------------
 * 3. LOAD COURSE
 * ------------------------------------------------------------------ */
function load_course(mysqli $conn, int $id): ?array {
    $s = $conn->prepare("SELECT * FROM courses WHERE id = ?");
    $s->bind_param("i", $id);
    $s->execute();
    return $s->get_result()->fetch_assoc() ?: null;
}

$course = load_course($conn, $course_id);
if (!$course) { http_response_code(404); die("Course not found."); }

// Ownership check (IDOR protection). Adjust the column name if yours differs.
foreach (['instructor_id', 'user_id', 'created_by'] as $owner_col) {
    if (array_key_exists($owner_col, $course)) {
        if (!$is_admin && (int) $course[$owner_col] !== $user_id) {
            http_response_code(403);
            die("You do not have permission to edit this course.");
        }
        break;
    }
}

$sym_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_res ? ($sym_res->fetch_assoc()['setting_value'] ?? '₦') : '₦';

$cats = [];
$cats_result = $conn->query("SELECT title FROM categories WHERE type = 'Course' ORDER BY title ASC");
while ($c = $cats_result->fetch_assoc()) $cats[] = $c['title'];

$levels    = ['Beginner', 'Intermediate', 'Advanced'];
$languages = ['English', 'Spanish'];
$providers = ['YouTube', 'Vimeo', 'HTML5'];
$statuses  = ['Active', 'Pending', 'Draft', 'Disabled'];
$tax_opts  = ['exempt', 'zero_rated', 'standard', 'non_taxable'];

$errors = [];
$flash  = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/* ------------------------------------------------------------------
 * 4. HANDLE UPDATE
 * ------------------------------------------------------------------ */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(419);
        die("Session expired. Reload the page and try again.");
    }

    $title       = trim($_POST['title'] ?? '');
    $short_desc  = clean_html($_POST['short_description'] ?? '');
    $description = clean_html($_POST['description'] ?? '');
    $category    = $_POST['category'] ?? '';
    $level       = $_POST['level'] ?? '';
    $language    = $_POST['language'] ?? '';
    $provider    = $_POST['video_provider'] ?? '';
    $video_url   = trim($_POST['video_url'] ?? '');
    $meta_kw     = trim($_POST['meta_keywords'] ?? '');
    $meta_desc   = trim($_POST['meta_desc'] ?? '');
    $price_raw   = trim($_POST['price'] ?? '');
	$orig_raw    = trim($_POST['original_price'] ?? '');

    if ($title === '' || mb_strlen($title) > 200)      $errors[] = 'Title is required (max 200 characters).';
    if (!in_array($category, $cats, true))             $errors[] = 'Choose a valid category.';
    if (!in_array($level, $levels, true))              $errors[] = 'Choose a valid level.';
    if (!in_array($language, $languages, true))        $errors[] = 'Choose a valid language.';
    if (!in_array($provider, $providers, true))        $errors[] = 'Choose a valid video provider.';
    if ($price_raw !== '' && (!is_numeric($price_raw) || (float) $price_raw < 0)) $errors[] = 'Price must be 0 or more.';
    if ($orig_raw !== '' && (!is_numeric($orig_raw) || (float) $orig_raw < 0))   $errors[] = 'Original price must be 0 or more.';
    if ($video_url !== '' && !filter_var($video_url, FILTER_VALIDATE_URL)) $errors[] = 'Video URL is not a valid link.';
    if (mb_strlen($meta_desc) > 320)                   $errors[] = 'Meta description is too long (max 320).';

    $price          = $price_raw === '' ? 0.00 : round((float) $price_raw, 2);
    $original_price = ($orig_raw === '' || (float) $orig_raw <= 0) ? null : round((float) $orig_raw, 2);
    if ($original_price !== null && $original_price <= $price) {
        $errors[] = 'Original (slashed) price must be higher than the current selling price.';
    }

    // Status: instructors cannot self-approve
    $status = $_POST['status'] ?? $course['status'];
    if (!in_array($status, $statuses, true)) $status = $course['status'];
    if (!$is_admin && $status === 'Active' && $course['status'] !== 'Active') $status = 'Pending';

    $tax_status = in_array($_POST['tax_status'] ?? '', $tax_opts, true) ? $_POST['tax_status'] : ($course['tax_status'] ?? 'exempt');

    // Talent pool
    $talent_on  = isset($_POST['talent_pool_enabled']) ? 1 : 0;
    $talent_url = trim($_POST['talent_pool_url'] ?? '');
    if ($talent_on) {
        if ($talent_url === '' || !preg_match('#^https?://#i', $talent_url) || !filter_var($talent_url, FILTER_VALIDATE_URL)) {
            $errors[] = 'Talent Pool needs a valid http(s) link.';
        }
    } else {
        $talent_url = '';
    }

    // Instructor name (prepared statements already escape: do NOT real_escape_string)
    $instructor_name = trim($_POST['instructor_name'] ?? '');
    if ($instructor_name === '') $instructor_name = $course['instructor_name'] ?: 'Crypto Evangelist Hub';
    $instructor_name = mb_substr($instructor_name, 0, 120);

    // Thumbnail
    $thumbnail = $course['thumbnail'];
    $old_thumb = null;
    if (!$errors) {
        [$new_thumb, $thumb_err] = save_thumbnail($_FILES['thumbnail'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
        if ($thumb_err) {
            $errors[] = $thumb_err;
        } elseif ($new_thumb) {
            $old_thumb = $course['thumbnail'];
            $thumbnail = $new_thumb;
        }
    }

    if (!$errors) {
        $sql = "UPDATE courses SET title=?, short_description=?, description=?, category=?, level=?, language=?,
                price=?, original_price=?, tax_status=?, status=?, video_provider=?, video_url=?, meta_keywords=?, meta_desc=?,
                thumbnail=?, talent_pool_enabled=?, talent_pool_url=?, instructor_name=? WHERE id=?";
        $stmt = $conn->prepare($sql);

        $stmt->bind_param(
            "ssssssddsssssssissi",
            $title, $short_desc, $description, $category, $level, $language,
            $price, $original_price,
            $tax_status, $status, $provider, $video_url, $meta_kw, $meta_desc, $thumbnail,
            $talent_on, $talent_url, $instructor_name,
            $course_id
        );

        if ($stmt->execute()) {
            // Remove the replaced image, only if it lives in our upload folder
            if ($old_thumb && strpos($old_thumb, 'assets/images/courses/') === 0) {
                $old_path = realpath(__DIR__ . '/../' . $old_thumb);
                $base     = realpath(__DIR__ . '/../assets/images/courses');
                if ($old_path && $base && strpos($old_path, $base) === 0) @unlink($old_path);
            }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => $status !== ($_POST['status'] ?? $status)
                ? 'Saved. Your course was sent for admin approval before going live.' : 'Course saved.'];
            header("Location: " . $_SERVER['REQUEST_URI']); 
            exit;
        }
        error_log("Course update failed: " . $stmt->error);
        $errors[] = 'Something went wrong while saving. Please try again.';
    }

    // On error, re-show what the user typed
    $course = array_merge($course, [
        'title' => $title, 'short_description' => $short_desc, 'description' => $description,
        'category' => $category, 'level' => $level, 'language' => $language, 'price' => $price_raw, 'original_price' => $orig_raw,
        'tax_status' => $tax_status, 'status' => $status, 'video_provider' => $provider, 'video_url' => $video_url,
        'meta_keywords' => $meta_kw, 'meta_desc' => $meta_desc, 'talent_pool_enabled' => $talent_on,
        'talent_pool_url' => $talent_url, 'instructor_name' => $instructor_name,
    ]);
}

$status_badge = [
    'Active' => 'bg-green-100 text-green-700', 'Pending' => 'bg-yellow-100 text-yellow-700',
    'Draft' => 'bg-gray-200 text-gray-700',  'Disabled' => 'bg-red-100 text-red-700',
][$course['status']] ?? 'bg-gray-200 text-gray-700';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Edit Course - Courseplus</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        .field-hint { font-size: .8rem; color: #6b7280; margin-top: .35rem; }
        .section-title { font-weight: 600; font-size: 1rem; margin-bottom: 1rem; }
        .cd-secondary-nav a { padding: .9rem .25rem; display: inline-block; }
        .cd-secondary-nav .uk-active a { color: #2563eb; border-bottom: 2px solid #2563eb; font-weight: 600; }
        .thumb-preview { width: 240px; aspect-ratio: 16/9; object-fit: cover; border-radius: .5rem; border: 1px solid #e5e7eb; background: #f3f4f6; }
        .dropzone { border: 2px dashed #cbd5e1; border-radius: .75rem; padding: 1.25rem; text-align: center; cursor: pointer; transition: border-color .15s, background .15s; }
        .dropzone:hover, .dropzone.drag { border-color: #2563eb; background: #eff6ff; }
        .savebar { position: sticky; bottom: 0; z-index: 30; background: #fff; border-top: 1px solid #e5e7eb; padding: .75rem 1.5rem;
                   display: flex; align-items: center; justify-content: space-between; gap: 1rem; border-radius: 0 0 .375rem .375rem; }
        .dirty-dot { display: none; color: #d97706; font-size: .85rem; }
        .dirty .dirty-dot { display: inline; }
        .btn-save { background: #2563eb; color: #fff; padding: .6rem 1.5rem; border-radius: .5rem; font-weight: 600; }
        .btn-save:hover { background: #1d4ed8; }
        .btn-save[disabled] { opacity: .6; cursor: wait; }
        :focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }

        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content, html.night-mode .savebar { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode select, html.night-mode textarea { background-color: #111827 !important; color: #fff !important; border-color: #374151 !important; }
        html.night-mode .shadow, html.night-mode .rounded-md { box-shadow: none !important; border: 1px solid #374151 !important; }
        html.night-mode .bg-gray-50, html.night-mode .dropzone { background-color: #111827 !important; border-color: #374151 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600, html.night-mode label, html.night-mode .field-hint { color: #9ca3af !important; }
        html.night-mode h3, html.night-mode h4 { color: #fff !important; }
        html.night-mode .savebar { border-color: #374151; }
    </style>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js" referrerpolicy="origin"></script>
</head>
<body>
<div id="wrapper" class="is-verticle admin-panel">

    <?php include 'includes/header.php'; ?>

    <div class="main_content">
        <div class="container">
            <div class="lg:w-11/12 mx-auto">

                <div class="flex items-center justify-between mb-8">
                    <div class="flex items-center">
                        <a href="courses.php" class="-ml-2 inline-flex p-1.5 text-xl" aria-label="Back to courses">
                            <ion-icon name="chevron-back-outline"></ion-icon>
                        </a>
                        <h3 class="font-semibold md:text-xl text-lg">
                            Edit course: <span class="text-blue-600"><?php echo e($course['title']); ?></span>
                        </h3>
                    </div>
                    <span class="px-3 py-1 rounded-full text-sm font-medium <?php echo $status_badge; ?>"><?php echo e($course['status']); ?></span>
                </div>

                <?php if ($flash): ?>
                    <div class="bg-green-50 border border-green-100 p-4 mb-4 text-green-700 rounded-md" role="status">
                        <?php echo e($flash['msg']); ?>
                    </div>
                <?php endif; ?>

                <?php if ($errors): ?>
                    <div class="bg-red-50 border border-red-100 p-4 mb-4 text-red-700 rounded-md" role="alert">
                        <p class="font-semibold mb-1">Fix the following, then save again:</p>
                        <ul class="list-disc ml-5">
                            <?php foreach ($errors as $err): ?><li><?php echo e($err); ?></li><?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <div class="bg-white rounded-md shadow">

                    <div class="z-20 bg-white overflow-hidden border-b" uk-sticky="cls-active:shadow rounded-none ;media 992; offset:67;bottom:true">
                        <nav class="cd-secondary-nav extanded px-6">
                            <ul class="space-x-6" uk-switcher="connect: #course_edit_tabs; animation: uk-animation-fade">
                                <li><a href="#">Basics</a></li>
                                <li><a href="#">Pricing &amp; status</a></li>
                                <li><a href="#">Media</a></li>
                                <li><a href="#">SEO</a></li>
                                <li><a href="#">Talent pool</a></li>
                            </ul>
                        </nav>
                    </div>

                    <form method="POST" action="" enctype="multipart/form-data" id="course_form" novalidate>
                        <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token']); ?>">

                        <ul id="course_edit_tabs" class="uk-switcher">

                            <!-- Basics -->
                            <li>
                                <div class="p-8">
                                    <div class="grid sm:grid-cols-3 sm:gap-6 gap-2 md:mt-4">
                                        <label class="font-medium" for="f_title">Course title <span class="text-red-600">*</span></label>
                                        <div class="col-span-2">
                                            <input id="f_title" type="text" name="title" maxlength="200" class="shadow-none with-border" value="<?php echo e($course['title']); ?>" required>
                                        </div>

                                        <label class="font-medium" for="f_instr">Created by</label>
                                        <div class="col-span-2">
                                            <input id="f_instr" type="text" name="instructor_name" maxlength="120" class="shadow-none with-border" value="<?php echo e($course['instructor_name'] ?? ''); ?>" placeholder="e.g. Crypto Evangelist Academy">
                                            <p class="field-hint">Shown to students as the course author.</p>
                                        </div>

                                        <label class="font-medium self-start">Short description</label>
                                        <div class="col-span-2">
                                            <textarea class="with-border p-4 tiny-editor" name="short_description" rows="5"><?php echo e($course['short_description']); ?></textarea>
                                        </div>

                                        <label class="font-medium self-start">Full description</label>
                                        <div class="col-span-2">
                                            <textarea class="with-border p-4 tiny-editor" name="description" rows="5"><?php echo e($course['description']); ?></textarea>
                                        </div>

                                        <label class="font-medium self-center" for="f_cat">Category</label>
                                        <select id="f_cat" class="selectpicker border rounded-md col-span-2" name="category">
                                            <?php foreach ($cats as $cat): ?>
                                                <option value="<?php echo e($cat); ?>" <?php echo $course['category'] === $cat ? 'selected' : ''; ?>><?php echo e($cat); ?></option>
                                            <?php endforeach; ?>
                                        </select>

                                        <label class="font-medium self-center" for="f_level">Level</label>
                                        <select id="f_level" class="selectpicker border rounded-md col-span-2" name="level">
                                            <?php foreach ($levels as $l): ?>
                                                <option <?php echo $course['level'] === $l ? 'selected' : ''; ?>><?php echo e($l); ?></option>
                                            <?php endforeach; ?>
                                        </select>

                                        <label class="font-medium self-center" for="f_lang">Language</label>
                                        <select id="f_lang" class="selectpicker border rounded-md col-span-2" name="language">
                                            <?php foreach ($languages as $l): ?>
                                                <option <?php echo $course['language'] === $l ? 'selected' : ''; ?>><?php echo e($l); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </li>

                            <!-- Pricing & status -->
                            <li>
                                <div class="p-8 w-4/5 mx-auto py-12">
                                    <div class="grid sm:grid-cols-3 sm:gap-6 gap-2">
                                        <label class="font-medium" for="f_price">Current selling price (<?php echo e($currency_symbol); ?>)</label>
                                        <div class="col-span-2">
                                            <input id="f_price" type="number" name="price" step="0.01" min="0" class="shadow-none with-border" value="<?php echo e($course['price']); ?>">
                                            <p class="field-hint">Enter 0 for a free course.</p>
                                        </div>

                                        <label class="font-medium" for="f_orig_price">Original / slashed price (<?php echo e($currency_symbol); ?>)</label>
                                        <div class="col-span-2">
                                            <input id="f_orig_price" type="number" name="original_price" step="0.01" min="0" class="shadow-none with-border" value="<?php echo !empty($course['original_price']) ? e($course['original_price']) : ''; ?>" placeholder="Optional e.g. 15000">
                                            <p class="field-hint">Optional compare-at price shown struck through beside the current price.</p>
                                        </div>

                                        <label class="font-medium" for="f_tax">VAT classification</label>
                                        <div class="col-span-2">
                                            <?php $curr_tax = $course['tax_status'] ?? 'exempt'; ?>
                                            <select id="f_tax" name="tax_status" class="border rounded p-2.5 w-full bg-white text-sm">
                                                <option value="exempt" <?php echo $curr_tax === 'exempt' ? 'selected' : ''; ?>>Exempt (educational course): 0%</option>
                                                <option value="zero_rated" <?php echo $curr_tax === 'zero_rated' ? 'selected' : ''; ?>>Zero-rated: 0%</option>
                                                <option value="standard" <?php echo $curr_tax === 'standard' ? 'selected' : ''; ?>>Standard-rated (VAT applies when enabled)</option>
                                                <option value="non_taxable" <?php echo $curr_tax === 'non_taxable' ? 'selected' : ''; ?>>Non-taxable / outside scope</option>
                                            </select>
                                        </div>

                                        <label class="font-medium" for="f_status">Status</label>
                                        <div class="col-span-2">
                                            <select id="f_status" class="selectpicker border rounded-md w-full" name="status">
                                                <?php if ($is_admin || $course['status'] === 'Active'): ?>
                                                    <option value="Active" <?php echo $course['status'] === 'Active' ? 'selected' : ''; ?>>Active</option>
                                                <?php endif; ?>
                                                <option value="Pending" <?php echo $course['status'] === 'Pending' ? 'selected' : ''; ?>>Pending</option>
                                                <option value="Draft" <?php echo $course['status'] === 'Draft' ? 'selected' : ''; ?>>Draft</option>
                                                <option value="Disabled" <?php echo $course['status'] === 'Disabled' ? 'selected' : ''; ?>>Disabled</option>
                                            </select>
                                            <?php if (!$is_admin): ?>
                                                <p class="field-hint">New courses go live after an admin approves them.</p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </li>

                            <!-- Media -->
                            <li>
                                <div class="p-8 w-4/5 mx-auto py-12">
                                    <div class="grid sm:grid-cols-3 sm:gap-6 gap-2">
                                        <label class="font-medium self-center" for="f_prov">Video provider</label>
                                        <select id="f_prov" class="selectpicker border rounded-md col-span-2" name="video_provider">
                                            <option value="YouTube" <?php echo $course['video_provider'] === 'YouTube' ? 'selected' : ''; ?>>YouTube</option>
                                            <option value="Vimeo" <?php echo $course['video_provider'] === 'Vimeo' ? 'selected' : ''; ?>>Vimeo</option>
                                            <option value="HTML5" <?php echo $course['video_provider'] === 'HTML5' ? 'selected' : ''; ?>>HTML5 (MP4)</option>
                                        </select>

                                        <label class="font-medium" for="f_vurl">Video URL</label>
                                        <div class="col-span-2">
                                            <input id="f_vurl" type="url" name="video_url" class="shadow-none with-border" value="<?php echo e($course['video_url']); ?>" placeholder="https://">
                                        </div>

                                        <label class="font-medium self-start">Thumbnail</label>
                                        <div class="col-span-2">
                                            <img id="thumb_preview" class="thumb-preview mb-3"
                                                 src="<?php echo !empty($course['thumbnail']) ? '../' . e($course['thumbnail']) : 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'; ?>"
                                                 alt="Current course thumbnail">
                                            <label class="dropzone block" id="dropzone" for="f_thumb">
                                                <ion-icon name="cloud-upload-outline" class="text-2xl"></ion-icon>
                                                <div class="font-medium">Choose an image or drop it here</div>
                                                <div class="field-hint" id="thumb_name">JPG, PNG or WebP, up to 2 MB. Leave empty to keep the current image.</div>
                                            </label>
                                            <input type="file" name="thumbnail" id="f_thumb" accept="image/jpeg,image/png,image/webp" class="hidden">
                                        </div>
                                    </div>
                                </div>
                            </li>

                            <!-- SEO -->
                            <li>
                                <div class="p-8 w-4/5 mx-auto py-12">
                                    <div class="grid sm:grid-cols-3 sm:gap-6 gap-2">
                                        <label class="font-medium self-start" for="f_kw">Meta keywords</label>
                                        <div class="col-span-2">
                                            <textarea id="f_kw" class="with-border p-4 resize-none" name="meta_keywords" rows="2"><?php echo e($course['meta_keywords']); ?></textarea>
                                            <p class="field-hint">Separate with commas.</p>
                                        </div>

                                        <label class="font-medium self-start" for="f_md">Meta description</label>
                                        <div class="col-span-2">
                                            <textarea id="f_md" class="with-border p-4" name="meta_desc" rows="3" maxlength="320"><?php echo e($course['meta_desc']); ?></textarea>
                                            <p class="field-hint"><span id="md_count">0</span> / 160 recommended</p>
                                        </div>
                                    </div>
                                </div>
                            </li>

                            <!-- Talent pool -->
                            <li>
                                <div class="p-8 w-4/5 mx-auto py-12">
                                    <div class="bg-blue-50 border border-blue-200 rounded-xl p-6 relative overflow-hidden">
                                        <div class="flex justify-between items-center relative z-10">
                                            <div>
                                                <h4 class="font-bold text-blue-900 text-lg">Talent pool button</h4>
                                                <p class="text-sm text-blue-700 mt-1">Show a "Join Talent Pool" button to students who finish this course.</p>
                                            </div>
                                            <label class="switch" aria-label="Enable talent pool">
                                                <input type="checkbox" name="talent_pool_enabled" id="talent_pool_toggle" <?php echo !empty($course['talent_pool_enabled']) ? 'checked' : ''; ?>>
                                                <span class="switch-button"></span>
                                            </label>
                                        </div>

                                        <div id="talent_url_box" class="<?php echo !empty($course['talent_pool_enabled']) ? '' : 'hidden'; ?> relative z-10 border-t border-blue-200 pt-5 mt-5">
                                            <label class="font-bold text-sm text-blue-900 block mb-2" for="f_turl">Task form link</label>
                                            <input id="f_turl" type="url" name="talent_pool_url" value="<?php echo e($course['talent_pool_url'] ?? ''); ?>" class="shadow-sm border rounded p-3 w-full bg-white" placeholder="https://docs.google.com/forms/...">
                                            <p class="field-hint">Students go here when they click "Submit task".</p>
                                        </div>
                                    </div>
                                </div>
                            </li>
                        </ul>

                        <div class="savebar" id="savebar">
                            <span class="text-sm text-gray-500">
                                <span class="dirty-dot">You have unsaved changes.</span>
                            </span>
                            <div class="flex items-center gap-3">
                                <a href="courses.php" class="px-4 py-2 text-sm text-gray-600">Cancel</a>
                                <button type="submit" class="btn-save" id="save_btn">Save changes</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <?php include 'includes/footer_content.php'; ?>
    </div>

    <?php include 'includes/sidebar.php'; ?>
</div>

<?php include 'includes/footer.php'; ?>

<script>
(function () {
    var form = document.getElementById('course_form');
    var bar = document.getElementById('savebar');
    var dirty = false, submitting = false;

    // TinyMCE
    tinymce.init({
        selector: '.tiny-editor',
        height: 300,
        menubar: false,
        plugins: 'link lists code',
        toolbar: 'undo redo | blocks | bold italic underline | alignleft aligncenter alignright | bullist numlist | link code',
        setup: function (ed) {
            ed.on('change input', function () { ed.save(); markDirty(); });
        }
    });

    function markDirty() { dirty = true; bar.classList.add('dirty'); }
    form.addEventListener('input', markDirty);
    form.addEventListener('change', markDirty);

    window.addEventListener('beforeunload', function (e) {
        if (dirty && !submitting) { e.preventDefault(); e.returnValue = ''; }
    });

    // Disable button on submit, make sure TinyMCE content is flushed
    form.addEventListener('submit', function () {
        tinymce.triggerSave();
        submitting = true;
        var b = document.getElementById('save_btn');
        b.disabled = true; b.textContent = 'Saving...';
    });

    // Talent pool toggle
    var toggle = document.getElementById('talent_pool_toggle');
    var box = document.getElementById('talent_url_box');
    toggle.addEventListener('change', function () { box.classList.toggle('hidden', !toggle.checked); });

    // Thumbnail preview + drag/drop + client-side size check
    var input = document.getElementById('f_thumb');
    var preview = document.getElementById('thumb_preview');
    var nameEl = document.getElementById('thumb_name');
    var dz = document.getElementById('dropzone');

    function showFile(file) {
        if (!file) return;
        if (file.size > 2 * 1024 * 1024) { alert('Thumbnail must be 2 MB or smaller.'); input.value = ''; return; }
        preview.src = URL.createObjectURL(file);
        nameEl.textContent = file.name;
    }
    input.addEventListener('change', function () { showFile(input.files[0]); });
    ['dragenter', 'dragover'].forEach(function (ev) {
        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('drag'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
        dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('drag'); });
    });
    dz.addEventListener('drop', function (e) {
        if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; showFile(input.files[0]); markDirty(); }
    });

    // Meta description counter
    var md = document.getElementById('f_md'), cnt = document.getElementById('md_count');
    function count() { cnt.textContent = md.value.length; }
    md.addEventListener('input', count); count();
})();
</script>
</body>
</html>