<?php
if (!defined('ABSPATH')) { exit; }

/** UA Project Manager Pay Box bridge. No Freemius SDK or private keys are bundled. */
final class UABE_PayBox {
    const SERVICE_SLUG = 'ua-book-encyclopedia';
    private static $initialized = false;

    public static function init() {
        if (self::$initialized) { return; }
        self::$initialized = true;
        self::register_service();
    }

    public static function manager_available() {
        return class_exists('UAPM\\PayBox\\UPB_Services') && class_exists('UAPM\\PayBox\\UPB_Freemius');
    }

    public static function register_service() {
        if (!self::manager_available()) { return; }

        // UAPM may have created this service from its project card using the
        // project's own slug. Reuse that record by its exact product name
        // instead of creating a second, empty/disabled service.
        foreach ((array) \UAPM\PayBox\UPB_Services::all() as $candidate) {
            if (!is_array($candidate) || 'license' !== ($candidate['service_type'] ?? 'license')) {
                continue;
            }
            $slug = sanitize_title((string) ($candidate['slug'] ?? ''));
            $name = strtolower(trim(preg_replace('/\\s+/u', ' ', (string) ($candidate['name'] ?? ''))));
            if (self::SERVICE_SLUG === $slug || 'ua book encyclopedia' === $name) {
                return;
            }
        }

        \UAPM\PayBox\UPB_Services::register(self::SERVICE_SLUG, 'UA Book Encyclopedia', array(
            'service_type' => 'license',
            'description' => 'PRO access for UA Book Encyclopedia: AI book research, generation and automatic publishing.',
            'enabled' => 0,
        ));
    }

    /**
     * Resolve the Pay Box service that actually grants this site's access.
     * A whitelist entry must remain effective even when the sales service is
     * disabled, and duplicate service records must not hide the matching row.
     */
    public static function service() {
        if (!self::manager_available()) { return null; }

        $user = wp_get_current_user();
        $email = ($user && !empty($user->user_email) && is_email($user->user_email))
            ? strtolower($user->user_email) : '';
        $domain = \UAPM\PayBox\UPB_Freemius::normalize_domain(wp_parse_url(home_url('/'), PHP_URL_HOST));
        $matches = array();

        foreach ((array) \UAPM\PayBox\UPB_Services::all() as $candidate) {
            if (!is_array($candidate)) { continue; }
            $candidate_slug = sanitize_title((string) ($candidate['slug'] ?? ''));
            $candidate_name = strtolower(trim(preg_replace('/\\s+/u', ' ', (string) ($candidate['name'] ?? ''))));
            $is_target_service = self::SERVICE_SLUG === $candidate_slug
                || 'ua book encyclopedia' === $candidate_name;

            if (!is_array($candidate)
                || !$is_target_service
                || 'license' !== ($candidate['service_type'] ?? 'license')
                || empty($candidate['id'])) {
                continue;
            }

            $id = (int) $candidate['id'];
            $whitelisted = \UAPM\PayBox\UPB_Freemius::is_whitelisted($id, $email, $domain);
            $email_active = $email && \UAPM\PayBox\UPB_Freemius::is_email_active($id, $email);
            $domain_active = $domain && \UAPM\PayBox\UPB_Freemius::is_domain_active($id, $domain);

            // Whitelist match has priority over enabled state and duplicate rows.
            $score = 0;
            if ($whitelisted) { $score += 10000; }
            if ($email_active) { $score += 1000; }
            if ($domain_active) { $score += 1000; }
            if (!empty($candidate['enabled'])) { $score += 100; }
            if (!empty($candidate['freemius_product_id']) && !empty($candidate['freemius_plan_id']) && !empty($candidate['freemius_secret_key'])) { $score += 10; }
            $matches[] = array('score' => $score, 'service' => $candidate);
        }

        if ($matches) {
            usort($matches, function($a, $b) { return $b['score'] <=> $a['score']; });
            return $matches[0]['service'];
        }

        return \UAPM\PayBox\UPB_Services::by_slug(self::SERVICE_SLUG);
    }

    public static function is_pro() {
        if (!self::manager_available()) { return false; }
        $service = self::service();
        if (!$service || empty($service['id'])) { return false; }

        $user = wp_get_current_user();
        $email = ($user && !empty($user->user_email) && is_email($user->user_email))
            ? $user->user_email : '';
        $domain = \UAPM\PayBox\UPB_Freemius::normalize_domain(wp_parse_url(home_url('/'), PHP_URL_HOST));
        $service_id = (int) $service['id'];

        // Explicit whitelist is a grant, not a paid transaction: it works even
        // if checkout/sales for this service are currently disabled.
        if (\UAPM\PayBox\UPB_Freemius::is_whitelisted($service_id, $email, $domain)) {
            return true;
        }

        // Paid licenses still require the service to be enabled.
        if (empty($service['enabled'])) { return false; }
        if ($email && \UAPM\PayBox\UPB_Freemius::is_email_active($service_id, $email)) {
            return true;
        }
        return $domain
            ? (bool) \UAPM\PayBox\UPB_Freemius::is_domain_active($service_id, $domain)
            : false;
    }
}
