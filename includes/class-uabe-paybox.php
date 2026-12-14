<?php
if (!defined('ABSPATH')) { exit; }

/** UA Project Manager Pay Box bridge (local UAPM classes + remote Pay Box Hub REST). */
final class UABE_PayBox {
    const SERVICE_SLUG    = 'ua-book-encyclopedia';
    const DEFAULT_HUB_URL = 'https://uaserver.pp.ua';
    const CACHE_KEY       = 'uabe_paybox_pro_status_v2';
    const GRACE_KEY       = 'uabe_paybox_pro_grace_v2';

    private static $initialized = false;
    private static $runtime_status = null;

    public static function init() {
        if (self::$initialized) { return; }
        self::$initialized = true;
        self::register_service();
    }

    public static function hub_url() {
        $base = defined('UABE_PAYBOX_HUB') && UABE_PAYBOX_HUB
            ? (string) UABE_PAYBOX_HUB
            : self::DEFAULT_HUB_URL;
        $base = apply_filters('uabe_paybox_hub_url', $base);
        return untrailingslashit(esc_url_raw($base));
    }

    public static function manager_available() {
        return class_exists('UAPM\\PayBox\\UPB_Services') && class_exists('UAPM\\PayBox\\UPB_Freemius');
    }

    public static function clear_cache() {
        self::$runtime_status = null;
        delete_transient(self::CACHE_KEY);
        delete_option(self::GRACE_KEY);
    }

    public static function register_service() {
        if (!self::manager_available()) { return; }

        foreach ((array) \UAPM\PayBox\UPB_Services::all() as $candidate) {
            if (!is_array($candidate) || 'license' !== ($candidate['service_type'] ?? 'license')) {
                continue;
            }
            $slug = sanitize_title((string) ($candidate['slug'] ?? ''));
            $name = strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($candidate['name'] ?? ''))));
            if (self::SERVICE_SLUG === $slug || 'ua book encyclopedia' === $name) {
                return;
            }
        }

        \UAPM\PayBox\UPB_Services::register(self::SERVICE_SLUG, 'UA Book Encyclopedia', array(
            'service_type' => 'license',
            'description'  => 'PRO access for UA Book Encyclopedia: AI book research, generation and automatic publishing.',
            'enabled'      => 0,
        ));
    }

    private static function current_email() {
        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
        if ($user && !empty($user->user_email) && is_email($user->user_email)) {
            return strtolower(trim($user->user_email));
        }
        $admin_email = get_option('admin_email', '');
        if ($admin_email && is_email($admin_email)) {
            return strtolower(trim($admin_email));
        }
        return '';
    }

    private static function normalize_domain($host_or_url) {
        $raw = trim((string) $host_or_url);
        if ($raw === '') { return ''; }
        if (strpos($raw, '://') !== false) {
            $raw = (string) wp_parse_url($raw, PHP_URL_HOST);
        }
        $raw = strtolower(trim($raw));
        if (strpos($raw, 'www.') === 0) {
            $raw = substr($raw, 4);
        }
        return $raw;
    }

    private static function current_domain() {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        if (self::manager_available() && method_exists('UAPM\\PayBox\\UPB_Freemius', 'normalize_domain')) {
            return \UAPM\PayBox\UPB_Freemius::normalize_domain($host);
        }
        return self::normalize_domain($host);
    }

    /**
     * Resolve local Pay Box service when UA Project Manager is installed on the same site.
     */
    public static function service() {
        if (!self::manager_available()) { return null; }

        $email   = self::current_email();
        $domain  = self::current_domain();
        $matches = array();

        foreach ((array) \UAPM\PayBox\UPB_Services::all() as $candidate) {
            if (!is_array($candidate) || 'license' !== ($candidate['service_type'] ?? 'license') || empty($candidate['id'])) {
                continue;
            }
            $candidate_slug = sanitize_title((string) ($candidate['slug'] ?? ''));
            $candidate_name = strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($candidate['name'] ?? ''))));
            if (self::SERVICE_SLUG !== $candidate_slug && 'ua book encyclopedia' !== $candidate_name) {
                continue;
            }

            $id            = (int) $candidate['id'];
            $whitelisted   = \UAPM\PayBox\UPB_Freemius::is_whitelisted($id, $email, $domain);
            $email_active  = $email && \UAPM\PayBox\UPB_Freemius::is_email_active($id, $email);
            $domain_active = $domain && \UAPM\PayBox\UPB_Freemius::is_domain_active($id, $domain);

            $score = 0;
            if ($whitelisted) { $score += 10000; }
            if ($email_active) { $score += 1000; }
            if ($domain_active) { $score += 1000; }
            if (!empty($candidate['enabled'])) { $score += 100; }
            if (!empty($candidate['freemius_product_id']) && !empty($candidate['freemius_plan_id']) && !empty($candidate['freemius_secret_key'])) { $score += 10; }
            $matches[] = array('score' => $score, 'service' => $candidate);
        }

        if ($matches) {
            usort($matches, function ($a, $b) { return $b['score'] <=> $a['score']; });
            return $matches[0]['service'];
        }

        return \UAPM\PayBox\UPB_Services::by_slug(self::SERVICE_SLUG);
    }

    private static function local_status() {
        $service = self::service();
        if (!$service || empty($service['id'])) {
            return array('active' => false, 'source' => 'local', 'method' => 'none', 'environment' => '', 'error' => '');
        }
        $email      = self::current_email();
        $domain     = self::current_domain();
        $service_id = (int) $service['id'];

        if (\UAPM\PayBox\UPB_Freemius::is_whitelisted($service_id, $email, $domain)) {
            return array('active' => true, 'source' => 'local', 'method' => $domain ? 'domain' : 'email', 'environment' => 'whitelist', 'error' => '');
        }

        if ($email && \UAPM\PayBox\UPB_Freemius::is_email_active($service_id, $email)) {
            return array('active' => true, 'source' => 'local', 'method' => 'email', 'environment' => 'production', 'error' => '');
        }
        if ($domain && \UAPM\PayBox\UPB_Freemius::is_domain_active($service_id, $domain)) {
            return array('active' => true, 'source' => 'local', 'method' => 'domain', 'environment' => 'production', 'error' => '');
        }

        return array(
            'active'      => false,
            'source'      => 'local',
            'method'      => 'none',
            'environment' => empty($service['enabled']) ? 'disabled' : 'not_found',
            'error'       => '',
        );
    }

    public static function status($force = false) {
        if (self::manager_available()) {
            $local = self::local_status();
            if (!empty($local['active'])) {
                return $local;
            }
            // If running on a subsite/local test or hub exists elsewhere, still verify remote hub when configured differently.
            $hub_host  = self::normalize_domain(self::hub_url());
            $site_host = self::current_domain();
            if ($hub_host === '' || $hub_host === $site_host) {
                return $local;
            }
        }

        if (!$force && is_array(self::$runtime_status)) {
            return self::$runtime_status;
        }

        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['active'])) {
                self::$runtime_status = $cached;
                return $cached;
            }
        }

        $hub = self::hub_url();
        if ($hub === '') {
            return array('active' => false, 'source' => 'remote', 'method' => 'none', 'environment' => '', 'error' => 'Hub URL is empty');
        }

        $endpoint = $hub . '/wp-json/upb/v1/license/status';
        $payload  = array(
            'service' => self::SERVICE_SLUG,
            'domain'  => self::current_domain(),
            'email'   => self::current_email(),
        );

        $response = wp_remote_post($endpoint, array(
            'timeout'     => 12,
            'redirection' => 2,
            'headers'     => array(
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ),
            'body'        => wp_json_encode($payload),
        ));

        if (is_wp_error($response)) {
            return self::fallback_on_network_error($response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            return self::fallback_on_network_error('HTTP ' . $code);
        }

        $env          = strtolower(trim((string) ($data['environment'] ?? '')));
        $allowed_envs = array('', '0', 'production', 'live', 'whitelist', 'privat_konvert', 'manual', 'gift');
        $expires      = isset($data['expires']) ? (int) $data['expires'] : 0;
        $lifetime     = !empty($data['lifetime']) || $expires === 0;
        $not_expired  = $lifetime || $expires > time();
        $is_active    = !empty($data['valid'])
            && (($data['status'] ?? 'active') === 'active')
            && in_array($env, $allowed_envs, true)
            && $not_expired;

        $result = array(
            'active'      => (bool) $is_active,
            'source'      => 'remote',
            'hub'         => $hub,
            'domain'      => $payload['domain'],
            'email'       => $payload['email'],
            'method'      => sanitize_text_field((string) ($data['method'] ?? 'none')),
            'environment' => sanitize_text_field($env !== '' ? $env : 'production'),
            'status'      => sanitize_text_field((string) ($data['status'] ?? 'not_found')),
            'checked_at'  => time(),
            'error'       => '',
        );

        set_transient(self::CACHE_KEY, $result, $is_active ? 6 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS);
        if ($is_active) {
            update_option(self::GRACE_KEY, $result, false);
        } else {
            delete_option(self::GRACE_KEY);
        }
        self::$runtime_status = $result;
        return $result;
    }

    private static function fallback_on_network_error($err_msg) {
        $grace = get_option(self::GRACE_KEY, array());
        if (is_array($grace) && !empty($grace['active']) && !empty($grace['checked_at']) && (int) $grace['checked_at'] > time() - DAY_IN_SECONDS) {
            $grace['error'] = sanitize_text_field((string) $err_msg);
            set_transient(self::CACHE_KEY, $grace, 5 * MINUTE_IN_SECONDS);
            self::$runtime_status = $grace;
            return $grace;
        }
        $fail = array(
            'active'      => false,
            'source'      => 'remote',
            'hub'         => self::hub_url(),
            'domain'      => self::current_domain(),
            'email'       => self::current_email(),
            'method'      => 'error',
            'environment' => '',
            'status'      => 'error',
            'checked_at'  => time(),
            'error'       => sanitize_text_field((string) $err_msg),
        );
        set_transient(self::CACHE_KEY, $fail, 2 * MINUTE_IN_SECONDS);
        self::$runtime_status = $fail;
        return $fail;
    }

    public static function is_pro($force = false) {
        $st = self::status($force);
        return !empty($st['active']);
    }
}
