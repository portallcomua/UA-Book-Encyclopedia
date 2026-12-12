<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Core {
    const CPT    = 'ua_book_record';
    const OPTION = 'uabe_settings';
    const CRON   = 'uabe_sync_bookmarket';
    const BATCH  = 'uabe_generate_batch_event';
    const TAX_AUTHOR    = 'uabe_author';
    const TAX_THEME     = 'uabe_theme';
    const TAX_CHARACTER = 'uabe_character';
    const SECTIONS = array('about','synopsis','background','plot','characters','events','ending');

    private static $syncing = false;

    public static function init() {
        add_action('init', array(__CLASS__, 'register_types'));
        add_action('init', array(__CLASS__, 'maybe_flush_rewrites'), 99);
        add_action('init', array(__CLASS__, 'maybe_schedule'));
        add_action('template_redirect', array(__CLASS__, 'legacy_book_redirect'), 1);
        add_action(self::CRON, array(__CLASS__, 'sync_bookmarket'));
        add_action(self::BATCH, array(__CLASS__, 'generate_batch'));
        add_action('uabe_generate_book_event', array(__CLASS__, 'generate_book'));
        add_action('transition_post_status', array(__CLASS__, 'on_listing_status'), 20, 3);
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
            'free_ai_api_key'  => '',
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
        // The legacy Pollinations endpoint stopped accepting unauthenticated generation requests.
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
                'name'=>'Книжкова енциклопедія','singular_name'=>'Книга','menu_name'=>'Енциклопедія книг',
                'add_new_item'=>'Додати книгу','edit_item'=>'Редагувати книгу','all_items'=>'Усі книги','search_items'=>'Шукати книги',
            ),
            'public'=>true,'show_in_rest'=>true,'has_archive'=>false,
            'rewrite'=>array('slug'=>'book','with_front'=>false),
            'menu_icon'=>'dashicons-book-alt',
            'supports'=>array('title','editor','excerpt','thumbnail','revisions'),
            'show_in_nav_menus'=>true,
        ));
        $tax = array(
            self::TAX_AUTHOR    => array('Автори','Автор','book-author'),
            self::TAX_THEME     => array('Теми й жанри','Тема','book-theme'),
            self::TAX_CHARACTER => array('Персонажі','Персонаж','book-character'),
        );
        foreach ($tax as $slug => $t) {
            register_taxonomy($slug, self::CPT, array(
                'labels'=>array('name'=>$t[0],'singular_name'=>$t[1],'search_items'=>'Шукати','add_new_item'=>'Додати','edit_item'=>'Редагувати'),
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
        if ($book && $book->post_status === 'publish') { wp_safe_redirect(get_permalink($book), 301); exit; }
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
        if (get_option('uabe_132_migration_done') !== '1') {
            self::create_pages();
            if (!empty($s['auto_generate'])) { self::queue_all_books(true, false); }
            wp_schedule_single_event(time() + 90, self::CRON);
            update_option('uabe_132_migration_done', '1', false);
        }
        // One-time catch-up for existing books that were never populated or remained partial.
        if (get_option('uabe_135_generation_migration_done') !== '1') {
            self::create_pages();
            if (!empty($s['auto_generate'])) {
                self::queue_all_books(true, false);
                self::schedule_batch(20);
            }
            update_option('uabe_135_generation_migration_done', '1', false);
        }
        // 1.3.7: repair the existing phrases page and retry incomplete books.
        if (get_option('uabe_137_page_generation_migration_done') !== '1') {
            self::create_pages();
            if (!empty($s['auto_generate'])) {
                self::queue_all_books(true, false);
                self::schedule_batch(20);
            }
            update_option('uabe_137_page_generation_migration_done', '1', false);
        }
        // 1.3.8: queue every published book that is missing any required encyclopedia section,
        // regardless of its old generation status.
        if (get_option('uabe_138_full_content_migration_done') !== '1') {
            self::create_pages();
            if (!empty($s['auto_generate'])) {
                self::queue_incomplete_books();
                self::schedule_batch(20);
                spawn_cron();
            }
            update_option('uabe_138_full_content_migration_done', '1', false);
        }
        // Continuous queue watchdog: recover interrupted work and restart missing cron events.
        self::recover_generation_queue();
    }

    private static function create_pages() {
        $s = self::settings(); $ch = array();
        $catalog = absint($s['catalog_page_id']) ? get_post(absint($s['catalog_page_id'])) : null;
        if (!$catalog || $catalog->post_type !== 'page') {
            $catalog = get_page_by_path('encyclopedia', OBJECT, 'page');
            if (!$catalog) {
                $id = wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Книжкова енциклопедія','post_name'=>'encyclopedia','post_content'=>'[ua_book_catalog]'));
                $catalog = !is_wp_error($id) ? get_post($id) : null;
            }
        }
        if ($catalog && $catalog->post_type === 'page') {
            if (!has_shortcode($catalog->post_content, 'ua_book_catalog')) {
                wp_update_post(array('ID'=>$catalog->ID,'post_content'=>trim($catalog->post_content) . "\n\n[ua_book_catalog]"));
            }
            $ch['catalog_page_id'] = (int)$catalog->ID;
        }

        $phrases = absint($s['phrases_page_id']) ? get_post(absint($s['phrases_page_id'])) : null;
        if (!$phrases || $phrases->post_type !== 'page') {
            $phrases = get_page_by_path('winged-phrases', OBJECT, 'page');
            if (!$phrases) {
                $id = wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Крилаті фрази з книг','post_name'=>'winged-phrases','post_content'=>'[ua_winged_phrases]'));
                $phrases = !is_wp_error($id) ? get_post($id) : null;
            }
        }
        if ($phrases && $phrases->post_type === 'page') {
            // Repair an existing page too: a stored page ID without the shortcode rendered no phrases.
            if (!has_shortcode($phrases->post_content, 'ua_winged_phrases')) {
                wp_update_post(array('ID'=>$phrases->ID,'post_content'=>trim($phrases->post_content) . "\n\n[ua_winged_phrases]"));
            }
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
        if (empty($s['clean_titles'])) { return array($t, $author); }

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

    /** trim() з багатобайтовими символами псує UTF-8 — обрізаємо регуляркою. */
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

    /* ---------------- Синхронізація оголошень ---------------- */

    public static function on_listing_status($new, $old, $post) {
        if (self::$syncing || !$post) { return; }
        $s = self::settings();
        if ($post->post_type !== sanitize_key($s['listing_post_type']) || $new !== 'publish') { return; }
        $id = (int)$post->ID;
        // Мета HivePress пишеться після зміни статусу — обробляємо в кінці запиту
        add_action('shutdown', function () use ($id) { UABE_Core::sync_listing($id); });
    }

    /** @return array|null [book_id, created] */
    public static function sync_listing($listing_id, $s = null) {
        $s = $s ?: self::settings();
        if (get_post_status($listing_id) !== 'publish') { return null; }
        $raw = get_the_title($listing_id);
        if (trim(wp_strip_all_tags($raw)) === '') { return null; }
        list($title, $author) = self::clean_listing_title($raw, self::listing_author($listing_id, $s));
        self::$syncing = true;
        $created = false;
        $book_id = self::find_canonical($title, $author, $listing_id);
        if (!$book_id) {
            $book_id = wp_insert_post(array('post_type'=>self::CPT,'post_status'=>'publish','post_title'=>$title,'post_content'=>'','post_excerpt'=>''));
            if (is_wp_error($book_id) || !$book_id) { self::$syncing = false; return null; }
            update_post_meta($book_id, '_uabe_title_key', self::normalize($title));
            self::set_author($book_id, $author);
            update_post_meta($book_id, '_uabe_generation_status', 'new');
            $created = true;
            self::match_cached_films($book_id);
            self::reindex($book_id);
        } elseif ($author !== '' && get_post_meta($book_id, '_uabe_author', true) === '') {
            self::set_author($book_id, $author);
        }
        $ids = get_post_meta($book_id, '_uabe_listing_ids', true);
        $ids = is_array($ids) ? array_map('intval', $ids) : array();
        if (!in_array((int)$listing_id, $ids, true)) { $ids[] = (int)$listing_id; update_post_meta($book_id, '_uabe_listing_ids', array_values(array_unique($ids))); }

        $thumb = get_post_thumbnail_id($listing_id);
        if (!$thumb) {
            $att = get_posts(array('post_type'=>'attachment','post_mime_type'=>'image','post_parent'=>$listing_id,'numberposts'=>1,'orderby'=>'menu_order ID','order'=>'ASC','fields'=>'ids'));
            $thumb = $att ? (int)$att[0] : 0;
        }
        $ldate = get_post_field('post_date_gmt', $listing_id);
        $cdate = get_post_meta($book_id, '_uabe_cover_listing_date', true);
        if ($thumb && !get_post_meta($book_id, '_uabe_cover_manual', true) && (!$cdate || strcmp((string)$ldate, (string)$cdate) > 0)) {
            set_post_thumbnail($book_id, $thumb);
            update_post_meta($book_id, '_uabe_cover_listing_date', $ldate);
        }
        if (absint(get_post_meta($listing_id, '_uabe_book_id', true)) !== (int)$book_id) { update_post_meta($listing_id, '_uabe_book_id', $book_id); }
        self::$syncing = false;
        if ($created && !empty($s['auto_generate'])) { self::queue_book($book_id); }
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
        $page = 1; $processed = 0; $created = 0;
        do {
            $q = new WP_Query(array('post_type'=>$type,'post_status'=>'publish','posts_per_page'=>200,'paged'=>$page,'fields'=>'ids','orderby'=>'ID','order'=>'ASC','update_post_term_cache'=>false));
            foreach ($q->posts as $lid) {
                $r = self::sync_listing($lid, $s);
                if ($r) { $processed++; if ($r[1]) { $created++; } }
            }
            $max = (int)$q->max_num_pages; $page++;
        } while ($page <= $max && $page <= 100);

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
            if (is_scalar($v) && $v !== '') { return self::term_or_text($v); }
        }
        foreach ((array)get_post_meta($listing_id) as $mk => $vals) {
            if (preg_match('/(^|_)(author|writer|avtor|автор)/iu', $mk) && !empty($vals[0]) && is_scalar($vals[0])) { return self::term_or_text($vals[0]); }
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
        if (is_numeric($v)) { $t = get_term((int)$v); if ($t && !is_wp_error($t)) { return sanitize_text_field($t->name); } }
        return sanitize_text_field((string)$v);
    }

    public static function set_author($book_id, $author) {
        $author = sanitize_text_field((string)$author);
        update_post_meta($book_id, '_uabe_author', $author);
        update_post_meta($book_id, '_uabe_author_key', self::normalize($author));
        wp_set_object_terms($book_id, $author !== '' ? array($author) : array(), self::TAX_AUTHOR, false);
    }

    private static function find_canonical($title, $author, $listing_id = 0) {
        $ov = $listing_id ? absint(get_post_meta($listing_id, '_uabe_book_id', true)) : 0;
        if ($ov && get_post_type($ov) === self::CPT && get_post_status($ov) !== 'trash') { return $ov; }
        $tk = self::normalize($title); $ak = self::normalize($author);
        if ($tk === '') { return 0; }
        $q = get_posts(array('post_type'=>self::CPT,'post_status'=>array('publish','draft','private','pending'),'numberposts'=>5,'fields'=>'ids','meta_query'=>array(array('key'=>'_uabe_title_key','value'=>$tk))));
        if (!$q) { return 0; }
        foreach ($q as $id) { if ((string)get_post_meta($id, '_uabe_author_key', true) === $ak) { return (int)$id; } }
        foreach ($q as $id) {
            $bk = (string)get_post_meta($id, '_uabe_author_key', true);
            if ($ak === '' || $bk === '') { return (int)$id; }
            $a1 = explode(' ', $ak); $a2 = explode(' ', $bk);
            $l1 = end($a1); $l2 = end($a2);
            if ($l1 === $l2 && mb_strlen($l1) >= 4) { return (int)$id; } // «Т. Шевченко» = «Тарас Шевченко»
        }
        return 0;
    }

    /* ---------------- Наповнення сторінок ---------------- */

    public static function queue_book($id) {
        update_post_meta($id, '_uabe_generation_status', 'queued');
        self::schedule_batch(60);
    }

    public static function schedule_batch($delay = 60) {
        $next = wp_next_scheduled(self::BATCH);
        if ($next && $next < time() - 60) {
            wp_unschedule_event($next, self::BATCH);
            $next = false;
        }
        if (!$next) { wp_schedule_single_event(time() + max(5, absint($delay)), self::BATCH); }
    }

    /** Recover abandoned processing records and ensure a pending batch has a live cron event. */
    public static function recover_generation_queue() {
        if (get_transient('uabe_queue_watchdog')) { return; }
        set_transient('uabe_queue_watchdog', 1, 60);
        $processing = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids',
            'meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>'processing')),
        ));
        foreach ($processing as $id) {
            $attempt = absint(get_post_meta($id, '_uabe_last_attempt', true));
            if (!$attempt || $attempt < time() - 15 * MINUTE_IN_SECONDS) {
                update_post_meta($id, '_uabe_generation_status', 'queued');
            }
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
        $ids = get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','meta_query'=>array('relation'=>'OR',
            array('key'=>'_uabe_generation_status','compare'=>'NOT EXISTS'),
            array('key'=>'_uabe_generation_status','value'=>$statuses,'compare'=>'IN'),
        )));
        foreach ($ids as $id) { update_post_meta($id, '_uabe_generation_status', 'queued'); }
        if ($ids) { self::schedule_batch(10); }
        return count($ids);
    }

    /**
     * Queue all published books missing one or more of the seven required text sections.
     * This checks actual content, not only the historical status flag.
     */
    public static function queue_incomplete_books() {
        $ids = get_posts(array(
            'post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,
            'fields'=>'ids','orderby'=>'ID','order'=>'ASC',
        ));
        $queued = 0;
        foreach ($ids as $id) {
            $missing = false;
            foreach (self::SECTIONS as $field) {
                if (trim((string)get_post_meta($id, '_uabe_' . $field, true)) === '') {
                    $missing = true;
                    break;
                }
            }
            if ($missing) {
                update_post_meta($id, '_uabe_generation_status', 'queued');
                $queued++;
            }
        }
        if ($queued) { self::schedule_batch(10); }
        return $queued;
    }

    public static function queued_count() {
        $q = new WP_Query(array('post_type'=>self::CPT,'post_status'=>'publish','posts_per_page'=>1,'fields'=>'ids','meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>'queued'))));
        return (int)$q->found_posts;
    }

    public static function generate_batch() {
        // add_option() provides an atomic lock across concurrent WP-Cron requests.
        $lock_key = 'uabe_batch_lock_option';
        $locked_at = absint(get_option($lock_key, 0));
        if ($locked_at && $locked_at > time() - 15 * MINUTE_IN_SECONDS) { return 0; }
        if ($locked_at) { delete_option($lock_key); }
        if (!add_option($lock_key, time(), '', false)) { return 0; }
        $processed = 0;
        try {
            if (function_exists('set_time_limit')) { @set_time_limit(600); }
            $s = self::settings();
            $limit = max(1, min(10, absint($s['batch_size'])));
            $ids = get_posts(array(
                'post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>$limit,
                'fields'=>'ids','orderby'=>'ID','order'=>'ASC',
                'meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>'queued')),
            ));
            foreach ($ids as $id) {
                try {
                    $result = self::generate_book($id);
                    if (is_wp_error($result)) {
                        update_post_meta($id, '_uabe_last_error', $result->get_error_message());
                    } else {
                        delete_post_meta($id, '_uabe_last_error');
                    }
                } catch (Throwable $error) {
                    update_post_meta($id, '_uabe_generation_status', 'error');
                    update_post_meta($id, '_uabe_last_error', sanitize_text_field($error->getMessage()));
                }
                $processed++;
            }
        } finally {
            delete_option($lock_key);
            if (self::queued_count()) {
                self::schedule_batch(5);
                if (!defined('DOING_CRON') || !DOING_CRON) { spawn_cron(); }
            }
        }
        return $processed;
    }

    /**
     * Наповнити книгу. Ручні правки адміністратора не перезаписуються ніколи.
     * $force — перезаписати автоматично створені розділи.
     */
    public static function generate_book($id, $force = false) {
        $id = absint($id);
        if (!$id || get_post_type($id) !== self::CPT) { return new WP_Error('uabe_book', 'Книгу не знайдено.'); }
        update_post_meta($id, '_uabe_generation_status', 'processing');
        update_post_meta($id, '_uabe_last_attempt', time());

        $title     = get_the_title($id);
        $author    = (string)get_post_meta($id, '_uabe_author', true);
        $manual    = get_post_meta($id, '_uabe_manual_fields', true);
        $manual    = is_array($manual) ? $manual : array();
        $prev_mode = (string)get_post_meta($id, '_uabe_ai_mode', true);
        $fields = array(); $source_urls = array(); $quotes = array(); $cover_url = ''; $biblio = array();

        // 1. Відкриті джерела (без ключів)
        $sources = UABE_Sources::research($title, $author);
        foreach ($sources as $src) {
            if (!empty($src['url'])) { $source_urls[] = $src['url']; }
            if (!$cover_url && !empty($src['image'])) { $cover_url = $src['image']; }
            if ($author === '' && !empty($src['authors'][0])) { $author = sanitize_text_field($src['authors'][0]); }
            switch ($src['source']) {
                case 'Українська Вікіпедія':
                    if (!empty($src['extract'])) { $fields['about'] = $src['extract']; }
                    foreach ((array)$src['sections'] as $k => $v) { $fields[$k] = $v; }
                    break;
                case 'Українські Вікіцитати':
                    $quotes = array_merge($quotes, (array)$src['quotes']);
                    break;
                case 'Google Books':
                    if (empty($fields['synopsis']) && !empty($src['description']) && mb_strlen($src['description']) > 80) { $fields['synopsis'] = $src['description']; }
                    if (!empty($src['publisher'])) { $biblio['publisher'] = 'Видавець: ' . sanitize_text_field($src['publisher']); }
                    if (!empty($src['publishedDate'])) { $biblio['year'] = 'Рік видання: ' . sanitize_text_field($src['publishedDate']); }
                    if (!empty($src['pages'])) { $biblio['pages'] = 'Сторінок: ' . absint($src['pages']); }
                    break;
                case 'Open Library':
                    if (!empty($src['first_publish_year'])) { $biblio['first'] = 'Перше видання: ' . absint($src['first_publish_year']); }
                    break;
            }
        }
        if ($biblio) { update_post_meta($id, '_uabe_biblio', array_values($biblio)); }

        // 2. AI: платний ключ → якщо нема, безкоштовний endpoint → якщо нема, лише джерела
        $mode = UABE_AI::mode();
        $ai = null;
        if ($mode !== 'none') {
            $ai = UABE_AI::generate($title, $author, $sources, $quotes, $mode);
            if (is_wp_error($ai)) {
                update_post_meta($id, '_uabe_ai_error', $ai->get_error_message());
                $ai = null;
            } else {
                delete_post_meta($id, '_uabe_ai_error');
                update_post_meta($id, '_uabe_ai_mode', $mode);
                if ($author === '' && !empty($ai['author'])) { $author = $ai['author']; }
                foreach (self::SECTIONS as $f) {
                    if (!empty($ai[$f]) && ($mode === 'paid' || empty($fields[$f]))) { $fields[$f] = $ai[$f]; }
                }
                // AI may explain a quote already found in a source, but must never invent a new quote.
                foreach ((array)$ai['quotes'] as $aq) {
                    foreach ($quotes as $qi => $q) {
                        if (self::normalize($q['text']) === self::normalize($aq['text'])) {
                            if (empty($q['meaning']) && !empty($aq['meaning'])) { $quotes[$qi]['meaning'] = $aq['meaning']; }
                            if (empty($q['context']) && !empty($aq['context'])) { $quotes[$qi]['context'] = $aq['context']; }
                            break;
                        }
                    }
                }
                if (!empty($ai['themes'])) { wp_set_object_terms($id, $ai['themes'], self::TAX_THEME, true); }
                if (!empty($ai['character_names'])) { wp_set_object_terms($id, $ai['character_names'], self::TAX_CHARACTER, true); }
            }
        }
        if ($author !== '' && get_post_meta($id, '_uabe_author', true) === '') { self::set_author($id, $author); }

        // 3. Збереження
        $upgrade = ($ai && $mode === 'paid' && $prev_mode !== 'paid'); // ключ додано пізніше — покращити старий текст
        foreach (self::SECTIONS as $f) {
            if (empty($fields[$f]) || in_array($f, $manual, true)) { continue; }
            $cur = (string)get_post_meta($id, '_uabe_' . $f, true);
            if ($cur === '' || $force || $upgrade) { update_post_meta($id, '_uabe_' . $f, sanitize_textarea_field($fields[$f])); }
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
        if ($cover_url && !get_post_meta($id, '_uabe_cover_url', true)) { update_post_meta($id, '_uabe_cover_url', esc_url_raw($cover_url)); }
        $old_src = get_post_meta($id, '_uabe_sources', true);
        update_post_meta($id, '_uabe_sources', array_values(array_unique(array_filter(array_merge(is_array($old_src) ? $old_src : array(), $source_urls)))));

        $filled = 0;
        foreach (self::SECTIONS as $f) { if ((string)get_post_meta($id, '_uabe_' . $f, true) !== '') { $filled++; } }
        $phr = get_post_meta($id, '_uabe_phrases', true);
        self::reindex($id);
        if ($filled === 0 && empty($phr)) {
            update_post_meta($id, '_uabe_generation_status', $mode === 'none' ? 'needs_api_key' : ($sources ? 'needs_editorial_content' : 'no_sources'));
            return new WP_Error('uabe_no_content', $mode === 'none' ? 'Відкриті джерела не дали достатньо матеріалу для статті. Потрібен API-ключ AI (можна використати безкоштовний тариф) для повного наповнення.' : 'AI та відкриті джерела не дали достатньо підтверджених відомостей. Потрібна редакторська перевірка.');
        }
        update_post_meta($id, '_uabe_generated_at', time());
        update_post_meta($id, '_uabe_generation_status', $filled === count(self::SECTIONS) ? 'complete' : ($mode === 'none' ? 'needs_api_key' : 'partial'));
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
            return new WP_Error('uabe_films_url', 'Джерело екранізацій має бути https://bookmarket.pp.ua/films/.');
        }
        if (!class_exists('DOMDocument')) { return new WP_Error('uabe_dom', 'На сервері не ввімкнено PHP-розширення DOM.'); }
        $catalog = array(); $seen = array();
        for ($page = 1; $page <= 15; $page++) {
            $url = $page === 1 ? $base : trailingslashit($base) . 'page/' . $page . '/';
            $res = wp_remote_get($url, array('timeout'=>25,'redirection'=>3,'headers'=>array('User-Agent'=>'Mozilla/5.0 UA-Book-Encyclopedia')));
            if (is_wp_error($res)) { if ($page === 1) { return $res; } break; }
            if (200 !== (int)wp_remote_retrieve_response_code($res)) { if ($page === 1) { return new WP_Error('uabe_films_http', 'Не вдалося завантажити каталог екранізацій.'); } break; }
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
        foreach (self::title_index() as $tk => $row) { // відсортовано від найдовших назв
            if (mb_strlen($tk) >= 4 && strpos($n, ' ' . $tk . ' ') !== false) { return (int)$row[0]; }
        }
        return 0;
    }

    /** [title_key => [id, title]] — для перелінковки, кеш 12 год. */
    public static function title_index() {
        $idx = get_transient('uabe_title_index');
        if (is_array($idx)) { return $idx; }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_uabe_title_key' WHERE p.post_type=%s AND p.post_status='publish' LIMIT 5000",
            self::CPT
        ));
        $idx = array();
        foreach ((array)$rows as $r) { if ($r->meta_value !== '' && !isset($idx[$r->meta_value])) { $idx[$r->meta_value] = array((int)$r->ID, $r->post_title); } }
        uksort($idx, function ($a, $b) { return mb_strlen($b) - mb_strlen($a); });
        set_transient('uabe_title_index', $idx, 12 * HOUR_IN_SECONDS);
        return $idx;
    }

    public static function grid_query_compat($args, $settings = array(), $runtime = array()) {
        if (!empty($settings['uabe_book_catalog']) || !empty($runtime['uabe_book_catalog'])) { $args['post_type'] = self::CPT; }
        return $args;
    }
}
