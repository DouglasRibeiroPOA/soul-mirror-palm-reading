<?php
if (!defined('ABSPATH')) exit;

/**
 * HAI_Email_OTP
 * Minimal email-based OTP flow (one row per email).
 * Table: {$wpdb->prefix}hai_email_otp
 *  - email VARCHAR(255) PK
 *  - code_hash CHAR(64), salt CHAR(16), consumed TINYINT(1), attempts TINYINT
 *  - expires_at DATETIME, created_at DATETIME, updated_at DATETIME
 */
class HAI_Email_OTP
{
    // ===== Public bootstrap (call once in main plugin) =====
    public static function init(): void
    {
        // Configure PHPMailer from options (Bluehost SMTP)
        add_action('phpmailer_init', [__CLASS__, 'configure_phpmailer']);

        // AJAX endpoints
        add_action('wp_ajax_hai_send_otp',         [__CLASS__, 'ajax_send_otp']);
        add_action('wp_ajax_nopriv_hai_send_otp',  [__CLASS__, 'ajax_send_otp']);

        add_action('wp_ajax_hai_verify_otp',         [__CLASS__, 'ajax_verify_otp']);
        add_action('wp_ajax_nopriv_hai_verify_otp',  [__CLASS__, 'ajax_verify_otp']);

        // Simple SMTP/mail self-test (DEV convenience)
        add_action('wp_ajax_hai_otp_selftest',        [__CLASS__, 'ajax_selftest']);
        add_action('wp_ajax_nopriv_hai_otp_selftest', [__CLASS__, 'ajax_selftest']);

        // Optional link-click verification (?otp=123456&email=user%40mail.com)
        add_action('init', [__CLASS__, 'maybe_handle_link_click']);
    }

    // ===== SMTP (Bluehost) via PHPMailer; reads from WP options =====
    // In class HAI_Email_OTP
    public static function configure_phpmailer($phpmailer)
    {
        $host = (string) get_option('hai_smtp_host');        // e.g. smtp.vitalguideshop.com
        $port = (int) (get_option('hai_smtp_port') ?: 587);  // prefer 587 STARTTLS
        $user = (string) get_option('hai_smtp_user');        // offers@vitalguideshop.com
        $pass = (string) get_option('hai_smtp_pass');        // mailbox password
        $from = (string) get_option('hai_smtp_from');        // MUST be same mailbox
        $from_name = (string) get_option('hai_smtp_from_name') ?: 'SoulMirror';

        // Minimal guard: require host/user/pass
        if (!$host || !$user || !$pass) return;

        // Strongly recommend: From must match the authenticated mailbox on OX/Bluehost
        if (!$from) $from = $user;

        $phpmailer->isSMTP();
        $phpmailer->Host       = $host;
        $phpmailer->Port       = $port;
        $phpmailer->SMTPAuth   = true;
        $phpmailer->Username   = $user;
        $phpmailer->Password   = $pass;
        $phpmailer->AuthType   = 'LOGIN';       // OX is fine with LOGIN/PLAIN; LOGIN is safest
        $phpmailer->Timeout    = 15;
        $phpmailer->CharSet    = 'UTF-8';
        $phpmailer->Hostname   = parse_url(home_url('/'), PHP_URL_HOST) ?: 'localhost';

        if ($port === 465) {
            $phpmailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;   // implicit TLS
            $phpmailer->SMTPAutoTLS = false;
        } else {
            $phpmailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS; // STARTTLS
            $phpmailer->SMTPAutoTLS = true;
        }

        // From/Sender must be the authenticated mailbox for OX servers
        $phpmailer->setFrom($from, $from_name, false);
        $phpmailer->Sender = $from;                  // envelope MAIL FROM
        $phpmailer->addReplyTo($from, $from_name);   // safe default

        // In dev, log the SMTP conversation
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $phpmailer->SMTPDebug   = 2;
            $phpmailer->Debugoutput = function ($str, $level) {
                error_log('[SMTP][' . $level . '] ' . $str);
            };
            // Relax SSL checks in local envs (do NOT use in prod)
            $phpmailer->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true,
                ],
            ];
        }
    }



    // ===== Generate + send OTP (single row per email) =====
    public static function send_otp(string $email, array $meta = []): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'hai_email_otp';

        $email = sanitize_email(strtolower(trim($email)));
        if ($email === '') return ['success' => false, 'error' => 'invalid_email'];

        if (self::has_used($email)) {
            return ['success' => false, 'error' => 'already_verified'];
        }

        // Generate code + salt + hash (same formula/order you already use)
        try {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } catch (\Throwable $e) {
            $code = str_pad((string) mt_rand(0, 999999), 6, '0', STR_PAD_LEFT);
        }
        $salt = bin2hex(random_bytes(8));
        $hash = hash('sha256', $code . $salt);
        $ttl  = 10 * 60; // 10 minutes

        // Normalize meta
        $name   = isset($meta['name'])   ? sanitize_text_field($meta['name'])   : null;
        $dob    = isset($meta['dob'])    ? sanitize_text_field($meta['dob'])    : null; // expect YYYY-MM-DD or null
        $gender = isset($meta['gender']) ? sanitize_text_field($meta['gender']) : null;
        $uuid   = isset($meta['uuid'])   ? sanitize_text_field($meta['uuid'])   : null;

        // Upsert and persist metadata
        $now = current_time('mysql');
        $exp = gmdate('Y-m-d H:i:s', time() + $ttl);

        // Use INSERT ... ON DUPLICATE KEY UPDATE to avoid losing columns
        $sql = $wpdb->prepare(
            "INSERT INTO {$table}
            (email, code_hash, salt, consumed, attempts, expires_at, verified_at, name, dob, gender, uuid, created_at, updated_at)
         VALUES
            (%s,    %s,        %s,   0,        0,        %s,        NULL,        %s,   %s,  %s,    %s,   %s,         %s)
         ON DUPLICATE KEY UPDATE
            code_hash = VALUES(code_hash),
            salt      = VALUES(salt),
            consumed  = 0,
            attempts  = 0,
            expires_at= VALUES(expires_at),
            verified_at = NULL,
            name      = VALUES(name),
            dob       = VALUES(dob),
            gender    = VALUES(gender),
            uuid      = VALUES(uuid),
            updated_at= VALUES(updated_at)",
            $email,
            $hash,
            $salt,
            $exp,
            $name,
            $dob,
            $gender,
            $uuid,
            $now,
            $now
        );

        $ok = $wpdb->query($sql);
        if ($ok === false) {
            error_log('[HAI_Email_OTP] send_otp DB error: ' . $wpdb->last_error);
            return ['success' => false, 'error' => 'db'];
        }

        // Build link-click URL
        $verify_url = add_query_arg([
            'otp'   => $code,
            'email' => rawurlencode($email),
        ], self::site_origin() . '/');

        // Compose & send email
        $subject = 'Your verification code';
        $html = '<p>Hi,</p>'
            . '<p>Your verification code is: <strong style="font-size:18px;letter-spacing:2px;">' . esc_html($code) . '</strong></p>'
            . '<p>You can also click to verify automatically:<br>'
            . '<a href="' . esc_url($verify_url) . '">' . esc_html($verify_url) . '</a></p>'
            . '<p>This code expires in 10 minutes and can be used once.</p>'
            . '<p>— SoulMirror</p>';

        $mail_ok = self::send_mail_html($email, $subject, $html);
        if (!$mail_ok) {
            return ['success' => false, 'error' => 'send_failed', 'message' => 'wp_mail failed'];
        }

        return ['success' => true, 'expires_in' => $ttl];
    }


    // ===== Verify + consume OTP =====
    public static function verify_otp(string $email, string $code): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'hai_email_otp';

        $email = sanitize_email(strtolower(trim($email)));
        $code  = preg_replace('/\D+/', '', (string)$code);
        if ($email === '' || $code === '') return ['success' => false, 'error' => 'invalid_input'];

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE email=%s LIMIT 1", $email));
        if (!$row) return ['success' => false, 'error' => 'no_code'];
        if ((int)$row->consumed === 1) return ['success' => false, 'error' => 'already_used'];
        if (strtotime($row->expires_at . ' UTC') < time()) return ['success' => false, 'error' => 'expired'];
        if ((int)$row->attempts >= 5) return ['success' => false, 'error' => 'too_many_attempts'];

        // Match your existing hashing order: code . salt
        $expected = (string)$row->code_hash;
        $given    = hash('sha256', $code . $row->salt);

        if (!hash_equals($expected, $given)) {
            $wpdb->update($table, ['attempts' => (int)$row->attempts + 1], ['email' => $email], ['%d'], ['%s']);
            return ['success' => false, 'error' => 'invalid_code'];
        }

        // Consume + set verified_at, keep metadata intact
        $now = current_time('mysql');
        $updated = $wpdb->update(
            $table,
            ['consumed' => 1, 'verified_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => $now],
            ['email' => $email],
            ['%d', '%s', '%s'],
            ['%s']
        );
        if ($updated === false) {
            error_log('[HAI_Email_OTP] verify_otp DB error: ' . $wpdb->last_error);
            return ['success' => false, 'error' => 'db'];
        }

        // Return the stored metadata so Questionnaire_Handler can pass it on
        $payload = [
            'email'  => $email,
            'name'   => (string)($row->name   ?? ''),
            'uuid'   => (string)($row->uuid   ?? ''),
            'dob'    => (string)($row->dob    ?? ''),
            'gender' => (string)($row->gender ?? ''),
        ];

        return ['success' => true, 'payload' => $payload];
    }


    // ===== Has this email already used the free flow? =====
    public static function has_used(string $email): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'hai_email_otp';
        $email = sanitize_email(strtolower(trim($email)));
        if ($email === '') return false;
        $val = $wpdb->get_var($wpdb->prepare("SELECT consumed FROM $table WHERE email=%s LIMIT 1", $email));
        return (string)$val === '1';
    }

    // ===== AJAX: send =====
    public static function ajax_send_otp(): void
    {
        $body  = json_decode(file_get_contents('php://input'), true);
        $email = sanitize_email($body['email'] ?? '');
        if ($email === '') wp_send_json_error(['message' => 'Email required.'], 400);

        $res = self::send_otp($email);
        if (empty($res['success'])) {
            // expose SMTP misconfig explicitly
            if (($res['error'] ?? '') === 'send_failed') {
                $host = (string) get_option('hai_smtp_host');
                $user = (string) get_option('hai_smtp_user');
                if (!$host || !$user) {
                    wp_send_json_error(['message' => 'Email not configured (SMTP host/username missing).'], 502);
                }
                $msg = $res['message'] ?? 'Could not send email. Try again.';
                wp_send_json_error(['message' => $msg], 502);
            }
            $map = [
                'already_verified' => 'This email already used the free flow.',
                'db'               => 'Temporary issue. Try again.',
                'invalid_email'    => 'Invalid email.',
            ];
            wp_send_json_error(['message' => $map[$res['error']] ?? 'Failed to send code.'], 400);
        }
        wp_send_json_success(['expires_in' => $res['expires_in'] ?? null]);
    }

    // ===== AJAX: verify =====
    public static function ajax_verify_otp(): void
    {
        $body  = json_decode(file_get_contents('php://input'), true);
        $email = sanitize_email($body['email'] ?? '');
        $code  = sanitize_text_field($body['code']  ?? '');
        if ($email === '' || $code === '') wp_send_json_error(['message' => 'Email and code required.'], 400);

        $v = self::verify_otp($email, $code);
        if (empty($v['success'])) {
            $map = [
                'invalid_input'     => 'Invalid input.',
                'no_code'           => 'No active code. Request a new one.',
                'already_used'      => 'This email already verified.',
                'expired'           => 'The code expired. Request a new one.',
                'too_many_attempts' => 'Too many attempts. Request a new code.',
                'invalid_code'      => 'Incorrect code.',
            ];
            wp_send_json_error(['message' => $map[$v['error']] ?? 'Could not verify.'], 400);
        }
        wp_send_json_success(['verified' => true]);
    }

    // ===== AJAX: simple self-test (DEV) =====
    public static function ajax_selftest(): void
    {
        $to = sanitize_email($_GET['to'] ?? $_POST['to'] ?? '');
        if (!$to) {
            wp_send_json_error(['message' => 'Provide ?to=you@example.com'], 400);
        }

        $subject = 'SMTP self-test';
        $html    = '<p>This is a test email from <strong>HAI_Email_OTP</strong>.</p>';
        $res     = self::send_mail_html($to, $subject, $html);

        if (is_wp_error($res)) {
            wp_send_json_error(['message' => $res->get_error_message()], 500);
        }
        wp_send_json_success(['message' => 'Mail sent OK']);
    }

    // ===== Link-click verification handler =====
    public static function maybe_handle_link_click(): void
    {
        if (!isset($_GET['otp']) || !isset($_GET['email'])) return;

        $email = sanitize_email($_GET['email']);
        $code  = sanitize_text_field($_GET['otp']);
        $res   = self::verify_otp($email, $code);

        // Redirect to same path without query (clean URL), with optional flag
        $target = remove_query_arg(['otp', 'email']);
        if (empty($res['success'])) $target = add_query_arg('otp_error', '1', $target);
        wp_safe_redirect($target);
        exit;
    }

    // ===== Utilities =====
    private static function site_origin(): string
    {
        $scheme = is_ssl() ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? parse_url(home_url('/'), PHP_URL_HOST);
        return $scheme . '://' . $host;
    }

    // Force HTML content for wp_mail during our send
    public static function mail_content_type_html()
    {
        return 'text/html';
    }

    private static function send_mail_html(string $to, string $subject, string $html): bool
    {
        try {
            $headers = ['Content-Type: text/html; charset=UTF-8'];
            $ok = wp_mail($to, $subject, $html, $headers);
            if (!$ok) throw new \Exception('wp_mail returned false');
            return true;
        } catch (\Throwable $e) {
            error_log('[OTP] send_mail_html exception: ' . $e->getMessage());
            return false;
        }
    }
}
