<?php

class HAI_MailerLite_Handler
{
    private $api_key;
    private $group_id;

    public function __construct()
    {
        $this->api_key = get_option('hai_mailerlite_api_key');
        $this->group_id = get_option('hai_mailerlite_group_id');
    }

public static function sync_user($name, $email, $uuid)
{
    try {
        $email = strtolower(trim((string)$email));
        $name  = trim((string)$name);
        $uuid  = trim((string)$uuid);

        if ($email === '' || !is_email($email)) {
            error_log("[MailerLite] Invalid email supplied to sync_user: {$email}");
            return ['success' => false, 'step' => 'input_validation', 'message' => 'Invalid email'];
        }

        $api_key  = get_option('hai_mailerlite_api_key');
        $group_id = get_option('hai_mailerlite_group_id');

        if (!$api_key || !$group_id) {
            error_log("[MailerLite] Missing API key or group ID");
            return ['success' => false, 'step' => 'config_check', 'message' => 'Missing MailerLite configuration'];
        }

        error_log("[MailerLite] sync_user start | email={$email}, name={$name}, uuid={$uuid}, group={$group_id}");

        // Step A: Fetch subscriber
        $subscriber = self::get_subscriber($email);
        $status_code = $subscriber['status_code'] ?? null;

        if ($status_code === 404) {
            error_log("[MailerLite] Subscriber not found (404). Creating new and adding to group {$group_id}");
            $created = self::create_subscriber($email, $name, $uuid, $group_id);
            error_log("[MailerLite] Create result: " . print_r($created, true));

            $ok = !empty($created['success']);
            return [
                'success' => (bool)$ok,
                'step'    => 'created_new',
                'status'  => $ok ? 'created' : 'create_failed',
                'details' => $created
            ];
        }

        if ($status_code && $status_code !== 200) {
            error_log("[MailerLite] get_subscriber unexpected status={$status_code}");
            return [
                'success' => false,
                'step'    => 'fetch_existing',
                'message' => 'Unexpected response fetching subscriber',
                'details' => $subscriber
            ];
        }

        // Step B: Existing subscriber
        $data       = $subscriber['data'] ?? [];
        $status     = $data['status'] ?? 'unknown';
        $groups     = array_column($data['groups'] ?? [], 'id');
        $in_group   = in_array($group_id, $groups, true);
        $is_active  = ($status === 'active');

        $current_company = $data['fields']['company'] ?? null;
        $desired_company = $uuid ?: ($current_company ?? '');

        error_log("[MailerLite] Existing subscriber | status={$status}, in_group=" . ($in_group ? 'yes' : 'no') . ", groups=" . implode(',', $groups));

        // Already synced
        if ($is_active && $in_group && (string)$current_company === (string)$desired_company) {
            error_log("[MailerLite] Already active, in group, and company matches. No action needed.");
            return [
                'success' => true,
                'step'    => 'noop',
                'status'  => 'already_synced'
            ];
        }

        // Reactivate if needed
        if (!$is_active) {
            error_log("[MailerLite] Inactive subscriber detected. Running reactivation sequence.");

            $u1 = self::update_subscriber($email, 'unsubscribed', [], $desired_company);
            error_log("[MailerLite] Reactivation step 1 (unsubscribed): " . print_r($u1, true));
            usleep(400000);

            $u2 = self::update_subscriber($email, 'active', [], $desired_company);
            error_log("[MailerLite] Reactivation step 2 (active): " . print_r($u2, true));
            usleep(400000);
        }

        // Final ensure active + group assignment
        error_log("[MailerLite] Ensuring subscriber is active and assigned to group {$group_id}");
        $final = self::update_subscriber($email, 'active', [$group_id], $desired_company);
        error_log("[MailerLite] Final group assignment result: " . print_r($final, true));

        // Optional verification fetch
        $check = self::get_subscriber($email);
        error_log("[MailerLite] Post-update check: " . print_r($check, true));

        $ok = !empty($final['success']);
        return [
            'success' => (bool)$ok,
            'step'    => 'final_update',
            'status'  => $ok ? 'synced' : 'final_update_failed',
            'details' => $final
        ];

    } catch (\Throwable $e) {
        error_log("[MailerLite] sync_user exception: " . $e->getMessage());
        return ['success' => false, 'step' => 'exception', 'message' => $e->getMessage()];
    }
}




    public static function get_subscriber($email)
    {
        $endpoint = 'subscribers/' . urlencode($email);
        $response = self::make_api_request('GET', $endpoint);

        error_log("📨 [MailerLite] Get subscriber response: " . print_r($response, true));

        // If we already added status_code in make_api_request, check here
        if (isset($response['status_code']) && $response['status_code'] === 404) {
            return [
                'success' => false,
                'status_code' => 404,
                'message' => 'Subscriber not found.'
            ];
        }

        // Still keep check for unsubscribed-and-blocked case
        if (
            isset($response['errors']['email'][0]) &&
            $response['errors']['email'][0] === 'This subscriber is unsubscribed and cannot be imported'
        ) {
            return [
                'success' => false,
                'status_code' => $response['status_code'] ?? 422,
                'message' => 'This subscriber is unsubscribed and cannot be imported',
                'errors' => $response['errors'],
                'subscriber' => $response['subscriber'] ?? null,
            ];
        }

        // If successful (status 200), just return full response
        return $response;
    }


    public static function create_subscriber($email, $name, $uuid, $group_id)
    {
        $endpoint = 'subscribers';

        $payload = [
            'email' => $email,
            'fields' => [
                'name' => $name,
                'company' => $uuid,
            ],
            'groups' => [$group_id],
        ];

        error_log("📦 [MailerLite] Creating new subscriber with payload:");
        error_log(print_r($payload, true));

        $response = self::make_api_request('POST', $endpoint, $payload);

        error_log("📬 [MailerLite] Create subscriber response: " . print_r($response, true));

        if (isset($response['success']) && $response['success'] === false) {
            // Subscriber está desinscrito permanentemente
            if (
                isset($response['errors']['email'][0]) &&
                $response['errors']['email'][0] === 'This subscriber is unsubscribed and cannot be imported'
            ) {
                return [
                    'success' => false,
                    'message' => $response['message'] ?? 'Cannot re-import unsubscribed subscriber.',
                    'errors' => $response['errors'],
                    'subscriber' => $response['subscriber']
                ];
            }

            return ['success' => false, 'message' => $response['message'] ?? 'Failed to create subscriber.'];
        }

        return ['success' => true, 'data' => $response['data'] ?? []];
    }


    public static function update_subscriber($email, $status, $groups = [], $company = '')
    {
        $endpoint = 'subscribers/' . urlencode($email);

        $data = [
            'status' => $status,
            'groups' => $groups,
        ];

        if (!empty($company)) {
            $data['fields'] = [
                'company' => $company,
            ];
        }

        error_log("🛠️ [MailerLite] Updating subscriber ($email) to status '$status' with groups:");
        error_log(print_r($groups, true));

        $response = self::make_api_request('PUT', $endpoint, $data);

        error_log("📬 [MailerLite] Update subscriber response: " . print_r($response, true));

        if (isset($response['data'])) {
            return ['success' => true, 'data' => $response['data']];
        }

        return [
            'success' => false,
            'message' => $response['message'] ?? 'Failed to update subscriber.',
            'errors' => $response['errors'] ?? [],
        ];
    }


    private static function make_api_request($method, $endpoint, $body = null)
    {
        $api_key = get_option('hai_mailerlite_api_key');
        $url = 'https://connect.mailerlite.com/api/' . $endpoint;

        $args = [
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ],
            'timeout' => 20,
            'method'  => $method,
        ];

        if ($body !== null) {
            $args['body'] = json_encode($body);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            error_log('[MailerLite] ⚠️ WP Error: ' . $response->get_error_message());
            return [
                'success' => false,
                'status_code' => 500,
                'message' => $response->get_error_message()
            ];
        }

        $status_code   = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        $parsed_body   = json_decode($response_body, true);

        // Always include the status code in the returned array
        if (is_array($parsed_body)) {
            $parsed_body['status_code'] = $status_code;
        }

        if ($status_code >= 200 && $status_code < 300) {
            return $parsed_body;
        }

        error_log("[MailerLite] ❌ Request failed. Code: $status_code");
        error_log("[MailerLite] ❌ Body: $response_body");

        return $parsed_body ?: [
            'success' => false,
            'status_code' => $status_code,
            'message' => 'Unknown error'
        ];
    }
}
