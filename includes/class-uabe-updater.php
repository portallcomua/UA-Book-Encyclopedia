<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Updater {
    const REPO  = 'portallcomua/UA-Book-Encyclopedia';
    const CACHE = 'uabe_github_release_v3';

    private static $initialized = false;

    public static function init() {
        if (self::$initialized) { return; }
        self::$initialized = true;
        add_filter('update_plugins_github.com', array(__CLASS__, 'update_uri'), 10, 4);
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'inject_update'));
        add_filter('plugins_api', array(__CLASS__, 'plugin_info'), 20, 3);
        add_filter('upgrader_source_selection', array(__CLASS__, 'fix_directory'), 10, 4);
        add_filter('http_request_args', array(__CLASS__, 'github_http_args'), 10, 2);
        add_action('upgrader_process_complete', array(__CLASS__, 'on_upgrade_complete'), 10, 2);
        add_action('delete_site_transient_update_plugins', array(__CLASS__, 'clear_cache'));
    }

    public static function clear_cache() {
        delete_site_transient(self::CACHE);
    }

    public static function on_upgrade_complete($upgrader, $options) {
        if (!empty($options['type']) && $options['type'] === 'plugin') {
            self::clear_cache();
        }
    }

    public static function github_http_args($args, $url) {
        $host = strtolower((string)wp_parse_url($url, PHP_URL_HOST));
        if (in_array($host, array('github.com', 'api.github.com', 'objects.githubusercontent.com', 'codeload.github.com'), true)) {
            if (empty($args['headers']) || !is_array($args['headers'])) { $args['headers'] = array(); }
            if (empty($args['headers']['User-Agent'])) {
                $args['headers']['User-Agent'] = 'UA-Book-Encyclopedia/' . UABE_VERSION . ' (+https://github.com/' . self::REPO . ')';
            }
            if ($host === 'api.github.com' && strpos((string)$url, '/zipball/') !== false && empty($args['headers']['Accept'])) {
                $args['headers']['Accept'] = 'application/vnd.github+json';
            }
            $args['timeout'] = max(60, (int)($args['timeout'] ?? 30));
        }
        return $args;
    }

    private static function fetch_release($endpoint) {
        $response = wp_remote_get($endpoint, array(
            'timeout' => 20,
            'headers' => array(
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'UA-Book-Encyclopedia-Updater/' . UABE_VERSION,
            ),
        ));
        if (is_wp_error($response) || 200 !== (int)wp_remote_retrieve_response_code($response)) {
            return null;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        return is_array($data) ? $data : null;
    }

    private static function release() {
        $force = is_admin() && !empty($_GET['force-check']);
        if (!$force) {
            $cached = get_site_transient(self::CACHE);
            if (false !== $cached) { return $cached; }
        }
        $data = self::fetch_release('https://api.github.com/repos/' . self::REPO . '/releases/latest');
        if (!$data || empty($data['tag_name']) || !self::package($data)) {
            $list = self::fetch_release('https://api.github.com/repos/' . self::REPO . '/releases?per_page=5');
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (is_array($item) && empty($item['draft']) && !empty($item['tag_name']) && self::package($item)) {
                        $data = $item;
                        break;
                    }
                }
            }
        }
        if (!is_array($data) || empty($data['tag_name'])) {
            set_site_transient(self::CACHE, array(), 3 * MINUTE_IN_SECONDS);
            return array();
        }
        set_site_transient(self::CACHE, $data, 15 * MINUTE_IN_SECONDS);
        return $data;
    }

    private static function version($release) {
        return ltrim((string)($release['tag_name'] ?? ''), 'vV ');
    }

    private static function package($release) {
        foreach ((array)($release['assets'] ?? array()) as $asset) {
            if (($asset['name'] ?? '') === 'ua-book-encyclopedia-pro.zip' && !empty($asset['browser_download_url'])) {
                return esc_url_raw($asset['browser_download_url']);
            }
        }
        return !empty($release['zipball_url']) ? esc_url_raw($release['zipball_url']) : '';
    }

    private static function build_payload($release, $plugin_file) {
        $version = self::version($release);
        $package = self::package($release);
        if (!$version || !$package || !preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version)) {
            return null;
        }
        return (object)array(
            'id'           => 'https://github.com/' . self::REPO,
            'slug'         => 'ua-book-encyclopedia',
            'plugin'       => $plugin_file,
            'version'      => $version,
            'new_version'  => $version,
            'url'          => !empty($release['html_url']) ? esc_url_raw($release['html_url']) : 'https://github.com/' . self::REPO . '/releases/latest',
            'package'      => $package,
            'tested'       => '6.9',
            'requires'     => '6.0',
            'requires_php' => '7.4',
        );
    }

    public static function update_uri($update, $plugin_data, $plugin_file, $locales = array()) {
        if ($plugin_file !== plugin_basename(UABE_FILE)) { return $update; }
        $uri = isset($plugin_data['UpdateURI']) ? (string)$plugin_data['UpdateURI'] : '';
        if (strtolower((string)wp_parse_url($uri, PHP_URL_HOST)) !== 'github.com' || strcasecmp(trim((string)wp_parse_url($uri, PHP_URL_PATH), '/'), self::REPO) !== 0) {
            return $update;
        }
        $release = self::release();
        $payload = self::build_payload($release, $plugin_file);
        if (!$payload) { return $update; }
        if (!version_compare($payload->version, UABE_VERSION, '>')) { return false; }
        return $payload;
    }

    public static function inject_update($transient) {
        if (!is_object($transient)) { return $transient; }
        $plugin = plugin_basename(UABE_FILE);
        $release = self::release();
        $payload = self::build_payload($release, $plugin);
        if (!$payload) { return $transient; }
        if (!version_compare($payload->version, UABE_VERSION, '>')) {
            unset($transient->response[$plugin]);
            $transient->no_update[$plugin] = $payload;
            return $transient;
        }
        unset($transient->no_update[$plugin]);
        $transient->response[$plugin] = $payload;
        return $transient;
    }

    public static function plugin_info($result, $action, $args) {
        if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'ua-book-encyclopedia') { return $result; }
        $r = self::release();
        if (!$r) { return $result; }
        return (object)array(
            'name'          => 'UA Book Encyclopedia',
            'slug'          => 'ua-book-encyclopedia',
            'version'       => self::version($r),
            'author'        => '<a href="https://uaserver.pp.ua/">UAServer</a>',
            'homepage'      => 'https://github.com/' . self::REPO,
            'requires'      => '6.0',
            'tested'        => '6.9',
            'requires_php'  => '7.4',
            'download_link' => self::package($r),
            'sections'      => array(
                'description' => __('Книжкова енциклопедія BookMarket для WordPress та HivePress.', 'ua-book-encyclopedia'),
                'changelog'   => !empty($r['body']) ? wp_kses_post(nl2br(esc_html($r['body']))) : '',
            ),
        );
    }

    public static function fix_directory($source, $remote_source, $upgrader, $hook_extra) {
        $plugin = plugin_basename(UABE_FILE);
        $is_ours = (!empty($hook_extra['plugin']) && $hook_extra['plugin'] === $plugin);
        if (!$is_ours && !empty($hook_extra['type']) && $hook_extra['type'] === 'plugin') {
            $is_ours = file_exists(trailingslashit($source) . 'ua-book-encyclopedia.php');
        }
        if (!$is_ours) { return $source; }

        $folder = dirname($plugin);
        if ($folder === '.' || $folder === '' || $folder === '/') { return $source; }
        $desired = trailingslashit($remote_source) . $folder;
        if (basename(untrailingslashit($source)) === basename($desired)) { return $source; }

        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($source, $desired, true)) {
            return trailingslashit($desired);
        }
        return $source;
    }
}
