<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Core {
    const CPT    = 'ua_book_record';
    const OPTION = 'uabe_settings';
    const CRON   = 'uabe_sync_bookmarket';
    const BATCH  = 'uabe_generate_batch_event';
    const LOCK   = 'uabe_batch_lock_option';
    const TAX_AUTHOR    = 'uabe_author';
    const TAX_THEME     = 'uabe_theme';
    const TAX_CHARACTER = 'uabe_character';
    const SECTIONS = array('about','synopsis','background','plot','characters','events','ending');

    private static $syncing = false;
    private static $pending_listing_sync = array();
    private static $shutdown_registered = false;

    public static function init() {
        load_plugin_textdomain('ua-book-encyclopedia', false, dirname(plugin_basename(UABE_FILE)) . '/languages');
        add_action('init', array(__CLASS__, 'register_types'));
        add_action('init', array(__CLASS__, 'maybe_flush_rewrites'), 99);
        add_action('init', array(__CLASS__, 'maybe_schedule'));
        add_action('template_redirect', array(__CLASS__, 'legacy_book_redirect'), 1);
        add_action('template_redirect', array(__CLASS__, 'guard_incomplete_book'), 2);
        add_action(self::CRON, array(__CLASS__, 'sync_bookmarket'));
        add_action(self::BATCH, array(__CLASS__, 'generate_batch'));
        add_action('uabe_generate_book_event', array(__CLASS__, 'generate_book'));

        add_action('transition_post_status', array(__CLASS__, 'on_listing_status'), 20, 3);
        add_action('save_post', array(__CLASS__, 'on_listing_save'), 99, 2);
        add_action('updated_post_meta', array(__CLASS__, 'on_listing_meta'), 20, 4);
        add_action('added_post_meta', array(__CLASS__, 'on_listing_meta'), 20, 4);
        add_action('deleted_post_meta', array(__CLASS__, 'on_listing_meta'), 20, 4);
        add_action('wp_trash_post', array(__CLASS__, 'on_listing_delete'), 20);
        add_action('before_delete_post', array(__CLASS__, 'on_listing_delete'), 20);

        add_filter('uacpg_query_args', array(__CLASS__, 'grid_query_compat'), 10, 3);

        UABE_Render::init();
        if (is_admin()) { UABE_Admin::init(); }
        if (UABE_EDITION !== 'wporg' && class_exists('UABE_PayBox')) { UABE_PayBox::init(); }
        if (UABE_EDITION !== 'wporg' && class_exists('UABE_Updater')) { UABE_Updater::init(); }
    }

    /* ---------------- Налаштування ---------------- */

    public static function defaults() {
        return array(
            'bookmarket_url'    => 'https://bookmarket.pp.ua/',
            'films_url'         => 'https://bookmarket.pp.ua/films/',
            'listing_post_type' => 'hp_listing',
            'author_meta_key'   => '',
            'clean_titles'      => 1,
            'auto_sync'         => 1,
            'auto_generate'     => 1,
            'batch_size'        => 2,
            'auto_link_titles'  => 1,
            'grid_preset_id'    => 0,
            'catalog_page_id'   => 0,
            'phrases_page_id'   => 0,
            'last_sync'         => 0,
            'last_error'        => '',
            'free_ai_enabled'   => 0,
            'free_ai_endpoint'  => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
            'free_ai_api_key'   => '',
            'free_ai_model'     => 'gemini-2.5-flash',
            'ai_enabled'        => 0,
            'ai_provider'       => 'openai',
            'ai_endpoint'       => '',
            'ai_model'          => 'gpt-4.1-mini',
            'ai_api_key'        => '',
            'ai_temperature'    => 0.4,
            'ai_max_tokens'     => 7000,
            'ai_timeout'        => 120,
        );
    }

    public static function settings() {
        $stored = get_option(self::OPTION, array());
        $stored = is_array($stored) ? $stored : array();
        if (($stored['free_ai_endpoint'] ?? '') === 'https://text.pollinations.ai/openai') {
            $stored['free_ai_enabled'] = 0;
            $stored['free_ai_endpoint'] = '';
            update_option(self::OPTION, $stored, false);
        }
        $s = wp_parse_args($stored, self::defaults());
        if ($s['ai_endpoint'] === 'https://api.openai.com/v1/chat/completions' && $s['ai_provider'] === 'openai') { $s['ai_endpoint'] = ''; }
        return $s;
    }

    public static function update_settings($changes) {
        $cur = get_option(self::OPTION, array());
        update_option(self::OPTION, array_merge(is_array($cur) ? $cur : array(), $changes), false);
    }

    /* ---------------- Типи записів і таксономії ---------------- */

    public static function register_types() {
        register_post_type(self::CPT, array(
            'labels' => array(
                'name'          => __('Книжкова енциклопедія', 'ua-book-encyclopedia'),
                'singular_name' => __('Книга', 'ua-book-encyclopedia'),
                'menu_name'     => __('Енциклопедія книг', 'ua-book-encyclopedia'),
                'add_new_item'  => __('Додати книгу', 'ua-book-encyclopedia'),
                'edit_item'     => __('Редагувати книгу', 'ua-book-encyclopedia'),
                'all_items'     => __('Усі книги', 'ua-book-encyclopedia'),
                'search_items'  => __('Шукати книги', 'ua-book-encyclopedia'),
            ),
            'public'=>true,'show_in_rest'=>true,'has_archive'=>false,
            'rewrite'=>array('slug'=>'book','with_front'=>false),
            'menu_icon'=>'dashicons-book-alt',
            'supports'=>array('title','editor','excerpt','thumbnail','revisions'),
            'show_in_nav_menus'=>true,
        ));
        $tax = array(
            self::TAX_AUTHOR    => array(__('Автори', 'ua-book-encyclopedia'), __('Автор', 'ua-book-encyclopedia'), 'book-author'),
            self::TAX_THEME     => array(__('Теми й жанри', 'ua-book-encyclopedia'), __('Тема', 'ua-book-encyclopedia'), 'book-theme'),
            self::TAX_CHARACTER => array(__('Персонажі', 'ua-book-encyclopedia'), __('Персонаж', 'ua-book-encyclopedia'), 'book-character'),
        );
        foreach ($tax as $slug => $t) {
            register_taxonomy($slug, self::CPT, array(
                'labels'=>array('name'=>$t[0],'singular_name'=>$t[1],'search_items'=>__('Шукати', 'ua-book-encyclopedia'),'add_new_item'=>__('Додати', 'ua-book-encyclopedia'),'edit_item'=>__('Редагувати', 'ua-book-encyclopedia')),
                'public'=>true,'show_in_rest'=>true,'show_admin_column'=>($slug !== self::TAX_CHARACTER),
                'hierarchical'=>false,'rewrite'=>array('slug'=>$t[2],'with_front'=>false),
            ));
        }
    }

    public static function maybe_flush_rewrites() {
        if (get_option('uabe_book_rewrite_version') !== '3') {
            flush_rewrite_rules(false);
            update_option('uabe_book_rewrite_version', '3', false);
        }
    }

    public static function legacy_book_redirect() {
        if (is_admin() || is_preview() || (defined('REST_REQUEST') && REST_REQUEST)) { return; }
        $path = trim((string)wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
        if (!preg_match('#^encyclopedia/([^/]+)/?$#', $path, $m) || $m[1] === 'page') { return; }
        $book = get_page_by_path(sanitize_title($m[1]), OBJECT, self::CPT);
        if ($book && $book->post_status === 'publish' && self::is_book_complete($book->ID)) {
            wp_safe_redirect(get_permalink($book), 301);
            exit;
        }
    }

    public static function guard_incomplete_book() {
        if (is_admin() || is_preview() || (defined('REST_REQUEST') && REST_REQUEST) || !is_singular(self::CPT)) { return; }
        $id = get_queried_object_id();
        if (!$id || current_user_can('edit_post', $id)) { return; }
        if (!self::is_book_complete($id)) {
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();
        }
    }

    public static function activate() {
        self::register_types();
        self::create_pages();
        if (!wp_next_scheduled(self::CRON)) { wp_schedule_event(time() + 120, 'twicedaily', self::CRON); }
        update_option('uabe_book_rewrite_version', '0', false);
        flush_rewrite_rules();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::CRON);
        wp_clear_scheduled_hook(self::BATCH);
        flush_rewrite_rules();
    }

    public static function maybe_schedule() {
        $s = self::settings();
        if (!empty($s['auto_sync']) && !wp_next_scheduled(self::CRON)) { wp_schedule_event(time() + 600, 'twicedaily', self::CRON); }
        elseif (empty($s['auto_sync']) && wp_next_scheduled(self::CRON)) { wp_clear_scheduled_hook(self::CRON); }

        if (get_option('uabe_150_migration_done') !== '1') {
            self::create_pages();
            self::merge_duplicate_books();
            self::audit_existing_books();
            if (!empty($s['auto_generate'])) {
                self::queue_incomplete_books();
                self::schedule_batch(15);
                if (!defined('DOING_CRON') || !DOING_CRON) { spawn_cron(); }
            }
            update_option('uabe_150_migration_done', '1', false);
        }

        if (get_option('uabe_151_phrases_migration_done') !== '1') {
            if (!empty($s['auto_generate'])) {
                self::queue_books_without_phrases();
                self::queue_incomplete_books();
                if (self::queued_count()) {
                    self::schedule_batch(15);
                    if (!defined('DOING_CRON') || !DOING_CRON) { spawn_cron(); }
                }
            }
            update_option('uabe_151_phrases_migration_done', '1', false);
        }

        if (get_option('uabe_160_migration_done') !== '1') {
            if (class_exists('UABE_PayBox')) {
                UABE_PayBox::clear_cache();
            }
            self::create_pages();
            self::merge_duplicate_books();
            self::audit_existing_books();
            if (!empty($s['auto_generate'])) {
                self::queue_incomplete_books();
                self::queue_books_without_phrases();
                if (self::queued_count()) {
                    self::schedule_batch(10);
                    if (!defined('DOING_CRON') || !DOING_CRON) { spawn_cron(); }
                }
            }
            update_option('uabe_160_migration_done', '1', false);
        }

        self::recover_generation_queue();
    }

    public static function ensure_pages() {
        self::create_pages();
    }

    private static function create_pages() {
        $s = self::settings(); $ch = array();
        $catalog = absint($s['catalog_page_id']) ? get_post(absint($s['catalog_page_id'])) : null;
        if (!$catalog || $catalog->post_type !== 'page' || $catalog->post_status === 'trash') {
            $catalog = get_page_by_path('encyclopedia', OBJECT, 'page');
            if ($catalog && $catalog->post_status === 'trash') {
                wp_untrash_post($catalog->ID);
                $catalog = get_post($catalog->ID);
            }
            if (!$catalog || $catalog->post_status === 'trash') {
                $id = wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Книжкова енциклопедія','post_name'=>'encyclopedia','post_content'=>'[ua_book_catalog]'));
                $catalog = !is_wp_error($id) ? get_post($id) : null;
            }
        }
        if ($catalog && $catalog->post_type === 'page') {
            $upd = array('ID'=>$catalog->ID);
            $dirty = false;
            if ($catalog->post_status !== 'publish') { $upd['post_status'] = 'publish'; $dirty = true; }
            if (!has_shortcode($catalog->post_content, 'ua_book_catalog')) {
                $upd['post_content'] = trim($catalog->post_content) . "\n\n[ua_book_catalog]";
                $dirty = true;
            }
            if ($dirty) { wp_update_post($upd); }
            $ch['catalog_page_id'] = (int)$catalog->ID;
        }

        $phrases = absint($s['phrases_page_id']) ? get_post(absint($s['phrases_page_id'])) : null;
        if (!$phrases || $phrases->post_type !== 'page' || $phrases->post_status === 'trash') {
            $phrases = get_page_by_path('winged-phrases', OBJECT, 'page');
            if ($phrases && $phrases->post_status === 'trash') {
                wp_untrash_post($phrases->ID);
                $phrases = get_post($phrases->ID);
            }
            if (!$phrases || $phrases->post_status === 'trash') {
                $id = wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Крилаті фрази з книг','post_name'=>'winged-phrases','post_content'=>'[ua_winged_phrases]'));
                $phrases = !is_wp_error($id) ? get_post($id) : null;
            }
        }
        if ($phrases && $phrases->post_type === 'page') {
            $upd = array('ID'=>$phrases->ID);
            $dirty = false;
            if ($phrases->post_status !== 'publish') { $upd['post_status'] = 'publish'; $dirty = true; }
            if (!has_shortcode($phrases->post_content, 'ua_winged_phrases')) {
                $upd['post_content'] = trim($phrases->post_content) . "\n\n[ua_winged_phrases]";
                $dirty = true;
            }
            if ($dirty) { wp_update_post($upd); }
            $ch['phrases_page_id'] = (int)$phrases->ID;
        }
        if ($ch) { self::update_settings($ch); }
    }

    /* ---------------- Нормалізація та очищення назв ---------------- */

    public static function normalize($str) {
        $str = function_exists('mb_strtolower') ? mb_strtolower(trim((string)$str), 'UTF-8') : strtolower(trim((string)$str));
        $str = str_replace(array('’','\'','ʼ','`'), '', $str);
        $str = remove_accents($str);
        $str = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $str);
        return trim(preg_replace('/\s+/u', ' ', $str));
    }

    /** «Продам книгу "Кобзар" Т. Шевченко, б/у» → ['Кобзар', 'Т. Шевченко'] */
    public static function clean_listing_title($title, $author = '') {
        $orig = trim(html_entity_decode(wp_strip_all_tags((string)$title), ENT_QUOTES, 'UTF-8'));
        $t = trim(preg_replace('/\s+/u', ' ', $orig));
        $s = self::settings();
        if (empty($s['clean_titles'])) { return array($t, trim((string)$author)); }

        if (preg_match('/[«"“„]([^»"”]{2,150})[»"”]/u', $t, $m)) {
            $rest = trim(str_replace($m[0], ' ', $t));
            $t = trim($m[1]);
            if ($author === '') {
                $rest = preg_replace('/^((продам|продаю|продається|продаж|книга|книжка|книгу|нова|б\/у|бу)\b[\s,.:–—-]*)+/iu', '', $rest);
                $rest = self::utrim(preg_replace('/[,;(].*$/u', '', $rest));
                if (self::looks_like_name($rest)) { $author = $rest; }
            }
        } else {
            $t = preg_replace('/^((продам|продаю|продається|продаж|віддам|обміняю|нова|книга|книжка|книгу|книги)\b[\s,.:–—-]*)+/iu', '', $t);
            if ($author === '' && preg_match('/^(.{2,120}?)\s+[—–-]\s+(.{3,60})$/u', $t, $m)) {
                if (self::looks_like_name($m[2])) { $t = $m[1]; $author = $m[2]; }
                elseif (self::looks_like_name($m[1])) { $t = $m[2]; $author = $m[1]; }
            }
        }
        $t = preg_replace('/\s*[(\[][^)\]]*(стан|б\/у|бу|нов|тверд|м.як|обкладинк|палітурк|видання|\d{4})[^)\]]*[)\]]\s*/iu', ' ', $t);
        $t = preg_replace('/[,;]\s*(б\/у|бу|нова|в ідеальному стані|відмінний стан|гарний стан|тверда обкладинка|м.яка обкладинка).*$/iu', '', $t);
        if ($author !== '' && mb_strlen($t) > mb_strlen($author) + 2) { $t = trim(str_ireplace($author, '', $t)); }
        $t = self::utrim($t);
        if ($t === '') { $t = $orig; }
        return apply_filters('uabe_clean_listing_title', array($t, trim((string)$author)), $title);
    }

    public static function utrim($s) {
        return (string)preg_replace('/^[\s\-–—.,:;"\'«»“”„]+|[\s\-–—.,:;"\'«»“”„]+$/u', '', (string)$s);
    }

    private static function looks_like_name($str) {
        $str = trim((string)$str);
        if ($str === '' || mb_strlen($str) > 60) { return false; }
        $words = preg_split('/\s+/u', $str);
        if (count($words) > 4) { return false; }
        foreach ($words as $w) { if (!preg_match('/^\p{Lu}[\p{L}\'’ʼ.-]*$/u', $w)) { return false; } }
        return true;
    }

    /* ---------------- Синхронізація оголошень HivePress ---------------- */

    private static function schedule_listing_shutdown($listing_id) {
        $listing_id = absint($listing_id);
        if (!$listing_id) { return; }
        self::$pending_listing_sync[$listing_id] = $listing_id;
        if (!self::$shutdown_registered) {
            self::$shutdown_registered = true;
            add_action('shutdown', array(__CLASS__, 'flush_pending_listing_sync'));
        }
    }

    public static function flush_pending_listing_sync() {
        if (!self::$pending_listing_sync) { return; }
        $ids = array_values(self::$pending_listing_sync);
        self::$pending_listing_sync = array();
        $s = self::settings();
        foreach ($ids as $id) {
            self::sync_listing($id, $s);
        }
    }

    public static function on_listing_status($new, $old, $post) {
        if (self::$syncing || !$post) { return; }
        $s = self::settings();
        if ($post->post_type !== sanitize_key($s['listing_post_type'])) { return; }
        if ($new === 'publish') {
            self::schedule_listing_shutdown($post->ID);
        } elseif ($old === 'publish' && $new !== 'publish') {
            self::detach_listing($post->ID);
        }
    }

    public static function on_listing_save($post_id, $post) {
        if (self::$syncing || !$post || wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) { return; }
        $s = self::settings();
        if ($post->post_type !== sanitize_key($s['listing_post_type'])) { return; }
        if ($post->post_status === 'publish') {
            self::schedule_listing_shutdown($post_id);
        } else {
            self::detach_listing($post_id);
        }
    }

    public static function on_listing_meta($meta_id, $post_id, $meta_key, $meta_value) {
        if (self::$syncing) { return; }
        if (in_array($meta_key, array('_uabe_book_id', '_uabe_book_manual', '_edit_lock', '_edit_last'), true)) { return; }
        $s = self::settings();
        if (get_post_type($post_id) !== sanitize_key($s['listing_post_type'])) { return; }
        $relevant = ($meta_key === '_thumbnail_id' || $meta_key === 'hp_images' || $meta_key === 'hp_price' || $meta_key === '_price' || $meta_key === 'price' || $meta_key === '_regular_price' || $meta_key === sanitize_key($s['author_meta_key']) || preg_match('/(^|_)(author|writer|avtor|автор)/iu', (string)$meta_key));
        if ($relevant && get_post_status($post_id) === 'publish') {
            self::schedule_listing_shutdown($post_id);
        }
    }

    public static function on_listing_delete($post_id) {
        if (self::$syncing) { return; }
        $s = self::settings();
        if (get_post_type($post_id) !== sanitize_key($s['listing_post_type'])) { return; }
        self::detach_listing($post_id);
    }

    public static function detach_listing($listing_id, $book_id = 0) {
        $listing_id = absint($listing_id);
        if (!$listing_id) { return; }
        $target_book = $book_id ? absint($book_id) : absint(get_post_meta($listing_id, '_uabe_book_id', true));
        if ($target_book && get_post_type($target_book) === self::CPT) {
            $ids = get_post_meta($target_book, '_uabe_listing_ids', true);
            if (is_array($ids)) {
                $filtered = array_values(array_diff(array_map('intval', $ids), array($listing_id)));
                update_post_meta($target_book, '_uabe_listing_ids', $filtered);
            }
            if (absint(get_post_meta($target_book, '_uabe_cover_listing_id', true)) === $listing_id) {
                delete_post_meta($target_book, '_uabe_cover_listing_id');
                delete_post_meta($target_book, '_uabe_cover_listing_date');
                self::refresh_book_cover($target_book);
            }
        }
        if (!$book_id) {
            delete_post_meta($listing_id, '_uabe_book_id');
        }
    }

    private static function listing_cover_id($listing_id) {
        $thumb = get_post_thumbnail_id($listing_id);
        if ($thumb) { return (int)$thumb; }
        $hp_images = get_post_meta($listing_id, 'hp_images', true);
        if (is_array($hp_images)) {
            foreach ($hp_images as $img_id) {
                if (absint($img_id)) { return absint($img_id); }
            }
        } elseif (is_numeric($hp_images) && absint($hp_images)) {
            return absint($hp_images);
        }
        $att = get_posts(array('post_type'=>'attachment','post_mime_type'=>'image','post_parent'=>$listing_id,'numberposts'=>1,'orderby'=>'menu_order ID','order'=>'ASC','fields'=>'ids'));
        return $att ? (int)$att[0] : 0;
    }

    private static function refresh_book_cover($book_id) {
        if (get_post_meta($book_id, '_uabe_cover_manual', true)) { return; }
        $ids = get_post_meta($book_id, '_uabe_listing_ids', true);
        $best_thumb = 0; $best_date = ''; $best_lid = 0;
        foreach (is_array($ids) ? array_map('absint', $ids) : array() as $lid) {
            if (get_post_status($lid) !== 'publish') { continue; }
            $thumb = self::listing_cover_id($lid);
            if (!$thumb) { continue; }
            $ldate = (string)get_post_field('post_date_gmt', $lid);
            if (!$best_thumb || strcmp($ldate, $best_date) > 0) {
                $best_thumb = $thumb; $best_date = $ldate; $best_lid = $lid;
            }
        }
        if ($best_thumb) {
            set_post_thumbnail($book_id, $best_thumb);
            update_post_meta($book_id, '_uabe_cover_listing_date', $best_date);
            update_post_meta($book_id, '_uabe_cover_listing_id', $best_lid);
        }
    }

    /** @return array|null [book_id, created] */
    public static function sync_listing($listing_id, $s = null) {
        $s = $s ?: self::settings();
        $listing_id = absint($listing_id);
        if (!$listing_id || get_post_status($listing_id) !== 'publish') {
            self::detach_listing($listing_id);
            return null;
        }
        $raw = get_the_title($listing_id);
        if (trim(wp_strip_all_tags($raw)) === '') { return null; }
        list($title, $author) = self::clean_listing_title($raw, self::listing_author($listing_id, $s));

        self::$syncing = true;
        $created = false;
        $prev_book = absint(get_post_meta($listing_id, '_uabe_book_id', true));
        $book_id = self::find_canonical($title, $author, $listing_id);

        if ($prev_book && $book_id && $prev_book !== $book_id) {
            self::detach_listing($listing_id, $prev_book);
        }

        if (!$book_id) {
            $book_id = wp_insert_post(array(
                'post_type'    => self::CPT,
                'post_status'  => 'draft',
                'post_title'   => $title,
                'post_content' => '',
                'post_excerpt' => '',
            ));
            if (is_wp_error($book_id) || !$book_id) { self::$syncing = false; return null; }
            update_post_meta($book_id, '_uabe_title_key', self::normalize($title));
            self::set_author($book_id, $author);
            update_post_meta($book_id, '_uabe_generation_status', 'new');
            update_post_meta($book_id, '_uabe_status_reason', __('Книгу створено з оголошення, очікує на наповнення.', 'ua-book-encyclopedia'));
            $created = true;
            self::match_cached_films($book_id);
            self::reindex($book_id);
        } elseif ($author !== '' && trim((string)get_post_meta($book_id, '_uabe_author', true)) === '') {
            self::set_author($book_id, $author);
        }

        $ids = get_post_meta($book_id, '_uabe_listing_ids', true);
        $ids = is_array($ids) ? array_map('intval', $ids) : array();
        if (!in_array((int)$listing_id, $ids, true)) {
            $ids[] = (int)$listing_id;
            update_post_meta($book_id, '_uabe_listing_ids', array_values(array_unique($ids)));
        }

        $thumb = self::listing_cover_id($listing_id);
        $ldate = (string)get_post_field('post_date_gmt', $listing_id);
        $cdate = (string)get_post_meta($book_id, '_uabe_cover_listing_date', true);
        if ($thumb && !get_post_meta($book_id, '_uabe_cover_manual', true) && (!$cdate || strcmp($ldate, $cdate) > 0 || !has_post_thumbnail($book_id))) {
            set_post_thumbnail($book_id, $thumb);
            update_post_meta($book_id, '_uabe_cover_listing_date', $ldate);
            update_post_meta($book_id, '_uabe_cover_listing_id', $listing_id);
        }
        if (absint(get_post_meta($listing_id, '_uabe_book_id', true)) !== (int)$book_id) {
            update_post_meta($listing_id, '_uabe_book_id', $book_id);
        }
        self::$syncing = false;

        if ($created && !empty($s['auto_generate'])) {
            self::queue_book($book_id);
        }
        return array($book_id, $created);
    }

    public static function sync_bookmarket() {
        $s = self::settings();
        $type = sanitize_key($s['listing_post_type']);
        if (!post_type_exists($type)) {
            self::update_settings(array('last_error'=>'Тип записів «' . $type . '» не знайдено. Для HivePress — hp_listing.'));
            return array('processed'=>0,'created'=>0,'linked'=>0,'films'=>0);
        }
        if (function_exists('set_time_limit')) { @set_time_limit(300); }
        self::merge_duplicate_books();

        $page = 1; $processed = 0; $created = 0; $active_by_book = array();
        do {
            $q = new WP_Query(array(
                'post_type'=>$type,'post_status'=>'publish','posts_per_page'=>200,'paged'=>$page,
                'fields'=>'ids','orderby'=>'ID','order'=>'ASC','update_post_term_cache'=>false,
            ));
            foreach ($q->posts as $lid) {
                $r = self::sync_listing($lid, $s);
                if ($r) {
                    $processed++;
                    if ($r[1]) { $created++; }
                    $active_by_book[(int)$r[0]][] = (int)$lid;
                }
            }
            $max = (int)$q->max_num_pages; $page++;
        } while ($page <= $max);

        // Очистити видалені / зняті з публікації оголошення у наявних книгах
        $books = get_posts(array('post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),'numberposts'=>-1,'fields'=>'ids'));
        foreach ($books as $bid) {
            $live = isset($active_by_book[(int)$bid]) ? array_values(array_unique($active_by_book[(int)$bid])) : array();
            $cur = get_post_meta($bid, '_uabe_listing_ids', true);
            $cur = is_array($cur) ? array_values(array_unique(array_map('intval', $cur))) : array();
            if ($cur !== $live) {
                update_post_meta($bid, '_uabe_listing_ids', $live);
                self::refresh_book_cover($bid);
            }
        }

        delete_transient('uabe_title_index');
        $films = self::import_films();
        self::update_settings(array('last_sync'=>time(),'last_error'=>''));
        $result = array('processed'=>$processed,'created'=>$created,'linked'=>$processed,'films'=>is_wp_error($films) ? 0 : absint($films),'time'=>time());
        update_option('uabe_last_sync_result', $result, false);
        update_option('uabe_last_films_import', array('count'=>$result['films'],'error'=>is_wp_error($films) ? $films->get_error_message() : '','time'=>time()), false);
        if (!empty($s['auto_generate'])) { self::queue_all_books(false); }
        return $result;
    }

    private static function listing_author($listing_id, $s) {
        $key = sanitize_key($s['author_meta_key']);
        if ($key !== '') {
            $v = get_post_meta($listing_id, $key, true);
            $resolved = self::term_or_text($v);
            if ($resolved !== '') { return $resolved; }
        }
        foreach ((array)get_post_meta($listing_id) as $mk => $vals) {
            if (preg_match('/(^|_)(author|writer|avtor|автор)/iu', $mk) && !empty($vals[0])) {
                $raw = maybe_unserialize($vals[0]);
                $resolved = self::term_or_text($raw);
                if ($resolved !== '') { return $resolved; }
            }
        }
        foreach (get_object_taxonomies(get_post_type($listing_id)) as $tax) {
            if (preg_match('/author|avtor|writer/i', $tax)) {
                $terms = wp_get_post_terms($listing_id, $tax, array('fields'=>'names'));
                if (!is_wp_error($terms) && $terms) { return sanitize_text_field($terms[0]); }
            }
        }
        return '';
    }

    private static function term_or_text($v) {
        if (is_array($v)) {
            foreach ($v as $item) {
                $res = self::term_or_text($item);
                if ($res !== '') { return $res; }
            }
            return '';
        }
        if (!is_scalar($v) || (string)$v === '') { return ''; }
        if (is_numeric($v)) {
            $t = get_term((int)$v);
            if ($t && !is_wp_error($t)) { return sanitize_text_field($t->name); }
        }
        return sanitize_text_field((string)$v);
    }

    public static function set_author($book_id, $author) {
        $author = sanitize_text_field((string)$author);
        update_post_meta($book_id, '_uabe_author', $author);
        update_post_meta($book_id, '_uabe_author_key', self::normalize($author));
        wp_set_object_terms($book_id, $author !== '' ? array($author) : array(), self::TAX_AUTHOR, false);
    }

    public static function authors_match($ak, $bk) {
        if ($ak === $bk) { return true; }
        if ($ak === '' || $bk === '') { return false; }
        $w1 = array_values(array_filter(explode(' ', $ak)));
        $w2 = array_values(array_filter(explode(' ', $bk)));
        $s1 = $w1; sort($s1);
        $s2 = $w2; sort($s2);
        if ($s1 === $s2) { return true; }

        // Перевірка ініціалів: «Т. Шевченко» / «Шевченко Т.» = «Тарас Шевченко»
        $long1 = array_values(array_filter($w1, function ($w) { return mb_strlen($w) >= 4; }));
        $long2 = array_values(array_filter($w2, function ($w) { return mb_strlen($w) >= 4; }));
        $shared = array_intersect($long1, $long2);
        if (!$shared) { return false; }
        // Переконатися, що інші довгі слова (наприклад, різні імена) не конфліктують
        $rem1 = array_values(array_diff($w1, $shared));
        $rem2 = array_values(array_diff($w2, $shared));
        if (!$rem1 || !$rem2) { return true; }
        foreach ($rem1 as $a) {
            foreach ($rem2 as $b) {
                if ($a === $b) { return true; }
                if ((mb_strlen($a) === 1 || mb_strlen($b) === 1) && mb_substr($a, 0, 1) === mb_substr($b, 0, 1)) { return true; }
            }
        }
        return false;
    }

    private static function find_canonical($title, $author, $listing_id = 0) {
        $tk = self::normalize($title); $ak = self::normalize($author);
        if ($tk === '') { return 0; }

        $ov = $listing_id ? absint(get_post_meta($listing_id, '_uabe_book_id', true)) : 0;
        $manual_link = $listing_id ? (bool)get_post_meta($listing_id, '_uabe_book_manual', true) : false;
        if ($ov && get_post_type($ov) === self::CPT && get_post_status($ov) !== 'trash') {
            if ($manual_link) { return $ov; }
            $ov_tk = (string)get_post_meta($ov, '_uabe_title_key', true);
            if ($ov_tk === '') { $ov_tk = self::normalize(get_the_title($ov)); }
            $ov_ak = (string)get_post_meta($ov, '_uabe_author_key', true);
            if ($ov_ak === '') { $ov_ak = self::normalize((string)get_post_meta($ov, '_uabe_author', true)); }
            if ($ov_tk === $tk && ($ak === $ov_ak || self::authors_match($ak, $ov_ak) || ($ak === '' && $ov_ak !== '') || ($ak !== '' && $ov_ak === ''))) {
                return $ov;
            }
        }

        $q = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','private','pending'),
            'numberposts'=>-1,'fields'=>'ids','orderby'=>'ID','order'=>'ASC',
            'meta_query'=>array(array('key'=>'_uabe_title_key','value'=>$tk)),
        ));
        if (!$q) { return 0; }
        foreach ($q as $id) {
            $bk = (string)get_post_meta($id, '_uabe_author_key', true);
            if ($bk === '') { $bk = self::normalize((string)get_post_meta($id, '_uabe_author', true)); }
            if ($bk === $ak) { return (int)$id; }
        }
        foreach ($q as $id) {
            $bk = (string)get_post_meta($id, '_uabe_author_key', true);
            if ($bk === '') { $bk = self::normalize((string)get_post_meta($id, '_uabe_author', true)); }
            if (self::authors_match($ak, $bk)) { return (int)$id; }
        }
        if ($ak === '' && count($q) === 1) { return (int)$q[0]; }
        if ($ak !== '') {
            foreach ($q as $id) {
                $bk = (string)get_post_meta($id, '_uabe_author_key', true);
                if ($bk === '') { return (int)$id; }
            }
        }
        return 0;
    }

    /** Безпечне об'єднання можливих дублікатів книг за (title_key + author_key). */
    public static function merge_duplicate_books() {
        $ids = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','private','pending'),
            'numberposts'=>-1,'fields'=>'ids','orderby'=>'ID','order'=>'ASC',
        ));
        if (count($ids) < 2) { return 0; }
        $groups = array();
        foreach ($ids as $id) {
            $tk = (string)get_post_meta($id, '_uabe_title_key', true);
            if ($tk === '') {
                $tk = self::normalize(get_the_title($id));
                if ($tk !== '') { update_post_meta($id, '_uabe_title_key', $tk); }
            }
            $ak = (string)get_post_meta($id, '_uabe_author_key', true);
            if ($ak === '') {
                $ak = self::normalize((string)get_post_meta($id, '_uabe_author', true));
                if ($ak !== '') { update_post_meta($id, '_uabe_author_key', $ak); }
            }
            if ($tk === '') { continue; }
            $groups[$tk . '|' . $ak][] = (int)$id;
        }
        $merged = 0;
        foreach ($groups as $gids) {
            if (count($gids) < 2) { continue; }
            usort($gids, function ($a, $b) {
                $ca = UABE_Core::filled_count($a);
                $cb = UABE_Core::filled_count($b);
                if ($ca !== $cb) { return $cb <=> $ca; }
                return $a <=> $b;
            });
            $primary = array_shift($gids);
            $primary_listings = get_post_meta($primary, '_uabe_listing_ids', true);
            $primary_listings = is_array($primary_listings) ? array_map('intval', $primary_listings) : array();
            foreach ($gids as $dup) {
                $dup_listings = get_post_meta($dup, '_uabe_listing_ids', true);
                foreach (is_array($dup_listings) ? $dup_listings : array() as $lid) {
                    $lid = absint($lid);
                    if ($lid) {
                        $primary_listings[] = $lid;
                        update_post_meta($lid, '_uabe_book_id', $primary);
                    }
                }
                foreach (self::SECTIONS as $f) {
                    if (trim((string)get_post_meta($primary, '_uabe_' . $f, true)) === '') {
                        $v = (string)get_post_meta($dup, '_uabe_' . $f, true);
                        if (trim($v) !== '') { update_post_meta($primary, '_uabe_' . $f, $v); }
                    }
                }
                if (!get_post_meta($primary, '_uabe_phrases', true) && get_post_meta($dup, '_uabe_phrases', true)) {
                    update_post_meta($primary, '_uabe_phrases', get_post_meta($dup, '_uabe_phrases', true));
                }
                if (!get_post_meta($primary, '_uabe_films', true) && get_post_meta($dup, '_uabe_films', true)) {
                    update_post_meta($primary, '_uabe_films', get_post_meta($dup, '_uabe_films', true));
                }
                if (!has_post_thumbnail($primary) && has_post_thumbnail($dup)) {
                    set_post_thumbnail($primary, get_post_thumbnail_id($dup));
                }
                wp_trash_post($dup);
                $merged++;
            }
            update_post_meta($primary, '_uabe_listing_ids', array_values(array_unique(array_filter($primary_listings))));
            self::sync_book_visibility($primary);
        }
        return $merged;
    }

    /* ---------------- Повнота, видимість та черга ---------------- */

    public static function missing_sections($book_id) {
        $missing = array();
        foreach (self::SECTIONS as $f) {
            if (trim((string)get_post_meta($book_id, '_uabe_' . $f, true)) === '') {
                $missing[] = $f;
            }
        }
        return $missing;
    }

    public static function filled_count($book_id) {
        return count(self::SECTIONS) - count(self::missing_sections($book_id));
    }

    public static function is_book_complete($book_id) {
        $book_id = absint($book_id);
        if (!$book_id || get_post_type($book_id) !== self::CPT) { return false; }
        return empty(self::missing_sections($book_id));
    }

    public static function sync_book_visibility($book_id) {
        $book_id = absint($book_id);
        if (!$book_id || get_post_type($book_id) !== self::CPT) { return false; }
        $post = get_post($book_id);
        if (!$post || $post->post_status === 'trash') { return false; }
        $complete = self::is_book_complete($book_id);
        $target_status = $complete ? 'publish' : 'draft';
        if ($post->post_status !== $target_status) {
            self::$syncing = true;
            wp_update_post(array('ID'=>$book_id, 'post_status'=>$target_status));
            self::$syncing = false;
        }
        if ($complete) {
            update_post_meta($book_id, '_uabe_generation_status', 'complete');
            delete_post_meta($book_id, '_uabe_status_reason');
            delete_post_meta($book_id, '_uabe_last_error');
            delete_post_meta($book_id, '_uabe_retry_count');
            delete_post_meta($book_id, '_uabe_retry_after');
        }
        return $complete;
    }

    private static function audit_existing_books() {
        $ids = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),
            'numberposts'=>-1,'fields'=>'ids',
        ));
        foreach ($ids as $id) {
            $missing = self::missing_sections($id);
            if (!$missing) {
                self::sync_book_visibility($id);
            } else {
                $st = (string)get_post_meta($id, '_uabe_generation_status', true);
                if ($st === 'complete' || $st === '') {
                    update_post_meta($id, '_uabe_generation_status', self::filled_count($id) > 0 ? 'partial' : 'new');
                }
                if ((string)get_post_meta($id, '_uabe_status_reason', true) === '') {
                    update_post_meta($id, '_uabe_status_reason', self::format_missing_reason($missing));
                }
                self::sync_book_visibility($id);
            }
        }
        delete_transient('uabe_title_index');
    }

    public static function format_missing_reason($missing, $prefix = '') {
        $labels = array();
        foreach ($missing as $f) {
            $labels[] = UABE_Render::LABELS[$f] ?? $f;
        }
        $tail = $labels ? sprintf(__('Бракує розділів (%d/7): %s.', 'ua-book-encyclopedia'), count($labels), implode(', ', $labels)) : '';
        return trim($prefix . ($prefix && $tail ? ' ' : '') . $tail);
    }

    public static function queue_book($id, $force = false) {
        $id = absint($id);
        if (!$id || get_post_type($id) !== self::CPT) { return; }
        if ($force) {
            update_post_meta($id, '_uabe_force_next', '1');
        }
        delete_post_meta($id, '_uabe_retry_after');
        update_post_meta($id, '_uabe_generation_status', 'queued');
        update_post_meta($id, '_uabe_status_reason', __('У черзі на автоматичне наповнення.', 'ua-book-encyclopedia'));
        self::schedule_batch(15);
    }

    public static function schedule_batch($delay = 60) {
        $next = wp_next_scheduled(self::BATCH);
        if ($next && $next < time() - 60) {
            wp_unschedule_event($next, self::BATCH);
            $next = false;
        }
        if (!$next) { wp_schedule_single_event(time() + max(5, absint($delay)), self::BATCH); }
    }

    public static function clear_batch_lock() {
        delete_option(self::LOCK);
        delete_transient('uabe_batch_lock');
    }

    /** Відновлення завислої черги та повторні спроби після мережевих/тимчасових помилок. */
    public static function recover_generation_queue() {
        if (get_transient('uabe_queue_watchdog')) { return; }
        set_transient('uabe_queue_watchdog', 1, 60);

        $processing = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),'numberposts'=>-1,'fields'=>'ids',
            'meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>'processing')),
        ));
        foreach ($processing as $id) {
            $attempt = absint(get_post_meta($id, '_uabe_last_attempt', true));
            if (!$attempt || $attempt < time() - 10 * MINUTE_IN_SECONDS) {
                update_post_meta($id, '_uabe_generation_status', 'queued');
                update_post_meta($id, '_uabe_status_reason', __('Повернуто в чергу після переривання попередньої обробки.', 'ua-book-encyclopedia'));
            }
        }

        // Автоматичний повтор книг із тимчасовою помилкою (відсутність інтернету, таймаут, 429/5xx)
        $errors = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),'numberposts'=>-1,'fields'=>'ids',
            'meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>'error')),
        ));
        $now = time();
        foreach ($errors as $id) {
            $retry_after = absint(get_post_meta($id, '_uabe_retry_after', true));
            $retries = absint(get_post_meta($id, '_uabe_retry_count', true));
            if ($retry_after && $retry_after <= $now && $retries < 6) {
                delete_post_meta($id, '_uabe_retry_after');
                update_post_meta($id, '_uabe_generation_status', 'queued');
                update_post_meta($id, '_uabe_status_reason', __('Повторна спроба після помилки або відновлення з’єднання.', 'ua-book-encyclopedia'));
            }
        }

        // Якщо PRO-ліцензія або AI-режим щойно активувалися — автоматично поставити в чергу книги зі статусом needs_api_key.
        $current_mode = UABE_AI::mode();
        $last_mode = (string)get_option('uabe_last_active_ai_mode', '');
        if ($current_mode !== 'none' && $current_mode !== $last_mode) {
            update_option('uabe_last_active_ai_mode', $current_mode, false);
            $s = self::settings();
            if (!empty($s['auto_generate'])) {
                self::queue_incomplete_books();
                self::queue_books_without_phrases();
            }
        } elseif ($current_mode === 'none' && $last_mode !== '') {
            update_option('uabe_last_active_ai_mode', '', false);
        }

        if (self::queued_count()) {
            self::schedule_batch(5);
            if (!defined('DOING_CRON') || !DOING_CRON) { spawn_cron(); }
        }
    }

    public static function queue_all_books($include_partial = false, $include_complete = false) {
        $statuses = array('new','error','processing');
        if ($include_partial) { $statuses = array_merge($statuses, array('partial','no_sources','needs_editorial_content','needs_api_key')); }
        if ($include_complete) { $statuses[] = 'complete'; }
        $ids = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),'numberposts'=>-1,'fields'=>'ids',
            'meta_query'=>array('relation'=>'OR',
                array('key'=>'_uabe_generation_status','compare'=>'NOT EXISTS'),
                array('key'=>'_uabe_generation_status','value'=>$statuses,'compare'=>'IN'),
            ),
        ));
        foreach ($ids as $id) {
            delete_post_meta($id, '_uabe_retry_count');
            delete_post_meta($id, '_uabe_retry_after');
            update_post_meta($id, '_uabe_generation_status', 'queued');
            update_post_meta($id, '_uabe_status_reason', __('У черзі на автоматичне наповнення.', 'ua-book-encyclopedia'));
        }
        if ($ids) { self::schedule_batch(10); }
        return count($ids);
    }

    /** Поставити в чергу книги без крилатих фраз (без приховування вже опублікованих). */
    public static function queue_books_without_phrases() {
        $ids = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),'numberposts'=>-1,
            'fields'=>'ids','orderby'=>'ID','order'=>'ASC',
        ));
        $queued = 0;
        foreach ($ids as $id) {
            $ph = get_post_meta($id, '_uabe_phrases', true);
            $has = false;
            foreach (is_array($ph) ? $ph : array() as $p) {
                if (is_array($p) && !empty($p['text'])) { $has = true; break; }
            }
            if (!$has) {
                if (self::is_book_complete($id)) {
                    update_post_meta($id, '_uabe_phrases_queued', '1');
                } else {
                    update_post_meta($id, '_uabe_generation_status', 'queued');
                }
                $queued++;
            }
        }
        if ($queued) { self::schedule_batch(10); }
        return $queued;
    }

    /** Поставити в чергу всі книги, у яких бракує хоча б одного обов'язкового розділу. */
    public static function queue_incomplete_books() {
        $ids = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),'numberposts'=>-1,
            'fields'=>'ids','orderby'=>'ID','order'=>'ASC',
        ));
        $queued = 0;
        foreach ($ids as $id) {
            $missing = self::missing_sections($id);
            if ($missing) {
                delete_post_meta($id, '_uabe_retry_count');
                delete_post_meta($id, '_uabe_retry_after');
                update_post_meta($id, '_uabe_generation_status', 'queued');
                update_post_meta($id, '_uabe_status_reason', __('У черзі на дозаповнення відсутніх розділів.', 'ua-book-encyclopedia'));
                $queued++;
            } else {
                self::sync_book_visibility($id);
            }
        }
        if ($queued) { self::schedule_batch(10); }
        return $queued;
    }

    public static function queued_count() {
        $q = new WP_Query(array(
            'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),
            'posts_per_page'=>1,'fields'=>'ids',
            'meta_query'=>array(
                'relation'=>'OR',
                array('key'=>'_uabe_generation_status','value'=>'queued'),
                array('key'=>'_uabe_phrases_queued','value'=>'1'),
            ),
        ));
        return (int)$q->found_posts;
    }

    public static function generate_batch() {
        $locked_at = absint(get_option(self::LOCK, 0));
        if ($locked_at && $locked_at > time() - 10 * MINUTE_IN_SECONDS) { return 0; }
        if ($locked_at) { delete_option(self::LOCK); }
        if (!add_option(self::LOCK, time(), '', false)) { return 0; }
        $processed = 0;
        try {
            if (function_exists('set_time_limit')) { @set_time_limit(600); }
            $s = self::settings();
            $limit = max(1, min(10, absint($s['batch_size'])));
            $ids = get_posts(array(
                'post_type'=>self::CPT,'post_status'=>array('publish','draft','pending','private'),'numberposts'=>$limit,
                'fields'=>'ids','orderby'=>'ID','order'=>'ASC',
                'meta_query'=>array(
                    'relation'=>'OR',
                    array('key'=>'_uabe_generation_status','value'=>'queued'),
                    array('key'=>'_uabe_phrases_queued','value'=>'1'),
                ),
            ));
            foreach ($ids as $id) {
                try {
                    $was_phrases_only = get_post_meta($id, '_uabe_phrases_queued', true) === '1';
                    delete_post_meta($id, '_uabe_phrases_queued');
                    $force = get_post_meta($id, '_uabe_force_next', true) === '1';
                    if ($force) { delete_post_meta($id, '_uabe_force_next'); }
                    $result = self::generate_book($id, $force);
                    if (is_wp_error($result)) {
                        update_post_meta($id, '_uabe_last_error', $result->get_error_message());
                        if ($was_phrases_only && in_array($result->get_error_code(), array('uabe_transient_error', 'uabe_pro_required'), true) && self::is_book_complete($id)) {
                            update_post_meta($id, '_uabe_phrases_queued', '1');
                        }
                    } else {
                        delete_post_meta($id, '_uabe_last_error');
                    }
                } catch (Throwable $error) {
                    update_post_meta($id, '_uabe_generation_status', 'error');
                    $msg = sanitize_text_field($error->getMessage());
                    update_post_meta($id, '_uabe_last_error', $msg);
                    update_post_meta($id, '_uabe_status_reason', __('Критична помилка обробки: ', 'ua-book-encyclopedia') . $msg);
                    self::schedule_retry($id);
                }
                $processed++;
            }
        } finally {
            delete_option(self::LOCK);
            if (self::queued_count()) {
                self::schedule_batch(5);
                if (!defined('DOING_CRON') || !DOING_CRON) { spawn_cron(); }
            }
        }
        return $processed;
    }

    private static function schedule_retry($book_id) {
        $retries = absint(get_post_meta($book_id, '_uabe_retry_count', true)) + 1;
        update_post_meta($book_id, '_uabe_retry_count', $retries);
        $delays = array(1 => 120, 2 => 300, 3 => 900, 4 => 1800, 5 => 3600, 6 => 7200);
        $delay = $delays[$retries] ?? 7200;
        if ($retries <= 6) {
            update_post_meta($book_id, '_uabe_retry_after', time() + $delay);
        } else {
            delete_post_meta($book_id, '_uabe_retry_after');
        }
    }

    /**
     * Наповнити книгу. Ручні правки адміністратора не перезаписуються ніколи.
     * $force — перезаписати автоматично створені розділи.
     */
    public static function generate_book($id, $force = false) {
        $id = absint($id);
        if (!$id || get_post_type($id) !== self::CPT) { return new WP_Error('uabe_book', __('Книгу не знайдено.', 'ua-book-encyclopedia')); }
        $was_complete = self::is_book_complete($id);
        if (!$was_complete) {
            update_post_meta($id, '_uabe_generation_status', 'processing');
        }
        update_post_meta($id, '_uabe_last_attempt', time());

        $title     = get_the_title($id);
        $author    = (string)get_post_meta($id, '_uabe_author', true);
        $manual    = get_post_meta($id, '_uabe_manual_fields', true);
        $manual    = is_array($manual) ? $manual : array();
        $prev_mode = (string)get_post_meta($id, '_uabe_ai_mode', true);
        $fields = array(); $source_urls = array(); $quotes = array(); $en_quotes = array(); $cover_url = ''; $biblio = array(); $src_themes = array();

        // 1. Відкриті джерела (Вікіпедія UK/EN, Вікіцитати UK/EN, Google Books, Open Library)
        $sources = UABE_Sources::research($title, $author);
        $source_net_err = UABE_Sources::had_network_error();
        $source_net_msgs = UABE_Sources::network_errors();
        foreach ($sources as $src) {
            if (!empty($src['url'])) { $source_urls[] = $src['url']; }
            if (!$cover_url && !empty($src['image'])) { $cover_url = $src['image']; }
            if ($author === '' && !empty($src['authors'][0])) { $author = sanitize_text_field($src['authors'][0]); }
            switch ($src['source']) {
                case 'Українська Вікіпедія':
                    if (!empty($src['extract'])) { $fields['about'] = $src['extract']; }
                    foreach ((array)$src['sections'] as $k => $v) { $fields[$k] = $v; }
                    if (!empty($src['quotes'])) { $quotes = array_merge($quotes, (array)$src['quotes']); }
                    break;
                case 'Українські Вікіцитати':
                    $quotes = array_merge($quotes, (array)$src['quotes']);
                    break;
                case 'English Wikiquote':
                    $en_quotes = array_merge($en_quotes, (array)$src['quotes']);
                    break;
                case 'Google Books':
                    if (empty($fields['synopsis']) && !empty($src['description']) && mb_strlen($src['description']) > 80) { $fields['synopsis'] = $src['description']; }
                    if (!empty($src['publisher'])) { $biblio['publisher'] = 'Видавець: ' . sanitize_text_field($src['publisher']); }
                    if (!empty($src['publishedDate'])) { $biblio['year'] = 'Рік видання: ' . sanitize_text_field($src['publishedDate']); }
                    if (!empty($src['pages'])) { $biblio['pages'] = 'Сторінок: ' . absint($src['pages']); }
                    if (!empty($src['categories'])) { $src_themes = array_merge($src_themes, (array)$src['categories']); }
                    break;
                case 'Open Library':
                    if (!empty($src['first_publish_year'])) { $biblio['first'] = 'Перше видання: ' . absint($src['first_publish_year']); }
                    if (!empty($src['subjects'])) { $src_themes = array_merge($src_themes, (array)$src['subjects']); }
                    break;
            }
        }
        if ($biblio) { update_post_meta($id, '_uabe_biblio', array_values($biblio)); }

        // 2. AI (безкоштовний free-tier або платний PRO)
        $mode = UABE_AI::mode();
        $ai = null;
        $ai_err = null;
        if ($mode !== 'none') {
            $ai = UABE_AI::generate($title, $author, $sources, $quotes, $mode, $en_quotes);
            if (is_wp_error($ai)) {
                $ai_err = $ai;
                update_post_meta($id, '_uabe_ai_error', $ai->get_error_message());
                $ai = null;
            } else {
                delete_post_meta($id, '_uabe_ai_error');
                update_post_meta($id, '_uabe_ai_mode', $mode);
                if ($author === '' && !empty($ai['author'])) { $author = $ai['author']; }
                foreach (self::SECTIONS as $f) {
                    if (!empty($ai[$f]) && ($mode === 'paid' || empty($fields[$f]))) { $fields[$f] = $ai[$f]; }
                }
                foreach ((array)$ai['quotes'] as $aq) {
                    if (empty($aq['text'])) { continue; }
                    $matched = false;
                    $ank = self::normalize($aq['text']);
                    foreach ($quotes as $qi => $q) {
                        if (self::normalize($q['text']) === $ank) {
                            if (empty($q['meaning']) && !empty($aq['meaning'])) { $quotes[$qi]['meaning'] = $aq['meaning']; }
                            if (empty($q['context']) && !empty($aq['context'])) { $quotes[$qi]['context'] = $aq['context']; }
                            $matched = true;
                            break;
                        }
                    }
                    if (!$matched) {
                        $quotes[] = array(
                            'text'       => $aq['text'],
                            'meaning'    => $aq['meaning'] ?? '',
                            'context'    => $aq['context'] ?? '',
                            'source_url' => '',
                        );
                    }
                }
                if (!empty($ai['themes'])) { wp_set_object_terms($id, $ai['themes'], self::TAX_THEME, true); }
                if (!empty($ai['character_names'])) { wp_set_object_terms($id, $ai['character_names'], self::TAX_CHARACTER, true); }
            }
        }
        if ((empty($ai) || empty($ai['themes'])) && $src_themes) {
            $clean_themes = array_slice(array_values(array_unique(array_filter(array_map('sanitize_text_field', $src_themes)))), 0, 6);
            if ($clean_themes) { wp_set_object_terms($id, $clean_themes, self::TAX_THEME, true); }
        }
        if ($author !== '' && trim((string)get_post_meta($id, '_uabe_author', true)) === '') { self::set_author($id, $author); }

        // 3. Збереження
        $upgrade = ($ai && $mode === 'paid' && $prev_mode !== 'paid');
        foreach (self::SECTIONS as $f) {
            if (empty($fields[$f]) || in_array($f, $manual, true)) { continue; }
            $cur = (string)get_post_meta($id, '_uabe_' . $f, true);
            if (trim($cur) === '' || $force || $upgrade) { update_post_meta($id, '_uabe_' . $f, sanitize_textarea_field($fields[$f])); }
        }
        if (!in_array('phrases', $manual, true)) {
            $old = get_post_meta($id, '_uabe_phrases', true);
            $all = ($force || !is_array($old)) ? $quotes : array_merge($old, $quotes);
            $uniq = array(); $seen = array();
            foreach ($all as $q) {
                if (!is_array($q) || empty($q['text'])) { continue; }
                $k = self::normalize($q['text']);
                if (isset($seen[$k])) {
                    $at = $seen[$k];
                    foreach (array('meaning','context','source_url') as $field) {
                        if (empty($uniq[$at][$field]) && !empty($q[$field])) { $uniq[$at][$field] = $q[$field]; }
                    }
                    continue;
                }
                $seen[$k] = count($uniq);
                $uniq[] = array('text'=>$q['text'],'meaning'=>$q['meaning'] ?? '','context'=>$q['context'] ?? '',
                    'source_url'=>!empty($q['source_url']) && wp_http_validate_url($q['source_url']) ? esc_url_raw($q['source_url']) : '');
            }
            if ($uniq) { update_post_meta($id, '_uabe_phrases', array_slice($uniq, 0, 20)); }
        }
        if ($cover_url && ($force || !get_post_meta($id, '_uabe_cover_url', true)) && !get_post_meta($id, '_uabe_cover_manual', true)) {
            update_post_meta($id, '_uabe_cover_url', esc_url_raw($cover_url));
        }
        $old_src = get_post_meta($id, '_uabe_sources', true);
        update_post_meta($id, '_uabe_sources', array_values(array_unique(array_filter(array_merge(is_array($old_src) ? $old_src : array(), $source_urls)))));

        self::match_cached_films($id);
        self::reindex($id);

        $missing = self::missing_sections($id);
        $filled  = count(self::SECTIONS) - count($missing);
        $phr     = get_post_meta($id, '_uabe_phrases', true);

        // Повністю заповнено -> публікуємо в каталог!
        if (!$missing) {
            update_post_meta($id, '_uabe_generated_at', time());
            self::sync_book_visibility($id);
            return true;
        }

        // Неповна або порожня книга -> залишається чернеткою в адмінці, прихована від відвідувачів
        self::sync_book_visibility($id);

        $is_transient_ai = $ai_err && UABE_AI::is_transient_error($ai_err);
        if ($is_transient_ai || ($source_net_err && $filled === 0)) {
            $err_msg = $ai_err ? $ai_err->get_error_message() : implode('; ', array_unique($source_net_msgs));
            update_post_meta($id, '_uabe_generation_status', 'error');
            self::schedule_retry($id);
            $tries = absint(get_post_meta($id, '_uabe_retry_count', true));
            $reason = self::format_missing_reason($missing, sprintf(__('Тимчасова помилка мережі/API (спроба %d/6): %s.', 'ua-book-encyclopedia'), $tries, $err_msg));
            update_post_meta($id, '_uabe_status_reason', $reason);
            return new WP_Error('uabe_transient_error', $reason);
        }

        if ($ai_err) {
            $code = $ai_err->get_error_code();
            $st = ($code === 'uabe_pro_required' || $code === 'uabe_ai_endpoint') ? 'needs_api_key' : 'error';
            update_post_meta($id, '_uabe_generation_status', $st);
            $reason = self::format_missing_reason($missing, $ai_err->get_error_message());
            update_post_meta($id, '_uabe_status_reason', $reason);
            return new WP_Error($code, $reason);
        }

        if ($filled === 0 && empty($phr)) {
            $st = $mode === 'none' ? 'needs_api_key' : ($sources ? 'needs_editorial_content' : 'no_sources');
            update_post_meta($id, '_uabe_generation_status', $st);
            $msg = $mode === 'none'
                ? __('Відкриті джерела не дали достатньо матеріалу. Потрібен AI API-ключ для повного наповнення.', 'ua-book-encyclopedia')
                : ($sources
                    ? __('AI та відкриті джерела не дали підтверджених відомостей. Потрібна ручна правка.', 'ua-book-encyclopedia')
                    : __('У відкритих джерелах відомості про цю книгу не знайдено. Потрібна ручна правка або уточнення назви/автора.', 'ua-book-encyclopedia'));
            update_post_meta($id, '_uabe_status_reason', $msg);
            return new WP_Error('uabe_no_content', $msg);
        }

        update_post_meta($id, '_uabe_generated_at', time());
        $st = ($mode === 'none') ? 'needs_api_key' : 'partial';
        update_post_meta($id, '_uabe_generation_status', $st);
        $prefix = $mode === 'none'
            ? sprintf(__('Заповнено %d/7 розділів без AI. Для решти потрібен AI API-ключ.', 'ua-book-encyclopedia'), $filled)
            : sprintf(__('Заповнено частково (%d/7 розділів).', 'ua-book-encyclopedia'), $filled);
        update_post_meta($id, '_uabe_status_reason', self::format_missing_reason($missing, $prefix));
        return true;
    }

    /** Пошуковий індекс: назва, автор, розділи, цитати, теми, персонажі. */
    public static function reindex($id) {
        $parts = array(get_the_title($id), get_post_meta($id, '_uabe_author', true), get_post_field('post_content', $id));
        foreach (self::SECTIONS as $f) { $parts[] = get_post_meta($id, '_uabe_' . $f, true); }
        $ph = get_post_meta($id, '_uabe_phrases', true);
        if (is_array($ph)) { foreach ($ph as $p) { $parts[] = ($p['text'] ?? '') . ' ' . ($p['meaning'] ?? ''); } }
        foreach (array(self::TAX_THEME, self::TAX_CHARACTER) as $tx) {
            $t = wp_get_post_terms($id, $tx, array('fields'=>'names'));
            if (!is_wp_error($t)) { $parts[] = implode(' ', $t); }
        }
        $parts = array_filter(array_map(function ($v) { return is_scalar($v) ? (string)$v : ''; }, $parts));
        update_post_meta($id, '_uabe_search_index', UABE_AI::cut(self::normalize(implode(' ', $parts)), 60000));
        delete_transient('uabe_title_index');
    }

    /* ---------------- Екранізації: лише https://bookmarket.pp.ua/films/ ---------------- */

    public static function import_films() {
        $base = self::settings()['films_url'];
        if (wp_parse_url($base, PHP_URL_HOST) !== 'bookmarket.pp.ua' || strpos((string)wp_parse_url($base, PHP_URL_PATH), '/films') !== 0) {
            return new WP_Error('uabe_films_url', __('Джерело екранізацій має бути https://bookmarket.pp.ua/films/.', 'ua-book-encyclopedia'));
        }
        if (!class_exists('DOMDocument')) { return new WP_Error('uabe_dom', __('На сервері не ввімкнено PHP-розширення DOM.', 'ua-book-encyclopedia')); }
        $catalog = array(); $seen = array();
        for ($page = 1; $page <= 15; $page++) {
            $url = $page === 1 ? $base : trailingslashit($base) . 'page/' . $page . '/';
            $res = wp_remote_get($url, array('timeout'=>25,'redirection'=>3,'headers'=>array('User-Agent'=>'Mozilla/5.0 UA-Book-Encyclopedia')));
            if (is_wp_error($res)) { if ($page === 1) { return $res; } break; }
            if (200 !== (int)wp_remote_retrieve_response_code($res)) { if ($page === 1) { return new WP_Error('uabe_films_http', __('Не вдалося завантажити каталог екранізацій.', 'ua-book-encyclopedia')); } break; }
            $new = 0;
            foreach (self::parse_films_html(wp_remote_retrieve_body($res), $url) as $f) {
                if (!isset($seen[$f['url']])) { $seen[$f['url']] = 1; $catalog[] = $f; $new++; }
            }
            if (!$new) { break; }
        }
        update_option('uabe_films_catalog', $catalog, false);
        update_option('uabe_films_imported_at', time(), false);
        delete_transient('uabe_title_index');
        $count = 0;
        foreach ($catalog as $film) {
            $book = self::find_book_in_text($film['context']);
            if ($book && self::attach_film($book, $film)) { $count++; }
        }
        return $count;
    }

    private static function parse_films_html($html, $page_url) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        $xp = new DOMXPath($dom);
        $out = array();
        foreach ($xp->query('//a[@href]') as $a) {
            $abs = self::absolute_url(trim($a->getAttribute('href')), $page_url);
            if (!$abs) { continue; }
            $host = strtolower((string)wp_parse_url($abs, PHP_URL_HOST));
            $path = (string)wp_parse_url($abs, PHP_URL_PATH);
            $video_host = (bool)preg_match('/(^|\.)(youtube\.com|youtu\.be|vimeo\.com)$/', $host);
            $film_page  = ($host === 'bookmarket.pp.ua' && preg_match('#^/films/(?!page/)[^/]+#', $path));
            if ((!$video_host && !$film_page) || preg_match('#/(category|tag|author|feed)/#', $path)) { continue; }

            $title = trim(preg_replace('/\s+/u', ' ', $a->textContent));
            $card = null;
            for ($n = $a->parentNode, $d = 0; $n && $d < 6; $n = $n->parentNode, $d++) {
                if ($n instanceof DOMElement && (in_array(strtolower($n->tagName), array('article','li'), true) || preg_match('/(film|movie|video|card|item|entry|post|listing)/i', $n->getAttribute('class')))) { $card = $n; break; }
            }
            $img = $a->getElementsByTagName('img')->item(0);
            if (!$img && $card) { $img = $card->getElementsByTagName('img')->item(0); }
            if (($title === '' || preg_match('/^(детальніше|дивитись|дивитися|переглянути|читати далі|watch|more)$/iu', $title)) && $card) {
                foreach (array('h2','h3','h4') as $h) { $he = $card->getElementsByTagName($h)->item(0); if ($he) { $title = trim($he->textContent); break; } }
            }
            $image = '';
            if ($img) {
                foreach (array('data-src','data-lazy-src','src') as $attr) { $v = trim($img->getAttribute($attr)); if ($v !== '' && strpos($v, 'data:') !== 0) { $image = $v; break; } }
                if ($title === '') { $title = trim($img->getAttribute('alt')); }
            }
            if ($title === '') { continue; }
            if ($image) { $image = self::absolute_url($image, $page_url); }
            if (!$image && ($yt = self::youtube_id($abs))) { $image = 'https://img.youtube.com/vi/' . $yt . '/hqdefault.jpg'; }
            $context = $title . ' ' . ($card ? $card->textContent : '');
            $out[] = array('title'=>sanitize_text_field($title),'url'=>esc_url_raw($abs),'image'=>esc_url_raw((string)$image),'context'=>UABE_AI::cut(trim(preg_replace('/\s+/u', ' ', $context)), 600));
        }
        return $out;
    }

    private static function absolute_url($href, $base) {
        if ($href === '' || $href[0] === '#' || stripos($href, 'javascript:') === 0 || stripos($href, 'mailto:') === 0) { return ''; }
        if (preg_match('#^https?://#i', $href)) { return $href; }
        if (strpos($href, '//') === 0) { return 'https:' . $href; }
        $p = wp_parse_url($base);
        $root = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? 'bookmarket.pp.ua');
        if ($href[0] === '/') { return $root . $href; }
        return $root . trailingslashit(dirname(($p['path'] ?? '/') . 'x')) . $href;
    }

    public static function youtube_id($url) {
        if (preg_match('~(?:youtu\.be/|youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/))([A-Za-z0-9_-]{11})~', (string)$url, $m)) { return $m[1]; }
        return '';
    }

    private static function attach_film($book_id, $film) {
        $films = get_post_meta($book_id, '_uabe_films', true);
        if (!is_array($films)) { $films = array(); }
        foreach ($films as $f) { if (!empty($f['url']) && $f['url'] === $film['url']) { return false; } }
        $films[] = array('title'=>$film['title'],'url'=>$film['url'],'image'=>$film['image']);
        update_post_meta($book_id, '_uabe_films', $films);
        return true;
    }

    private static function match_cached_films($book_id) {
        $tk = (string)get_post_meta($book_id, '_uabe_title_key', true);
        if (mb_strlen($tk) < 4) { return; }
        foreach ((array)get_option('uabe_films_catalog', array()) as $film) {
            if (!empty($film['context']) && strpos(' ' . self::normalize($film['context']) . ' ', ' ' . $tk . ' ') !== false) { self::attach_film($book_id, $film); }
        }
    }

    private static function find_book_in_text($text) {
        $n = ' ' . self::normalize($text) . ' ';
        if (trim($n) === '') { return 0; }
        foreach (self::all_title_index() as $tk => $row) {
            if (mb_strlen($tk) >= 4 && strpos($n, ' ' . $tk . ' ') !== false) { return (int)$row[0]; }
        }
        return 0;
    }

    /** Усі книги (для прив'язки екранізацій). */
    private static function all_title_index() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_uabe_title_key' WHERE p.post_type=%s AND p.post_status IN ('publish','draft','pending','private') LIMIT 5000",
            self::CPT
        ));
        $idx = array();
        foreach ((array)$rows as $r) { if ($r->meta_value !== '' && !isset($idx[$r->meta_value])) { $idx[$r->meta_value] = array((int)$r->ID, $r->post_title); } }
        uksort($idx, function ($a, $b) { return mb_strlen($b) - mb_strlen($a); });
        return $idx;
    }

    /** [title_key => [id, title]] — лише готові опубліковані книги для публічної перелінковки. */
    public static function title_index() {
        $idx = get_transient('uabe_title_index');
        if (is_array($idx)) { return $idx; }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_uabe_title_key' INNER JOIN {$wpdb->postmeta} s ON s.post_id=p.ID AND s.meta_key='_uabe_generation_status' AND s.meta_value='complete' WHERE p.post_type=%s AND p.post_status='publish' LIMIT 5000",
            self::CPT
        ));
        $idx = array();
        foreach ((array)$rows as $r) { if ($r->meta_value !== '' && !isset($idx[$r->meta_value])) { $idx[$r->meta_value] = array((int)$r->ID, $r->post_title); } }
        uksort($idx, function ($a, $b) { return mb_strlen($b) - mb_strlen($a); });
        set_transient('uabe_title_index', $idx, 12 * HOUR_IN_SECONDS);
        return $idx;
    }

    public static function grid_query_compat($args, $settings = array(), $runtime = array()) {
        if (!empty($settings['uabe_book_catalog']) || !empty($runtime['uabe_book_catalog']) || ($args['post_type'] ?? '') === self::CPT) {
            $args['post_type'] = self::CPT;
            $args['post_status'] = 'publish';
            $mq = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : array();
            $mq[] = array('key'=>'_uabe_generation_status','value'=>'complete');
            $args['meta_query'] = $mq;
        }
        return $args;
    }
}
