<?php
defined('ABSPATH') || exit;

class HAI_Questionnaire_Handler
{
    /**
     * Register AJAX endpoints.
     */
    public static function init()
    {
        // OTP-only flow
        add_action('wp_ajax_hai_otp_start',        [self::class, 'handle_otp_start']);
        add_action('wp_ajax_nopriv_hai_otp_start', [self::class, 'handle_otp_start']);

        add_action('wp_ajax_hai_otp_verify',        [self::class, 'handle_otp_verify']);
        add_action('wp_ajax_nopriv_hai_otp_verify', [self::class, 'handle_otp_verify']);

        // MailerLite sync / routing decision (called AFTER verification by your JS)
        add_action('wp_ajax_hai_handle_subscriber',        [self::class, 'handle_subscriber']);
        add_action('wp_ajax_nopriv_hai_handle_subscriber', [self::class, 'handle_subscriber']);

        // Single “generate report” endpoint (called on survey completion)
        add_action('wp_ajax_hai_generate_report',        [self::class, 'handle_generate_report']);
        add_action('wp_ajax_nopriv_hai_generate_report', [self::class, 'handle_generate_report']);
    }

    // ------------------------------------------------------------
    // Utilities
    // ------------------------------------------------------------
    private static function external_url(string $path): string
    {
        if ($path === '' || $path[0] !== '/') $path = '/' . ltrim($path, '/');
        // point to your account site host
        return 'https://soul-mirror.local' . $path;
    }

    private static function current_absolute_url(): string
    {
        $scheme = is_ssl() ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? '';
        $uri    = $_SERVER['REQUEST_URI'] ?? '/';
        return $scheme . '://' . $host . $uri;
    }

    // ------------------------------------------------------------
    // OTP FLOW
    // ------------------------------------------------------------

    /**
     * Start OTP for a (guest) email. Stores minimal payload with the OTP row.
     * JS should call this when leaving the Intro page (if not logged-in).
     * Body: { name, email, uuid, dob, gender }
     * Returns: { success:true, data:{ status:'verify_email', expires_in:int } }
     *          or { success:true, data:{ status:'show_packages', redirect_url:'...' } }
     */
    public static function handle_otp_start()
    {
        try {
            $body   = json_decode(file_get_contents('php://input'), true) ?: [];
            $name   = sanitize_text_field($body['name']   ?? '');
            $email  = sanitize_email($body['email'] ?? '');
            $uuid   = sanitize_text_field($body['uuid']   ?? '');
            $dobRaw = sanitize_text_field($body['dob']    ?? '');
            $gender = sanitize_text_field($body['gender'] ?? '');

            if ($name === '' || $email === '') {
                wp_send_json_error(['message' => 'Name and email are required.'], 400);
            }

            // If already verified/used intro in the past, send to offerings.
            if (class_exists('HAI_Email_OTP') && HAI_Email_OTP::has_used($email)) {
                $offerings_url = add_query_arg('show_access_denied', 'true', self::external_url('/offerings/'));
                wp_send_json_success(['status' => 'show_packages', 'redirect_url' => $offerings_url]);
                return;
            }

            if (!class_exists('HAI_Email_OTP')) {
                error_log('[HAI] HAI_Email_OTP class missing on OTP start');
                wp_send_json_error(['message' => 'Verification service unavailable.'], 503);
            }

            // Normalize DOB to DATE if it looks valid (YYYY-MM-DD); otherwise save null
            $dob = null;
            if ($dobRaw && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dobRaw)) {
                $dob = $dobRaw;
            }

            // Pass the minimal payload to be stored with the OTP
            $otp = HAI_Email_OTP::send_otp($email, [
                'name'   => $name,
                'dob'    => $dob,      // may be null
                'gender' => $gender,
                'uuid'   => $uuid
            ]);

            if (empty($otp['success'])) {
                wp_send_json_error(['message' => 'Could not send verification email. Please try again.'], 502);
                return;
            }

            wp_send_json_success([
                'status'     => 'verify_email',
                'expires_in' => $otp['expires_in'] ?? null
            ]);
        } catch (\Throwable $e) {
            error_log('[HAI] handle_otp_start fatal: ' . $e->getMessage());
            wp_send_json_error(['message' => 'Unable to start verification. Please try again.'], 500);
        }
    }

    /**
     * Verify OTP code for a given email.
     * Body: { email, code }
     * Returns: { success:true, data:{ status:'verified', payload:{ name,email,uuid,dob,gender } } }
     */
    public static function handle_otp_verify()
    {
        try {
            $body  = json_decode(file_get_contents('php://input'), true) ?: [];
            $email = sanitize_email($body['email'] ?? '');
            $code  = sanitize_text_field($body['code']  ?? '');

            if ($email === '' || $code === '') {
                wp_send_json_error(['message' => 'Email and code are required.'], 400);
            }
            if (!class_exists('HAI_Email_OTP')) {
                error_log('[HAI] HAI_Email_OTP class missing on OTP verify');
                wp_send_json_error(['message' => 'Verification service unavailable.'], 503);
            }

            $result = HAI_Email_OTP::verify_otp($email, $code);
            if (empty($result['success'])) {
                wp_send_json_error(['message' => $result['message'] ?? 'Invalid or expired code.'], 400);
            }

            // The OTP class should return the stored fields as payload
            $payload = $result['payload'] ?? [];
            wp_send_json_success([
                'status'  => 'verified',
                'payload' => [
                    'name'   => sanitize_text_field($payload['name']   ?? ''),
                    'email'  => sanitize_email($payload['email'] ?? $email),
                    'uuid'   => sanitize_text_field($payload['uuid']   ?? ''),
                    'dob'    => sanitize_text_field($payload['dob']    ?? ''),
                    'gender' => sanitize_text_field($payload['gender'] ?? ''),
                ],
            ]);
        } catch (\Throwable $e) {
            error_log('[HAI] handle_otp_verify fatal: ' . $e->getMessage());
            wp_send_json_error(['message' => 'Verification failed. Please try again.'], 500);
        }
    }

    // ------------------------------------------------------------
    // SUBSCRIBER FLOW (unchanged logic; called AFTER OTP verify)
    // ------------------------------------------------------------

    /**
     * AJAX handler: lookup or create subscriber, then return one of:
     *  - proceed       (new user → free trial)
     *  - show_packages (used trial only → redirect to offerings)
     *  - login         (has account_id → redirect to login with account_id)
     *
     * Body: { name, email, uuid, gender?, dob? }
     * IMPORTANT: Call this only after OTP verification for guests.
     */

    public static function handle_subscriber()
    {
        try {
            $raw  = file_get_contents('php://input') ?: '';
            $body = json_decode($raw, true);

            $name_in = sanitize_text_field($body['name'] ?? '');
            $email   = sanitize_email($body['email'] ?? '');
            $uuid    = sanitize_text_field($body['uuid'] ?? '');

            if ($email === '') {
                error_log('[HAI] handle_subscriber: missing email');
                wp_send_json_error(['message' => 'Email is required.', 'status' => 'validation'], 400);
            }

            // Fallback name if empty (DB -> local-part)
            $safe_name = $name_in;
            if ($safe_name === '') {
                try {
                    $existing = HAI_Persistence_Handler::find_user_by_email($email);
                    if ($existing && !empty($existing->name)) $safe_name = sanitize_text_field($existing->name);
                } catch (\Throwable $e) { /* ignore */
                }
                if ($safe_name === '') {
                    $local = strstr($email, '@', true) ?: $email;
                    $safe_name = ucwords(str_replace(['.', '_', '-', '+'], ' ', $local));
                }
            }

            // ENSURE ML CLASS IS LOADED (adjust path if different)
            if (!class_exists('HAI_MailerLite_Handler')) {
                error_log('[HAI] handle_subscriber: HAI_MailerLite_Handler class missing');
                wp_send_json_error(['message' => 'Lead capture unavailable (config).'], 503);
            }

            // MailerLite sync — HARD GATE: must succeed
            $ml_sync = ['success' => false];
            try {
                $ml_sync = HAI_MailerLite_Handler::sync_user($safe_name, $email, $uuid);
            } catch (\Throwable $e) {
                error_log('[HAI] handle_subscriber: MailerLite sync exception: ' . $e->getMessage());
                $ml_sync = ['success' => false, 'step' => 'exception', 'message' => $e->getMessage()];
            }

            // Require success
            if (empty($ml_sync['success'])) {
                error_log('[HAI] handle_subscriber: MailerLite sync failed: ' . print_r($ml_sync, true));
                // 502 → “dependent upstream” style; keeps JS on verify page
                wp_send_json_error([
                    'message' => 'Lead capture temporarily unavailable. Please try again.',
                    'status'  => 'mailerlite_failed',
                    'sync'    => $ml_sync
                ], 502);
            }

            // Lookup existing record for routing (unchanged)
            $user = null;
            try {
                $user = HAI_Persistence_Handler::find_user_by_email($email);
            } catch (\Throwable $e) {
            }

            $set_block = function (string $em) {
                $norm = strtolower(trim($em));
                setcookie('hai_force_intro', '1',  time() + 31536000, '/', '', is_ssl(), true);
                setcookie('hai_block_email', rawurlencode($norm), time() + 31536000, '/', '', is_ssl(), true);
            };
            $clear_block = function () {
                setcookie('hai_force_intro', '', time() - 3600, '/', '', is_ssl(), true);
                setcookie('hai_block_email', '', time() - 3600, '/', '', is_ssl(), true);
            };

            if (!$user) {
                $clear_block();
                wp_send_json_success(['status' => 'proceed', 'sync' => $ml_sync]);
                return;
            }

            if (empty($user->account_id) && empty($user->profile_id)) {
                $set_block($email);
                $offerings_url = add_query_arg('show_access_denied', 'true', self::external_url('/offerings/'));
                wp_send_json_success(['status' => 'show_packages', 'redirect_url' => $offerings_url, 'sync' => $ml_sync]);
                return;
            }

            $login_base = self::external_url('/login/');
            $login_url  = add_query_arg('account_id', $user->account_id, $login_base);
            $set_block($email);
            wp_send_json_success(['status' => 'login', 'redirect_url' => $login_url, 'sync' => $ml_sync]);
        } catch (\Throwable $e) {
            error_log('[HAI] handle_subscriber fatal: ' . $e->getMessage());
            wp_send_json_error(['message' => 'Internal error.'], 500);
        }
    }


    // ------------------------------------------------------------
    // REPORT GENERATION (unchanged)
    // ------------------------------------------------------------

    private static function save_response(array $data): void
    {
        $ok = HAI_Persistence_Handler::save_response_data($data);
        if ($ok !== true) {
            error_log("HAI_Questionnaire_Handler::save_response failed: " . print_r($ok, true));
        }
    }

    private static function save_html_and_context(string $uuid, string $html, ?string $context_id): void
    {
        $ok = HAI_Persistence_Handler::save_html_and_context($uuid, $html, $context_id);
        if ($ok !== true) {
            error_log("HAI_Questionnaire_Handler::save_html_and_context failed for UUID {$uuid}");
        }
    }

    public static function handle_generate_report()
    {
        $account_base = (string) (get_option('sm_account_base') ?: 'https://soul-mirror.local');
        $account_base = rtrim($account_base, '/');
        $current_url  = (function () {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host   = $_SERVER['HTTP_HOST'] ?? parse_url(home_url(), PHP_URL_HOST);
            $uri    = $_SERVER['REQUEST_URI'] ?? '/';
            return $scheme . '://' . $host . $uri;
        })();
        $offerings_url_tpl = $account_base . '/offerings/?show_access_denied=true';
        $login_url_tpl     = $account_base . '/login/?redirect=' . rawurlencode($current_url);

        try {
            $raw  = file_get_contents('php://input') ?: '';
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                wp_send_json_error(['error' => 'Invalid JSON body.'], 400);
                return;
            }

            $uuid    = isset($data['uuid'])   ? sanitize_text_field($data['uuid'])   : '';
            $module  = isset($data['module']) ? sanitize_text_field($data['module']) : '';
            $answers = $data['answers'] ?? null;

            if ($uuid === '' || $module === '' || !is_array($answers)) {
                wp_send_json_error(['error' => 'Missing fields: uuid, module, and answers are required.'], 400);
                return;
            }

            $name           = sanitize_text_field($data['name']   ?? '');
            $email_norm     = strtolower(trim(sanitize_email($data['email'] ?? '')));
            $gender         = sanitize_text_field($data['gender'] ?? '');
            $requestedTopic = sanitize_text_field($data['topic']  ?? 'intro');

            // Read JWT from cookie or Authorization header
            $token = $_COOKIE['sm_jwt'] ?? null;
            if (!$token) {
                $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
                if (stripos($auth, 'Bearer ') === 0) $token = trim(substr($auth, 7));
            }
            $hasToken = !empty($token);

            if ($hasToken && class_exists('SM_Account')) {
                try {
                    $sm_user = SM_Account::get_sm_user_from_jwt($token);
                    if ($sm_user) {
                        if (!empty($sm_user->email)) {
                            $email_norm = strtolower(trim(sanitize_email($sm_user->email)));
                        }
                        if ($name === ''   && !empty($sm_user->full_name)) $name   = sanitize_text_field($sm_user->full_name);
                        if ($gender === '' && !empty($sm_user->gender))    $gender = sanitize_text_field($sm_user->gender);
                    }
                } catch (\Throwable $e) { /* ignore */
                }
            }

            if ($email_norm === '') {
                wp_send_json_error(['error' => 'Email is required.'], 400);
                return;
            }

            $offerings_url = $offerings_url_tpl;
            $effectiveTopic    = 'intro';
            $resume_context_id = null;

            if (!$hasToken) {
                $already_had_intro = false;
                try {
                    $already_had_intro = (bool) HAI_Persistence_Handler::has_completed_report_for_email(
                        $email_norm,
                        $module ?: 'palm-reading'
                    );
                } catch (\Throwable $e) {
                    error_log('[HAI] has_completed_report_for_email error: ' . $e->getMessage());
                    $already_had_intro = false;
                }

                if ($already_had_intro) {
                    wp_send_json_success([
                        'error'        => 'You need credits to continue.',
                        'purchase_url' => $offerings_url,
                    ]);
                    return;
                }

                $effectiveTopic = 'intro';
            } else {
                $allowed   = ['general', 'love', 'wealth', 'energy', 'intro'];
                $candidate = in_array($requestedTopic, $allowed, true) ? $requestedTopic : 'general';
                $effectiveTopic = ($candidate === 'intro') ? 'general' : $candidate;

                $reference = sprintf('%s:%s:%s', $module, $effectiveTopic, $uuid);
                $creditResult = self::use_credit_via_account_api($token, $module, $effectiveTopic, 1, $reference);

                if (empty($creditResult['success'])) {
                    if (($creditResult['reason'] ?? '') === 'invalid') {
                        $login_url = $login_url_tpl;
                        wp_send_json_success(['redirect' => $login_url]);
                        return;
                    }
                    wp_send_json_success([
                        'error'        => 'Not enough credits.',
                        'purchase_url' => $offerings_url,
                    ]);
                    return;
                }

                try {
                    if (method_exists('HAI_Persistence_Handler', 'get_last_context_id_for_email')) {
                        $resume_context_id = HAI_Persistence_Handler::get_last_context_id_for_email($email_norm, $module);
                        if (!is_string($resume_context_id) || $resume_context_id === '') $resume_context_id = null;
                    }
                } catch (\Throwable $e) {
                    $resume_context_id = null;
                }
            }

            $data['name']   = $name;
            $data['email']  = $email_norm;
            $data['gender'] = $gender;
            $data['module'] = $module;
            self::save_response($data);

            if (!class_exists('HAI_OpenAI')) {
                error_log('[HAI] HAI_OpenAI class is missing.');
                wp_send_json_error(['error' => 'Service temporarily unavailable. Please try again later.'], 503);
                return;
            }

            $openai = HAI_OpenAI::generate_mystical_report($data, $effectiveTopic, $resume_context_id);
            if (empty($openai['success'])) {
                $msg = $openai['error'] ?? 'Service temporarily unavailable. Please try again later.';
                wp_send_json_error(['error' => $msg], 502);
                return;
            }

            self::save_html_and_context($uuid, $openai['html'], $openai['context_id'] ?? null);

            wp_send_json_success([
                'html'       => $openai['html'],
                'context_id' => $openai['context_id'] ?? null,
            ]);
        } catch (\Throwable $e) {
            error_log('[HAI] handle_generate_report fatal: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            wp_send_json_error(['error' => 'Service temporarily unavailable. Please try again later.'], 500);
        }
    }

    private static function use_credit_via_account_api(string $jwt, string $module, string $topic, int $amount = 1, string $reference = ''): array
    {
        $account_base = (string) (get_option('sm_account_base') ?: 'https://soul-mirror.local');
        $account_base = rtrim($account_base, '/');
        if (!defined('SM_API_NAMESPACE')) define('SM_API_NAMESPACE', 'soulmirror/v1');
        $url = $account_base . '/wp-json/' . SM_API_NAMESPACE . '/credits/use';

        $args = [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $jwt,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'body' => wp_json_encode([
                'module'    => $module,
                'amount'    => $amount,
                'topic'     => $topic,
                'reference' => $reference,
            ]),
        ];

        $res = wp_remote_post($url, $args);

        if (is_wp_error($res)) {
            error_log('[HAI] use_credit_via_account_api WP_Error: ' . $res->get_error_message() . ' url=' . $url);
            return ['success' => false, 'reason' => 'unreachable', 'code' => 0];
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        $text = wp_remote_retrieve_response_message($res);
        $body = json_decode(wp_remote_retrieve_body($res), true);

        $mask = substr($jwt, 0, 8) . '...';
        error_log(sprintf(
            '[HAI] credits/use → %d %s (ns=%s, module=%s, topic=%s, token=%s)',
            $code,
            $text,
            SM_API_NAMESPACE,
            $module,
            $topic,
            $mask
        ));

        if ($code === 401) return ['success' => false, 'reason' => 'invalid', 'code' => $code];
        if ($code === 402) return ['success' => false, 'reason' => 'insufficient', 'code' => $code];

        if ($code >= 200 && $code < 300 && is_array($body)) {
            if (!empty($body['success'])) {
                $remaining = $body['credits_remaining'] ?? ($body['data']['remaining'] ?? null);
                return ['success' => true, 'remaining' => is_numeric($remaining) ? (int)$remaining : null];
            }
            return ['success' => false, 'reason' => 'insufficient', 'code' => $code];
        }

        return ['success' => false, 'reason' => 'bad_status', 'code' => $code];
    }
}
