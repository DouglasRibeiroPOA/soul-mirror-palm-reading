<?php
/*
Plugin Name: Holistic AI Experiences
Description: Modular plugin to deliver AI-powered holistic experiences like palm reading and aura insights.
Version: 2.1
Author: Simone Moreira
*/
defined('ABSPATH') || exit;

/** ------------------------------------------------------------------
 * Assets only when [holistic_questionnaire] is present
 * -----------------------------------------------------------------*/
function hai_enqueue_scripts() {
    if (!is_singular()) return;
    global $post;
    if (empty($post->post_content) || !has_shortcode($post->post_content, 'holistic_questionnaire')) return;

    $plugin_url = plugin_dir_url(__FILE__);
    $plugin_dir = plugin_dir_path(__FILE__);

    // SurveyJS core
    wp_enqueue_style( 'hai-survey-default',  $plugin_url.'imports/default.css', [], filemtime($plugin_dir.'imports/default.css'));
    wp_enqueue_style( 'hai-survey-theme',    $plugin_url.'imports/index.css',   [], filemtime($plugin_dir.'imports/index.css'));
    wp_enqueue_script('hai-survey-core',     $plugin_url.'imports/survey.core.min.js', [], filemtime($plugin_dir.'imports/survey.core.min.js'), true);
    wp_enqueue_script('hai-survey-i18n',     $plugin_url.'imports/survey.i18n.min.js', ['hai-survey-core'], filemtime($plugin_dir.'imports/survey.i18n.min.js'), true);
    wp_enqueue_script('hai-survey-ui',       $plugin_url.'imports/survey-js-ui.js',    ['hai-survey-core'], filemtime($plugin_dir.'imports/survey-js-ui.js'),    true);
    wp_enqueue_script('hai-survey-theme-js', $plugin_url.'imports/theme.index.js',     ['hai-survey-core'], filemtime($plugin_dir.'imports/theme.index.js'),     true);

    // Your main assets
    wp_enqueue_style( 'hai-style',  $plugin_url.'assets/css/style.css', [], filemtime($plugin_dir.'assets/css/style.css'));
    wp_enqueue_script('hai-script', $plugin_url.'assets/js/script.js',  ['hai-survey-core'], filemtime($plugin_dir.'assets/js/script.js'), true);

    // Token capture
    wp_enqueue_script('sm-token-capture', $plugin_url.'assets/js/sm-token-capture.js', [], filemtime($plugin_dir.'assets/js/sm-token-capture.js'), true);

    wp_localize_script('hai-script', 'HaiSurvey', [
        'ajaxUrl' => admin_url('admin-ajax.php'),
    ]);
}
add_action('wp_enqueue_scripts', 'hai_enqueue_scripts');

/** ------------------------------------------------------------------
 * Shortcode
 * -----------------------------------------------------------------*/
function hai_render_questionnaire_shortcode($atts){
    $atts = shortcode_atts(['module' => 'palm-reading'], $atts);
    ob_start();
    hai_load_template('templates/holistic-questionnaire.php', ['module' => $atts['module']]);
    return ob_get_clean();
}
add_shortcode('holistic_questionnaire', 'hai_render_questionnaire_shortcode');

/** ------------------------------------------------------------------
 * Template loader
 * -----------------------------------------------------------------*/
if (!function_exists('hai_load_template')) {
    function hai_load_template($file, $vars = []) {
        $path = plugin_dir_path(__FILE__) . $file;
        if (!file_exists($path)) {
            error_log("Template not found: $path");
            return;
        }
        extract($vars);
        include $path;
    }
}

/** ------------------------------------------------------------------
 * Includes
 * -----------------------------------------------------------------*/
require_once plugin_dir_path(__FILE__) . 'includes/class-hai-openai.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-hai-questionnaire-handler.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-hai-persistence-handler.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-hai-mailerlite-handler.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-hai-email-otp.php'; // <-- NEW


add_action('wp_mail_failed', function($wp_error){
    error_log('[SMTP] wp_mail_failed: '.$wp_error->get_error_message().' | data='.print_r($wp_error->get_error_data(), true));
});


add_action('wp_ajax_hai_smtp_test', function(){
    if (!current_user_can('manage_options')) wp_send_json_error(['message'=>'Forbidden'], 403);
    $to = sanitize_email($_GET['to'] ?? get_option('hai_smtp_user'));
    add_filter('wp_mail_content_type', function(){ return 'text/plain'; });
    $ok = wp_mail($to, 'SMTP Test (Holistic AI)', "It works!\n\nTime: ".gmdate('c'));
    remove_all_filters('wp_mail_content_type');
    if (!$ok) wp_send_json_error(['message'=>'wp_mail failed; check logs'], 500);
    wp_send_json_success(['sent_to'=>$to]);
});

add_action('wp_ajax_hai_smtp_probe', function () {
    $host = (string) (get_option('hai_smtp_host') ?: 'smtp.vitalguideshop.com');
    $ports = [587, 465];
    $out = [];
    foreach ($ports as $p) {
        $errno = 0; $errstr = '';
        $t0 = microtime(true);
        $fp = @fsockopen($host, $p, $errno, $errstr, 5);
        $ok = (bool)$fp;
        if ($fp) fclose($fp);
        $out[] = [
            'host'   => $host,
            'port'   => $p,
            'ok'     => $ok,
            'timeMs' => round((microtime(true)-$t0)*1000),
            'errno'  => $errno,
            'errstr' => $errstr,
        ];
    }
    wp_send_json_success(['probes' => $out]);
});


add_action('wp_ajax_hai_smtp_diag', function () {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Forbidden'], 403);
    }

    $to  = isset($_GET['to']) ? sanitize_email($_GET['to']) : '';
    if (!$to) $to = get_option('admin_email');

    // Capture PHPMailer debug into a buffer
    $debug = [];
    add_action('phpmailer_init', function($phpmailer) use (&$debug) {
        $phpmailer->SMTPDebug   = 3; // more verbose than 2
        $phpmailer->Debugoutput = function ($str, $level) use (&$debug) {
            $debug[] = '['.$level.'] '.$str;
        };
    }, 999);

    $subject = 'SMTP Diag (Holistic AI)';
    $message = 'It works! Time: ' . gmdate('c');
    $ok = wp_mail($to, $subject, $message);

    if (!$ok) {
        $last_err = get_transient('wp_mail_failed'); // may be empty
        wp_send_json_error([
            'message' => 'wp_mail failed',
            'debug'   => $debug,
            'options' => [
                'host' => get_option('hai_smtp_host'),
                'port' => get_option('hai_smtp_port'),
                'user' => get_option('hai_smtp_user'),
                'from' => get_option('hai_smtp_from'),
            ],
            'last_error' => $last_err
        ], 500);
    }
    wp_send_json_success([
        'sent'  => true,
        'to'    => $to,
        'debug' => $debug
    ]);
});

// Also capture wp_mail_failed for context into a transient you can read above
add_action('wp_mail_failed', function ($wp_error) {
    set_transient('wp_mail_failed', $wp_error ? $wp_error->get_error_message() : 'unknown', 60);
    error_log('[SMTP] wp_mail_failed: ' . ($wp_error ? $wp_error->get_error_message() : 'unknown'));
}, 10, 1);


/** ------------------------------------------------------------------
 * Settings (OpenAI, MailerLite, SMTP for Bluehost)
 * -----------------------------------------------------------------*/
add_action('admin_menu', function () {
    add_options_page('Holistic AI Settings', 'Holistic AI', 'manage_options', 'holistic-ai-settings', 'hai_render_settings_page');
});

add_action('admin_init', function () {
    // Existing
    register_setting('hai_settings_group', 'openai_api_key',          ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('hai_settings_group', 'hai_mailerlite_api_key',  ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('hai_settings_group', 'hai_mailerlite_group_id', ['sanitize_callback' => 'sanitize_text_field']);

    // NEW: SMTP / Bluehost
    register_setting('hai_settings_group', 'hai_smtp_host',       ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('hai_settings_group', 'hai_smtp_port',       ['sanitize_callback' => function($v){ return (int)$v ?: 465; }]);
    register_setting('hai_settings_group', 'hai_smtp_user',       ['sanitize_callback' => 'sanitize_email']);
    register_setting('hai_settings_group', 'hai_smtp_pass',       ['sanitize_callback' => 'sanitize_text_field']); // consider storing in wp-config for prod
    register_setting('hai_settings_group', 'hai_smtp_from',       ['sanitize_callback' => 'sanitize_email']);
    register_setting('hai_settings_group', 'hai_smtp_from_name',  ['sanitize_callback' => 'sanitize_text_field']);
});

function hai_render_settings_page(){ ?>
<div class="wrap">
  <h1>Holistic AI Settings</h1>
  <form method="post" action="options.php">
    <?php settings_fields('hai_settings_group'); do_settings_sections('hai_settings_group'); ?>
    <table class="form-table">
      <tr>
        <th scope="row">OpenAI API Key</th>
        <td>
          <input type="text" name="openai_api_key" value="<?php echo esc_attr(get_option('openai_api_key')); ?>" size="50" />
          <p class="description">Used to generate mystical reports.</p>
        </td>
      </tr>
      <tr>
        <th scope="row">MailerLite API Key</th>
        <td><input type="text" name="hai_mailerlite_api_key" value="<?php echo esc_attr(get_option('hai_mailerlite_api_key')); ?>" size="50" /></td>
      </tr>
      <tr>
        <th scope="row">MailerLite Group ID</th>
        <td><input type="text" name="hai_mailerlite_group_id" value="<?php echo esc_attr(get_option('hai_mailerlite_group_id')); ?>" size="50" /></td>
      </tr>
      <tr><th colspan="2"><hr><h2>SMTP (Bluehost)</h2></th></tr>
      <tr>
        <th scope="row">SMTP Host</th>
        <td><input type="text" name="hai_smtp_host" value="<?php echo esc_attr(get_option('hai_smtp_host')); ?>" placeholder="mail.yourdomain.com" size="50" /></td>
      </tr>
      <tr>
        <th scope="row">SMTP Port</th>
        <td><input type="number" name="hai_smtp_port" value="<?php echo esc_attr(get_option('hai_smtp_port', 465)); ?>" min="1" max="65535" /></td>
      </tr>
      <tr>
        <th scope="row">SMTP Username</th>
        <td><input type="email" name="hai_smtp_user" value="<?php echo esc_attr(get_option('hai_smtp_user')); ?>" placeholder="noreply@yourdomain.com" size="50" /></td>
      </tr>
      <tr>
        <th scope="row">SMTP Password</th>
        <td><input type="password" name="hai_smtp_pass" value="<?php echo esc_attr(get_option('hai_smtp_pass')); ?>" size="50" /></td>
      </tr>
      <tr>
        <th scope="row">From Email</th>
        <td><input type="email" name="hai_smtp_from" value="<?php echo esc_attr(get_option('hai_smtp_from')); ?>" placeholder="noreply@yourdomain.com" size="50" /></td>
      </tr>
      <tr>
        <th scope="row">From Name</th>
        <td><input type="text" name="hai_smtp_from_name" value="<?php echo esc_attr(get_option('hai_smtp_from_name', 'SoulMirror')); ?>" size="50" /></td>
      </tr>
    </table>
    <?php submit_button(); ?>
  </form>
</div>
<?php }

/** ------------------------------------------------------------------
 * Activation: create both tables (questionnaire + OTP)
 * -----------------------------------------------------------------*/
function hai_plugin_activate() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    // 1) Questionnaire table (unchanged)
    $table_name = $wpdb->prefix . 'holistic_palm_reading';
    $sql = "CREATE TABLE $table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        uuid varchar(64) NOT NULL,
        module varchar(100) NOT NULL,
        name text,
        email text,
        gender varchar(50),
        answers_json longtext,
        openai_html longtext,
        account_id varchar(64),
        profile_id varchar(64),
        openai_context_id varchar(100) DEFAULT NULL,
        submitted_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) $charset_collate;";
    dbDelta($sql);

    // 2) OTP table (minimal payload + verified_at)
    $otp_table = $wpdb->prefix . 'hai_email_otp';
    $sql2 = "CREATE TABLE $otp_table (
        email        VARCHAR(255)     NOT NULL,
        code_hash    CHAR(64)         NOT NULL,
        salt         CHAR(16)         NOT NULL,
        consumed     TINYINT(1)       NOT NULL DEFAULT 0,
        attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
        expires_at   DATETIME         NOT NULL,
        verified_at  DATETIME         NULL,

        -- Minimal payload captured at OTP start
        name         VARCHAR(255)     NULL,
        dob          DATE             NULL,
        gender       VARCHAR(20)      NULL,
        uuid         CHAR(36)         NULL,

        created_at   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

        PRIMARY KEY (email),
        KEY idx_expires  (expires_at),
        KEY idx_consumed (consumed),
        KEY idx_verified (verified_at)
    ) $charset_collate;";
    dbDelta($sql2);

    // Optional: schedule daily cleanup of expired OTPs
    if (!wp_next_scheduled('hai_purge_expired_otps')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'hai_purge_expired_otps');
    }
}
register_activation_hook(__FILE__, 'hai_plugin_activate');

/** ------------------------------------------------------------------
 * Daily cleanup for expired OTPs
 * -----------------------------------------------------------------*/
add_action('hai_purge_expired_otps', function () {
    global $wpdb;
    $table = $wpdb->prefix . 'hai_email_otp';
    // Remove rows whose OTP is past expiry (keeps verified rows if you want to audit later)
    $wpdb->query("DELETE FROM $table WHERE expires_at < NOW() AND verified_at IS NULL");
});

/** ------------------------------------------------------------------
 * Boot classes
 * -----------------------------------------------------------------*/
HAI_Email_OTP::init();           // SMTP + AJAX + link-click verify
HAI_Questionnaire_Handler::init();

