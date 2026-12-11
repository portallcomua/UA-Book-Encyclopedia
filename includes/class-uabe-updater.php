<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Updater {
    const REPO = 'portallcomua/UA-Book-Encyclopedia';
    const CACHE = 'uabe_github_release_v2';

    public static function init() {
        add_filter('update_plugins_github.com',array(__CLASS__,'update_uri'),10,4);
        add_filter('pre_set_site_transient_update_plugins',array(__CLASS__,'inject_update'));
        add_filter('plugins_api',array(__CLASS__,'plugin_info'),20,3);
        add_filter('upgrader_source_selection',array(__CLASS__,'fix_directory'),10,4);
    }

    private static function release() {
        $cached = get_site_transient(self::CACHE);
        if (false !== $cached) { return $cached; }
        $response = wp_remote_get('https://api.github.com/repos/'.self::REPO.'/releases/latest',array(
            'timeout'=>15,'headers'=>array('Accept'=>'application/vnd.github+json','User-Agent'=>'UA-Book-Encyclopedia-Updater')
        ));
        if (is_wp_error($response) || 200 !== (int)wp_remote_retrieve_response_code($response)) {
            set_site_transient(self::CACHE,array(),5*MINUTE_IN_SECONDS); return array();
        }
        $data = json_decode(wp_remote_retrieve_body($response),true);
        if (!is_array($data) || empty($data['tag_name'])) { $data = array(); }
        set_site_transient(self::CACHE,$data,15*MINUTE_IN_SECONDS);
        return $data;
    }

    private static function version($release) { return ltrim((string)($release['tag_name'] ?? ''),'vV '); }

    private static function package($release) {
        foreach ((array)($release['assets'] ?? array()) as $asset) {
            if (($asset['name'] ?? '') === 'ua-book-encyclopedia-pro.zip' && !empty($asset['browser_download_url'])) {
                return esc_url_raw($asset['browser_download_url']);
            }
        }
        return !empty($release['zipball_url']) ? esc_url_raw($release['zipball_url']) : '';
    }

    public static function update_uri($update,$plugin_data,$plugin_file,$locales=array()) {
        if ($plugin_file !== plugin_basename(UABE_FILE)) { return $update; }
        $uri = isset($plugin_data['UpdateURI']) ? (string)$plugin_data['UpdateURI'] : '';
        if (strtolower((string)wp_parse_url($uri,PHP_URL_HOST)) !== 'github.com' || strcasecmp(trim((string)wp_parse_url($uri,PHP_URL_PATH),'/'),self::REPO)!==0) { return $update; }
        $release = self::release(); $version = self::version($release); $package = self::package($release);
        if (!$version || !$package || !preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/',$version)) { return $update; }
        if (!version_compare($version,UABE_VERSION,'>')) { return false; }
        return (object)array('id'=>'https://github.com/'.self::REPO,'slug'=>'ua-book-encyclopedia','plugin'=>$plugin_file,'version'=>$version,'new_version'=>$version,'url'=>'https://github.com/'.self::REPO.'/releases/latest','package'=>$package,'requires'=>'6.0','requires_php'=>'7.4');
    }

    public static function inject_update($transient) {
        if (!is_object($transient)) { return $transient; }
        $release = self::release(); $version = self::version($release); $package = self::package($release);
        if (!$version || !$package || !version_compare($version,UABE_VERSION,'>')) { return $transient; }
        $plugin = plugin_basename(UABE_FILE);
        unset($transient->no_update[$plugin]);
        $transient->response[$plugin] = (object)array('slug'=>'ua-book-encyclopedia','plugin'=>$plugin,'new_version'=>$version,'url'=>'https://github.com/'.self::REPO,'package'=>$package,'requires'=>'6.0','requires_php'=>'7.4');
        return $transient;
    }

    public static function plugin_info($result,$action,$args) {
        if ($action!=='plugin_information' || empty($args->slug) || $args->slug!=='ua-book-encyclopedia') { return $result; }
        $r=self::release(); if (!$r) { return $result; }
        return (object)array('name'=>'UA Book Encyclopedia','slug'=>'ua-book-encyclopedia','version'=>self::version($r),'author'=>'<a href="https://uaserver.pp.ua/">UAServer</a>','homepage'=>'https://github.com/'.self::REPO,'download_link'=>self::package($r),'sections'=>array('description'=>'Книжкова енциклопедія BookMarket.','changelog'=>!empty($r['body'])?wp_kses_post($r['body']):''));
    }

    public static function fix_directory($source,$remote_source,$upgrader,$hook_extra) {
        if (empty($hook_extra['plugin']) || $hook_extra['plugin']!==plugin_basename(UABE_FILE)) { return $source; }
        $desired=trailingslashit($remote_source).dirname(plugin_basename(UABE_FILE));
        if (basename(untrailingslashit($source))===basename($desired)) { return $source; }
        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($source,$desired,true)) { return trailingslashit($desired); }
        return $source;
    }
}
