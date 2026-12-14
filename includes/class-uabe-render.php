<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Render {
    private static $rendering = false;

    const LABELS = array(
        'about'      => 'Про книгу',
        'synopsis'   => 'Короткий опис',
        'background' => 'Передумови та історичний контекст',
        'plot'       => 'Переказ сюжету',
        'characters' => 'Головні персонажі',
        'events'     => 'Основні події',
        'ending'     => 'Фінал книги',
    );

    public static function init() {
        add_action('init', array(__CLASS__, 'shortcodes'));
        add_action('wp_ajax_uabe_phrase_panel', array(__CLASS__, 'ajax_phrase_panel'));
        add_action('wp_ajax_nopriv_uabe_phrase_panel', array(__CLASS__, 'ajax_phrase_panel'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('pre_get_posts', array(__CLASS__, 'filter_public_queries'));
        add_filter('the_content', array(__CLASS__, 'single_content'), 30);
        add_filter('the_content', array(__CLASS__, 'listing_content'), 31);
        add_action('wp_head', array(__CLASS__, 'json_ld'));
        add_filter('hivepress/v1/templates/listing_view_page', array(__CLASS__, 'hivepress_block'));
    }

    public static function shortcodes() {
        add_shortcode('ua_book_catalog', array(__CLASS__, 'catalog_shortcode'));
        add_shortcode('ua_book_grid', array(__CLASS__, 'grid_shortcode'));
        add_shortcode('ua_winged_phrases', array(__CLASS__, 'phrases_shortcode'));
        add_shortcode('ua_book_link', array(__CLASS__, 'book_link_shortcode'));
    }

    public static function filter_public_queries($query) {
        if (is_admin() || !$query->is_main_query()) { return; }
        if ($query->is_tax(array(UABE_Core::TAX_AUTHOR, UABE_Core::TAX_THEME, UABE_Core::TAX_CHARACTER))) {
            $query->set('post_status', 'publish');
            $mq = (array)$query->get('meta_query');
            $mq[] = array('key'=>'_uabe_generation_status','value'=>'complete');
            $query->set('meta_query', $mq);
        }
    }

    public static function assets() {
        wp_register_style('uabe-public', UABE_URL . 'assets/css/public.css', array(), UABE_VERSION);
        wp_register_script('uabe-public', UABE_URL . 'assets/js/public.js', array(), UABE_VERSION, true);
        wp_localize_script('uabe-public', 'UABEPublic', array(
            'ajaxUrl'    => admin_url('admin-ajax.php'),
            'nonce'      => wp_create_nonce('uabe_phrase_panel'),
            'loading'    => __('Завантаження крилатих фраз…', 'ua-book-encyclopedia'),
            'error'      => __('Не вдалося завантажити фрази. Спробуйте ще раз.', 'ua-book-encyclopedia'),
            'countLabel' => __('Книг із фразами:', 'ua-book-encyclopedia'),
        ));
        $s = UABE_Core::settings();
        $page_ids = array_filter(array(absint($s['catalog_page_id'] ?? 0), absint($s['phrases_page_id'] ?? 0)));
        $has_sc = false;
        if (is_singular()) {
            $qo = get_queried_object();
            if ($qo instanceof WP_Post) {
                $has_sc = has_shortcode($qo->post_content, 'ua_book_catalog')
                    || has_shortcode($qo->post_content, 'ua_book_grid')
                    || has_shortcode($qo->post_content, 'ua_winged_phrases');
            }
        }
        if (is_singular(UABE_Core::CPT)
            || is_tax(array(UABE_Core::TAX_AUTHOR, UABE_Core::TAX_THEME, UABE_Core::TAX_CHARACTER))
            || ($page_ids && is_page($page_ids))
            || $has_sc) {
            wp_enqueue_style('uabe-public');
            wp_enqueue_script('uabe-public');
        }
    }

    private static function enqueue() { wp_enqueue_style('uabe-public'); wp_enqueue_script('uabe-public'); }

    /* ---------------- Дані книги ---------------- */

    public static function cover_html($id, $size = 'medium', $class = '') {
        $alt = esc_attr(get_the_title($id));
        if (has_post_thumbnail($id)) { return get_the_post_thumbnail($id, $size, array('class'=>$class, 'loading'=>'lazy', 'alt'=>$alt)); }
        $url = get_post_meta($id, '_uabe_cover_url', true);
        if ($url) { return '<img class="' . esc_attr($class) . '" loading="lazy" src="' . esc_url($url) . '" alt="' . $alt . '">'; }
        return '<span class="uabe-no-cover" aria-hidden="true"><span>' . esc_html(UABE_AI::cut(get_the_title($id), 40)) . '</span></span>';
    }

    /** Ціна та посилання на кожне опубліковане оголошення HivePress. */
    public static function listings($book_id) {
        $book_id = absint($book_id);
        if (!$book_id) { return array(); }
        $ids = get_post_meta($book_id, '_uabe_listing_ids', true);
        $id_list = array_unique(array_filter(array_map('absint', is_array($ids) ? $ids : array())));

        $listing_type = sanitize_key(UABE_Core::settings()['listing_post_type']);
        if ($listing_type && post_type_exists($listing_type)) {
            $linked = get_posts(array(
                'post_type'      => $listing_type,
                'post_status'    => 'publish',
                'numberposts'    => -1,
                'fields'         => 'ids',
                'meta_query'     => array(array('key'=>'_uabe_book_id','value'=>$book_id,'type'=>'NUMERIC')),
            ));
            if ($linked) {
                $id_list = array_values(array_unique(array_merge($id_list, array_map('absint', $linked))));
            }
        }

        $out = array();
        foreach ($id_list as $lid) {
            $p = get_post($lid);
            if (!$p || $p->post_status !== 'publish') { continue; }
            if ($listing_type && $p->post_type !== $listing_type) { continue; }
            $assigned = absint(get_post_meta($lid, '_uabe_book_id', true));
            if ($assigned && $assigned !== $book_id) { continue; }
            $price = self::listing_price($lid);
            $out[] = array(
                'id'    => $lid,
                'title' => get_the_title($lid),
                'url'   => get_permalink($lid),
                'price' => $price['text'],
                'value' => $price['value'],
                'date'  => get_the_date('d.m.Y', $lid),
            );
        }
        usort($out, function ($a, $b) {
            if ($a['value'] === null && $b['value'] === null) { return $a['id'] <=> $b['id']; }
            if ($a['value'] === null) { return 1; }
            if ($b['value'] === null) { return -1; }
            return $a['value'] <=> $b['value'];
        });
        return $out;
    }

    private static function listing_price($id) {
        foreach (array('hp_price','_price','price','_regular_price') as $key) {
            $v = get_post_meta($id, $key, true);
            if ($v !== '' && is_scalar($v)) {
                if (is_numeric($v)) {
                    $num = (float)$v;
                    $dec = (abs($num - round($num)) > 0.001) ? 2 : 0;
                    return array('text'=>number_format_i18n($num, $dec) . ' ' . __('грн', 'ua-book-encyclopedia'), 'value'=>$num);
                }
                $txt = sanitize_text_field((string)$v);
                $num = null;
                if (preg_match('/(\d+(?:[.,]\d+)?)/', str_replace(' ', '', $txt), $m)) {
                    $num = (float)str_replace(',', '.', $m[1]);
                }
                return array('text'=>$txt, 'value'=>$num);
            }
        }
        return array('text'=>'', 'value'=>null);
    }

    private static function format_listing_link_label($book_title, $author, $price_text) {
        $parts = array(trim((string)$book_title));
        if (trim((string)$author) !== '') { $parts[] = trim((string)$author); }
        $parts[] = trim((string)$price_text) !== '' ? trim((string)$price_text) : __('ціна договірна', 'ua-book-encyclopedia');
        return implode(' / ', $parts);
    }

    /* ---------------- Каталог із пошуком ---------------- */

    public static function catalog_shortcode($atts = array()) {
        $atts = shortcode_atts(array('view'=>'auto','columns'=>4,'count'=>24,'author'=>'','theme'=>''), $atts, 'ua_book_catalog');
        if ($atts['view'] === 'grid') { return self::grid_shortcode($atts); }
        self::enqueue();
        $search = isset($_GET['uabe_q']) ? sanitize_text_field(wp_unslash($_GET['uabe_q'])) : '';
        $sort   = isset($_GET['uabe_sort']) ? sanitize_key(wp_unslash($_GET['uabe_sort'])) : 'title';
        $paged  = max(1, absint($_GET['uabe_page'] ?? 1));
        $per    = max(1, min(96, absint($atts['count']) ?: 24));

        $args = array(
            'post_type'      => UABE_Core::CPT,
            'post_status'    => 'publish',
            'posts_per_page' => $per,
            'paged'          => $paged,
        );
        if ($sort === 'new') { $args['orderby'] = 'date'; $args['order'] = 'DESC'; }
        else { $args['orderby'] = 'title'; $args['order'] = 'ASC'; }
        $tax = array();
        if ($atts['author'] !== '') { $tax[] = array('taxonomy'=>UABE_Core::TAX_AUTHOR,'field'=>'slug','terms'=>sanitize_title($atts['author'])); }
        if ($atts['theme'] !== '') { $tax[] = array('taxonomy'=>UABE_Core::TAX_THEME,'field'=>'slug','terms'=>sanitize_title($atts['theme'])); }
        if ($tax) { $args['tax_query'] = $tax; }

        $mq = array('relation'=>'AND', array('key'=>'_uabe_generation_status','value'=>'complete'));
        if ($search !== '') {
            $words = array_slice(array_filter(explode(' ', UABE_Core::normalize($search)), function ($w) { return mb_strlen($w) >= 2; }), 0, 6);
            foreach ($words as $w) { $mq[] = array('key'=>'_uabe_search_index','value'=>$w,'compare'=>'LIKE'); }
        }
        $args['meta_query'] = $mq;
        $q = new WP_Query($args);
        $base = remove_query_arg(array('uabe_page'));

        $h  = '<div class="uabe uabe-catalog-wrap">';
        $h .= '<form class="uabe-search" method="get" action="' . esc_url(get_permalink()) . '" role="search">';
        $h .= '<label class="screen-reader-text" for="uabe-q">' . esc_html__('Пошук книги', 'ua-book-encyclopedia') . '</label>';
        $h .= '<input id="uabe-q" type="search" name="uabe_q" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Назва, автор, персонаж або подія…', 'ua-book-encyclopedia') . '">';
        $h .= '<select name="uabe_sort" aria-label="' . esc_attr__('Сортування', 'ua-book-encyclopedia') . '"><option value="title"' . selected($sort, 'title', false) . '>' . esc_html__('За назвою', 'ua-book-encyclopedia') . '</option><option value="new"' . selected($sort, 'new', false) . '>' . esc_html__('Нові', 'ua-book-encyclopedia') . '</option></select>';
        $h .= '<button type="submit">' . esc_html__('Знайти', 'ua-book-encyclopedia') . '</button>';
        if ($search !== '') { $h .= '<a class="uabe-reset" href="' . esc_url(remove_query_arg(array('uabe_q','uabe_page'))) . '">' . esc_html__('Скинути', 'ua-book-encyclopedia') . '</a>'; }
        $h .= '</form><p class="uabe-results-count">' . esc_html__('Книг:', 'ua-book-encyclopedia') . ' ' . number_format_i18n((int)$q->found_posts) . '</p>';
        $h .= '<div class="uabe-catalog uabe-cols-' . min(6, max(1, absint($atts['columns']))) . '">';
        while ($q->have_posts()) { $q->the_post(); $h .= self::card(get_the_ID()); }
        wp_reset_postdata();
        if (!$q->have_posts()) { $h .= '<p class="uabe-no-results">' . ($search !== '' ? esc_html__('За цим запитом книг не знайдено.', 'ua-book-encyclopedia') : esc_html__('Каталог ще наповнюється.', 'ua-book-encyclopedia')) . '</p>'; }
        $h .= '</div>';
        if ($q->max_num_pages > 1) {
            $links = paginate_links(array('base'=>add_query_arg('uabe_page', '%#%', $base),'format'=>'','current'=>$paged,'total'=>(int)$q->max_num_pages,'type'=>'array','prev_text'=>'←','next_text'=>'→'));
            if ($links) { $h .= '<nav class="uabe-pagination" aria-label="' . esc_attr__('Сторінки каталогу', 'ua-book-encyclopedia') . '">' . implode('', $links) . '</nav>'; }
        }
        return $h . '</div>';
    }

    public static function card($id) {
        $url = get_permalink($id);
        $author = get_post_meta($id, '_uabe_author', true);
        $listings = self::listings($id);
        $summary = get_post_meta($id, '_uabe_synopsis', true) ?: get_post_meta($id, '_uabe_about', true);
        $h  = '<article class="uabe-book-card"><a class="uabe-cover-link" href="' . esc_url($url) . '">' . self::cover_html($id, 'medium') . '</a>';
        $h .= '<div class="uabe-card-body"><h3><a href="' . esc_url($url) . '">' . esc_html(get_the_title($id)) . '</a></h3>';
        if ($author) { $h .= '<p class="uabe-author">' . esc_html($author) . '</p>'; }
        if ($summary) { $h .= '<p class="uabe-card-summary">' . esc_html(wp_trim_words(wp_strip_all_tags($summary), 26, '…')) . '</p>'; }
        $h .= '<p class="uabe-card-meta">';
        if ($listings) {
            $min = $listings[0]['price'];
            $h .= '<span class="uabe-chip">' . sprintf(esc_html(_n('%s пропозиція', '%s пропозицій', count($listings), 'ua-book-encyclopedia')), number_format_i18n(count($listings))) . '</span>';
            if ($min) { $h .= '<span class="uabe-chip uabe-chip-price">' . esc_html__('від', 'ua-book-encyclopedia') . ' ' . esc_html($min) . '</span>'; }
        }
        $films = get_post_meta($id, '_uabe_films', true);
        if (is_array($films) && $films) { $h .= '<span class="uabe-chip">▶ ' . esc_html__('екранізація', 'ua-book-encyclopedia') . '</span>'; }
        $h .= '</p><a class="uabe-read-more" href="' . esc_url($url) . '">' . esc_html__('Сторінка книги →', 'ua-book-encyclopedia') . '</a></div></article>';
        return $h;
    }

    /** UA Category Posts Grid: пресет із налаштувань, інакше звичайний каталог. */
    public static function grid_shortcode($atts = array()) {
        $atts = is_array($atts) ? $atts : array();
        $preset = absint($atts['id'] ?? UABE_Core::settings()['grid_preset_id']);
        if ($preset && class_exists('UACPG_Renderer') && method_exists('UACPG_Renderer', 'render_grid')) {
            $out = UACPG_Renderer::render_grid($preset, array('post_type'=>UABE_Core::CPT, 'uabe_book_catalog'=>1));
            if (is_string($out) && $out !== '') { return $out; }
        }
        if ($preset && shortcode_exists('ua_category_posts_grid')) {
            return do_shortcode('[ua_category_posts_grid id="' . $preset . '" post_type="' . UABE_Core::CPT . '"]');
        }
        $atts['view'] = 'auto';
        return self::catalog_shortcode($atts);
    }

    /* ---------------- Сторінка книги ---------------- */

    public static function single_content($content) {
        if (self::$rendering || is_admin() || !is_singular(UABE_Core::CPT) || (int)get_the_ID() !== (int)get_queried_object_id()) { return $content; }
        $id = get_the_ID();
        if (!UABE_Core::is_book_complete($id) && !current_user_can('edit_post', $id)) { return ''; }

        self::$rendering = true;
        self::enqueue();
        $author = (string)get_post_meta($id, '_uabe_author', true);
        $listings = self::listings($id);
        $phrases = get_post_meta($id, '_uabe_phrases', true);
        $phrases = is_array($phrases) ? array_filter($phrases, function ($p) { return is_array($p) && !empty($p['text']); }) : array();
        $films = get_post_meta($id, '_uabe_films', true);
        $films = is_array($films) ? array_filter($films, function ($f) { return !empty($f['url']); }) : array();
        $s = UABE_Core::settings();

        $sections = array();
        foreach (self::LABELS as $k => $label) {
            $v = (string)get_post_meta($id, '_uabe_' . $k, true);
            if (trim($v) !== '') { $sections[$k] = $v; }
        }

        // Шапка
        $h  = '<div class="uabe uabe-detail">';
        $h .= '<header class="uabe-hero"><div class="uabe-hero-cover">' . self::cover_html($id, 'large') . '</div><div class="uabe-hero-info">';
        if ($author) {
            $term = get_term_by('name', $author, UABE_Core::TAX_AUTHOR);
            $link = $term && !is_wp_error($term) ? get_term_link($term) : '';
            $h .= '<p class="uabe-hero-author">' . ($link && !is_wp_error($link) ? '<a href="' . esc_url($link) . '">' . esc_html($author) . '</a>' : esc_html($author)) . '</p>';
        }
        if (!empty($sections['synopsis'])) { $h .= '<p class="uabe-lead">' . esc_html(wp_trim_words($sections['synopsis'], 55, '…')) . '</p>'; }
        $biblio = get_post_meta($id, '_uabe_biblio', true);
        if (is_array($biblio) && $biblio) { $h .= '<p class="uabe-biblio">' . esc_html(implode(' · ', $biblio)) . '</p>'; }
        $h .= self::terms_chips($id);
        $h .= '<div class="uabe-hero-actions">';
        if ($listings) { $h .= '<a class="uabe-btn uabe-btn-primary" href="#uabe-buy">' . esc_html__('Оголошення', 'ua-book-encyclopedia') . ($listings[0]['price'] ? ' ' . esc_html__('від', 'ua-book-encyclopedia') . ' ' . esc_html($listings[0]['price']) : '') . ' · ' . count($listings) . '</a>'; }
        if ($films) { $h .= '<a class="uabe-btn" href="#uabe-films">▶ ' . esc_html__('Дивитися екранізацію', 'ua-book-encyclopedia') . '</a>'; }
        $h .= '</div></div></header>';

        // Зміст сторінки
        $toc = array();
        foreach ($sections as $k => $v) { $toc['uabe-' . $k] = self::LABELS[$k]; }
        if ($phrases) { $toc['uabe-quotes'] = __('Крилаті фрази', 'ua-book-encyclopedia'); }
        if ($films) { $toc['uabe-films'] = __('Екранізації', 'ua-book-encyclopedia'); }
        $toc['uabe-buy'] = __('Оголошення цієї книги', 'ua-book-encyclopedia');
        if (count($toc) > 2) {
            $h .= '<nav class="uabe-toc" aria-label="' . esc_attr__('Зміст', 'ua-book-encyclopedia') . '"><strong>' . esc_html__('Зміст', 'ua-book-encyclopedia') . '</strong><ol>';
            foreach ($toc as $anchor => $label) { $h .= '<li><a href="#' . esc_attr($anchor) . '">' . esc_html($label) . '</a></li>'; }
            $h .= '</ol></nav>';
        }
        if (trim(wp_strip_all_tags($content)) !== '') { $h .= '<div class="uabe-original-content">' . $content . '</div>'; }

        foreach ($sections as $k => $v) {
            $h .= '<section class="uabe-section" id="uabe-' . esc_attr($k) . '"><h2>' . esc_html(self::LABELS[$k]) . '</h2>' . self::text_html($v, $id, !empty($s['auto_link_titles']), in_array($k, array('characters','events'), true)) . '</section>';
        }
        if (count($sections) < count(self::LABELS) && current_user_can('edit_post', $id)) {
            $generation_status = (string)get_post_meta($id, '_uabe_generation_status', true);
            $is_waiting = in_array($generation_status, array('queued','processing'), true);
            $message = $is_waiting
                ? __('Енциклопедичну статтю поставлено в чергу. Вона стане видимою відвідувачам після повного наповнення.', 'ua-book-encyclopedia')
                : __('Книга ще не повністю заповнена (чернетка — прихована від відвідувачів).', 'ua-book-encyclopedia');
            $h .= '<section class="uabe-section uabe-pending"><p>' . esc_html($message) . '</p>';
            if (!$is_waiting) {
                $gen_url = wp_nonce_url(admin_url('admin-post.php?action=uabe_generate&book_id=' . $id), 'uabe_generate_' . $id);
                $h .= '<p><a class="uabe-btn uabe-btn-primary" href="' . esc_url($gen_url) . '">' . esc_html__('Дозаповнити книгу', 'ua-book-encyclopedia') . '</a></p>';
            }
            $h .= '</section>';
        }

        if ($phrases) {
            $h .= '<section class="uabe-section" id="uabe-quotes"><h2>' . esc_html__('Крилаті фрази та цитати', 'ua-book-encyclopedia') . '</h2><div class="uabe-quotes">';
            foreach ($phrases as $p) { $h .= self::quote_html($p); }
            $ph_url = !empty($s['phrases_page_id']) ? get_permalink($s['phrases_page_id']) : home_url('/winged-phrases/');
            $h .= '</div><p><a href="' . esc_url($ph_url) . '">' . esc_html__('Усі крилаті фрази з книг →', 'ua-book-encyclopedia') . '</a></p></section>';
        }

        if ($films) {
            $h .= '<section class="uabe-section" id="uabe-films"><h2>' . esc_html__('Екранізації та відео', 'ua-book-encyclopedia') . '</h2><div class="uabe-films">';
            foreach ($films as $f) {
                $img = !empty($f['image']) ? $f['image'] : (($yt = UABE_Core::youtube_id($f['url'])) ? 'https://img.youtube.com/vi/' . $yt . '/hqdefault.jpg' : '');
                $h .= '<a class="uabe-film" href="' . esc_url($f['url']) . '" target="_blank" rel="noopener">';
                $h .= '<span class="uabe-film-thumb">' . ($img ? '<img loading="lazy" src="' . esc_url($img) . '" alt="' . esc_attr($f['title'] ?? '') . '">' : '') . '<span class="uabe-play" aria-hidden="true">▶</span></span>';
                $h .= '<span class="uabe-film-title">' . esc_html($f['title'] ?? __('Екранізація', 'ua-book-encyclopedia')) . '</span></a>';
            }
            $h .= '</div></section>';
        }

        $h .= '<section class="uabe-section uabe-buy" id="uabe-buy"><h2>' . esc_html__('Оголошення цієї книги', 'ua-book-encyclopedia') . '</h2>' . self::listings_html($listings, $id) . '</section>';
        $h .= self::related_html($id);

        $src = get_post_meta($id, '_uabe_sources', true);
        if (is_array($src) && $src) {
            $h .= '<section class="uabe-sources"><h2>' . esc_html__('Джерела', 'ua-book-encyclopedia') . '</h2><ul>';
            foreach ($src as $u) { if (is_string($u) && wp_http_validate_url($u)) { $h .= '<li><a href="' . esc_url($u) . '" target="_blank" rel="noopener nofollow">' . esc_html(wp_parse_url($u, PHP_URL_HOST)) . '</a></li>'; } }
            $h .= '</ul></section>';
        }
        $h .= '</div>';
        self::$rendering = false;
        return $h;
    }

    private static function terms_chips($id) {
        $h = '';
        foreach (array(UABE_Core::TAX_THEME => '', UABE_Core::TAX_CHARACTER => 'uabe-chip-char') as $tax => $cls) {
            $terms = get_the_terms($id, $tax);
            if (!$terms || is_wp_error($terms)) { continue; }
            foreach (array_slice($terms, 0, 10) as $t) {
                $l = get_term_link($t);
                if (!is_wp_error($l)) { $h .= '<a class="uabe-chip ' . $cls . '" href="' . esc_url($l) . '">' . esc_html($t->name) . '</a>'; }
            }
        }
        return $h ? '<p class="uabe-terms">' . $h . '</p>' : '';
    }

    private static function quote_source_label($url) {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if (strpos($host, 'uk.wikiquote.org') !== false) { return __('Джерело: Українські Вікіцитати ↗', 'ua-book-encyclopedia'); }
        if (strpos($host, 'en.wikiquote.org') !== false) { return __('Джерело: English Wikiquote ↗', 'ua-book-encyclopedia'); }
        if (strpos($host, 'uk.wikipedia.org') !== false) { return __('Джерело: Українська Вікіпедія ↗', 'ua-book-encyclopedia'); }
        if (strpos($host, 'en.wikipedia.org') !== false) { return __('Джерело: English Wikipedia ↗', 'ua-book-encyclopedia'); }
        return $host ? sprintf(__('Джерело (%s) ↗', 'ua-book-encyclopedia'), $host) : __('Джерело ↗', 'ua-book-encyclopedia');
    }

    public static function quote_html($p) {
        $h = '<blockquote class="uabe-quote"><p>«' . esc_html(UABE_Core::utrim($p['text'])) . '»</p>';
        if (!empty($p['meaning'])) { $h .= '<p class="uabe-quote-meaning"><strong>' . esc_html__('Значення:', 'ua-book-encyclopedia') . '</strong> ' . esc_html($p['meaning']) . '</p>'; }
        if (!empty($p['context'])) { $h .= '<cite>' . esc_html($p['context']) . '</cite>'; }
        if (!empty($p['source_url']) && wp_http_validate_url($p['source_url'])) {
            $h .= '<p class="uabe-quote-source"><a href="' . esc_url($p['source_url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::quote_source_label($p['source_url'])) . '</a></p>';
        }
        return $h . '</blockquote>';
    }

    private static function text_html($text, $self_id, $autolink, $as_list = false) {
        $esc = esc_html($text);
        if ($autolink) { $esc = self::autolink($esc, $self_id); }
        $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $esc)));
        if ($as_list && count($lines) > 1) {
            return '<ul class="uabe-list">' . implode('', array_map(function ($l) { return '<li>' . preg_replace('/^[-•*\d.)\s]+/u', '', $l) . '</li>'; }, $lines)) . '</ul>';
        }
        return '<div class="uabe-text">' . wpautop($esc) . '</div>';
    }

    private static function autolink($html, $self_id) {
        static $done = array();
        $self_key = (string)get_post_meta($self_id, '_uabe_title_key', true);
        foreach (UABE_Core::title_index() as $tk => $row) {
            if ($tk === $self_key || (int)$row[0] === (int)$self_id || isset($done[$row[0]]) || mb_strlen($row[1]) < 5) { continue; }
            $title = esc_html($row[1]);
            if ((function_exists('mb_stripos') ? mb_stripos($html, $title) : stripos($html, $title)) === false) { continue; }
            $re = '/(?<![\p{L}\p{N}])(' . preg_quote($title, '/') . ')(?![\p{L}\p{N}])/iu';
            $parts = preg_split('/(<a\b[^>]*>.*?<\/a>)/su', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $i => $part) {
                if ($i % 2 === 1) { continue; }
                $new = preg_replace($re, '<a class="uabe-autolink" href="' . esc_url(get_permalink($row[0])) . '">$1</a>', $part, 1);
                if ($new !== null && $new !== $part) { $parts[$i] = $new; $done[$row[0]] = 1; break; }
            }
            $html = implode('', $parts);
            if (count($done) >= 15) { break; }
        }
        return $html;
    }

    /** Простий список відповідних оголошень HivePress у форматі: Назва книги / Автор / Ціна */
    private static function listings_html($listings, $book_id = 0) {
        if (!$listings) { return '<p class="uabe-empty">' . esc_html__('Наразі активних оголошень цієї книги немає. Загляньте пізніше — сторінка оновлюється автоматично.', 'ua-book-encyclopedia') . '</p>'; }
        $book_title = $book_id ? get_the_title($book_id) : '';
        $author = $book_id ? (string)get_post_meta($book_id, '_uabe_author', true) : '';
        $h = '<ul class="uabe-listings-simple">';
        foreach ($listings as $l) {
            $label = self::format_listing_link_label($book_title !== '' ? $book_title : $l['title'], $author, $l['price']);
            $h .= '<li><a href="' . esc_url($l['url']) . '">' . esc_html($label) . '</a></li>';
        }
        return $h . '</ul>';
    }

    private static function related_html($id) {
        $h = '';
        $authors = wp_get_post_terms($id, UABE_Core::TAX_AUTHOR, array('fields'=>'ids'));
        if (!is_wp_error($authors) && $authors) {
            $same = get_posts(array(
                'post_type'=>UABE_Core::CPT,'post_status'=>'publish','numberposts'=>8,'post__not_in'=>array($id),
                'tax_query'=>array(array('taxonomy'=>UABE_Core::TAX_AUTHOR,'terms'=>$authors)),
                'meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>'complete')),
            ));
            if ($same) { $h .= self::mini_list(__('Інші книги автора', 'ua-book-encyclopedia'), $same); }
        }
        $terms = array();
        foreach (array(UABE_Core::TAX_THEME, UABE_Core::TAX_CHARACTER) as $tx) {
            $t = wp_get_post_terms($id, $tx, array('fields'=>'ids'));
            if (!is_wp_error($t) && $t) { $terms[$tx] = $t; }
        }
        if ($terms) {
            $tq = array('relation'=>'OR');
            foreach ($terms as $tx => $ids) { $tq[] = array('taxonomy'=>$tx,'terms'=>$ids); }
            $cand = get_posts(array(
                'post_type'=>UABE_Core::CPT,'post_status'=>'publish','numberposts'=>40,'post__not_in'=>array($id),
                'tax_query'=>$tq,
                'meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>'complete')),
            ));
            $scored = array();
            foreach ($cand as $c) {
                $score = 0;
                foreach ($terms as $tx => $ids) {
                    $ct = wp_get_post_terms($c->ID, $tx, array('fields'=>'ids'));
                    if (!is_wp_error($ct)) { $score += count(array_intersect($ids, $ct)) * ($tx === UABE_Core::TAX_CHARACTER ? 2 : 1); }
                }
                $scored[] = array($score, $c);
            }
            usort($scored, function ($a, $b) { return $b[0] <=> $a[0]; });
            $similar = array_map(function ($x) { return $x[1]; }, array_slice($scored, 0, 8));
            if ($similar) { $h .= self::mini_list(__('Схожі книги', 'ua-book-encyclopedia'), $similar); }
        }
        return $h ? '<section class="uabe-section uabe-related" id="uabe-related">' . $h . '</section>' : '';
    }

    private static function mini_list($title, $posts) {
        $h = '<h2>' . esc_html($title) . '</h2><div class="uabe-mini">';
        foreach ($posts as $p) {
            $h .= '<a class="uabe-mini-item" href="' . esc_url(get_permalink($p)) . '">' . self::cover_html($p->ID, 'thumbnail') . '<span>' . esc_html(get_the_title($p)) . '</span></a>';
        }
        return $h . '</div>';
    }

    /* ---------------- Крилаті фрази ---------------- */

    public static function phrases_shortcode() {
        self::enqueue();
        $ids = get_posts(array(
            'post_type'      => UABE_Core::CPT,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'title',
            'order'          => 'ASC',
            'meta_query'     => array(
                array('key'=>'_uabe_phrases','compare'=>'EXISTS'),
            ),
        ));
        $groups = array();
        foreach ($ids as $id) {
            $raw = get_post_meta($id, '_uabe_phrases', true);
            $author = trim((string)get_post_meta($id, '_uabe_author', true));
            $title = get_the_title($id);
            $title_key = (string)get_post_meta($id, '_uabe_title_key', true);
            if ($title_key === '') { $title_key = UABE_Core::normalize($title); }
            $author_key = (string)get_post_meta($id, '_uabe_author_key', true);
            if ($author_key === '') { $author_key = UABE_Core::normalize($author); }
            $group_key = $title_key . '|' . $author_key;
            $valid_phrases = array();
            foreach (is_array($raw) ? $raw : array() as $phrase) {
                if (!is_array($phrase) || empty($phrase['text'])) { continue; }
                $txt = UABE_Core::utrim(wp_strip_all_tags((string)$phrase['text']));
                $pkey = UABE_Core::normalize($txt);
                if ($txt === '' || $pkey === '') { continue; }
                $valid_phrases[$pkey] = trim($txt . ' ' . wp_strip_all_tags((string)($phrase['meaning'] ?? '')) . ' ' . wp_strip_all_tags((string)($phrase['context'] ?? '')));
            }
            if (!$valid_phrases) { continue; }
            if (!isset($groups[$group_key])) {
                $groups[$group_key] = array('title'=>$title,'author'=>$author,'book_ids'=>array(),'phrase_map'=>array());
            }
            $groups[$group_key]['book_ids'][] = (int)$id;
            foreach ($valid_phrases as $pkey => $ptext) {
                if (!isset($groups[$group_key]['phrase_map'][$pkey])) {
                    $groups[$group_key]['phrase_map'][$pkey] = $ptext;
                }
            }
            if ($groups[$group_key]['author'] === '' && $author !== '') { $groups[$group_key]['author'] = $author; }
        }
        $h = '<div class="uabe uabe-phrases">';
        if ($groups) {
            $h .= '<div class="uabe-phrase-search-wrap">';
            $h .= '<label class="screen-reader-text" for="uabe-phrase-filter">' . esc_html__('Пошук крилатої фрази, книги або автора', 'ua-book-encyclopedia') . '</label>';
            $h .= '<input id="uabe-phrase-filter" class="uabe-phrase-filter" type="search" placeholder="' . esc_attr__('Пошук фрази, назви книги або автора…', 'ua-book-encyclopedia') . '">';
            $h .= '<span class="uabe-phrase-status" aria-live="polite">' . esc_html__('Книг із фразами:', 'ua-book-encyclopedia') . ' ' . number_format_i18n(count($groups)) . '</span>';
            $h .= '</div>';
            foreach ($groups as $group) {
                $book_ids = array_values(array_unique(array_map('absint', $group['book_ids'])));
                if (!$book_ids) { continue; }
                $panel_id = 'uabe-phrase-panel-' . $book_ids[0];
                $count = count($group['phrase_map']);
                $search_blob = UABE_Core::normalize($group['title'] . ' ' . $group['author'] . ' ' . implode(' ', $group['phrase_map']));
                $h .= '<section class="uabe-phrase-book" data-search="' . esc_attr($search_blob) . '">';
                $h .= '<button class="uabe-phrase-toggle" type="button" aria-expanded="false" aria-controls="' . esc_attr($panel_id) . '" data-book-ids="' . esc_attr(implode(',', $book_ids)) . '">';
                $h .= '<span>' . esc_html($group['title']) . ($group['author'] !== '' ? ' <small>— ' . esc_html($group['author']) . '</small>' : '') . '</span>';
                $h .= '<span class="uabe-phrase-meta"><span class="uabe-count" title="' . esc_attr__('Кількість фраз', 'ua-book-encyclopedia') . '">' . number_format_i18n($count) . '</span><span class="uabe-phrase-chevron" aria-hidden="true">＋</span></span>';
                $h .= '</button><div class="uabe-phrase-panel" id="' . esc_attr($panel_id) . '" hidden aria-live="polite"></div></section>';
            }
            $h .= '<p class="uabe-phrase-empty" hidden>' . esc_html__('За цим запитом крилатих фраз або книг не знайдено.', 'ua-book-encyclopedia') . '</p>';
        } else {
            $h .= '<p class="uabe-empty">' . esc_html__('Крилаті фрази ще не додані до енциклопедії.', 'ua-book-encyclopedia') . '</p>';
        }
        return $h . '</div>';
    }

    /** AJAX: повертає фрази (з поясненням, контекстом та джерелом), оголошення та посилання на книгу/кіно. */
    public static function ajax_phrase_panel() {
        check_ajax_referer('uabe_phrase_panel', 'nonce');
        $raw_ids = isset($_POST['book_ids']) ? sanitize_text_field(wp_unslash($_POST['book_ids'])) : '';
        $ids = array_values(array_unique(array_filter(array_map('absint', explode(',', $raw_ids)))));
        if (!$ids || count($ids) > 100) { wp_send_json_error(array('message'=>__('Некоректний запит.', 'ua-book-encyclopedia')), 400); }
        $first = get_post($ids[0]);
        if (!$first || $first->post_type !== UABE_Core::CPT || $first->post_status !== 'publish') { wp_send_json_error(array('message'=>__('Книгу не знайдено.', 'ua-book-encyclopedia')), 404); }
        $title_key = (string)get_post_meta($ids[0], '_uabe_title_key', true);
        if ($title_key === '') { $title_key = UABE_Core::normalize(get_the_title($ids[0])); }
        $author_key = (string)get_post_meta($ids[0], '_uabe_author_key', true);
        if ($author_key === '') { $author_key = UABE_Core::normalize((string)get_post_meta($ids[0], '_uabe_author', true)); }
        foreach ($ids as $id) {
            if (get_post_type($id) !== UABE_Core::CPT || get_post_status($id) !== 'publish') { wp_send_json_error(array('message'=>__('Некоректний запис книги.', 'ua-book-encyclopedia')), 400); }
            $tk = (string)get_post_meta($id, '_uabe_title_key', true);
            if ($tk === '') { $tk = UABE_Core::normalize(get_the_title($id)); }
            $ak = (string)get_post_meta($id, '_uabe_author_key', true);
            if ($ak === '') { $ak = UABE_Core::normalize((string)get_post_meta($id, '_uabe_author', true)); }
            if ($tk !== $title_key || $ak !== $author_key) { wp_send_json_error(array('message'=>__('Записи не належать одній книзі.', 'ua-book-encyclopedia')), 400); }
        }
        wp_send_json_success(array('html'=>self::phrase_panel_html($ids)));
    }

    private static function phrase_panel_html($book_ids) {
        $title = get_the_title($book_ids[0]);
        $author = trim((string)get_post_meta($book_ids[0], '_uabe_author', true));
        $phrases = array(); $seen = array(); $film_url = ''; $listing_map = array();
        foreach ($book_ids as $book_id) {
            $raw = get_post_meta($book_id, '_uabe_phrases', true);
            foreach (is_array($raw) ? $raw : array() as $phrase) {
                if (!is_array($phrase) || empty($phrase['text'])) { continue; }
                $line = UABE_Core::utrim(wp_strip_all_tags((string)$phrase['text']));
                $key = UABE_Core::normalize($line);
                if ($line === '' || $key === '') { continue; }
                $item = array(
                    'text'       => $line,
                    'meaning'    => sanitize_textarea_field((string)($phrase['meaning'] ?? '')),
                    'context'    => sanitize_text_field((string)($phrase['context'] ?? '')),
                    'source_url' => !empty($phrase['source_url']) && wp_http_validate_url($phrase['source_url']) ? esc_url_raw($phrase['source_url']) : '',
                );
                if (isset($seen[$key])) {
                    $at = $seen[$key];
                    foreach (array('meaning','context','source_url') as $f) {
                        if ($phrases[$at][$f] === '' && $item[$f] !== '') { $phrases[$at][$f] = $item[$f]; }
                    }
                    continue;
                }
                $seen[$key] = count($phrases);
                $phrases[] = $item;
            }
            foreach (self::listings($book_id) as $listing) { $listing_map[(int)$listing['id']] = $listing; }
            if ($film_url === '') {
                $films = get_post_meta($book_id, '_uabe_films', true);
                foreach (is_array($films) ? $films : array() as $item) {
                    if (!empty($item['url']) && wp_http_validate_url($item['url'])) {
                        $film_url = $item['url'];
                        break;
                    }
                }
            }
        }
        if (!$phrases) { return '<p class="uabe-empty">' . esc_html__('Для цієї книги крилатих фраз поки немає.', 'ua-book-encyclopedia') . '</p>'; }
        $listings = array_values($listing_map);
        usort($listings, function ($a, $b) {
            if ($a['value'] === null && $b['value'] === null) { return $a['id'] <=> $b['id']; }
            if ($a['value'] === null) { return 1; }
            if ($b['value'] === null) { return -1; }
            return $a['value'] <=> $b['value'];
        });
        $h = '<div class="uabe-quotes">';
        foreach ($phrases as $phrase) { $h .= self::quote_html($phrase); }
        $h .= '</div>';
        if ($listings) {
            $h .= '<ul class="uabe-phrase-listings">';
            foreach ($listings as $listing) {
                $label = self::format_listing_link_label($title, $author, $listing['price']);
                $h .= '<li><a href="' . esc_url($listing['url']) . '">' . esc_html($label) . '</a></li>';
            }
            $h .= '</ul>';
        }
        $actions = array();
        if ($film_url !== '') {
            $actions[] = '<a href="' . esc_url($film_url) . '" target="_blank" rel="noopener noreferrer">▶ ' . esc_html__('Дивитись кіно', 'ua-book-encyclopedia') . '</a>';
        }
        if (UABE_Core::is_book_complete($book_ids[0])) {
            $actions[] = '<a href="' . esc_url(get_permalink($book_ids[0])) . '">' . esc_html__('Сторінка книги →', 'ua-book-encyclopedia') . '</a>';
        }
        if ($actions) {
            $h .= '<div class="uabe-phrase-actions">' . implode(' ', $actions) . '</div>';
        }
        return $h;
    }

    /* ---------------- Перелінковка з оголошення на книгу ---------------- */

    public static function book_link_shortcode($atts = array()) {
        $lid = absint($atts['listing'] ?? get_the_ID());
        $book = absint(get_post_meta($lid, '_uabe_book_id', true));
        if (!$book || get_post_status($book) !== 'publish' || !UABE_Core::is_book_complete($book)) { return ''; }
        self::enqueue();
        $n = count(self::listings($book));
        return '<div class="uabe uabe-listing-box"><a href="' . esc_url(get_permalink($book)) . '"><strong>📖 ' . esc_html(get_the_title($book)) . '</strong> — ' . esc_html__('енциклопедична сторінка: опис, сюжет, цитати, екранізації', 'ua-book-encyclopedia') . ($n > 1 ? ' ' . sprintf(esc_html__('та ще %d пропозицій', 'ua-book-encyclopedia'), $n - 1) : '') . ' →</a></div>';
    }

    public static function listing_content($content) {
        $s = UABE_Core::settings();
        if (is_admin() || !is_singular(sanitize_key($s['listing_post_type'])) || (int)get_the_ID() !== (int)get_queried_object_id() || has_shortcode($content, 'ua_book_link')) { return $content; }
        return $content . self::book_link_shortcode(array('listing'=>get_the_ID()));
    }

    public static function hivepress_block($template) {
        if (!function_exists('hivepress') || !is_array($template)) { return $template; }
        $html = self::book_link_shortcode(array('listing'=>get_queried_object_id()));
        if ($html === '') { return $template; }
        $block = array('uabe_book_link'=>array('type'=>'content','content'=>$html,'_order'=>25));
        try {
            $hp = hivepress();
            if (isset($hp->helper) && method_exists($hp->helper, 'merge_trees')) {
                return $hp->helper->merge_trees($template, array('blocks'=>array('page_content'=>array('blocks'=>$block))));
            }
        } catch (\Throwable $e) { return $template; }
        return $template;
    }

    /* ---------------- SEO: schema.org Book ---------------- */

    public static function json_ld() {
        if (!is_singular(UABE_Core::CPT)) { return; }
        $id = get_queried_object_id();
        if (!UABE_Core::is_book_complete($id)) { return; }
        $data = array('@context'=>'https://schema.org','@type'=>'Book','name'=>get_the_title($id),'url'=>get_permalink($id),'inLanguage'=>'uk');
        $a = get_post_meta($id, '_uabe_author', true);
        if ($a) { $data['author'] = array('@type'=>'Person','name'=>$a); }
        $d = get_post_meta($id, '_uabe_synopsis', true) ?: get_post_meta($id, '_uabe_about', true);
        if ($d) { $data['description'] = wp_trim_words(wp_strip_all_tags($d), 50, '…'); }
        $img = get_the_post_thumbnail_url($id, 'large') ?: get_post_meta($id, '_uabe_cover_url', true);
        if ($img) { $data['image'] = $img; }
        $ls = self::listings($id);
        $prices = array_filter(array_map(function ($l) { return $l['value']; }, $ls), function ($v) { return $v !== null; });
        if ($prices) { $data['offers'] = array('@type'=>'AggregateOffer','priceCurrency'=>'UAH','lowPrice'=>min($prices),'highPrice'=>max($prices),'offerCount'=>count($ls)); }
        echo '<script type="application/ld+json">' . wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>' . "\n";
    }
}
