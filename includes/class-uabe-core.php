<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Core {
    const CPT = 'ua_book_record';
    const OPTION = 'uabe_settings';
    const CRON = 'uabe_sync_bookmarket';
    private static $rendering = false;

    public static function init() {
        add_action('init', array(__CLASS__, 'register_cpt'));
        add_action('init', array(__CLASS__, 'maybe_flush_rewrites'), 99);
        add_action('template_redirect', array(__CLASS__, 'legacy_book_redirect'), 1);
        add_action('init', array(__CLASS__, 'shortcodes'));
        add_action('init', array(__CLASS__, 'maybe_schedule'));
        add_action(self::CRON, array(__CLASS__, 'sync_bookmarket'));
        add_action('uabe_generate_book_event', array(__CLASS__, 'generate_book'));
        add_action('uabe_generate_batch_event', array(__CLASS__, 'generate_batch'));
        add_action('admin_menu', array(__CLASS__, 'admin_menu'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
        add_action('admin_post_uabe_sync', array(__CLASS__, 'admin_sync'));
        add_action('admin_post_uabe_generate', array(__CLASS__, 'admin_generate'));
        add_action('admin_post_uabe_import_films', array(__CLASS__, 'admin_import_films'));
        add_action('admin_post_uabe_generate_all', array(__CLASS__, 'admin_generate_all'));
        add_action('admin_post_uabe_test_ai', array(__CLASS__, 'admin_test_ai'));
        add_filter('the_content', array(__CLASS__, 'single_content'), 30);
        add_filter('manage_' . self::CPT . '_posts_columns', array(__CLASS__, 'columns'));
        add_action('manage_' . self::CPT . '_posts_custom_column', array(__CLASS__, 'column_content'), 10, 2);
        add_action('save_post_' . self::CPT, array(__CLASS__, 'save_book_meta'), 10, 2);
        add_action('add_meta_boxes', array(__CLASS__, 'add_meta_boxes'));
        add_action('save_post', array(__CLASS__, 'save_listing_override'), 10, 2);
        add_action('wp_enqueue_scripts', array(__CLASS__, 'assets'));
        add_filter('uacpg_query_args', array(__CLASS__, 'grid_query_compat'), 10, 3);
        if (UABE_EDITION !== 'wporg' && class_exists('UABE_PayBox')) { UABE_PayBox::init(); }
        if (UABE_EDITION !== 'wporg' && class_exists('UABE_Updater')) { UABE_Updater::init(); }
    }

    public static function defaults() {
        return array(
            'bookmarket_url' => 'https://bookmarket.pp.ua/',
            'films_url' => 'https://bookmarket.pp.ua/films/',
            'listing_post_type' => 'hp_listing',
            'author_meta_key' => '',
            'auto_sync' => 1,
            'auto_generate' => 1,
            'grid_preset_id' => 0,
            'catalog_page_id' => 0,
            'phrases_page_id' => 0,
            'last_sync' => 0,
            'last_error' => '',
            'ai_enabled' => 0,
            'ai_endpoint' => 'https://api.openai.com/v1/chat/completions',
            'ai_model' => 'gpt-4.1-mini',
            'ai_api_key' => '',
            'ai_temperature' => 0.4,
            'ai_max_tokens' => 7000,
            'ai_timeout' => 120,
        );
    }

    public static function settings() {
        return wp_parse_args(get_option(self::OPTION, array()), self::defaults());
    }

    public static function register_cpt() {
        register_post_type(self::CPT, array(
            'labels' => array(
                'name' => 'Книжкова енциклопедія',
                'singular_name' => 'Книга',
                'add_new_item' => 'Додати книгу',
                'edit_item' => 'Редагувати книгу',
                'all_items' => 'Усі книги',
            ),
            'public' => true,
            'show_in_rest' => true,
            'has_archive' => false,
            'rewrite' => array('slug' => 'book', 'with_front' => false),
            'menu_icon' => 'dashicons-book-alt',
            'supports' => array('title', 'editor', 'excerpt', 'thumbnail', 'revisions'),
            'show_in_nav_menus' => true,
        ));
    }

    /** Flush rewrite rules once after upgrading the book URL base. */
    public static function maybe_flush_rewrites() {
        if (get_option('uabe_book_rewrite_version') !== '2') {
            flush_rewrite_rules(false);
            update_option('uabe_book_rewrite_version', '2', false);
        }
    }

    /** Preserve legacy /encyclopedia/{book}/ links after moving books to /book/{book}/. */
    public static function legacy_book_redirect() {
        if (is_admin() || is_preview() || (defined('REST_REQUEST') && REST_REQUEST)) { return; }
        $path = trim((string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
        if (!preg_match('#^encyclopedia/([^/]+)/?$#', $path, $matches)) { return; }
        $book = get_page_by_path(sanitize_title($matches[1]), OBJECT, self::CPT);
        if (!$book || $book->post_status !== 'publish') { return; }
        $target = get_permalink($book);
        if ($target) {
            wp_safe_redirect($target, 301);
            exit;
        }
    }

    public static function activate() {
        self::register_cpt();
        self::create_pages();
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 300, 'twicedaily', self::CRON);
        }
        flush_rewrite_rules();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::CRON);
        flush_rewrite_rules();
    }

    public static function maybe_schedule() {
        $s = self::settings();
        if (!empty($s['auto_sync']) && !wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 600, 'twicedaily', self::CRON);
        } elseif (empty($s['auto_sync']) && wp_next_scheduled(self::CRON)) {
            wp_clear_scheduled_hook(self::CRON);
        }
    }

    private static function create_pages() {
        $s = self::settings();
        if (empty($s['catalog_page_id']) || !get_post($s['catalog_page_id'])) {
            $existing = get_page_by_path('encyclopedia',OBJECT,'page');
            $id = $existing ? $existing->ID : wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Книжкова енциклопедія','post_name'=>'encyclopedia','post_content'=>'[ua_book_catalog]'));
            if (!is_wp_error($id) && $id) { $s['catalog_page_id'] = $id; }
        }
        if (empty($s['phrases_page_id']) || !get_post($s['phrases_page_id'])) {
            $existing = get_page_by_path('winged-phrases',OBJECT,'page');
            $id = $existing ? $existing->ID : wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Крилаті фрази з книг','post_name'=>'winged-phrases','post_content'=>'[ua_winged_phrases]'));
            if (!is_wp_error($id) && $id) { $s['phrases_page_id'] = $id; }
        }
        update_option(self::OPTION, $s, false);
    }

    public static function shortcodes() {
        add_shortcode('ua_book_catalog', array(__CLASS__, 'catalog_shortcode'));
        add_shortcode('ua_winged_phrases', array(__CLASS__, 'phrases_shortcode'));
        add_shortcode('ua_book_grid', array(__CLASS__, 'catalog_shortcode'));
    }

    public static function assets() {
        wp_register_style('uabe-public', UABE_URL . 'assets/css/public.css', array(), UABE_VERSION);
        wp_register_script('uabe-public', UABE_URL . 'assets/js/public.js', array(), UABE_VERSION, true);
    }

    public static function catalog_shortcode($atts = array()) {
        $atts = shortcode_atts(array('view'=>'auto','columns'=>3,'count'=>-1), $atts, 'ua_book_catalog');
        $s = self::settings();
        if ($atts['view'] === 'grid' && !empty($s['grid_preset_id']) && class_exists('UACPG_Renderer') && function_exists('uacpg_is_pro') && uacpg_is_pro()) {
            return UACPG_Renderer::render_grid(absint($s['grid_preset_id']), array('post_type'=>self::CPT));
        }
        $search = isset($_GET['uabe_q']) ? sanitize_text_field(wp_unslash($_GET['uabe_q'])) : '';
        $args = array('post_type'=>self::CPT,'post_status'=>'publish','posts_per_page'=>max(-1,(int)$atts['count']),'orderby'=>'title','order'=>'ASC','no_found_rows'=>false);
        if ($search !== '') {
            $args['meta_query'] = array('relation'=>'OR',
                array('key'=>'_uabe_author','value'=>$search,'compare'=>'LIKE'),
                array('key'=>'_uabe_title_key','value'=>self::normalize($search),'compare'=>'LIKE')
            );
        }
        $q = new WP_Query($args);
        wp_enqueue_style('uabe-public');
        $html = '<div class="uabe-catalog-wrap"><form class="uabe-search" method="get" action="' . esc_url(get_permalink()) . '"><label class="screen-reader-text" for="uabe-q">Пошук книги або автора</label><input id="uabe-q" type="search" name="uabe_q" value="' . esc_attr($search) . '" placeholder="Назва книги або автор"><button type="submit">Знайти</button>';
        if ($search !== '') { $html .= '<a href="' . esc_url(remove_query_arg('uabe_q')) . '">Скинути</a>'; }
        $html .= '</form><p class="uabe-results-count">Знайдено книг: ' . absint($q->found_posts) . '</p>';
        $html .= '<div class="uabe-catalog uabe-cols-' . min(5,max(1,absint($atts['columns']))) . '">';
        while ($q->have_posts()) {
            $q->the_post();
            $id = get_the_ID(); $cover = get_the_post_thumbnail_url($id, 'medium'); $author = get_post_meta($id, '_uabe_author', true);
            $listings = get_post_meta($id,'_uabe_listing_ids',true); $listing_count = is_array($listings) ? count($listings) : 0;
            $html .= '<article class="uabe-book-card"><a class="uabe-cover-link" href="' . esc_url(get_permalink($id)) . '">';
            if ($cover) { $html .= '<img loading="lazy" src="' . esc_url($cover) . '" alt="' . esc_attr(get_the_title()) . '">'; }
            else { $html .= '<span class="uabe-no-cover" aria-hidden="true">📖</span>'; }
            $html .= '</a><h3><a href="' . esc_url(get_permalink($id)) . '">' . esc_html(get_the_title()) . '</a></h3>';
            if ($author) { $html .= '<p class="uabe-author">' . esc_html($author) . '</p>'; }
            $summary = get_post_meta($id,'_uabe_synopsis',true);
            if (!$summary) { $summary = get_post_meta($id,'_uabe_about',true); }
            if ($summary) { $html .= '<p class="uabe-card-summary">' . esc_html(wp_trim_words(wp_strip_all_tags($summary),32,'…')) . '</p>'; }
            $html .= '<p class="uabe-card-meta">' . sprintf(esc_html(_n('%s оголошення','%s оголошень',$listing_count,'ua-book-encyclopedia')), number_format_i18n($listing_count)) . '</p><a class="uabe-read-more" href="' . esc_url(get_permalink($id)) . '">Повна сторінка книги →</a></article>';
        }
        wp_reset_postdata();
        if (!$q->have_posts() && $search !== '') { $html .= '<p class="uabe-no-results">За цим запитом книг не знайдено.</p>'; }
        $html .= '</div></div>';
        return $html;
    }

    public static function phrases_shortcode() {
        $q = new WP_Query(array('post_type'=>self::CPT,'post_status'=>'publish','posts_per_page'=>-1,'orderby'=>'title','order'=>'ASC','meta_query'=>array(array('key'=>'_uabe_phrases','compare'=>'EXISTS'))));
        wp_enqueue_style('uabe-public'); wp_enqueue_script('uabe-public');
        $html = '<div class="uabe-phrases">';
        while ($q->have_posts()) {
            $q->the_post();
            $id = get_the_ID(); $author = get_post_meta($id,'_uabe_author',true);
            $phrases = get_post_meta($id,'_uabe_phrases',true);
            if (!is_array($phrases) || !$phrases) { continue; }
            $html .= '<section class="uabe-phrase-book"><button class="uabe-phrase-toggle" type="button" aria-expanded="false"><span>' . esc_html(get_the_title()) . ($author ? ' — ' . esc_html($author) : '') . '</span><span aria-hidden="true">＋</span></button><div class="uabe-phrase-panel" hidden>';
            foreach ($phrases as $phrase) {
                if (is_array($phrase) && !empty($phrase['text'])) {
                    $html .= '<blockquote><p>' . esc_html($phrase['text']) . '</p>';
                    if (!empty($phrase['context'])) { $html .= '<cite>' . esc_html($phrase['context']) . '</cite>'; }
                    $html .= '</blockquote>';
                }
            }
            $html .= '<p><a href="' . esc_url(get_permalink($id)) . '">Сторінка книги</a></p>' . self::listing_links($id) . '</div></section>';
        }
        wp_reset_postdata();
        $html .= '</div>';
        return $html;
    }

    public static function single_content($content) {
        if (!is_singular(self::CPT) || !in_the_loop() || !is_main_query() || self::$rendering) { return $content; }
        self::$rendering = true;
        $id = get_the_ID();
        $author = get_post_meta($id,'_uabe_author',true);
        $about = get_post_meta($id,'_uabe_about',true);
        $synopsis = get_post_meta($id,'_uabe_synopsis',true);
        $background = get_post_meta($id,'_uabe_background',true);
        $plot = get_post_meta($id,'_uabe_plot',true);
        $characters = get_post_meta($id,'_uabe_characters',true);
        $events = get_post_meta($id,'_uabe_events',true);
        $ending = get_post_meta($id,'_uabe_ending',true);
        $phrases = get_post_meta($id,'_uabe_phrases',true);
        $films = get_post_meta($id,'_uabe_films',true);
        $sources = get_post_meta($id,'_uabe_sources',true);
        $html = '<div class="uabe-detail">';
        if ($content !== '') { $html .= '<div class="uabe-original-content">' . $content . '</div>'; }
        if ($author) { $html .= '<p class="uabe-author">Автор: ' . esc_html($author) . '</p>'; }
        if (has_post_thumbnail($id)) { $html .= '<div class="uabe-detail-cover">' . get_the_post_thumbnail($id,'large') . '</div>'; }
        if ($about) { $html .= '<section class="uabe-section"><h2>Про книгу</h2><div>' . wp_kses_post(wpautop($about)) . '</div></section>'; }
        if ($synopsis) { $html .= '<section class="uabe-section"><h2>Короткий опис</h2><div>' . wp_kses_post(wpautop($synopsis)) . '</div></section>'; }
        if ($background) { $html .= '<section class="uabe-section"><h2>Передумови та історія створення</h2><div>' . wp_kses_post(wpautop($background)) . '</div></section>'; }
        if ($plot) { $html .= '<section class="uabe-section"><h2>Переказ сюжету</h2><div>' . wp_kses_post(wpautop($plot)) . '</div></section>'; }
        if ($characters) { $html .= '<section class="uabe-section"><h2>Головні персонажі</h2><div>' . wp_kses_post(wpautop($characters)) . '</div></section>'; }
        if ($events) { $html .= '<section class="uabe-section"><h2>Основні події</h2><div>' . wp_kses_post(wpautop($events)) . '</div></section>'; }
        if ($ending) { $html .= '<section class="uabe-section"><h2>Фінал книги</h2><div>' . wp_kses_post(wpautop($ending)) . '</div></section>'; }
        if (is_array($phrases) && $phrases) {
            $html .= '<section class="uabe-section"><h2>Крилаті фрази</h2>';
            foreach ($phrases as $p) { if (!empty($p['text'])) { $html .= '<blockquote><p>' . esc_html($p['text']) . '</p>' . (!empty($p['context']) ? '<cite>' . esc_html($p['context']) . '</cite>' : '') . '</blockquote>'; } }
            $html .= '<p><a href="' . esc_url(home_url('/winged-phrases/')) . '">Усі крилаті фрази з книг →</a></p></section>';
        }
        if (is_array($films) && $films) {
            $html .= '<section class="uabe-section"><h2>Екранізації з BookMarket</h2><div class="uabe-films">';
            foreach ($films as $film) {
                if (empty($film['url'])) { continue; }
                $html .= '<a class="uabe-film" href="' . esc_url($film['url']) . '" target="_blank" rel="noopener noreferrer">';
                if (!empty($film['image'])) { $html .= '<img loading="lazy" src="' . esc_url($film['image']) . '" alt="' . esc_attr($film['title'] ?? '') . '">'; }
                $html .= '<span>' . esc_html($film['title'] ?? 'Екранізація') . '</span><strong>Відкрити відео ↗</strong></a>';
            }
            $html .= '</div></section>';
        }
        $html .= '<section class="uabe-section uabe-buy"><h2>Де придбати цю книгу</h2>' . self::listing_links($id) . '</section>';
        if (is_array($sources) && $sources) {
            $html .= '<section class="uabe-sources"><h2>Джерела</h2><ul>';
            foreach ($sources as $source) { if (is_string($source) && wp_http_validate_url($source)) { $html .= '<li><a href="' . esc_url($source) . '" target="_blank" rel="noopener noreferrer">' . esc_html(wp_parse_url($source,PHP_URL_HOST)) . '</a></li>'; } }
            $html .= '</ul></section>';
        }
        $html .= '</div>';
        self::$rendering = false;
        return $html;
    }

    private static function listing_links($book_id) {
        $ids = get_post_meta($book_id,'_uabe_listing_ids',true);
        if (!is_array($ids) || !$ids) { return '<p>Наразі активних оголошень цієї книги немає.</p>'; }
        $html = '<ul class="uabe-listings">';
        foreach (array_unique(array_map('absint',$ids)) as $listing_id) {
            $p = get_post($listing_id);
            if (!$p || $p->post_status !== 'publish') { continue; }
            $price = self::listing_price($listing_id);
            $html .= '<li><a href="' . esc_url(get_permalink($listing_id)) . '" target="_blank" rel="noopener noreferrer">' . esc_html(get_the_title($listing_id)) . '</a>';
            if ($price !== '') { $html .= ' <span class="uabe-price">' . esc_html($price) . '</span>'; }
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    private static function listing_price($id) {
        $keys = array('_price','hp_price','price');
        foreach ($keys as $key) { $v = get_post_meta($id,$key,true); if ($v !== '' && is_scalar($v)) { return is_numeric($v) ? number_format_i18n((float)$v,0) . ' грн' : sanitize_text_field($v); } }
        $all = get_post_meta($id);
        foreach ($all as $key=>$values) { if (stripos($key,'price') !== false && !empty($values[0]) && is_scalar($values[0])) { return sanitize_text_field((string)$values[0]); } }
        return '';
    }

    public static function sync_bookmarket() {
        $s = self::settings();
        $type = sanitize_key($s['listing_post_type']);
        $page = 1; $processed = 0; $created = 0; $linked = 0;
        do {
            $q = new WP_Query(array('post_type'=>$type,'post_status'=>'publish','posts_per_page'=>100,'paged'=>$page,'fields'=>'ids','orderby'=>'date','order'=>'DESC','no_found_rows'=>false));
            foreach ($q->posts as $listing_id) {
                $title = trim(wp_strip_all_tags(get_the_title($listing_id)));
                if ($title === '') { continue; }
                $author = self::listing_author($listing_id, $s);
                $book_id = self::find_canonical($title, $author, $listing_id);
                if (!$book_id) {
                    $book_id = wp_insert_post(array('post_type'=>self::CPT,'post_status'=>'publish','post_title'=>$title,'post_content'=>'','post_excerpt'=>''));
                    if (is_wp_error($book_id) || !$book_id) { continue; }
                    update_post_meta($book_id,'_uabe_author',$author);
                    update_post_meta($book_id,'_uabe_title_key',self::normalize($title));
                    update_post_meta($book_id,'_uabe_author_key',self::normalize($author));
                    $created++;
                }
                $ids = get_post_meta($book_id,'_uabe_listing_ids',true);
                if (!is_array($ids)) { $ids = array(); }
                if (!in_array((int)$listing_id,$ids,true)) { $ids[] = (int)$listing_id; update_post_meta($book_id,'_uabe_listing_ids',$ids); $linked++; }
                $thumb = get_post_thumbnail_id($listing_id);
                $listing_date = get_post_field('post_date_gmt',$listing_id);
                if (!$listing_date || $listing_date === '0000-00-00 00:00:00') { $listing_date = get_post_field('post_date',$listing_id); }
                $cover_date = get_post_meta($book_id,'_uabe_cover_listing_date',true);
                if ($thumb && (!$cover_date || strcmp((string)$listing_date,(string)$cover_date) > 0)) {
                    set_post_thumbnail($book_id,$thumb);
                    update_post_meta($book_id,'_uabe_cover_listing_date',$listing_date);
                }
                update_post_meta($listing_id,'_uabe_book_id',$book_id);
                $processed++;
                if (UABE_EDITION !== 'wporg' && !empty($s['auto_generate']) && !self::has_generated_content($book_id) && self::can_generate()) {
                    update_post_meta($book_id,'_uabe_generation_status','queued');
                    if (!wp_next_scheduled('uabe_generate_batch_event')) { wp_schedule_single_event(time()+90,'uabe_generate_batch_event'); }
                }
            }
            $max = (int)$q->max_num_pages;
            wp_reset_postdata();
            $page++;
        } while ($page <= $max && $page <= 50);
        $s['last_sync'] = time();
        $s['last_error'] = '';
        update_option(self::OPTION,$s,false);
        update_option('uabe_last_sync_result',array('processed'=>$processed,'created'=>$created,'linked'=>$linked,'time'=>time()),false);
        $film_result = self::import_films();
        update_option('uabe_last_films_import',array('count'=>is_wp_error($film_result)?0:absint($film_result),'error'=>is_wp_error($film_result)?$film_result->get_error_message():'','time'=>time()),false);
        return array('processed'=>$processed,'created'=>$created,'linked'=>$linked,'films'=>is_wp_error($film_result)?0:absint($film_result));
    }

    private static function listing_author($listing_id,$s) {
        $key = sanitize_key($s['author_meta_key']);
        if ($key !== '') { $v = get_post_meta($listing_id,$key,true); if (is_scalar($v) && $v !== '') { return sanitize_text_field($v); } }
        $all = get_post_meta($listing_id);
        foreach ($all as $meta_key=>$values) {
            if (preg_match('/author|writer|book.?author|автор/i',$meta_key) && !empty($values[0]) && is_scalar($values[0])) {
                return sanitize_text_field((string)$values[0]);
            }
        }
        return '';
    }

    private static function normalize($str) {
        $lower = function_exists('mb_strtolower') ? mb_strtolower(trim((string)$str),'UTF-8') : strtolower(trim((string)$str));
        $str = remove_accents($lower);
        $str = preg_replace('/[^\p{L}\p{N}]+/u',' ',$str);
        return trim(preg_replace('/\s+/u',' ',$str));
    }

    private static function find_canonical($title,$author,$listing_id=0) {
        $override = $listing_id ? absint(get_post_meta($listing_id,'_uabe_book_id',true)) : 0;
        if ($override && get_post_type($override) === self::CPT) { return $override; }
        $tk = self::normalize($title); $ak = self::normalize($author);
        if ($tk === '') { return 0; }
        $q = new WP_Query(array('post_type'=>self::CPT,'post_status'=>array('publish','draft','private'),'posts_per_page'=>10,'fields'=>'ids','meta_query'=>array(array('key'=>'_uabe_title_key','value'=>$tk),array('key'=>'_uabe_author_key','value'=>$ak))));
        if (!empty($q->posts)) { return (int)$q->posts[0]; }
        // Exact title fallback only when author is absent on both sides; never merge different known authors.
        if ($ak === '') {
            $q2 = new WP_Query(array('post_type'=>self::CPT,'post_status'=>array('publish','draft','private'),'posts_per_page'=>5,'fields'=>'ids','meta_query'=>array('relation'=>'AND',array('key'=>'_uabe_title_key','value'=>$tk),array('key'=>'_uabe_author_key','value'=>''))));
            if (!empty($q2->posts)) { return (int)$q2->posts[0]; }
        }
        return 0;
    }

    private static function has_generated_content($id) {
        if (get_post_meta($id,'_uabe_generation_status',true) === 'complete') { return true; }
        $s = self::settings();
        if (!empty($s['ai_enabled']) && !empty($s['ai_api_key'])) { return false; }
        return (bool) get_post_meta($id,'_uabe_generated_at',true);
    }

    private static function can_generate() {
        return true;
    }

    /** Import verifiable catalogue and encyclopedia data without paid APIs or fabricated facts. */
    public static function generate_book($id) {
        $id = absint($id);
        if (!$id || get_post_type($id) !== self::CPT) { return new WP_Error('uabe_book','Книгу не знайдено.'); }
        update_post_meta($id,'_uabe_generation_status','processing');
        $title = get_the_title($id);
        $author = get_post_meta($id,'_uabe_author',true);
        $sources = self::research_sources($title,$author);
        $ai_fields = array();
        if (!empty(self::settings()['ai_enabled']) && !empty(self::settings()['ai_api_key'])) {
            $ai_result = self::ai_generate_sections($title,$author,$sources);
            if (is_wp_error($ai_result)) {
                update_post_meta($id,'_uabe_ai_error',$ai_result->get_error_message());
            } else {
                $ai_fields = $ai_result;
                delete_post_meta($id,'_uabe_ai_error');
            }
        }
        if (!$sources && !$ai_fields) {
            update_post_meta($id,'_uabe_generation_status','no_sources');
            return new WP_Error('uabe_no_sources','У безкоштовних каталогах не знайдено підтверджених відомостей про цю книгу.');
        }

        $bibliography = array();
        $descriptions = array();
        $source_urls = array();
        $sections = array();
        $phrases = get_post_meta($id,'_uabe_phrases',true);
        if (!is_array($phrases)) { $phrases = array(); }
        $wanted_title = self::normalize($title);
        foreach ($sources as $source) {
            $source_title = self::normalize($source['title'] ?? '');
            if ($source_title !== '' && $wanted_title !== '' && strpos($source_title,$wanted_title) === false && strpos($wanted_title,$source_title) === false) { continue; }
            if (!empty($source['description'])) {
                $description = trim(wp_strip_all_tags($source['description']));
                if (strlen($description) > 80) { $descriptions[] = $description; }
            }
            if (!empty($source['extract'])) {
                $extract = trim(wp_strip_all_tags($source['extract']));
                if (strlen($extract) > 120) { $descriptions[] = $extract; }
            }
            if (!empty($source['authors']) && is_array($source['authors']) && !$author) {
                $author = sanitize_text_field($source['authors'][0]);
                update_post_meta($id,'_uabe_author',$author);
                update_post_meta($id,'_uabe_author_key',self::normalize($author));
                $bibliography[] = 'Автор: ' . implode(', ', array_map('sanitize_text_field',$source['authors']));
            }
            if (!empty($source['publishedDate'])) { $bibliography[] = 'Рік видання: ' . sanitize_text_field($source['publishedDate']); }
            if (!empty($source['first_publish_year'])) { $bibliography[] = 'Перше видання: ' . absint($source['first_publish_year']); }
            if (!empty($source['publisher'])) { $bibliography[] = 'Видавець: ' . sanitize_text_field($source['publisher']); }
            if (!empty($source['url']) && wp_http_validate_url($source['url'])) { $source_urls[] = esc_url_raw($source['url']); }

            if (($source['source'] ?? '') === 'Українська Вікіпедія' && !empty($source['title'])) {
                $wiki_data = self::wikipedia_book_sections($source['title']);
                foreach ($wiki_data as $field=>$value) {
                    if ($value !== '' && empty($sections[$field])) { $sections[$field] = $value; }
                }
            }
            if (($source['source'] ?? '') === 'Українські Вікіцитати' && !empty($source['quotes'])) {
                foreach ($source['quotes'] as $quote) {
                    if (empty($quote['text'])) { continue; }
                    $exists = false;
                    foreach ($phrases as $old) {
                        if (is_array($old) && self::normalize($old['text'] ?? '') === self::normalize($quote['text'])) { $exists = true; break; }
                    }
                    if (!$exists) { $phrases[] = $quote; }
                }
            }
        }

        $descriptions = array_values(array_unique($descriptions));
        $fields = array(
            'about' => $ai_fields['about'] ?? ($bibliography ? sanitize_textarea_field(implode("\n",array_unique($bibliography))) : ''),
            'synopsis' => $ai_fields['synopsis'] ?? (!empty($descriptions[0]) ? sanitize_textarea_field($descriptions[0]) : ''),
            'background' => $ai_fields['background'] ?? ($sections['background'] ?? ''),
            'plot' => $ai_fields['plot'] ?? ($sections['plot'] ?? ''),
            'characters' => $ai_fields['characters'] ?? ($sections['characters'] ?? ''),
            'events' => $ai_fields['events'] ?? ($sections['events'] ?? ''),
            'ending' => $ai_fields['ending'] ?? ($sections['ending'] ?? '')
        );
        foreach ($fields as $field=>$value) {
            if ($value !== '' && !get_post_meta($id,'_uabe_'.$field,true)) {
                update_post_meta($id,'_uabe_'.$field,$value);
            }
        }
        if ($phrases) { update_post_meta($id,'_uabe_phrases',$phrases); }
        $existing_sources = get_post_meta($id,'_uabe_sources',true);
        if (!is_array($existing_sources)) { $existing_sources = array(); }
        update_post_meta($id,'_uabe_sources',array_values(array_unique(array_merge($existing_sources,$source_urls))));

        $required_fields = array('about','synopsis','background','plot','characters','events','ending');
        $filled = 0;
        foreach ($required_fields as $field) {
            if (get_post_meta($id,'_uabe_'.$field,true)) { $filled++; }
        }
        if ($filled || $phrases) {
            update_post_meta($id,'_uabe_generated_at',time());
            update_post_meta($id,'_uabe_generation_status',$filled === count($required_fields) ? 'complete' : 'partial');
            delete_post_meta($id,'_uabe_generation_error');
            return true;
        }
        update_post_meta($id,'_uabe_generation_status','needs_editorial_content');
        return new WP_Error('uabe_no_description','Знайдено джерела, але вони не містять достатніх підтверджених відомостей. Заповни відсутні розділи вручну.');
    }

    /** Generate original encyclopedia sections through an OpenAI-compatible paid API. */
    private static function ai_generate_sections($title,$author,$sources=array()) {
        $s = self::settings();
        $endpoint = esc_url_raw(trim($s['ai_endpoint']));
        $key = trim((string)$s['ai_api_key']);
        $model = sanitize_text_field($s['ai_model']);
        if (!$key || !$endpoint || !$model) { return new WP_Error('uabe_ai_config','Заповни URL API, модель і ключ.'); }
        if (wp_parse_url($endpoint,PHP_URL_SCHEME) !== 'https') { return new WP_Error('uabe_ai_https','Для API дозволено лише HTTPS endpoint.'); }
        $source_notes = array();
        foreach ((array)$sources as $source) {
            $line = trim(($source['source'] ?? '').' — '.($source['title'] ?? '').': '.($source['description'] ?? $source['extract'] ?? ''));
            if ($line !== '') { $source_notes[] = (function_exists('mb_substr') ? mb_substr(wp_strip_all_tags($line),0,1800) : substr(wp_strip_all_tags($line),0,1800)); }
        }
        $system = 'Ти — редактор української книжкової енциклопедії. Створи точний, оригінально сформульований довідковий матеріал українською мовою. Не вигадуй факти, цитати, персонажів або події. Якщо впевнених відомостей немає, поверни порожній рядок для відповідного поля. Не відтворюй текст книги та не створюй надмірно детальний переказ, який замінює читання оригіналу. Переказ має бути змістовним оглядом ключових сюжетних ліній і розв’язки своїми словами. Поверни ЛИШЕ валідний JSON object із ключами about, synopsis, background, plot, characters, events, ending. Значення кожного ключа — звичайний текст українською, без HTML та Markdown.';
        $user = "Книга: {$title}\nАвтор: {$author}\n\nДоступні бібліографічні/довідкові дані (можуть бути неповними; не сприймай їх як підтвердження непов'язаних фактів):\n".implode("\n\n",array_slice($source_notes,0,8))."\n\nПідготуй сім окремих розділів енциклопедичної сторінки. about: відомості про твір, жанр і місце в творчості автора; synopsis: коротка анотація; background: передумови, історія створення та контекст; plot: зв'язний огляд сюжету; characters: головні персонажі й ролі; events: ключові події; ending: пояснення фіналу зі спойлерами. Не повторюй одне й те саме між розділами. Не вигадуй точних дат, біографічних деталей чи авторських цитат.";
        $body = array(
            'model'=>$model,
            'messages'=>array(array('role'=>'system','content'=>$system),array('role'=>'user','content'=>$user)),
            'temperature'=>max(0,min(1,(float)$s['ai_temperature'])),
            'max_tokens'=>max(1200,min(12000,absint($s['ai_max_tokens']))),
            'response_format'=>array('type'=>'json_object')
        );
        $timeout = max(20,min(180,absint($s['ai_timeout'])));
        $args = array('timeout'=>$timeout,'redirection'=>0,'headers'=>array('Authorization'=>'Bearer '.$key,'Content-Type'=>'application/json','Accept'=>'application/json'),'body'=>wp_json_encode($body),'data_format'=>'body');
        $response = wp_remote_post($endpoint,$args);
        if (is_wp_error($response)) { return new WP_Error('uabe_ai_http',$response->get_error_message()); }
        $code = (int)wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response),true);
        if ($code < 200 || $code >= 300) {
            $message = $data['error']['message'] ?? ('HTTP '.$code);
            return new WP_Error('uabe_ai_api','Помилка AI API: '.sanitize_text_field($message));
        }
        $content = $data['choices'][0]['message']['content'] ?? '';
        if (is_array($content)) {
            $parts = array();
            foreach ($content as $part) { if (is_array($part) && isset($part['text'])) { $parts[]=$part['text']; } }
            $content = implode("\n",$parts);
        }
        $content = trim((string)$content);
        $content = preg_replace('/^\x60{3}(?:json)?\s*|\s*\x60{3}$/i','',$content);
        $decoded = json_decode($content,true);
        if (!is_array($decoded)) { return new WP_Error('uabe_ai_json','AI API повернув невалідний JSON. Перевір сумісність моделі з JSON-відповідями.'); }
        $result = array();
        foreach (array('about','synopsis','background','plot','characters','events','ending') as $field) {
            $value = isset($decoded[$field]) && is_scalar($decoded[$field]) ? trim((string)$decoded[$field]) : '';
            if ($value !== '') { $result[$field] = sanitize_textarea_field($value); }
        }
        if (!$result) { return new WP_Error('uabe_ai_empty','AI API не повернув жодного заповненого розділу.'); }
        return $result;
    }

    /** Verify API credentials without generating or saving book content. */
    public static function admin_test_ai() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden'); }
        check_admin_referer('uabe_test_ai');
        $s = self::settings();
        $result = self::ai_generate_sections('Кобзар','Тарас Шевченко',array());
        $status = is_wp_error($result) ? '0' : '1';
        $message = is_wp_error($result) ? $result->get_error_message() : 'Підключення успішне. Модель повернула структуровані розділи.';
        $preview = is_wp_error($result) ? array() : $result;
        update_option('uabe_ai_test_result',array('status'=>$status,'message'=>$message,'preview'=>$preview,'time'=>time()),false);
        wp_safe_redirect(add_query_arg('uabe_ai_test',$status,admin_url('edit.php?post_type='.self::CPT.'&page=uabe-settings'))); exit;
    }

    /** Extract article sections only when an actual matching Wikipedia article exists. */
    private static function wikipedia_book_sections($page_title) {
        $url = 'https://uk.wikipedia.org/w/api.php?action=parse&page=' . rawurlencode($page_title) . '&prop=wikitext&format=json';
        $res = wp_remote_get($url,array('timeout'=>20,'headers'=>array('User-Agent'=>'UA-Book-Encyclopedia/1.1 (+https://bookmarket.pp.ua/)')));
        if (is_wp_error($res) || 200 !== (int)wp_remote_retrieve_response_code($res)) { return array(); }
        $data = json_decode(wp_remote_retrieve_body($res),true);
        $wikitext = $data['parse']['wikitext']['*'] ?? '';
        if ($wikitext === '') { return array(); }
        preg_match_all('/^(={2,6})\s*(.*?)\s*\1\s*$/mu',$wikitext,$matches,PREG_OFFSET_CAPTURE);
        if (empty($matches[0])) { return array(); }
        $result = array();
        for ($i=0;$i<count($matches[0]);$i++) {
            $heading = self::normalize($matches[2][$i][0]);
            $begin = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $finish = isset($matches[0][$i+1]) ? $matches[0][$i+1][1] : strlen($wikitext);
            $body = trim(substr($wikitext,$begin,$finish-$begin));
            if ($body === '') { continue; }
            $field = '';
            if (preg_match('/історія створення|передумови|історія написання|публікація|історія видання/u',$heading)) { $field='background'; }
            elseif (preg_match('/сюжет|зміст|переказ/u',$heading)) { $field='plot'; }
            elseif (preg_match('/персонаж|дійові особи|герої/u',$heading)) { $field='characters'; }
            elseif (preg_match('/основні події|події твору|хронологія/u',$heading)) { $field='events'; }
            elseif (preg_match('/фінал|кінцівка|розв’язка|розвязка/u',$heading)) { $field='ending'; }
            if ($field === '' || !empty($result[$field])) { continue; }
            $body = preg_replace('/<ref\b[^>]*>.*?<\/ref>/isu',' ',$body);
            $body = preg_replace('/<ref\b[^\/]*\/\s*>/isu',' ',$body);
            $body = preg_replace('/\{\{[^{}]*\}\}/u',' ',$body);
            $body = preg_replace('/\[\[([^\]|]+)\|([^\]]+)\]\]/u','$2',$body);
            $body = preg_replace('/\[\[([^\]]+)\]\]/u','$1',$body);
            $body = preg_replace('/\'{2,5}/u','',$body);
            $body = preg_replace('/^\s*[*#;:].*$/mu','',$body);
            $body = trim(preg_replace('/[ \t]+\n/u',"\n",wp_strip_all_tags($body)));
            if (strlen($body) >= 120) {
                $result[$field] = sanitize_textarea_field($body);
            }
        }
        return $result;
    }

    /** Process a small batch so shared hosting never times out on the whole catalogue. */
    public static function generate_batch() {
        if (!self::can_generate()) { return; }
        $s = self::settings();
        $ids = get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>3,'fields'=>'ids','meta_query'=>array('relation'=>'OR',
            array('key'=>'_uabe_generation_status','compare'=>'NOT EXISTS'),
            array('key'=>'_uabe_generation_status','value'=>'queued','compare'=>'=')
        )));
        foreach ($ids as $id) {
            $r = self::generate_book($id);
            if (is_wp_error($r)) { continue; }
            usleep(250000);
        }
        $remaining = get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>1,'fields'=>'ids','meta_query'=>array('relation'=>'OR',
            array('key'=>'_uabe_generation_status','compare'=>'NOT EXISTS'),
            array('key'=>'_uabe_generation_status','value'=>'queued','compare'=>'=')
        )));
        if ($remaining && !wp_next_scheduled('uabe_generate_batch_event')) { wp_schedule_single_event(time()+90,'uabe_generate_batch_event'); }
    }

    public static function queue_all_books() {
        $ids = get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids'));
        $queued = 0;
        foreach ($ids as $id) {
            if (self::has_generated_content($id)) { continue; }
            update_post_meta($id,'_uabe_generation_status','queued'); $queued++;
        }
        if ($queued && !wp_next_scheduled('uabe_generate_batch_event')) { wp_schedule_single_event(time()+15,'uabe_generate_batch_event'); }
        return $queued;
    }

    private static function research_sources($title,$author) {
        $out = array();
        $google_queries = array('intitle:'.$title.($author !== '' ? ' inauthor:'.$author : ''), $title);
        foreach (array_unique($google_queries) as $google_query) {
            $google = wp_remote_get('https://www.googleapis.com/books/v1/volumes?q=' . rawurlencode($google_query) . '&maxResults=10',array('timeout'=>20));
            if (!is_wp_error($google) && 200 === (int)wp_remote_retrieve_response_code($google)) {
                $d = json_decode(wp_remote_retrieve_body($google),true);
                foreach ((array)($d['items'] ?? array()) as $item) {
                    $v = $item['volumeInfo'] ?? array();
                    $out[] = array('source'=>'Google Books','title'=>$v['title'] ?? '', 'authors'=>$v['authors'] ?? array(), 'description'=>wp_strip_all_tags($v['description'] ?? ''),'publishedDate'=>$v['publishedDate'] ?? '', 'publisher'=>$v['publisher'] ?? '', 'url'=>$v['infoLink'] ?? '');
                }
            }
            if ($out) { break; }
        }
        $open_url = 'https://openlibrary.org/search.json?title='.rawurlencode($title).($author !== '' ? '&author='.rawurlencode($author) : '').'&limit=10';
        $open = wp_remote_get($open_url,array('timeout'=>20));
        if (!is_wp_error($open) && 200 === (int)wp_remote_retrieve_response_code($open)) {
            $d = json_decode(wp_remote_retrieve_body($open),true);
            foreach ((array)($d['docs'] ?? array()) as $item) {
                $out[] = array('source'=>'Open Library','title'=>$item['title'] ?? '', 'authors'=>$item['author_name'] ?? array(), 'first_publish_year'=>$item['first_publish_year'] ?? '', 'key'=>$item['key'] ?? '', 'url'=>!empty($item['key'])?'https://openlibrary.org'.$item['key']:'');
            }
        }
        $wiki = wp_remote_get('https://uk.wikipedia.org/w/api.php?action=query&generator=search&gsrsearch='.rawurlencode('"'.$title.'" '.$author).'&gsrlimit=5&prop=extracts|info&exchars=5000&explaintext=1&inprop=url&format=json',array('timeout'=>20,'headers'=>array('User-Agent'=>'UA-Book-Encyclopedia/1.1 (+https://bookmarket.pp.ua/)')));
        if (!is_wp_error($wiki) && 200 === (int)wp_remote_retrieve_response_code($wiki)) {
            $d = json_decode(wp_remote_retrieve_body($wiki),true);
            foreach ((array)($d['query']['pages'] ?? array()) as $item) {
                $out[] = array('source'=>'Українська Вікіпедія','title'=>$item['title'] ?? '', 'extract'=>$item['extract'] ?? '', 'url'=>$item['fullurl'] ?? '');
            }
        }
        $quote_search = wp_remote_get('https://uk.wikiquote.org/w/api.php?action=query&generator=search&gsrsearch='.rawurlencode('"'.$title.'"').'&gsrlimit=3&prop=extracts|info&exchars=12000&explaintext=1&inprop=url&format=json',array('timeout'=>20,'headers'=>array('User-Agent'=>'UA-Book-Encyclopedia/1.1 (+https://bookmarket.pp.ua/)')));
        if (!is_wp_error($quote_search) && 200 === (int)wp_remote_retrieve_response_code($quote_search)) {
            $d = json_decode(wp_remote_retrieve_body($quote_search),true);
            foreach ((array)($d['query']['pages'] ?? array()) as $item) {
                $extract = $item['extract'] ?? '';
                $quotes = array();
                $lines = preg_split('/\r\n|\r|\n/u',$extract);
                foreach ($lines as $index=>$line) {
                    if (preg_match('/[«“"]([^»”"]{25,500})[»”"]/u',$line,$m)) {
                        $attribution = '';
                        if (!empty($lines[$index+1]) && preg_match('/автор|розділ|частина|сторінка|джерело|—|–/iu',$lines[$index+1])) {
                            $attribution = sanitize_text_field(trim($lines[$index+1]));
                        }
                        $quotes[] = array('text'=>sanitize_text_field($m[1]),'context'=>trim('Вікіцитати: '.($item['title'] ?? 'Книга').($attribution ? ' — '.$attribution : '')));
                    }
                }
                if ($quotes) {
                    $out[] = array('source'=>'Українські Вікіцитати','title'=>$item['title'] ?? '', 'quotes'=>$quotes,'url'=>$item['fullurl'] ?? '');
                }
            }
        }
        return $out;
    }

    public static function import_films() {
        $url = self::settings()['films_url'];
        if (wp_parse_url($url,PHP_URL_HOST) !== 'bookmarket.pp.ua' || wp_parse_url($url,PHP_URL_PATH) !== '/films/') { return new WP_Error('uabe_films_url','Джерело екранізацій має бути https://bookmarket.pp.ua/films/.'); }
        $res = wp_remote_get($url,array('timeout'=>25,'redirection'=>3,'headers'=>array('User-Agent'=>'Mozilla/5.0 UA-Book-Encyclopedia')));
        if (is_wp_error($res)) { return $res; }
        if (200 !== (int)wp_remote_retrieve_response_code($res)) { return new WP_Error('uabe_films_http','Не вдалося завантажити каталог екранізацій.'); }
        $html = wp_remote_retrieve_body($res);
        if (!class_exists('DOMDocument')) { return new WP_Error('uabe_dom','На сервері не ввімкнено DOMDocument.'); }
        $dom = new DOMDocument(); libxml_use_internal_errors(true); $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html); libxml_clear_errors();
        $xpath = new DOMXPath($dom); $count = 0;
        foreach ($xpath->query('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '' || strpos($href,'#') === 0) { continue; }
            $absolute = wp_parse_url($href,PHP_URL_SCHEME) ? $href : home_url($href);
            $host = wp_parse_url($absolute,PHP_URL_HOST);
            if (!in_array(strtolower((string)$host),array('bookmarket.pp.ua','youtube.com','www.youtube.com','youtu.be','www.youtu.be','vimeo.com','www.vimeo.com'),true)) { continue; }
            $title = trim(preg_replace('/\s+/u',' ',wp_strip_all_tags($a->textContent)));
            if ($title === '') {
                $heading = $a->getElementsByTagName('h2')->item(0) ?: $a->getElementsByTagName('h3')->item(0);
                if ($heading) { $title = trim(wp_strip_all_tags($heading->textContent)); }
            }
            $img = $a->getElementsByTagName('img')->item(0);
            $image = $img ? $img->getAttribute('src') : '';
            if ($image && !wp_parse_url($image,PHP_URL_SCHEME)) { $image = home_url($image); }
            if ($title === '' && $img) { $title = $img->getAttribute('alt'); }
            if ($title === '') { continue; }
            $norm = self::normalize($title);
            $context = $title;
            $node = $a->parentNode;
            for ($depth=0; $depth<5 && $node; $depth++, $node=$node->parentNode) {
                if ($node instanceof DOMElement) {
                    $tag = strtolower($node->tagName);
                    $classes = ' ' . strtolower($node->getAttribute('class')) . ' ';
                    if (in_array($tag,array('article','li'),true) || preg_match('/(film|movie|video|card|item|entry)/',$classes)) { $context .= ' ' . $node->textContent; break; }
                }
            }
            $book_id = self::find_book_in_text($context);
            if (!$book_id) { continue; }
            $films = get_post_meta($book_id,'_uabe_films',true); if (!is_array($films)) { $films = array(); }
            $exists = false; foreach ($films as $f) { if (!empty($f['url']) && $f['url'] === $absolute) { $exists = true; } }
            if (!$exists) { $films[] = array('title'=>$title,'url'=>esc_url_raw($absolute),'image'=>esc_url_raw($image)); update_post_meta($book_id,'_uabe_films',$films); $count++; }
        }
        update_option('uabe_films_imported_at',time(),false);
        return $count;
    }

    private static function find_book_by_title($normalized) {
        $q = new WP_Query(array('post_type'=>self::CPT,'post_status'=>'publish','posts_per_page'=>5,'fields'=>'ids','meta_query'=>array(array('key'=>'_uabe_title_key','value'=>$normalized))));
        return !empty($q->posts) ? (int)$q->posts[0] : 0;
    }

    private static function find_book_in_text($text) {
        $normalized = self::normalize($text);
        if ($normalized === '') { return 0; }
        $books = get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids'));
        $best_id = 0; $best_len = 0;
        foreach ($books as $book_id) {
            $title = get_post_meta($book_id,'_uabe_title_key',true);
            if ($title && strlen($title) >= 5 && strpos($normalized,$title) !== false && strlen($title) > $best_len) { $best_id = (int)$book_id; $best_len = strlen($title); }
        }
        return $best_id;
    }

    public static function grid_query_compat($args,$settings,$runtime) {
        if (!empty($settings['uabe_book_catalog'])) { $args['post_type'] = self::CPT; }
        return $args;
    }

    public static function admin_menu() {
        add_submenu_page('edit.php?post_type='.self::CPT,'Налаштування енциклопедії','Налаштування','manage_options','uabe-settings',array(__CLASS__,'settings_page'));
    }

    public static function register_settings() {
        register_setting('uabe_settings_group',self::OPTION,array(__CLASS__,'sanitize_settings'));
    }

    public static function sanitize_settings($input) {
        $old = self::settings();
        $out = $old;
        $out['bookmarket_url'] = 'https://bookmarket.pp.ua/';
        $out['films_url'] = 'https://bookmarket.pp.ua/films/';
        $out['listing_post_type'] = sanitize_key($input['listing_post_type'] ?? 'hp_listing');
        $out['author_meta_key'] = sanitize_key($input['author_meta_key'] ?? '');
        $out['auto_sync'] = !empty($input['auto_sync']) ? 1 : 0;
        $out['auto_generate'] = !empty($input['auto_generate']) ? 1 : 0;
        $out['grid_preset_id'] = absint($input['grid_preset_id'] ?? 0);
        $out['ai_enabled'] = !empty($input['ai_enabled']) ? 1 : 0;
        $endpoint = esc_url_raw(trim($input['ai_endpoint'] ?? $old['ai_endpoint']));
        $out['ai_endpoint'] = (wp_parse_url($endpoint,PHP_URL_SCHEME) === 'https') ? $endpoint : $old['ai_endpoint'];
        $out['ai_model'] = sanitize_text_field($input['ai_model'] ?? $old['ai_model']);
        $new_key = trim((string)($input['ai_api_key'] ?? ''));
        $out['ai_api_key'] = $new_key !== '' ? sanitize_text_field($new_key) : $old['ai_api_key'];
        $out['ai_temperature'] = max(0,min(1,(float)($input['ai_temperature'] ?? $old['ai_temperature'])));
        $out['ai_max_tokens'] = max(1200,min(12000,absint($input['ai_max_tokens'] ?? $old['ai_max_tokens'])));
        $out['ai_timeout'] = max(20,min(180,absint($input['ai_timeout'] ?? $old['ai_timeout'])));
        return $out;
    }

    public static function settings_page() {
        if (!current_user_can('manage_options')) { return; }
        $s = self::settings(); $result = get_option('uabe_last_sync_result',array()); $film_result = get_option('uabe_last_films_import',array());
        $total_books = (int)(wp_count_posts(self::CPT)->publish ?? 0);
        $done_books = count(get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','meta_key'=>'_uabe_generation_status','meta_value'=>'complete')));
        $partial_books = count(get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','meta_key'=>'_uabe_generation_status','meta_value'=>'partial')));
        $queued_books = count(get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','meta_key'=>'_uabe_generation_status','meta_value'=>'queued')));
        $failed_books = count(get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids','meta_key'=>'_uabe_generation_status','meta_value'=>'error')));
        echo '<div class="wrap"><h1>UA Book Encyclopedia</h1>';
        echo '<p>Каталог книг і сторінки створюються з оголошень BookMarket. Повторні оголошення об’єднуються за назвою та автором.</p>';
        echo '<form method="post" action="options.php">'; settings_fields('uabe_settings_group');
        echo '<table class="form-table"><tr><th>Тип запису оголошень</th><td><input name="'.esc_attr(self::OPTION).'[listing_post_type]" value="'.esc_attr($s['listing_post_type']).'"><p class="description">Для HivePress зазвичай hp_listing.</p></td></tr>';
        echo '<tr><th>Meta key автора</th><td><input name="'.esc_attr(self::OPTION).'[author_meta_key]" value="'.esc_attr($s['author_meta_key']).'" placeholder="автоматичне визначення"></td></tr>';
        echo '<tr><th colspan="2"><h2>AI API — повне автоматичне наповнення</h2></th></tr>';
        echo '<tr><th>Увімкнути AI</th><td><label><input type="checkbox" name="'.esc_attr(self::OPTION).'[ai_enabled]" value="1" '.checked($s['ai_enabled'],1,false).'> Генерувати всі розділи енциклопедії через AI API</label></td></tr>';
        echo '<tr><th>API endpoint</th><td><input class="regular-text" type="url" name="'.esc_attr(self::OPTION).'[ai_endpoint]" value="'.esc_attr($s['ai_endpoint']).'"><p class="description">OpenAI-compatible Chat Completions endpoint. За замовчуванням OpenAI: https://api.openai.com/v1/chat/completions. Підтримуються також сумісні провайдери з власним URL.</p></td></tr>';
        echo '<tr><th>Модель</th><td><input class="regular-text" name="'.esc_attr(self::OPTION).'[ai_model]" value="'.esc_attr($s['ai_model']).'" placeholder="gpt-4.1-mini"></td></tr>';
        echo '<tr><th>API key</th><td><input class="regular-text" type="password" autocomplete="new-password" name="'.esc_attr(self::OPTION).'[ai_api_key]" value="" placeholder="'.(!empty($s['ai_api_key'])?'Ключ збережено — залиш порожнім, щоб не змінювати':'Встав API key').'"><p class="description">Ключ зберігається в налаштуваннях WordPress і не виводиться назад у форму. Не вставляй сюди ключі з обмеженнями, несумісними з Chat Completions.</p></td></tr>';
        echo '<tr><th>Температура / max tokens</th><td><input type="number" step="0.1" min="0" max="1" name="'.esc_attr(self::OPTION).'[ai_temperature]" value="'.esc_attr($s['ai_temperature']).'" style="width:80px"> <input type="number" min="1200" max="12000" name="'.esc_attr(self::OPTION).'[ai_max_tokens]" value="'.absint($s['ai_max_tokens']).'" style="width:100px"></td></tr>';
        echo '<tr><th>Тайм-аут API</th><td><input type="number" min="20" max="180" name="'.esc_attr(self::OPTION).'[ai_timeout]" value="'.absint($s['ai_timeout']).'"> секунд</td></tr>';
        echo '<tr><th>Автоматичне наповнення</th><td><label><input type="checkbox" name="'.esc_attr(self::OPTION).'[auto_generate]" value="1" '.checked($s['auto_generate'],1,false).'> Автоматично наповнювати книги з доступних джерел та AI API (якщо налаштований)</label><p class="description">Без API працює імпорт доступних відкритих даних. Для повного наповнення увімкни AI API вище; ключ можна додати пізніше.</p></td></tr>';
        echo '<tr><th>Автосинхронізація</th><td><label><input type="checkbox" name="'.esc_attr(self::OPTION).'[auto_sync]" value="1" '.checked($s['auto_sync'],1,false).'> Перевіряти оголошення двічі на добу</label></td></tr>';
        echo '<tr><th>ID сітки UA Category Posts Grid</th><td><input type="number" min="0" name="'.esc_attr(self::OPTION).'[grid_preset_id]" value="'.absint($s['grid_preset_id']).'"><p class="description">Необов’язково. Вкажи ID готового пресета сітки для виводу каталогу.</p></td></tr></table>';
        submit_button('Зберегти налаштування'); echo '</form>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:12px">';
        echo '<input type="hidden" name="action" value="uabe_test_ai">';
        wp_nonce_field('uabe_test_ai');
        echo '<button class="button" type="submit" '.(empty($s['ai_api_key'])?'disabled':'').'>Перевірити API-з’єднання та генерацію</button></form>';
        $test = get_option('uabe_ai_test_result',array());
        if ($test) {
            echo '<div class="notice '.(!empty($test['status'])?'notice-success':'notice-error').' inline"><p><strong>Останній тест API:</strong> '.(!empty($test['status'])?'Успішно':'Помилка').' — '.esc_html($test['message']??'').'</p></div>';
            if (!empty($test['preview']) && is_array($test['preview'])) {
                echo '<details style="margin:12px 0;padding:12px;border:1px solid #ccd0d4;background:#fff"><summary><strong>Переглянути тестовий результат (Кобзар — Тарас Шевченко)</strong></summary>';
                $preview_labels = array('about'=>'Про книгу','synopsis'=>'Короткий опис','background'=>'Передумови та контекст','plot'=>'Переказ сюжету','characters'=>'Головні персонажі','events'=>'Основні події','ending'=>'Фінал зі спойлерами');
                foreach ($preview_labels as $field=>$label) {
                    echo '<h3>'.esc_html($label).'</h3>';
                    echo !empty($test['preview'][$field]) ? '<p style="max-width:900px;white-space:pre-wrap">'.esc_html($test['preview'][$field]).'</p>' : '<p><em>Модель не повернула цей розділ.</em></p>';
                }
                echo '</details>';
            }
        }
        echo '<hr><h2>Синхронізація та імпорт</h2>';
        echo '<p>Автоматичне наповнення з відкритих джерел: повністю заповнено '.absint($done_books).' / '.absint($total_books).'; частково заповнено '.absint($partial_books).'; у черзі '.absint($queued_books).'; помилки '.absint($failed_books).'. AI API: '.(!empty($s['ai_enabled']) && !empty($s['ai_api_key'])?'увімкнено':'не налаштовано').'. Часткові записи не позначаються як повністю готові.</p>';
        echo '<p>Остання синхронізація: '.(!empty($s['last_sync']) ? esc_html(wp_date('d.m.Y H:i',$s['last_sync'])) : 'ще не виконувалась').'</p>';
        if ($result) { echo '<p>Перевірено оголошень: '.absint($result['processed']??0).'; нових книг: '.absint($result['created']??0).'; прив’язано оголошень: '.absint($result['linked']??0).'.</p>'; }
        if ($film_result) { echo '<p>Останній імпорт екранізацій з /films/: додано '.absint($film_result['count']??0).'. '.(!empty($film_result['error'])?'Помилка: '.esc_html($film_result['error']):'').'</p>'; }
        echo '<a class="button button-primary" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_sync'),'uabe_sync')).'">Синхронізувати зараз</a> ';
        echo '<a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_import_films'),'uabe_import_films')).'">Імпортувати екранізації з BookMarket</a> '; 
        echo '<a class="button button-primary" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_generate_all'),'uabe_generate_all')).'">Наповнити всі книги з безкоштовних джерел</a> ';
        echo '<p><code>[ua_book_catalog]</code> — каталог; <code>[ua_winged_phrases]</code> — розгортання фраз; <code>[ua_book_grid]</code> — каталог із налаштованим пресетом Grid.</p>';
        echo '<p>Сторінки: <a href="'.esc_url(home_url('/encyclopedia/')).'" target="_blank">/encyclopedia/</a> · <a href="'.esc_url(home_url('/winged-phrases/')).'" target="_blank">/winged-phrases/</a></p>';
        echo '</div>';
    }

    public static function admin_sync() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden'); }
        check_admin_referer('uabe_sync');
        $r = self::sync_bookmarket();
        wp_safe_redirect(add_query_arg('uabe_synced',absint($r['processed']),admin_url('edit.php?post_type='.self::CPT.'&page=uabe-settings'))); exit;
    }

    public static function admin_import_films() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden'); }
        check_admin_referer('uabe_import_films');
        $r = self::import_films();
        $n = is_wp_error($r) ? 0 : absint($r);
        wp_safe_redirect(add_query_arg('uabe_films',$n,admin_url('edit.php?post_type='.self::CPT.'&page=uabe-settings'))); exit;
    }

    public static function admin_generate_all() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden'); }
        check_admin_referer('uabe_generate_all');
        $queued = self::queue_all_books();
        wp_safe_redirect(add_query_arg('uabe_queued',$queued,admin_url('edit.php?post_type='.self::CPT.'&page=uabe-settings'))); exit;
    }

    public static function admin_generate() {
        $id = absint($_GET['book_id'] ?? 0);
        if (!current_user_can('edit_post',$id)) { wp_die('Forbidden'); }
        check_admin_referer('uabe_generate_'.$id);
        $r = self::generate_book($id);
        $url = get_edit_post_link($id,'url');
        wp_safe_redirect(add_query_arg('uabe_generated',is_wp_error($r)?'0':'1',$url)); exit;
    }

    public static function columns($cols) { $cols['uabe_author']='Автор'; $cols['uabe_listings']='Оголошення'; return $cols; }
    public static function column_content($column,$id) {
        if ($column==='uabe_author') { echo esc_html(get_post_meta($id,'_uabe_author',true)); }
        if ($column==='uabe_listings') { $ids=get_post_meta($id,'_uabe_listing_ids',true); echo is_array($ids)?count($ids):0; }
    }


    public static function add_meta_boxes() {
        add_meta_box('uabe-book-data','Дані книжкової енциклопедії',array(__CLASS__,'render_book_metabox'),self::CPT,'normal','high');
        $s = self::settings();
        add_meta_box('uabe-listing-book','Прив’язка до книги енциклопедії',array(__CLASS__,'render_listing_metabox'),sanitize_key($s['listing_post_type']),'side','default');
    }

    public static function render_book_metabox($post) {
        wp_nonce_field('uabe_book_meta','uabe_book_meta_nonce');
        $fields = array(
            'author'=>array('Автор',get_post_meta($post->ID,'_uabe_author',true),1),
            'about'=>array('Про книгу',get_post_meta($post->ID,'_uabe_about',true),4),
            'synopsis'=>array('Короткий опис',get_post_meta($post->ID,'_uabe_synopsis',true),4),
            'background'=>array('Передумови та історія створення',get_post_meta($post->ID,'_uabe_background',true),5),
            'plot'=>array('Переказ сюжету',get_post_meta($post->ID,'_uabe_plot',true),8),
            'characters'=>array('Головні персонажі',get_post_meta($post->ID,'_uabe_characters',true),5),
            'events'=>array('Основні події',get_post_meta($post->ID,'_uabe_events',true),5),
            'ending'=>array('Фінал книги',get_post_meta($post->ID,'_uabe_ending',true),5)
        );
        $phrases = get_post_meta($post->ID,'_uabe_phrases',true); if (!is_array($phrases)) { $phrases = array(); }
        $lines = array(); foreach ($phrases as $p) { if (!empty($p['text'])) { $lines[] = $p['text'] . (!empty($p['context']) ? ' | ' . $p['context'] : ''); } }
        $films = get_post_meta($post->ID,'_uabe_films',true); if (!is_array($films)) { $films = array(); }
        $film_lines = array();
        foreach ($films as $film) {
            if (!empty($film['title']) && !empty($film['url'])) {
                $film_lines[] = $film['title'] . ' | ' . $film['url'] . (!empty($film['image']) ? ' | ' . $film['image'] : '');
            }
        }
        foreach ($fields as $key=>$field) {
            echo '<p><label><strong>'.esc_html($field[0]).'</strong><br>';
            if ($key === 'author') { echo '<input type="text" name="uabe_author" value="'.esc_attr($field[1]).'" class="widefat">'; }
            else { echo '<textarea name="uabe_'.$key.'" rows="'.absint($field[2]).'" class="widefat">'.esc_textarea($field[1]).'</textarea>'; }
            echo '</label></p>';
        }
        echo '<p><label><strong>Крилаті фрази (одна на рядок; після вертикальної риски — автор/контекст)</strong><br><textarea name="uabe_phrases" rows="6" class="widefat">'.esc_textarea(implode("\n",$lines)).'</textarea></label></p>';
        echo '<p><label><strong>Екранізації (назва | URL відео | URL зображення; один запис на рядок)</strong><br><textarea name="uabe_films" rows="5" class="widefat">'.esc_textarea(implode("\n",$film_lines)).'</textarea></label></p>';
        $status = get_post_meta($post->ID,'_uabe_generation_status',true);
        if ($status) { echo '<p><strong>Статус наповнення:</strong> '.esc_html($status).'</p>'; }
        echo '<p><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_generate&book_id='.$post->ID),'uabe_generate_'.$post->ID)).'">Оновити відомості з безкоштовних джерел</a></p>';
        echo '<p class="description">Обкладинка задається стандартним блоком «Зображення запису». Усі поля можна відредагувати вручну.</p>';
    }

    public static function render_listing_metabox($post) {
        $selected = absint(get_post_meta($post->ID,'_uabe_book_id',true));
        $books = get_posts(array('post_type'=>self::CPT,'post_status'=>'publish','numberposts'=>-1,'orderby'=>'title','order'=>'ASC'));
        wp_nonce_field('uabe_listing_book','uabe_listing_book_nonce');
        echo '<p><label for="uabe_book_id">Канонічна сторінка книги</label></p><select name="uabe_book_id" id="uabe_book_id" class="widefat"><option value="0">Автоматичне визначення</option>';
        foreach ($books as $book) {
            echo '<option value="'.absint($book->ID).'" '.selected($selected,$book->ID,false).'>'.esc_html($book->post_title.' — '.get_post_meta($book->ID,'_uabe_author',true)).'</option>';
        }
        echo '</select><p class="description">Вибери книгу вручну, якщо назва або автор оголошення визначилися неоднозначно.</p>';
    }

    public static function save_listing_override($post_id,$post) {
        if (!$post || wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('edit_post',$post_id)) { return; }
        $s = self::settings();
        if ($post->post_type !== sanitize_key($s['listing_post_type']) || !isset($_POST['uabe_book_id']) || !isset($_POST['uabe_listing_book_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['uabe_listing_book_nonce'])),'uabe_listing_book')) { return; }
        $book_id = absint($_POST['uabe_book_id']);
        if ($book_id && get_post_type($book_id) !== self::CPT) { $book_id = 0; }
        update_post_meta($post_id,'_uabe_book_id',$book_id);
    }

    public static function save_book_meta($post_id,$post) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) { return; }
        if (!current_user_can('edit_post',$post_id)) { return; }
        if (!isset($_POST['uabe_book_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['uabe_book_meta_nonce'])),'uabe_book_meta')) { return; }
        if (isset($_POST['uabe_author'])) {
            $author = sanitize_text_field(wp_unslash($_POST['uabe_author']));
            update_post_meta($post_id,'_uabe_author',$author);
            update_post_meta($post_id,'_uabe_title_key',self::normalize($post->post_title));
            update_post_meta($post_id,'_uabe_author_key',self::normalize($author));
        }
        foreach (array('about','synopsis','background','plot','characters','events','ending') as $field) {
            if (isset($_POST['uabe_'.$field])) { update_post_meta($post_id,'_uabe_'.$field,sanitize_textarea_field(wp_unslash($_POST['uabe_'.$field]))); }
        }
        if (isset($_POST['uabe_phrases'])) {
            $items = array();
            foreach (preg_split('/\r\n|\r|\n/',wp_unslash($_POST['uabe_phrases'])) as $line) {
                $parts = explode('|',$line,2); $phrase = sanitize_text_field(trim($parts[0]));
                if ($phrase !== '') { $items[] = array('text'=>$phrase,'context'=>sanitize_text_field(trim($parts[1] ?? ''))); }
            }
            update_post_meta($post_id,'_uabe_phrases',$items);
        }
        if (isset($_POST['uabe_films'])) {
            $items = array();
            foreach (preg_split('/\r\n|\r|\n/',wp_unslash($_POST['uabe_films'])) as $line) {
                $parts = array_map('trim',explode('|',$line,3));
                $film_title = sanitize_text_field($parts[0] ?? '');
                $film_url = esc_url_raw($parts[1] ?? '');
                $film_image = esc_url_raw($parts[2] ?? '');
                if ($film_title !== '' && $film_url !== '' && wp_http_validate_url($film_url)) {
                    $items[] = array('title'=>$film_title,'url'=>$film_url,'image'=>($film_image && wp_http_validate_url($film_image)) ? $film_image : '');
                }
            }
            update_post_meta($post_id,'_uabe_films',$items);
        }
    }
}
