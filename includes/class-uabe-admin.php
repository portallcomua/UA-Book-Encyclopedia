<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Admin {

    const STATUS = array(
        'new'                     => 'Нова',
        'queued'                  => 'У черзі',
        'processing'              => 'Обробка',
        'complete'                => 'Готово',
        'partial'                 => 'Частково',
        'no_sources'              => 'Немає джерел',
        'needs_editorial_content' => 'Потрібна ручна правка',
        'needs_api_key'           => 'Потрібен AI API-ключ',
        'error'                   => 'Помилка',
    );

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
        add_action('update_option_' . UABE_Core::OPTION, array(__CLASS__, 'settings_updated'), 10, 3);
        add_action('admin_notices', array(__CLASS__, 'notices'));
        foreach (array('sync','generate','import_films','generate_all','queue_phrases','test_ai','run_batch','check_updates','check_license') as $a) {
            add_action('admin_post_uabe_' . $a, array(__CLASS__, 'action_' . $a));
        }
        add_action('wp_ajax_uabe_admin_run_batch', array(__CLASS__, 'ajax_admin_run_batch'));
        add_action('add_meta_boxes', array(__CLASS__, 'meta_boxes'));
        add_action('save_post_' . UABE_Core::CPT, array(__CLASS__, 'save_book'), 10, 2);
        add_action('save_post', array(__CLASS__, 'save_listing'), 10, 2);
        add_filter('manage_' . UABE_Core::CPT . '_posts_columns', array(__CLASS__, 'columns'));
        add_action('manage_' . UABE_Core::CPT . '_posts_custom_column', array(__CLASS__, 'column'), 10, 2);
        add_filter('post_row_actions', array(__CLASS__, 'row_actions'), 10, 2);
        add_action('restrict_manage_posts', array(__CLASS__, 'admin_filter_dropdown'));
        add_action('pre_get_posts', array(__CLASS__, 'admin_filter_query'));
    }

    private static function back($args = array()) {
        wp_safe_redirect(add_query_arg($args, admin_url('edit.php?post_type=' . UABE_Core::CPT . '&page=uabe-settings')));
        exit;
    }

    private static function guard($nonce) {
        if (!current_user_can('manage_options')) { wp_die(__('Недостатньо прав.', 'ua-book-encyclopedia')); }
        check_admin_referer($nonce);
    }

    public static function menu() {
        add_submenu_page(
            'edit.php?post_type=' . UABE_Core::CPT,
            __('Налаштування енциклопедії', 'ua-book-encyclopedia'),
            __('Налаштування', 'ua-book-encyclopedia'),
            'manage_options',
            'uabe-settings',
            array(__CLASS__, 'page')
        );
    }

    public static function register_settings() {
        register_setting('uabe_settings_group', UABE_Core::OPTION, array('sanitize_callback'=>array(__CLASS__, 'sanitize')));
    }

    public static function settings_updated($old, $new, $option) {
        UABE_Core::ensure_pages();
        if (class_exists('UABE_PayBox')) {
            UABE_PayBox::clear_cache();
        }
        if (UABE_AI::mode() !== 'none') {
            UABE_Core::queue_incomplete_books();
            UABE_Core::queue_books_without_phrases();
            spawn_cron();
        }
    }

    public static function sanitize($in) {
        $in  = is_array($in) ? $in : array();
        $old = UABE_Core::settings();
        $out = $old;
        $out['listing_post_type'] = sanitize_key($in['listing_post_type'] ?? 'hp_listing') ?: 'hp_listing';
        $out['author_meta_key']   = sanitize_key($in['author_meta_key'] ?? '');
        foreach (array('clean_titles','auto_sync','auto_generate','auto_link_titles','free_ai_enabled','ai_enabled') as $cb) { $out[$cb] = !empty($in[$cb]) ? 1 : 0; }
        $out['batch_size']     = max(1, min(10, absint($in['batch_size'] ?? 2)));
        $out['grid_preset_id'] = absint($in['grid_preset_id'] ?? 0);

        $fe = esc_url_raw(trim((string)($in['free_ai_endpoint'] ?? '')));
        $out['free_ai_endpoint'] = (wp_parse_url($fe, PHP_URL_SCHEME) === 'https') ? $fe : $old['free_ai_endpoint'];
        $out['free_ai_model']    = sanitize_text_field($in['free_ai_model'] ?? 'openai');
        $free_key = trim((string)($in['free_ai_api_key'] ?? ''));
        if (!empty($in['free_ai_api_key_delete'])) { $out['free_ai_api_key'] = ''; }
        elseif ($free_key !== '') { $out['free_ai_api_key'] = sanitize_text_field($free_key); $out['free_ai_enabled'] = 1; }

        $providers = UABE_AI::providers();
        $out['ai_provider'] = isset($providers[$in['ai_provider'] ?? '']) ? $in['ai_provider'] : 'openai';
        $ep = esc_url_raw(trim((string)($in['ai_endpoint'] ?? '')));
        $out['ai_endpoint'] = ($ep === '' || wp_parse_url($ep, PHP_URL_SCHEME) === 'https') ? $ep : $old['ai_endpoint'];
        $out['ai_model']    = sanitize_text_field($in['ai_model'] ?? '');
        $key = trim((string)($in['ai_api_key'] ?? ''));
        if (!empty($in['ai_api_key_delete'])) { $out['ai_api_key'] = ''; }
        elseif ($key !== '') { $out['ai_api_key'] = sanitize_text_field($key); }
        if ($key !== '') { $out['ai_enabled'] = 1; }
        $out['ai_temperature'] = max(0, min(1, (float)($in['ai_temperature'] ?? 0.4)));
        $out['ai_max_tokens']  = max(1200, min(16000, absint($in['ai_max_tokens'] ?? 7000)));
        $out['ai_timeout']     = max(20, min(240, absint($in['ai_timeout'] ?? 120)));
        return $out;
    }

    private static function count_statuses($statuses) {
        $q = new WP_Query(array(
            'post_type'      => UABE_Core::CPT,
            'post_status'    => array('publish','draft','pending','private'),
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => array(array('key'=>'_uabe_generation_status','value'=>(array)$statuses,'compare'=>'IN')),
        ));
        return (int)$q->found_posts;
    }

    private static function count_waiting() {
        $q = new WP_Query(array(
            'post_type'      => UABE_Core::CPT,
            'post_status'    => array('publish','draft','pending','private'),
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => array('relation'=>'OR',
                array('key'=>'_uabe_generation_status','compare'=>'NOT EXISTS'),
                array('key'=>'_uabe_generation_status','value'=>array('new','queued','processing'),'compare'=>'IN'),
            ),
        ));
        return (int)$q->found_posts;
    }

    private static function total_books_count() {
        $counts = wp_count_posts(UABE_Core::CPT);
        if (!$counts) { return 0; }
        return (int)($counts->publish ?? 0) + (int)($counts->draft ?? 0) + (int)($counts->pending ?? 0) + (int)($counts->private ?? 0);
    }

    public static function notices() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (empty($_GET['page']) && empty($_GET['uabe_generated']) && empty($_GET['uabe_generation']) && empty($_GET['uabe_updates']) && !isset($_GET['uabe_license']) && (!$screen || $screen->post_type !== UABE_Core::CPT)) { return; }
        $map = array(
            'uabe_synced'  => array('success', __('Синхронізацію виконано. Оброблено оголошень: %d.', 'ua-book-encyclopedia')),
            'uabe_films'   => array('success', __('Імпорт екранізацій: прив’язано нових відео — %d.', 'ua-book-encyclopedia')),
            'uabe_queued'  => array('success', __('Поставлено в чергу книг: %d. Наповнення йде у фоні.', 'ua-book-encyclopedia')),
            'uabe_phrases_queued' => array('success', __('Поставлено в чергу книг без крилатих фраз: %d.', 'ua-book-encyclopedia')),
            'uabe_batch'   => array('success', __('Оброблено книг зараз: %d.', 'ua-book-encyclopedia')),
        );
        foreach ($map as $k => $m) {
            if (isset($_GET[$k])) { printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($m[0]), esc_html(sprintf($m[1], absint($_GET[$k])))); }
        }
        if (isset($_GET['uabe_generation']) && $_GET['uabe_generation'] === 'queued') {
            echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__('Книгу поставлено в чергу наповнення. Статус оновиться після завершення фонової обробки.', 'ua-book-encyclopedia') . '</p></div>';
        }
        if (isset($_GET['uabe_updates'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Кеш оновлень GitHub очищено. Тепер сторінка «Плагіни» покаже найновіший реліз.', 'ua-book-encyclopedia') . '</p></div>';
        }
        if (isset($_GET['uabe_license'])) {
            $ok = $_GET['uabe_license'] === '1';
            $msg = $ok
                ? __('PRO-ліцензію UA Project Manager → Pay Box підтверджено. Незаповнені книги поставлено в чергу.', 'ua-book-encyclopedia')
                : __('PRO-ліцензію не знайдено або Pay Box хаб недоступний. Перевірте домен/email у білому списку UA Project Manager → Pay Box.', 'ua-book-encyclopedia');
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $ok ? 'success' : 'warning', esc_html($msg));
        }
        if (isset($_GET['uabe_generated'])) {
            $ok = $_GET['uabe_generated'] === '1';
            $msg = $ok ? __('Сторінку книги наповнено.', 'ua-book-encyclopedia') : __('Наповнити не вдалося: ', 'ua-book-encyclopedia') . sanitize_text_field(wp_unslash($_GET['uabe_msg'] ?? ''));
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $ok ? 'success' : 'error', esc_html($msg));
        }
    }

    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        $s = UABE_Core::settings();
        $o = esc_attr(UABE_Core::OPTION);
        $total    = self::total_books_count();
        $complete = self::count_statuses(array('complete'));
        $partial  = self::count_statuses(array('partial'));
        $waiting  = self::count_waiting();
        $errors   = self::count_statuses(array('error'));
        $needs    = self::count_statuses(array('needs_api_key','needs_editorial_content','no_sources'));
        $mode = UABE_AI::mode();
        $paybox_st = class_exists('UABE_PayBox') ? UABE_PayBox::status() : array('active' => false);
        $paybox_ready = !empty($paybox_st['active']);
        $res = get_option('uabe_last_sync_result', array());
        $fr  = get_option('uabe_last_films_import', array());
        $providers = UABE_AI::providers();
        $queued_now = UABE_Core::queued_count();
        ?>
        <div class="wrap uabe-admin">
        <h1>📚 UA Book Encyclopedia <small style="font-size:13px;color:#666">v<?php echo esc_html(UABE_VERSION); ?></small></h1>
        <?php if (UABE_EDITION !== 'wporg') : ?>
            <p class="description">
                <strong>UA Project Manager Pay Box:</strong>
                <?php if ($paybox_ready) : ?>
                    <span style="color:#1d7a36;font-weight:600"><?php echo esc_html__('PRO-ліцензія активна', 'ua-book-encyclopedia'); ?></span>
                    (<?php echo esc_html(($paybox_st['environment'] ?? 'active') . ' · ' . ($paybox_st['method'] ?? 'domain') . (!empty($paybox_st['domain']) ? ' · ' . $paybox_st['domain'] : '')); ?>).
                <?php else : ?>
                    <span style="color:#b32d2e;font-weight:600"><?php echo esc_html__('PRO-ліцензія не активна.', 'ua-book-encyclopedia'); ?></span>
                    <?php echo esc_html(sprintf(__('Домен: %s · сервіс: ua-book-encyclopedia.', 'ua-book-encyclopedia'), $paybox_st['domain'] ?? wp_parse_url(home_url('/'), PHP_URL_HOST))); ?>
                    <?php if (!empty($paybox_st['error'])) { echo ' (' . esc_html($paybox_st['error']) . ')'; } ?>
                <?php endif; ?>
                <a class="button button-small" style="margin-left:8px" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_check_license'), 'uabe_check_license')); ?>"><?php echo esc_html__('Перевірити PRO-ліцензію зараз', 'ua-book-encyclopedia'); ?></a>
            </p>
        <?php endif; ?>
        <?php if (!empty($s['last_error'])) : ?><div class="notice notice-error"><p><?php echo esc_html($s['last_error']); ?></p></div><?php endif; ?>

        <div style="display:flex;gap:12px;flex-wrap:wrap;margin:16px 0">
            <?php
            $cards = array(
                array(__('Всього книг у каталозі', 'ua-book-encyclopedia'), $total, '#0057b7'),
                array(__('Повністю заповнено', 'ua-book-encyclopedia'), $complete, '#1d7a36'),
                array(__('Заповнено частково', 'ua-book-encyclopedia'), $partial, '#dba617'),
                array(__('Очікують обробки', 'ua-book-encyclopedia'), $waiting, '#2271b1'),
                array(__('Мають помилки', 'ua-book-encyclopedia'), $errors, '#b32d2e'),
                array(__('Потребують даних або API', 'ua-book-encyclopedia'), $needs, '#8c5300'),
            );
            foreach ($cards as $c) {
                echo '<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid ' . esc_attr($c[2]) . ';padding:10px 16px;min-width:155px"><div style="font-size:22px;font-weight:600">' . number_format_i18n($c[1]) . '</div><div style="color:#646970">' . esc_html($c[0]) . '</div></div>';
            }
            ?>
            <div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #ffd700;padding:10px 16px"><div style="font-size:15px;font-weight:600"><?php echo esc_html(UABE_AI::mode_label($mode)); ?></div><div style="color:#646970"><?php echo esc_html__('Режим генерації', 'ua-book-encyclopedia'); ?></div></div>
        </div>

        <h2><?php echo esc_html__('Дії', 'ua-book-encyclopedia'); ?></h2>
        <p>
            <a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_sync'), 'uabe_sync')); ?>">🔄 <?php echo esc_html__('Синхронізувати оголошення', 'ua-book-encyclopedia'); ?></a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_import_films'), 'uabe_import_films')); ?>">🎬 <?php echo esc_html__('Імпортувати екранізації з /films/', 'ua-book-encyclopedia'); ?></a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_generate_all'), 'uabe_generate_all')); ?>">📝 <?php echo esc_html__('Наповнити нові книги', 'ua-book-encyclopedia'); ?></a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_generate_all&partial=1'), 'uabe_generate_all')); ?>">✨ <?php echo esc_html__('Дозаповнити всі незаповнені книги', 'ua-book-encyclopedia'); ?></a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_queue_phrases'), 'uabe_queue_phrases')); ?>">💬 <?php echo esc_html__('Дозібрати крилаті фрази', 'ua-book-encyclopedia'); ?></a>
            <a class="button" id="uabe-run-batch-btn" data-nonce="<?php echo esc_attr(wp_create_nonce('uabe_admin_run_batch')); ?>" data-queued="<?php echo absint($queued_now); ?>" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_run_batch'), 'uabe_run_batch')); ?>">▶ <?php echo esc_html__('Обробити чергу зараз', 'ua-book-encyclopedia'); ?></a>
            <?php if (UABE_EDITION !== 'wporg') : ?>
                <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_check_updates'), 'uabe_check_updates')); ?>">⬆ <?php echo esc_html__('Перевірити оновлення PRO', 'ua-book-encyclopedia'); ?></a>
            <?php endif; ?>
        </p>
        <div id="uabe-batch-progress" style="display:none;margin:8px 0 12px;padding:10px 14px;background:#fff;border:1px solid #c3c4c7;border-left:4px solid #0057b7;max-width:720px"></div>
        <p class="description">
            <?php echo esc_html__('Остання синхронізація:', 'ua-book-encyclopedia'); ?> <?php echo !empty($s['last_sync']) ? esc_html(wp_date('d.m.Y H:i', $s['last_sync'])) : esc_html__('ще не виконувалась', 'ua-book-encyclopedia'); ?>.
            <?php if ($res) { echo esc_html(sprintf(__('Оголошень: %d, нових книг: %d.', 'ua-book-encyclopedia'), $res['processed'] ?? 0, $res['created'] ?? 0)); } ?>
            <?php if ($fr) { echo esc_html(sprintf(__(' Екранізацій прив’язано: %d.', 'ua-book-encyclopedia'), $fr['count'] ?? 0)) . (!empty($fr['error']) ? ' <span style="color:#b32d2e">' . esc_html($fr['error']) . '</span>' : ''); } ?>
            <?php echo esc_html__('Повністю заповнені книги публікуються в каталозі автоматично; неповні й помилкові залишаються чернетками в адмінці до завершення наповнення.', 'ua-book-encyclopedia'); ?>
        </p>

        <form method="post" action="options.php">
        <?php settings_fields('uabe_settings_group'); ?>

        <h2>🤖 <?php echo esc_html__('Генерація текстів', 'ua-book-encyclopedia'); ?></h2>
        <table class="form-table" role="presentation">
        <tr><th><?php echo esc_html__('Відкриті джерела', 'ua-book-encyclopedia'); ?></th><td>
            <p><strong><?php echo esc_html__('Без API-ключа:', 'ua-book-encyclopedia'); ?></strong> <?php echo esc_html__('українська Вікіпедія, Вікіцитати, Google Books та Open Library. Результат залежить від наявності матеріалів про конкретну книгу.', 'ua-book-encyclopedia'); ?></p>
            <label><input type="checkbox" name="<?php echo $o; ?>[free_ai_enabled]" value="1" <?php checked($s['free_ai_enabled'], 1); ?>> <?php echo esc_html__('Використовувати безкоштовний тариф AI (може працювати з безкоштовним API-ключем)', 'ua-book-encyclopedia'); ?></label>
            <p><input class="regular-text" type="url" name="<?php echo $o; ?>[free_ai_endpoint]" value="<?php echo esc_attr($s['free_ai_endpoint']); ?>" placeholder="https://…/v1/chat/completions"> <?php echo esc_html__('модель', 'ua-book-encyclopedia'); ?> <input type="text" name="<?php echo $o; ?>[free_ai_model]" value="<?php echo esc_attr($s['free_ai_model']); ?>" style="width:160px"></p>
            <p><input class="regular-text" type="password" autocomplete="new-password" name="<?php echo $o; ?>[free_ai_api_key]" value="" placeholder="<?php echo !empty($s['free_ai_api_key']) ? esc_attr('Безкоштовний ключ збережено: …' . substr($s['free_ai_api_key'], -4)) : esc_attr__('Безкоштовний API-ключ (якщо потрібен провайдеру)', 'ua-book-encyclopedia'); ?>"></p>
            <?php if (!empty($s['free_ai_api_key'])) : ?><label><input type="checkbox" name="<?php echo $o; ?>[free_ai_api_key_delete]" value="1"> <?php echo esc_html__('видалити безкоштовний ключ', 'ua-book-encyclopedia'); ?></label><?php endif; ?>
            <p class="description"><?php echo esc_html__('Безкоштовний тариф може мати ліміти та нижчу якість. Наприклад, ключ із безкоштовною квотою Google AI Studio можна використати тут. Для платних тарифів використовуйте налаштування нижче.', 'ua-book-encyclopedia'); ?></p>
        </td></tr>
        <tr><th><?php echo esc_html__('Платний AI (якість вища)', 'ua-book-encyclopedia'); ?></th><td>
            <label><input type="checkbox" name="<?php echo $o; ?>[ai_enabled]" value="1" <?php checked($s['ai_enabled'], 1); ?>> <?php echo esc_html__('Використовувати AI з API-ключем (потрібна активна PRO-ліцензія)', 'ua-book-encyclopedia'); ?></label>
        </td></tr>
        <tr><th><?php echo esc_html__('Провайдер', 'ua-book-encyclopedia'); ?></th><td>
            <select name="<?php echo $o; ?>[ai_provider]" id="uabe-provider">
            <?php foreach ($providers as $k => $p) { echo '<option value="' . esc_attr($k) . '" ' . selected($s['ai_provider'], $k, false) . ' data-endpoint="' . esc_attr($p['endpoint']) . '">' . esc_html($p['label']) . '</option>'; } ?>
            </select>
        </td></tr>
        <tr><th><?php echo esc_html__('API-ключ', 'ua-book-encyclopedia'); ?></th><td>
            <input class="regular-text" type="password" autocomplete="new-password" name="<?php echo $o; ?>[ai_api_key]" value="" placeholder="<?php echo !empty($s['ai_api_key']) ? esc_attr('Збережено: …' . substr($s['ai_api_key'], -4) . ' — залиш порожнім, щоб не змінювати') : 'sk-… / AIza… / sk-ant-…'; ?>">
            <?php if (!empty($s['ai_api_key'])) : ?><label style="margin-left:8px"><input type="checkbox" name="<?php echo $o; ?>[ai_api_key_delete]" value="1"> <?php echo esc_html__('видалити ключ', 'ua-book-encyclopedia'); ?></label><?php endif; ?>
        </td></tr>
        <tr><th><?php echo esc_html__('Модель', 'ua-book-encyclopedia'); ?></th><td>
            <input class="regular-text" list="uabe-models" name="<?php echo $o; ?>[ai_model]" value="<?php echo esc_attr($s['ai_model']); ?>">
            <datalist id="uabe-models"><?php foreach ($providers as $p) { foreach ($p['models'] as $m) { echo '<option value="' . esc_attr($m) . '">'; } } ?></datalist>
            <p class="description"><?php echo esc_html__('Обери зі списку або впиши модель провайдера. Pollinations також потребує власний API-ключ.', 'ua-book-encyclopedia'); ?></p>
        </td></tr>
        <tr><th><?php echo esc_html__('Власний endpoint', 'ua-book-encyclopedia'); ?></th><td>
            <input class="regular-text" type="url" name="<?php echo $o; ?>[ai_endpoint]" value="<?php echo esc_attr($s['ai_endpoint']); ?>" placeholder="<?php echo esc_attr__('порожньо = endpoint обраного провайдера', 'ua-book-encyclopedia'); ?>">
        </td></tr>
        <tr><th><?php echo esc_html__('Параметри', 'ua-book-encyclopedia'); ?></th><td>
            <?php echo esc_html__('температура', 'ua-book-encyclopedia'); ?> <input type="number" step="0.1" min="0" max="1" name="<?php echo $o; ?>[ai_temperature]" value="<?php echo esc_attr($s['ai_temperature']); ?>" style="width:70px">
            max tokens <input type="number" min="1200" max="16000" name="<?php echo $o; ?>[ai_max_tokens]" value="<?php echo absint($s['ai_max_tokens']); ?>" style="width:90px">
            <?php echo esc_html__('тайм-аут', 'ua-book-encyclopedia'); ?> <input type="number" min="20" max="240" name="<?php echo $o; ?>[ai_timeout]" value="<?php echo absint($s['ai_timeout']); ?>" style="width:70px"> с
        </td></tr>
        </table>

        <h2>⚙️ <?php echo esc_html__('Автоматизація та BookMarket', 'ua-book-encyclopedia'); ?></h2>
        <table class="form-table" role="presentation">
        <tr><th><?php echo esc_html__('Тип записів оголошень', 'ua-book-encyclopedia'); ?></th><td><input name="<?php echo $o; ?>[listing_post_type]" value="<?php echo esc_attr($s['listing_post_type']); ?>"> <span class="description">HivePress: hp_listing</span></td></tr>
        <tr><th><?php echo esc_html__('Meta key автора', 'ua-book-encyclopedia'); ?></th><td><input name="<?php echo $o; ?>[author_meta_key]" value="<?php echo esc_attr($s['author_meta_key']); ?>" placeholder="<?php echo esc_attr__('автовизначення', 'ua-book-encyclopedia'); ?>"> <span class="description"><?php echo esc_html__('напр. hp_author; порожньо — шукати автоматично (мета й атрибути HivePress)', 'ua-book-encyclopedia'); ?></span></td></tr>
        <tr><th><?php echo esc_html__('Очищення назв', 'ua-book-encyclopedia'); ?></th><td><label><input type="checkbox" name="<?php echo $o; ?>[clean_titles]" value="1" <?php checked($s['clean_titles'], 1); ?>> <?php echo esc_html__('Прибирати «Продам», «б/у», стан, рік із назв оголошень і виділяти автора («Кобзар — Т. Шевченко»)', 'ua-book-encyclopedia'); ?></label></td></tr>
        <tr><th><?php echo esc_html__('Автосинхронізація', 'ua-book-encyclopedia'); ?></th><td><label><input type="checkbox" name="<?php echo $o; ?>[auto_sync]" value="1" <?php checked($s['auto_sync'], 1); ?>> <?php echo esc_html__('Повна перевірка двічі на добу (нові, змінені й видалені оголошення синхронізуються автоматично)', 'ua-book-encyclopedia'); ?></label></td></tr>
        <tr><th><?php echo esc_html__('Автонаповнення', 'ua-book-encyclopedia'); ?></th><td><label><input type="checkbox" name="<?php echo $o; ?>[auto_generate]" value="1" <?php checked($s['auto_generate'], 1); ?>> <?php echo esc_html__('Автоматично збирати й публікувати енциклопедичні сторінки для нових книг', 'ua-book-encyclopedia'); ?></label>
            <p><?php echo esc_html__('Книг за один фоновий прохід:', 'ua-book-encyclopedia'); ?> <input type="number" min="1" max="10" name="<?php echo $o; ?>[batch_size]" value="<?php echo absint($s['batch_size']); ?>" style="width:60px"> <span class="description"><?php echo esc_html__('на слабкому хостингу — 1–2', 'ua-book-encyclopedia'); ?></span></p></td></tr>
        <tr><th><?php echo esc_html__('Внутрішня перелінковка', 'ua-book-encyclopedia'); ?></th><td><label><input type="checkbox" name="<?php echo $o; ?>[auto_link_titles]" value="1" <?php checked($s['auto_link_titles'], 1); ?>> <?php echo esc_html__('Автоматично робити посиланнями назви інших книг енциклопедії в текстах', 'ua-book-encyclopedia'); ?></label></td></tr>
        <tr><th>UA Category Posts Grid</th><td><input type="number" min="0" name="<?php echo $o; ?>[grid_preset_id]" value="<?php echo absint($s['grid_preset_id']); ?>"> <span class="description"><?php echo esc_html__('ID пресета для [ua_book_grid]; 0 — вбудований каталог', 'ua-book-encyclopedia'); ?></span></td></tr>
        </table>
        <?php submit_button(__('Зберегти налаштування', 'ua-book-encyclopedia')); ?>
        </form>

        <h2>🧪 <?php echo esc_html__('Тест генерації', 'ua-book-encyclopedia'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="uabe_test_ai"><?php wp_nonce_field('uabe_test_ai'); ?>
            <select name="mode"><option value="auto"><?php echo esc_html__('Поточний режим', 'ua-book-encyclopedia'); ?> (<?php echo esc_html(UABE_AI::mode_label($mode)); ?>)</option><option value="paid" <?php disabled(empty($s['ai_api_key'])); ?>><?php echo esc_html__('Платний AI', 'ua-book-encyclopedia'); ?></option><option value="free"><?php echo esc_html__('Безкоштовний AI', 'ua-book-encyclopedia'); ?></option><option value="sources"><?php echo esc_html__('Лише відкриті джерела', 'ua-book-encyclopedia'); ?></option></select>
            <button class="button" type="submit"><?php echo esc_html__('Згенерувати тест: «Кобзар» — Тарас Шевченко', 'ua-book-encyclopedia'); ?></button>
        </form>
        <?php
        $t = get_option('uabe_ai_test_result', array());
        if ($t) {
            echo '<div class="notice ' . (!empty($t['status']) ? 'notice-success' : 'notice-error') . ' inline" style="margin-top:10px"><p><strong>' . esc_html($t['label'] ?? '') . ':</strong> ' . esc_html($t['message'] ?? '') . ' <em>(' . esc_html(wp_date('d.m H:i', $t['time'] ?? time())) . ')</em></p></div>';
            if (!empty($t['preview']) && is_array($t['preview'])) {
                echo '<details open style="margin:12px 0;padding:12px;border:1px solid #ccd0d4;background:#fff;max-width:960px"><summary><strong>' . esc_html__('Результат', 'ua-book-encyclopedia') . '</strong></summary>';
                foreach (UABE_Render::LABELS as $f => $l) {
                    if (!empty($t['preview'][$f])) { echo '<h3>' . esc_html($l) . '</h3><p style="white-space:pre-wrap">' . esc_html($t['preview'][$f]) . '</p>'; }
                }
                if (!empty($t['preview']['quotes'])) {
                    echo '<h3>' . esc_html__('Цитати', 'ua-book-encyclopedia') . '</h3>';
                    foreach ($t['preview']['quotes'] as $q) { echo '<blockquote>«' . esc_html($q['text']) . '»' . (!empty($q['meaning']) ? '<br><small>' . esc_html($q['meaning']) . '</small>' : '') . '</blockquote>'; }
                }
                echo '</details>';
            }
        }
        ?>
        <h2><?php echo esc_html__('Шорткоди', 'ua-book-encyclopedia'); ?></h2>
        <p><code>[ua_book_catalog]</code> · <code>[ua_book_catalog columns="3" count="24" author="slug" theme="slug"]</code> · <code>[ua_book_grid]</code> · <code>[ua_winged_phrases]</code> · <code>[ua_book_link]</code></p>
        <p><?php echo esc_html__('Сторінки:', 'ua-book-encyclopedia'); ?> <a href="<?php echo esc_url(home_url('/encyclopedia/')); ?>" target="_blank">/encyclopedia/</a> · <a href="<?php echo esc_url(home_url('/winged-phrases/')); ?>" target="_blank">/winged-phrases/</a> · <code>/book/назва/</code> · <code>/book-author/…</code> · <code>/book-theme/…</code></p>
        </div>
        <script>
        (function(){
            var p=document.getElementById('uabe-provider');
            if(p){var ep=document.querySelector('input[name="<?php echo $o; ?>[ai_endpoint]"]');function u(){var o=p.options[p.selectedIndex];if(ep)ep.placeholder=o.getAttribute('data-endpoint')||'https://…/v1/chat/completions';}p.addEventListener('change',u);u();}
            var btn=document.getElementById('uabe-run-batch-btn'), box=document.getElementById('uabe-batch-progress');
            if(!btn||!box||!window.fetch||!window.FormData)return;
            var running=false, totalDone=0;
            function step(){
                var fd=new FormData();
                fd.append('action','uabe_admin_run_batch');
                fd.append('nonce',btn.getAttribute('data-nonce')||'');
                fetch(window.ajaxurl||'<?php echo esc_js(admin_url('admin-ajax.php')); ?>',{method:'POST',credentials:'same-origin',body:fd})
                .then(function(r){if(!r.ok)throw new Error('HTTP '+r.status);return r.json();})
                .then(function(res){
                    if(!res||!res.success||!res.data)throw new Error('Invalid');
                    totalDone+=parseInt(res.data.processed||0,10);
                    var rem=parseInt(res.data.remaining||0,10);
                    box.style.display='block';
                    box.textContent='Оброблено в цій сесії: '+totalDone+' · залишилось у черзі: '+rem+(rem>0?' (продовжуємо…)':' — чергу завершено! Оновлюємо сторінку…');
                    if(rem>0 && parseInt(res.data.processed||0,10)>0){ setTimeout(step, 350); }
                    else { running=false; btn.classList.remove('disabled'); setTimeout(function(){location.reload();}, 900); }
                })
                .catch(function(err){
                    running=false; btn.classList.remove('disabled');
                    box.style.display='block';
                    box.textContent='Покрокова обробка зупинилась ('+err.message+'). Оброблено: '+totalDone+'. Натисніть ще раз або дочекайтесь фонової черги.';
                });
            }
            btn.addEventListener('click', function(e){
                e.preventDefault();
                if(running)return;
                running=true; btn.classList.add('disabled');
                box.style.display='block';
                box.textContent='Запуск обробки черги (поетапно без таймауту)…';
                step();
            });
        })();
        </script>
        <?php
    }

    /* ---------------- Дії ---------------- */

    public static function action_sync() { self::guard('uabe_sync'); $r = UABE_Core::sync_bookmarket(); self::back(array('uabe_synced'=>absint($r['processed']))); }

    public static function action_import_films() { self::guard('uabe_import_films'); $r = UABE_Core::import_films(); self::back(array('uabe_films'=>is_wp_error($r) ? 0 : absint($r))); }

    public static function action_generate_all() {
        self::guard('uabe_generate_all');
        $n = !empty($_GET['partial']) ? UABE_Core::queue_incomplete_books() : UABE_Core::queue_all_books(false, false);
        spawn_cron();
        self::back(array('uabe_queued'=>$n));
    }

    public static function action_queue_phrases() {
        self::guard('uabe_queue_phrases');
        $n = UABE_Core::queue_books_without_phrases();
        spawn_cron();
        self::back(array('uabe_phrases_queued'=>$n));
    }

    public static function action_check_license() {
        self::guard('uabe_check_license');
        $ok = false;
        if (class_exists('UABE_PayBox')) {
            UABE_PayBox::clear_cache();
            $ok = UABE_PayBox::is_pro(true);
            if ($ok) {
                UABE_Core::queue_incomplete_books();
                UABE_Core::queue_books_without_phrases();
                spawn_cron();
            }
        }
        self::back(array('uabe_license' => $ok ? '1' : '0'));
    }

    public static function action_run_batch() {
        self::guard('uabe_run_batch');
        UABE_Core::clear_batch_lock();
        $n = UABE_Core::generate_batch();
        self::back(array('uabe_batch'=>$n));
    }

    public static function ajax_admin_run_batch() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => __('Недостатньо прав.', 'ua-book-encyclopedia')), 403); }
        check_ajax_referer('uabe_admin_run_batch', 'nonce');
        UABE_Core::clear_batch_lock();
        $n = UABE_Core::generate_batch();
        $remaining = UABE_Core::queued_count();
        wp_send_json_success(array('processed' => (int)$n, 'remaining' => (int)$remaining));
    }

    public static function action_check_updates() {
        self::guard('uabe_check_updates');
        if (class_exists('UABE_Updater')) {
            UABE_Updater::clear_cache();
        }
        delete_site_transient('update_plugins');
        wp_update_plugins();
        self::back(array('uabe_updates'=>1));
    }

    public static function action_test_ai() {
        self::guard('uabe_test_ai');
        $m = sanitize_key($_POST['mode'] ?? 'auto');
        if ($m === 'sources') {
            $src = UABE_Sources::research('Кобзар', 'Тарас Шевченко');
            $prev = array();
            foreach ($src as $x) {
                if (!empty($x['extract']) && empty($prev['about'])) { $prev['about'] = UABE_AI::cut($x['extract'], 1500); }
                foreach ((array)($x['sections'] ?? array()) as $k => $v) { $prev[$k] = UABE_AI::cut($v, 1500); }
                if (!empty($x['quotes'])) { $prev['quotes'] = array_slice($x['quotes'], 0, 5); }
            }
            $names = array_unique(array_map(function ($x) { return $x['source']; }, $src));
            $r = $src ? $prev : new WP_Error('x', __('Відкриті джерела не відповіли (перевір вихідні HTTP-запити з сервера).', 'ua-book-encyclopedia'));
            $label = __('Відкриті джерела', 'ua-book-encyclopedia');
            $msg = $src ? __('Знайдено: ', 'ua-book-encyclopedia') . implode(', ', $names) : '';
        } else {
            $mode = in_array($m, array('paid','free'), true) ? $m : UABE_AI::mode();
            $label = UABE_AI::mode_label($mode);
            $r = $mode === 'none' ? new WP_Error('x', __('AI вимкнено — працюють лише відкриті джерела.', 'ua-book-encyclopedia')) : UABE_AI::test($mode);
            $msg = __('Підключення успішне, розділи згенеровано.', 'ua-book-encyclopedia');
        }
        update_option('uabe_ai_test_result', array(
            'status'=>is_wp_error($r) ? 0 : 1, 'label'=>$label,
            'message'=>is_wp_error($r) ? $r->get_error_message() : $msg,
            'preview'=>is_wp_error($r) ? array() : $r, 'time'=>time(),
        ), false);
        self::back();
    }

    public static function action_generate() {
        $id = absint($_GET['book_id'] ?? 0);
        if (!$id || !current_user_can('edit_post', $id)) { wp_die(__('Недостатньо прав.', 'ua-book-encyclopedia')); }
        check_admin_referer('uabe_generate_' . $id);
        $force = !empty($_GET['force']);
        UABE_Core::queue_book($id, $force);
        spawn_cron();
        $referer = wp_get_referer();
        if ($referer && strpos($referer, admin_url()) === 0) {
            $target = remove_query_arg(array('uabe_generation','uabe_generated','uabe_msg'), $referer);
        } else {
            $target = get_post_status($id) === 'publish' ? get_permalink($id) : admin_url('edit.php?post_type=' . UABE_Core::CPT);
        }
        wp_safe_redirect(add_query_arg('uabe_generation', 'queued', $target));
        exit;
    }

    /* ---------------- Список книг та фільтр статусів ---------------- */

    public static function admin_filter_dropdown($post_type) {
        if ($post_type !== UABE_Core::CPT) { return; }
        $cur = isset($_GET['uabe_status_filter']) ? sanitize_key(wp_unslash($_GET['uabe_status_filter'])) : '';
        echo '<select name="uabe_status_filter">';
        echo '<option value="">' . esc_html__('Усі статуси наповнення', 'ua-book-encyclopedia') . '</option>';
        foreach (self::STATUS as $k => $label) {
            echo '<option value="' . esc_attr($k) . '" ' . selected($cur, $k, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
    }

    public static function admin_filter_query($query) {
        if (!is_admin() || !$query->is_main_query() || $query->get('post_type') !== UABE_Core::CPT) { return; }
        $st = isset($_GET['uabe_status_filter']) ? sanitize_key(wp_unslash($_GET['uabe_status_filter'])) : '';
        if ($st !== '' && isset(self::STATUS[$st])) {
            $mq = (array)$query->get('meta_query');
            $mq[] = array('key'=>'_uabe_generation_status','value'=>$st);
            $query->set('meta_query', $mq);
        }
    }

    public static function columns($cols) {
        $new = array();
        foreach ($cols as $k => $v) {
            $new[$k] = $v;
            if ($k === 'title') {
                $new['uabe_listings'] = __('Оголошення', 'ua-book-encyclopedia');
                $new['uabe_status']   = __('Статус наповнення', 'ua-book-encyclopedia');
            }
        }
        return $new;
    }

    public static function column($col, $id) {
        if ($col === 'uabe_listings') {
            $ids = get_post_meta($id, '_uabe_listing_ids', true);
            echo is_array($ids) ? count($ids) : 0;
            return;
        }
        if ($col === 'uabe_status') {
            $st = (string)get_post_meta($id, '_uabe_generation_status', true);
            $filled = UABE_Core::filled_count($id);
            $total_sec = count(UABE_Core::SECTIONS);
            $pub = get_post_status($id) === 'publish' && $filled === $total_sec;
            $label = self::STATUS[$st] ?? ($st ?: '—');
            $color = $st === 'complete' ? '#1d7a36' : (in_array($st, array('error','no_sources'), true) ? '#b32d2e' : (in_array($st, array('needs_api_key','needs_editorial_content','partial'), true) ? '#8c5300' : '#2271b1'));
            echo '<strong style="color:' . esc_attr($color) . '">' . esc_html($label) . '</strong>';
            echo ' <span style="color:#646970">(' . (int)$filled . '/' . (int)$total_sec . ')</span>';
            echo '<br><small style="color:#50575e">' . ($pub ? esc_html__('У публічному каталозі', 'ua-book-encyclopedia') : esc_html__('Чернетка — приховано від відвідувачів', 'ua-book-encyclopedia')) . '</small>';

            $reason = (string)get_post_meta($id, '_uabe_status_reason', true);
            $err = (string)get_post_meta($id, '_uabe_last_error', true);
            if (!$reason) { $reason = (string)get_post_meta($id, '_uabe_ai_error', true); }
            if ($reason === '' && $err !== '') { $reason = $err; }
            if ($reason === '' && $filled < $total_sec) {
                $reason = UABE_Core::format_missing_reason(UABE_Core::missing_sections($id));
            }
            if ($reason !== '' && $st !== 'complete') {
                echo '<br><small style="color:#646970;display:inline-block;max-width:340px">' . esc_html($reason) . '</small>';
            }
        }
    }

    public static function row_actions($actions, $post) {
        if ($post->post_type === UABE_Core::CPT && current_user_can('edit_post', $post->ID)) {
            $base = admin_url('admin-post.php?action=uabe_generate&book_id=' . $post->ID);
            $actions['uabe_gen'] = '<a href="' . esc_url(wp_nonce_url($base, 'uabe_generate_' . $post->ID)) . '">' . esc_html__('Наповнити', 'ua-book-encyclopedia') . '</a>';
            $actions['uabe_regen'] = '<a href="' . esc_url(wp_nonce_url($base . '&force=1', 'uabe_generate_' . $post->ID)) . '">' . esc_html__('Перегенерувати', 'ua-book-encyclopedia') . '</a>';
        }
        return $actions;
    }

    /* ---------------- Ручне редагування ---------------- */

    public static function meta_boxes() {
        add_meta_box('uabe-book-data', __('Енциклопедична сторінка книги', 'ua-book-encyclopedia'), array(__CLASS__, 'book_box'), UABE_Core::CPT, 'normal', 'high');
        add_meta_box('uabe-book-listings', __('Оголошення продавців', 'ua-book-encyclopedia'), array(__CLASS__, 'listings_box'), UABE_Core::CPT, 'side', 'default');
        add_meta_box('uabe-listing-book', __('Книга в енциклопедії', 'ua-book-encyclopedia'), array(__CLASS__, 'listing_box'), sanitize_key(UABE_Core::settings()['listing_post_type']), 'side', 'default');
    }

    public static function book_box($post) {
        wp_nonce_field('uabe_book_meta', 'uabe_book_meta_nonce');
        $id = $post->ID;
        $manual = (array)get_post_meta($id, '_uabe_manual_fields', true);
        $rows = array('author'=>array(__('Автор', 'ua-book-encyclopedia'), 1)) + array_map(function ($l) { return array($l, 6); }, UABE_Render::LABELS);
        $rows['plot'][1] = 12;
        foreach ($rows as $k => $r) {
            $val = $k === 'author' ? get_post_meta($id, '_uabe_author', true) : get_post_meta($id, '_uabe_' . $k, true);
            $badge = in_array($k, $manual, true) ? ' <span style="color:#2271b1;font-weight:400">✎ ' . esc_html__('ручна правка (AI не перезапише)', 'ua-book-encyclopedia') . '</span>' : '';
            echo '<p><label><strong>' . esc_html($r[0]) . '</strong>' . $badge . '<br>';
            if ($k === 'author') { echo '<input type="text" class="widefat" name="uabe_author" value="' . esc_attr($val) . '">'; }
            else { echo '<textarea class="widefat" rows="' . absint($r[1]) . '" name="uabe_' . esc_attr($k) . '">' . esc_textarea($val) . '</textarea>'; }
            echo '</label></p>';
        }
        $ph = get_post_meta($id, '_uabe_phrases', true);
        $lines = array();
        foreach ((is_array($ph) ? $ph : array()) as $p) {
            if (!empty($p['text'])) { $lines[] = $p['text'] . ' | ' . ($p['meaning'] ?? '') . ' | ' . ($p['context'] ?? '') . ' | ' . ($p['source_url'] ?? ''); }
        }
        echo '<p><label><strong>' . esc_html__('Крилаті фрази', 'ua-book-encyclopedia') . '</strong> — <code>фраза | пояснення значення | хто/де сказав | URL джерела</code>' . (in_array('phrases', $manual, true) ? ' <span style="color:#2271b1">✎ ручна правка</span>' : '') . '<br><textarea class="widefat" rows="7" name="uabe_phrases">' . esc_textarea(implode("\n", $lines)) . '</textarea></label></p>';

        $films = get_post_meta($id, '_uabe_films', true);
        $fl = array();
        foreach ((is_array($films) ? $films : array()) as $f) { if (!empty($f['url'])) { $fl[] = ($f['title'] ?? '') . ' | ' . $f['url'] . (!empty($f['image']) ? ' | ' . $f['image'] : ''); } }
        echo '<p><label><strong>' . esc_html__('Екранізації та відео', 'ua-book-encyclopedia') . '</strong> — <code>назва | URL | URL прев’ю</code><br><textarea class="widefat" rows="4" name="uabe_films">' . esc_textarea(implode("\n", $fl)) . '</textarea></label></p>';

        $src = get_post_meta($id, '_uabe_sources', true);
        echo '<p><label><strong>' . esc_html__('Джерела', 'ua-book-encyclopedia') . '</strong><br><textarea class="widefat" rows="3" name="uabe_sources">' . esc_textarea(implode("\n", is_array($src) ? $src : array())) . '</textarea></label></p>';
        echo '<p><label><strong>' . esc_html__('Обкладинка за URL', 'ua-book-encyclopedia') . '</strong><br><input class="widefat" type="url" name="uabe_cover_url" value="' . esc_attr(get_post_meta($id, '_uabe_cover_url', true)) . '"></label></p>';
        echo '<p><label><input type="checkbox" name="uabe_cover_manual" value="1" ' . checked((bool)get_post_meta($id, '_uabe_cover_manual', true), true, false) . '> ' . esc_html__('Не замінювати обкладинку фото з нових оголошень', 'ua-book-encyclopedia') . '</label></p>';

        $st = (string)get_post_meta($id, '_uabe_generation_status', true);
        $reason = (string)get_post_meta($id, '_uabe_status_reason', true);
        $err = (string)get_post_meta($id, '_uabe_last_error', true);
        $ai_err = (string)get_post_meta($id, '_uabe_ai_error', true);
        $filled = UABE_Core::filled_count($id);
        echo '<hr><p><strong>' . esc_html__('Статус:', 'ua-book-encyclopedia') . '</strong> ' . esc_html(self::STATUS[$st] ?? ($st ?: '—')) . ' (' . (int)$filled . '/' . count(UABE_Core::SECTIONS) . ') · <strong>' . esc_html__('Режим:', 'ua-book-encyclopedia') . '</strong> ' . esc_html(UABE_AI::mode_label()) . '</p>';
        if ($reason !== '') { echo '<p><strong>' . esc_html__('Причина / деталі:', 'ua-book-encyclopedia') . '</strong> ' . esc_html($reason) . '</p>'; }
        if ($err !== '' && $err !== $reason) { echo '<p style="color:#b32d2e"><strong>' . esc_html__('Помилка обробки:', 'ua-book-encyclopedia') . '</strong> ' . esc_html($err) . '</p>'; }
        if ($ai_err !== '' && $ai_err !== $err && $ai_err !== $reason) { echo '<p style="color:#b32d2e"><strong>' . esc_html__('Помилка AI:', 'ua-book-encyclopedia') . '</strong> ' . esc_html($ai_err) . '</p>'; }

        $gen = admin_url('admin-post.php?action=uabe_generate&book_id=' . $id);
        echo '<p><a class="button button-primary" href="' . esc_url(wp_nonce_url($gen, 'uabe_generate_' . $id)) . '">' . esc_html__('Дозаповнити порожні розділи', 'ua-book-encyclopedia') . '</a> ';
        echo '<a class="button" href="' . esc_url(wp_nonce_url($gen . '&force=1', 'uabe_generate_' . $id)) . '" onclick="return confirm(\'Перегенерувати всі автоматичні розділи? Ручні правки збережуться.\')">' . esc_html__('Перегенерувати', 'ua-book-encyclopedia') . '</a></p>';
        echo '<p class="description">' . esc_html__('Книга автоматично з’явиться в публічному каталозі після заповнення всіх 7 розділів. Ручні правки не перезаписуються автоматично.', 'ua-book-encyclopedia') . '</p>';
    }

    public static function listings_box($post) {
        $ls = UABE_Render::listings($post->ID);
        if (!$ls) { echo '<p>' . esc_html__('Немає опублікованих оголошень.', 'ua-book-encyclopedia') . '</p>'; return; }
        echo '<ul>';
        foreach ($ls as $l) { echo '<li><a href="' . esc_url(get_edit_post_link($l['id'])) . '">' . esc_html($l['title']) . '</a> — ' . esc_html($l['price'] ?: '—') . '</li>'; }
        echo '</ul>';
    }

    public static function listing_box($post) {
        $sel = absint(get_post_meta($post->ID, '_uabe_book_id', true));
        wp_nonce_field('uabe_listing_book', 'uabe_listing_book_nonce');
        echo '<p><label for="uabe_book_id">' . esc_html__('ID книги енциклопедії (0 — автоматично)', 'ua-book-encyclopedia') . '</label></p>';
        echo '<input type="number" min="0" class="widefat" name="uabe_book_id" id="uabe_book_id" value="' . absint($sel) . '">';
        if ($sel && get_post_type($sel) === UABE_Core::CPT) {
            echo '<p>' . esc_html__('Зараз:', 'ua-book-encyclopedia') . ' <a href="' . esc_url(get_edit_post_link($sel)) . '">' . esc_html(get_the_title($sel)) . '</a></p>';
        }
        echo '<p class="description">' . esc_html__('Вкажи ID вручну, якщо оголошення потрібно примусово закріпити за конкретною книгою.', 'ua-book-encyclopedia') . '</p>';
    }

    public static function save_listing($post_id, $post) {
        if (!$post || wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('edit_post', $post_id)) { return; }
        if ($post->post_type !== sanitize_key(UABE_Core::settings()['listing_post_type'])) { return; }
        if (!isset($_POST['uabe_book_id'], $_POST['uabe_listing_book_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['uabe_listing_book_nonce'])), 'uabe_listing_book')) { return; }
        $new = absint($_POST['uabe_book_id']);
        if ($new && get_post_type($new) !== UABE_Core::CPT) { $new = 0; }
        $old = absint(get_post_meta($post_id, '_uabe_book_id', true));
        if ($old && $old !== $new) {
            UABE_Core::detach_listing($post_id, $old);
        }
        if ($new) {
            update_post_meta($post_id, '_uabe_book_id', $new);
            update_post_meta($post_id, '_uabe_book_manual', '1');
        } else {
            delete_post_meta($post_id, '_uabe_book_id');
            delete_post_meta($post_id, '_uabe_book_manual');
        }
        UABE_Core::sync_listing($post_id);
    }

    public static function save_book($post_id, $post) {
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id) || !current_user_can('edit_post', $post_id)) { return; }
        if (!isset($_POST['uabe_book_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['uabe_book_meta_nonce'])), 'uabe_book_meta')) { return; }
        $manual = (array)get_post_meta($post_id, '_uabe_manual_fields', true);
        $mark = function ($field, $old, $new) use (&$manual) {
            if (trim((string)$old) === trim((string)$new)) { return; }
            if (trim((string)$new) === '') { $manual = array_values(array_diff($manual, array($field))); }
            elseif (!in_array($field, $manual, true)) { $manual[] = $field; }
        };
        update_post_meta($post_id, '_uabe_title_key', UABE_Core::normalize($post->post_title));
        if (isset($_POST['uabe_author'])) { UABE_Core::set_author($post_id, wp_unslash($_POST['uabe_author'])); }
        foreach (UABE_Core::SECTIONS as $f) {
            if (!isset($_POST['uabe_' . $f])) { continue; }
            $new = sanitize_textarea_field(wp_unslash($_POST['uabe_' . $f]));
            $mark($f, get_post_meta($post_id, '_uabe_' . $f, true), $new);
            update_post_meta($post_id, '_uabe_' . $f, $new);
        }
        if (isset($_POST['uabe_phrases'])) {
            $items = array();
            foreach (preg_split('/\r\n|\r|\n/', wp_unslash($_POST['uabe_phrases'])) as $line) {
                $p = array_map('trim', explode('|', $line, 4));
                $text = sanitize_text_field($p[0] ?? '');
                if ($text === '') { continue; }
                $meaning = count($p) === 2 ? '' : sanitize_textarea_field($p[1] ?? '');
                $context = count($p) === 2 ? sanitize_text_field($p[1]) : sanitize_text_field($p[2] ?? '');
                $source_url = esc_url_raw($p[3] ?? '');
                $items[] = array('text'=>$text,'meaning'=>$meaning,'context'=>$context,'source_url'=>($source_url && wp_http_validate_url($source_url)) ? $source_url : '');
            }
            $old = get_post_meta($post_id, '_uabe_phrases', true);
            $old_lines = array();
            foreach ((is_array($old) ? $old : array()) as $o) { $old_lines[] = ($o['text'] ?? '') . '|' . ($o['meaning'] ?? '') . '|' . ($o['context'] ?? '') . '|' . ($o['source_url'] ?? ''); }
            $new_lines = array_map(function ($i) { return $i['text'] . '|' . $i['meaning'] . '|' . $i['context'] . '|' . $i['source_url']; }, $items);
            $mark('phrases', implode("\n", $old_lines), implode("\n", $new_lines));
            update_post_meta($post_id, '_uabe_phrases', $items);
        }
        if (isset($_POST['uabe_films'])) {
            $items = array();
            foreach (preg_split('/\r\n|\r|\n/', wp_unslash($_POST['uabe_films'])) as $line) {
                $p = array_map('trim', explode('|', $line, 3));
                $url = esc_url_raw($p[1] ?? '');
                if ($url === '' || !wp_http_validate_url($url)) { continue; }
                $img = esc_url_raw($p[2] ?? '');
                $items[] = array('title'=>sanitize_text_field($p[0] ?: 'Екранізація'),'url'=>$url,'image'=>($img && wp_http_validate_url($img)) ? $img : '');
            }
            update_post_meta($post_id, '_uabe_films', $items);
        }
        if (isset($_POST['uabe_sources'])) {
            $urls = array();
            foreach (preg_split('/\s+/', wp_unslash($_POST['uabe_sources'])) as $u) { $u = esc_url_raw(trim($u)); if ($u && wp_http_validate_url($u)) { $urls[] = $u; } }
            update_post_meta($post_id, '_uabe_sources', array_values(array_unique($urls)));
        }
        if (isset($_POST['uabe_cover_url'])) { update_post_meta($post_id, '_uabe_cover_url', esc_url_raw(wp_unslash($_POST['uabe_cover_url']))); }
        update_post_meta($post_id, '_uabe_cover_manual', empty($_POST['uabe_cover_manual']) ? '' : '1');
        update_post_meta($post_id, '_uabe_manual_fields', array_values(array_unique($manual)));
        UABE_Core::reindex($post_id);

        remove_action('save_post_' . UABE_Core::CPT, array(__CLASS__, 'save_book'), 10);
        if (!UABE_Core::sync_book_visibility($post_id)) {
            $missing = UABE_Core::missing_sections($post_id);
            update_post_meta($post_id, '_uabe_generation_status', UABE_Core::filled_count($post_id) > 0 ? 'partial' : 'new');
            update_post_meta($post_id, '_uabe_status_reason', UABE_Core::format_missing_reason($missing));
        }
        add_action('save_post_' . UABE_Core::CPT, array(__CLASS__, 'save_book'), 10, 2);
    }
}
