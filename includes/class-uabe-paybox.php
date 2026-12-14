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
        return class_exists('\\UAPM\\PayBox\\UPB_Services') && class_exists('\\UAPM\\PayBox\\UPB_Freemius');
    }

    public static function register_service() {
        if (!self::manager_available()) { return; }
        $service = \\UAPM\\PayBox\\UPB_Services::by_slug(self::SERVICE_SLUG);
        if (!$service && function_exists('\\UAPM\\PayBox\\upb_register_service')) {
            \\UAPM\\PayBox\\upb_register_service(self::SERVICE_SLUG, 'UA Book Encyclopedia', array(
                'service_type'=>'license',
                'description'=>'PRO access for UA Book Encyclopedia: AI book research, generation and automatic publishing.',
                'enabled'=>0,
            ));
        }
    }

    /**
     * Resolve the exact service record. If legacy duplicate records share the
     * same slug, prefer the enabled record that actually grants this site's
     * whitelist/license instead of the most configured duplicate.
     */
    public static function service() {
        if (!self::manager_available()) { return null; }

        $email = '';
        $user = wp_get_current_user();
        if ($user && !empty($user->user_email) && is_email($user->user_email)) {
            $email = strtolower($user->user_email);
        }
        $domain = \\UAPM\\PayBox\\UPB_Freemius::normalize_domain(wp_parse_url(home_url('/'), PHP_URL_HOST));
        $matches = array();

        foreach ((array) \\UAPM\\PayBox\\UPB_Services::all() as $candidate) {
            if (!is_array($candidate)
                || self::SERVICE_SLUG !== ($candidate['slug'] ?? '')
                || 'license' !== ($candidate['service_type'] ?? 'license')
                || empty($candidate['enabled'])
                || empty($candidate['id'])) {
                continue;
            }

            $id = (int) $candidate['id'];
            $score = 10;
            if (\\UAPM\\PayBox\\UPB_Freemius::is_whitelisted($id, $email, $domain)) { $score += 1000; }
            if ($email && \\UAPM\\PayBox\\UPB_Freemius::is_email_active($id, $email)) { $score += 100; }
            if ($domain && \\UAPM\\PayBox\\UPB_Freemius::is_domain_active($id, $domain)) { $score += 100; }
            if (!empty($candidate['freemius_product_id']) && !empty($candidate['freemius_plan_id']) && !empty($candidate['freemius_secret_key'])) { $score += 10; }
            $matches[] = array('score'=>$score, 'service'=>$candidate);
        }

        if ($matches) {
            usort($matches, function($a, $b) { return $b['score'] <=> $a['score']; });
            return $matches[0]['service'];
        }

        return \\UAPM\\PayBox\\UPB_Services::by_slug(self::SERVICE_SLUG);
    }

    public static function is_pro() {
        if (!self::manager_available()) { return false; }
        $service = self::service();
        if (!$service || empty($service['id']) || empty($service['enabled'])) { return false; }

        $user = wp_get_current_user();
        $email = ($user && !empty($user->user_email) && is_email($user->user_email)) ? $user->user_email : '';
        $domain = \\UAPM\\PayBox\\UPB_Freemius::normalize_domain(wp_parse_url(home_url('/'), PHP_URL_HOST));

        // Whitelist is an explicit PRO grant and must be checked before
        // regular license lookups, using both the current admin email and site domain.
        if (\\UAPM\\PayBox\\UPB_Freemius::is_whitelisted((int)$service['id'], $email, $domain)) {
            return true;
        }
        if ($email && \\UAPM\\PayBox\\UPB_Freemius::is_email_active((int)$service['id'], $email)) {
            return true;
        }
        return $domain ? (bool)\\UAPM\\PayBox\\UPB_Freemius::is_domain_active((int)$service['id'], $domain) : false;
    }
}
