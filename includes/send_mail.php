<?php
// includes/send_mail.php

// Define path to PHPMailer
$base_path = __DIR__ . '/../assets/libs/PHPMailer/src/';
require_once $base_path . 'Exception.php';
require_once $base_path . 'PHPMailer.php';
require_once $base_path . 'SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function send_system_email($to_email, $subject, $body) {
    global $conn;

    // 1. FAST VALIDATION: Don't waste time on invalid emails
    $to_email = trim($to_email);
    if (!filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    // 2. STATIC CACHING: Fetch settings ONCE per batch
    static $cached_settings = null;
    if ($cached_settings === null) {
        $cached_settings = [];
        $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'smtp_%' OR setting_key LIKE 'email_%' OR setting_key = 'site_name'");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $cached_settings[$row['setting_key']] = $row['setting_value'];
            }
        }
    }
    $settings = $cached_settings;

    $mail = new PHPMailer(true);

    try {
        
        $mail->CharSet  = 'UTF-8';
        $mail->Encoding = 'base64';

        // 4. TIMEOUT SAFETY (Prevents hung connections from freezing the server)
        $mail->Timeout = 10; 

        // Server Settings
        if (!empty($settings['smtp_host'])) {
            $mail->isSMTP();
            $mail->Host = $settings['smtp_host'];
            $mail->Port = intval($settings['smtp_port'] ?? 587);

            // Auth Logic
            if (!empty($settings['smtp_user'])) {
                $mail->SMTPAuth   = true;
                $mail->Username   = $settings['smtp_user'];
                $mail->Password   = $settings['smtp_pass'];
            } else {
                $mail->SMTPAuth    = false;
                $mail->SMTPAutoTLS = false;
            }

            // Encryption Logic
            if (!empty($settings['smtp_encryption']) && $settings['smtp_encryption'] !== 'none') {
                $mail->SMTPSecure = $settings['smtp_encryption'];
            } else {
                $mail->SMTPSecure  = '';
                $mail->SMTPAutoTLS = false;
            }
			
            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true
                ]
            ];
        } else {
            // Fallback to PHP Mail
            $mail->isMail();
        }

        // Sender & Recipient
        $from_email = !empty($settings['email_from_address']) ? $settings['email_from_address'] : 'noreply@' . ($_SERVER['HTTP_HOST'] ?? 'cryptoevangelist.ai');
        $from_name  = !empty($settings['email_from_name']) ? $settings['email_from_name'] : ($settings['site_name'] ?? 'Crypto Evangelist Hub');
        
        $mail->setFrom($from_email, $from_name);
        $mail->addAddress($to_email);

        // Content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->AltBody = strip_tags($body);

        $mail->send();
        return true;
} catch (Exception $e) {
        error_log("PHPMailer Error ({$to_email}): " . $mail->ErrorInfo);
        return false;
    }
}

/**
 * Shared Email Helpers for Courses, Books & Orders
 */
function ceh_mail_base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $_SERVER['HTTP_HOST'] ?? 'cryptoevangelist.ai');
    return ($https ? 'https' : 'http') . '://' . $host;
}

function ceh_mail_currency_symbol(?string $code, mysqli $conn): string {
    $map = ['NGN' => '₦', 'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'GHS' => 'GH₵', 'KES' => 'KSh', 'ZAR' => 'R'];
    $code = strtoupper(trim((string)$code));
    if ($code !== '' && isset($map[$code])) {
        return $map[$code];
    }
    $res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
    return $res ? ($res->fetch_assoc()['setting_value'] ?? '₦') : '₦';
}

function ceh_mail_order_paid_amount(array $order): float {
    if (($order['payment_method'] ?? '') === 'coupon' || ($order['payment_provider'] ?? '') === 'system') {
        return 0.00;
    }
    $paid = floatval($order['total_customer_paid'] ?? 0);
    if ($paid > 0) {
        return $paid;
    }
    return max(0.00, floatval($order['net_amount'] ?? 0) + floatval($order['gateway_fee'] ?? 0));
}

function send_course_enrollment_email(mysqli $conn, int $user_id, int $course_id, ?array $order = null): bool {
    $u_st = $conn->prepare("SELECT email, first_name, username FROM users WHERE id = ? LIMIT 1");
    $u_st->bind_param("i", $user_id);
    $u_st->execute();
    $user = $u_st->get_result()->fetch_assoc();
    $u_st->close();

    if (!$user || empty($user['email'])) return false;

    $c_st = $conn->prepare("SELECT title FROM courses WHERE id = ? LIMIT 1");
    $c_st->bind_param("i", $course_id);
    $c_st->execute();
    $course = $c_st->get_result()->fetch_assoc();
    $c_st->close();

    if (!$course) return false;

    $tpl = [];
    $s_res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('site_name', 'email_enroll_subject', 'email_enroll_body')");
    if ($s_res) {
        while ($r = $s_res->fetch_assoc()) {
            $tpl[$r['setting_key']] = $r['setting_value'];
        }
    }

    $site_name    = !empty(trim($tpl['site_name'] ?? '')) ? $tpl['site_name'] : 'Crypto Evangelist Hub';
    $student_name = !empty(trim($user['first_name'] ?? '')) ? $user['first_name'] : ($user['username'] ?? 'Learner');
    $course_link  = ceh_mail_base_url() . '/course-watch?id=' . $course_id;

    $raw_subj = !empty(trim($tpl['email_enroll_subject'] ?? '')) ? $tpl['email_enroll_subject'] : 'Welcome to {course_title}';
    $raw_body = !empty(trim($tpl['email_enroll_body'] ?? '')) ? $tpl['email_enroll_body'] : '<p>Hi {student_name},</p><p>You have successfully enrolled in <strong>{course_title}</strong>. Click below to start learning.</p>';

    $tags = [
        '{student_name}' => htmlspecialchars($student_name, ENT_QUOTES, 'UTF-8'),
        '{course_title}' => htmlspecialchars($course['title'], ENT_QUOTES, 'UTF-8'),
        '{site_name}'    => htmlspecialchars($site_name, ENT_QUOTES, 'UTF-8'),
        '{course_link}'  => $course_link,
    ];

    $subject   = str_replace(array_keys($tags), array_values($tags), $raw_subj);
    $body_html = str_replace(array_keys($tags), array_values($tags), html_entity_decode($raw_body, ENT_QUOTES, 'UTF-8'));

    // Include Receipt Box if this came from an order (paid or coupon)
    $receipt_box = '';
    if ($order) {
        $sym        = ceh_mail_currency_symbol($order['currency'] ?? '', $conn);
        $paid_amt   = ceh_mail_order_paid_amount($order);
        $order_ref  = htmlspecialchars($order['order_ref'] ?? '', ENT_QUOTES, 'UTF-8');
        $pay_method = htmlspecialchars(ucwords(str_replace('_', ' ', $order['payment_method'] ?? 'online')), ENT_QUOTES, 'UTF-8');
        $receipt_box = "
            <div style='background: #f1f5f9; border-radius: 8px; padding: 16px; margin: 24px 0; font-size: 13px;'>
                <div style='margin-bottom: 6px;'><span style='color: #64748b;'>Order Reference:</span> <strong style='font-family: monospace;'>{$order_ref}</strong></div>
                <div style='margin-bottom: 6px;'><span style='color: #64748b;'>Payment Method:</span> <strong>{$pay_method}</strong></div>
                <div><span style='color: #64748b;'>Amount Settled:</span> <strong>{$sym}" . number_format($paid_amt, 2) . "</strong></div>
            </div>";
    }

    $site_esc = htmlspecialchars($site_name, ENT_QUOTES, 'UTF-8');
    $html = "
    <div style='background-color: #f3f4f6; padding: 40px 16px; font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif;'>
        <div style='max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px rgba(0,0,0,0.05);'>
            <div style='background-color: #0f1115; border-bottom: 4px solid #2dd4bf; padding: 28px; text-align: center;'>
                <h1 style='color: #ffffff; margin: 0; font-size: 22px; letter-spacing: 0.5px;'>{$site_esc}</h1>
                <p style='color: #2dd4bf; font-size: 13px; margin: 6px 0 0 0; text-transform: uppercase; font-weight: bold;'>Enrollment Confirmed</p>
            </div>
            <div style='padding: 36px 28px; color: #374151; font-size: 15px; line-height: 1.65;'>
                {$body_html}
                {$receipt_box}
                <div style='text-align: center; margin: 32px 0 16px 0;'>
                    <a href='{$course_link}' style='background: linear-gradient(135deg, #2563eb, #4f46e5); color: #ffffff; padding: 14px 32px; text-decoration: none; border-radius: 8px; font-weight: bold; font-size: 15px; display: inline-block;'>
                        Start Learning Now
                    </a>
                </div>
            </div>
            <div style='background-color: #f9fafb; padding: 18px; text-align: center; border-top: 1px solid #e5e7eb;'>
                <p style='margin: 0; font-size: 12px; color: #9ca3af;'>&copy; " . date('Y') . " {$site_esc}. All rights reserved.</p>
            </div>
        </div>
    </div>";

    return send_system_email($user['email'], $subject, $html);
}

function send_book_access_email(mysqli $conn, int $user_id, int $book_id, ?array $order = null): bool {
    $u_st = $conn->prepare("SELECT email, first_name, username FROM users WHERE id = ? LIMIT 1");
    $u_st->bind_param("i", $user_id);
    $u_st->execute();
    $user = $u_st->get_result()->fetch_assoc();
    $u_st->close();

    if (!$user || empty($user['email'])) return false;

    $b_st = $conn->prepare("SELECT title FROM books WHERE id = ? LIMIT 1");
    $b_st->bind_param("i", $book_id);
    $b_st->execute();
    $book = $b_st->get_result()->fetch_assoc();
    $b_st->close();

    if (!$book) return false;

    $s_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_name' LIMIT 1");
    $site_name = $s_res ? ($s_res->fetch_assoc()['setting_value'] ?? 'Crypto Evangelist Hub') : 'Crypto Evangelist Hub';

    $student_name = !empty(trim($user['first_name'] ?? '')) ? $user['first_name'] : ($user['username'] ?? 'Learner');
    $base         = ceh_mail_base_url();
    $book_link    = $base . '/book-details?id=' . $book_id;
    $locker_link  = $base . '/my-purchases';

    $title_esc   = htmlspecialchars($book['title'], ENT_QUOTES, 'UTF-8');
    $name_esc    = htmlspecialchars($student_name, ENT_QUOTES, 'UTF-8');
    $site_esc    = htmlspecialchars($site_name, ENT_QUOTES, 'UTF-8');

    if ($order) {
        $sym        = ceh_mail_currency_symbol($order['currency'] ?? '', $conn);
        $paid_amt   = ceh_mail_order_paid_amount($order);
        $order_ref  = htmlspecialchars($order['order_ref'] ?? '', ENT_QUOTES, 'UTF-8');
        $pay_method = htmlspecialchars(ucwords(str_replace('_', ' ', $order['payment_method'] ?? 'online')), ENT_QUOTES, 'UTF-8');
        $subject    = "Receipt & Access Confirmation: " . $book['title'];
        $badge_text = "Payment Confirmed";
        $intro_text = "Thank you for your purchase. Your digital resource has been unlocked and is ready to download anytime.";
        $details_box = "
            <div style='background: #f1f5f9; border-radius: 8px; padding: 16px; margin-bottom: 24px; font-size: 13px;'>
                <div style='margin-bottom: 8px;'><span style='color: #64748b;'>Order Reference:</span> <strong style='font-family: monospace;'>{$order_ref}</strong></div>
                <div style='margin-bottom: 8px;'><span style='color: #64748b;'>Resource:</span> <strong>{$title_esc}</strong></div>
                <div style='margin-bottom: 8px;'><span style='color: #64748b;'>Payment Method:</span> <strong>{$pay_method}</strong></div>
                <div><span style='color: #64748b;'>Amount Paid:</span> <strong style='color: #0f172a;'>{$sym}" . number_format($paid_amt, 2) . "</strong></div>
            </div>";
        $cta_url  = $locker_link;
        $cta_text = "Download in My Purchases";
    } else {
        $subject     = "Your Resource is Ready: " . $book['title'];
        $badge_text  = "Resource Unlocked";
        $intro_text  = "You now have full access to <strong>{$title_esc}</strong>. Click the button below to open or download it.";
        $details_box = "";
        $cta_url     = $book_link;
        $cta_text    = "Open Resource Now";
    }

    $html = "
    <div style='background-color: #f8fafc; padding: 40px 15px; font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; color: #1e293b;'>
        <div style='max-width: 560px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; overflow: hidden;'>
            <div style='background: #0f172a; border-bottom: 4px solid #10b981; padding: 24px; text-align: center;'>
                <h1 style='color: #ffffff; margin: 0; font-size: 20px; font-weight: 800;'>{$site_esc}</h1>
                <p style='color: #10b981; font-size: 13px; font-weight: 700; margin: 6px 0 0 0; text-transform: uppercase;'>{$badge_text}</p>
            </div>
            <div style='padding: 30px 24px;'>
                <p style='font-size: 15px; margin: 0 0 16px 0;'>Hi <strong>{$name_esc}</strong>,</p>
                <p style='font-size: 14px; color: #475569; line-height: 1.6; margin: 0 0 20px 0;'>{$intro_text}</p>
                {$details_box}
                <div style='text-align: center; margin: 28px 0;'>
                    <a href='{$cta_url}' style='display: inline-block; background: #0f172a; color: #ffffff; text-decoration: none; font-weight: 700; font-size: 14px; padding: 12px 28px; border-radius: 8px;'>
                        {$cta_text}
                    </a>
                </div>
                <p style='font-size: 11px; color: #94a3b8; text-align: center; margin: 24px 0 0 0;'>
                    Direct resource page: <a href='{$book_link}' style='color: #2563eb;'>{$book_link}</a>
                </p>
            </div>
        </div>
    </div>";

    return send_system_email($user['email'], $subject, $html);
}

function send_order_fulfillment_email(mysqli $conn, int $order_id): bool {
    $st = $conn->prepare("SELECT * FROM orders WHERE id = ? LIMIT 1");
    $st->bind_param("i", $order_id);
    $st->execute();
    $order = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$order) return false;

    $uid = (int)$order['user_id'];
    $iid = (int)$order['item_id'];

    if ($order['item_type'] === 'course') {
        return send_course_enrollment_email($conn, $uid, $iid, $order);
    }
    return send_book_access_email($conn, $uid, $iid, $order);
}
?>