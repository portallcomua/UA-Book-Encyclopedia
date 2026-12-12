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
        $service = \UAPM\PayBox\UPB_Services::by_slug(self::SERVICE_SLUG);
        if (!$service && function_exists('\\UAPM\\PayBox\\upb_register_service')) {
            \UAPM\PayBox\upb_register_service(self::SERVICE_SLUG, 'UA Book Encyclopedia', array(
                'service_type'=>'license',
                'description'=>'PRO access for UA Book Encyclopedia: AI book research, generation and automatic publishing.',
                'enabled'=>0,
            ));
        }
    }

    public static function service() {
        if (!self::manager_available()) { return null; }
        return \UAPM\PayBox\UPB_Services::by_slug(self::SERVICE_SLUG);
    }

    public static function is_pro() {
        if (!self::manager_available()) { return false; }
        $service = self::service();
        if (!$service || empty($service['id']) || empty($service['enabled'])) { return false; }
        $user = wp_get_current_user();
        if ($user && is_email($user->user_email) && \UAPM\PayBox\UPB_Freemius::is_email_active((int)$service['id'],$user->user_email)) { return true; }
        $domain = wp_parse_url(home_url('/'),PHP_URL_HOST);
        return $domain ? (bool)\UAPM\PayBox\UPB_Freemius::is_domain_active((int)$service['id'],$domain) : false;
    }
}
