<?php
if (!defined('ABSPATH')) { exit; }

final class UABE_Admin {

    const STATUS = array(
        'new'=>'Нова','queued'=>'У черзі','processing'=>'Обробка','complete'=>'Готово','partial'=>'Частково',
        'no_sources'=>'Немає джерел','needs_editorial_content'=>'Потрібна ручна правка','needs_api_key'=>'Потрібен AI API-ключ','error'=>'Помилка',
    );

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
        add_action('update_option_' . UABE_Core::OPTION, array(__CLASS__, 'settings_updated'), 10, 3);
        add_action('admin_notices', array(__CLASS__, 'notices'));
        foreach (array('sync','generate','import_films','generate_all','test_ai','run_batch') as $a) {
            add_action('admin_post_uabe_' . $a, array(__CLASS__, 'action_' . $a));
        }
        add_action('add_meta_boxes', array(__CLASS__, 'meta_boxes'));
        add_action('save_post_' . UABE_Core::CPT, array(__CLASS__, 'save_book'), 10, 2);
        add_action('save_post', array(__CLASS__, 'save_listing'), 10, 2);
        add_filter('manage_' . UABE_Core::CPT . '_posts_columns', array(__CLASS__, 'columns'));
        add_action('manage_' . UABE_Core::CPT . '_posts_custom_column', array(__CLASS__, 'column'), 10, 2);
        add_filter('post_row_actions', array(__CLASS__, 'row_actions'), 10, 2);
    }

    private static function back($args = array()) {
        wp_safe_redirect(add_query_arg($args, admin_url('edit.php?post_type=' . UABE_Core::CPT . '&page=uabe-settings')));
        exit;
    }

    private static function guard($nonce) {
        if (!current_user_can('manage_options')) { wp_die('Недостатньо прав.'); }
        check_admin_referer($nonce);
    }

    public static function menu() {
        add_submenu_page('edit.php?post_type=' . UABE_Core::CPT, 'Налаштування енциклопедії', 'Налаштування', 'manage_options', 'uabe-settings', array(__CLASS__, 'page'));
    }

    public static function register_settings() {
        register_setting('uabe_settings_group', UABE_Core::OPTION, array('sanitize_callback'=>array(__CLASS__, 'sanitize')));
    }

    public static function settings_updated($old, $new, $option) {
        if (UABE_AI::mode() !== 'none' && (!empty($new['ai_api_key']) || !empty($new['free_ai_api_key']) || !empty($new['free_ai_endpoint']))) {
            UABE_Core::queue_incomplete_books();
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
        // Ключ уведено → AI вмикається автоматично
        if ($key !== '') { $out['ai_enabled'] = 1; }
        $out['ai_temperature'] = max(0, min(1, (float)($in['ai_temperature'] ?? 0.4)));
        $out['ai_max_tokens']  = max(1200, min(16000, absint($in['ai_max_tokens'] ?? 7000)));
        $out['ai_timeout']     = max(20, min(240, absint($in['ai_timeout'] ?? 120)));
        return $out;
    }

    private static function count_status($status) {
        $q = new WP_Query(array('post_type'=>UABE_Core::CPT,'post_status'=>'publish','posts_per_page'=>1,'fields'=>'ids','meta_query'=>array(array('key'=>'_uabe_generation_status','value'=>$status))));
        return (int)$q->found_posts;
    }

    public static function notices() {
        if (empty($_GET['page']) && empty($_GET['uabe_generated'])) { return; }
        $map = array(
            'uabe_synced'    => array('success', 'Синхронізацію виконано. Оброблено оголошень: %d.'),
            'uabe_films'     => array('success', 'Імпорт екранізацій: прив’язано нових відео — %d.'),
            'uabe_queued'    => array('success', 'Поставлено в чергу книг: %d. Наповнення йде у фоні.'),
            'uabe_batch'     => array('success', 'Оброблено книг зараз: %d.'),
        );
        foreach ($map as $k => $m) {
            if (isset($_GET[$k])) { printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($m[0]), esc_html(sprintf($m[1], absint($_GET[$k])))); }
        }
        if (isset($_GET['uabe_generated'])) {
            $ok = $_GET['uabe_generated'] === '1';
            $msg = $ok ? 'Сторінку книги наповнено.' : 'Наповнити не вдалося: ' . sanitize_text_field(wp_unslash($_GET['uabe_msg'] ?? ''));
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $ok ? 'success' : 'error', esc_html($msg));
        }
    }

    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        $s = UABE_Core::settings();
        $o = esc_attr(UABE_Core::OPTION);
        $total = (int)(wp_count_posts(UABE_Core::CPT)->publish ?? 0);
        $mode = UABE_AI::mode();
        $paybox_ready = class_exists('UABE_PayBox') && UABE_PayBox::is_pro();
        $res = get_option('uabe_last_sync_result', array());
        $fr  = get_option('uabe_last_films_import', array());
        $providers = UABE_AI::providers();
        ?>
        <div class="wrap uabe-admin">
        <h1>📚 UA Book Encyclopedia <small style="font-size:13px;color:#666">v<?php echo esc_html(UABE_VERSION); ?></small></h1>
        <?php if (UABE_EDITION !== 'wporg') : ?><p class="description"><strong>UA Project Manager Pay Box:</strong> <?php echo $paybox_ready ? 'PRO-ліцензія активна.' : 'PRO-ліцензія не активна або сервіс не ввімкнений. Перевір сервіс ua-book-encyclopedia у UA Project Manager → Pay Box.'; ?></p><?php endif; ?>
        <?php if (!empty($s['last_error'])) : ?><div class="notice notice-error"><p><?php echo esc_html($s['last_error']); ?></p></div><?php endif; ?>

        <div style="display:flex;gap:12px;flex-wrap:wrap;margin:16px 0">
            <?php
            $cards = array(
                'Книг у каталозі'=>$total,'Повністю готові'=>self::count_status('complete'),'Частково'=>self::count_status('partial'),
                'У черзі'=>self::count_status('queued'),'Потрібен API-ключ'=>self::count_status('needs_api_key'),'Потрібна правка'=>self::count_status('needs_editorial_content') + self::count_status('no_sources'),
            );
            foreach ($cards as $l => $n) { echo '<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #0057b7;padding:10px 16px;min-width:130px"><div style="font-size:22px;font-weight:600">' . number_format_i18n($n) . '</div><div style="color:#646970">' . esc_html($l) . '</div></div>'; }
            ?>
            <div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #ffd700;padding:10px 16px"><div style="font-size:15px;font-weight:600"><?php echo esc_html(UABE_AI::mode_label($mode)); ?></div><div style="color:#646970">Режим генерації</div></div>
        </div>

        <h2>Дії</h2>
        <p>
            <a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_sync'), 'uabe_sync')); ?>">🔄 Синхронізувати оголошення</a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_import_films'), 'uabe_import_films')); ?>">🎬 Імпортувати екранізації з /films/</a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_generate_all'), 'uabe_generate_all')); ?>">📝 Наповнити нові книги</a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_generate_all&partial=1'), 'uabe_generate_all')); ?>">✨ Дозаповнити всі незаповнені книги</a>
            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_run_batch'), 'uabe_run_batch')); ?>">▶ Обробити чергу зараз</a>
        </p>
        <p class="description">
            Остання синхронізація: <?php echo !empty($s['last_sync']) ? esc_html(wp_date('d.m.Y H:i', $s['last_sync'])) : 'ще не виконувалась'; ?>.
            <?php if ($res) { echo esc_html(sprintf('Оголошень: %d, нових книг: %d.', $res['processed'] ?? 0, $res['created'] ?? 0)); } ?>
            <?php if ($fr) { echo esc_html(sprintf(' Екранізацій прив’язано: %d.', $fr['count'] ?? 0)) . (!empty($fr['error']) ? ' <span style="color:#b32d2e">' . esc_html($fr['error']) . '</span>' : ''); } ?>
            «Дозаповнити всі незаповнені книги» перевіряє фактичну наявність усіх семи розділів і ставить у чергу кожну книгу, де бракує хоча б одного. Уже заповнені розділи та ручні правки не перезаписуються.
        </p>

        <form method="post" action="options.php">
        <?php settings_fields('uabe_settings_group'); ?>

        <h2>🤖 Генерація текстів</h2>
        <table class="form-table" role="presentation">
        <tr><th>Відкриті джерела</th><td>
            <p><strong>Без API-ключа:</strong> українська Вікіпедія, Вікіцитати, Google Books та Open Library. Результат залежить від наявності матеріалів про конкретну книгу.</p>
            <label><input type="checkbox" name="<?php echo $o; ?>[free_ai_enabled]" value="1" <?php checked($s['free_ai_enabled'], 1); ?>> Використовувати безкоштовний тариф AI (може працювати з безкоштовним API-ключем)</label>
            <p><input class="regular-text" type="url" name="<?php echo $o; ?>[free_ai_endpoint]" value="<?php echo esc_attr($s['free_ai_endpoint']); ?>" placeholder="https://…/v1/chat/completions"> модель <input type="text" name="<?php echo $o; ?>[free_ai_model]" value="<?php echo esc_attr($s['free_ai_model']); ?>" style="width:160px"></p>
            <p><input class="regular-text" type="password" autocomplete="new-password" name="<?php echo $o; ?>[free_ai_api_key]" value="" placeholder="<?php echo !empty($s['free_ai_api_key']) ? esc_attr('Безкоштовний ключ збережено: …' . substr($s['free_ai_api_key'], -4)) : 'Безкоштовний API-ключ (якщо потрібен провайдеру)'; ?>"></p>
            <?php if (!empty($s['free_ai_api_key'])) : ?><label><input type="checkbox" name="<?php echo $o; ?>[free_ai_api_key_delete]" value="1"> видалити безкоштовний ключ</label><?php endif; ?>
            <p class="description">Безкоштовний тариф може мати ліміти та нижчу якість. Наприклад, ключ із безкоштовною квотою Google AI Studio можна використати тут. Для платних тарифів використовуйте налаштування нижче.</p>
        </td></tr>
        <tr><th>Платний AI (якість вища)</th><td>
            <label><input type="checkbox" name="<?php echo $o; ?>[ai_enabled]" value="1" <?php checked($s['ai_enabled'], 1); ?>> Використовувати AI з API-ключем (потрібна активна PRO-ліцензія)</label>
        </td></tr>
        <tr><th>Провайдер</th><td>
            <select name="<?php echo $o; ?>[ai_provider]" id="uabe-provider">
            <?php foreach ($providers as $k => $p) { echo '<option value="' . esc_attr($k) . '" ' . selected($s['ai_provider'], $k, false) . ' data-endpoint="' . esc_attr($p['endpoint']) . '">' . esc_html($p['label']) . '</option>'; } ?>
            </select>
        </td></tr>
        <tr><th>API-ключ</th><td>
            <input class="regular-text" type="password" autocomplete="new-password" name="<?php echo $o; ?>[ai_api_key]" value="" placeholder="<?php echo !empty($s['ai_api_key']) ? esc_attr('Збережено: …' . substr($s['ai_api_key'], -4) . ' — залиш порожнім, щоб не змінювати') : 'sk-… / AIza… / sk-ant-…'; ?>">
            <?php if (!empty($s['ai_api_key'])) : ?><label style="margin-left:8px"><input type="checkbox" name="<?php echo $o; ?>[ai_api_key_delete]" value="1"> видалити ключ</label><?php endif; ?>
        </td></tr>
        <tr><th>Модель</th><td>
            <input class="regular-text" list="uabe-models" name="<?php echo $o; ?>[ai_model]" value="<?php echo esc_attr($s['ai_model']); ?>">
            <datalist id="uabe-models"><?php foreach ($providers as $p) { foreach ($p['models'] as $m) { echo '<option value="' . esc_attr($m) . '">'; } } ?></datalist>
            <p class="description">Обери зі списку або впиши модель провайдера. Pollinations також потребує власний API-ключ.</p>
        </td></tr>
        <tr><th>Власний endpoint</th><td>
            <input class="regular-text" type="url" name="<?php echo $o; ?>[ai_endpoint]" value="<?php echo esc_attr($s['ai_endpoint']); ?>" placeholder="порожньо = endpoint обраного провайдера">
        </td></tr>
        <tr><th>Параметри</th><td>
            температура <input type="number" step="0.1" min="0" max="1" name="<?php echo $o; ?>[ai_temperature]" value="<?php echo esc_attr($s['ai_temperature']); ?>" style="width:70px">
            max tokens <input type="number" min="1200" max="16000" name="<?php echo $o; ?>[ai_max_tokens]" value="<?php echo absint($s['ai_max_tokens']); ?>" style="width:90px">
            тайм-аут <input type="number" min="20" max="240" name="<?php echo $o; ?>[ai_timeout]" value="<?php echo absint($s['ai_timeout']); ?>" style="width:70px"> с
        </td></tr>
        </table>

        <h2>⚙️ Автоматизація та BookMarket</h2>
        <table class="form-table" role="presentation">
        <tr><th>Тип записів оголошень</th><td><input name="<?php echo $o; ?>[listing_post_type]" value="<?php echo esc_attr($s['listing_post_type']); ?>"> <span class="description">HivePress: hp_listing</span></td></tr>
        <tr><th>Meta key автора</th><td><input name="<?php echo $o; ?>[author_meta_key]" value="<?php echo esc_attr($s['author_meta_key']); ?>" placeholder="автовизначення"> <span class="description">напр. hp_author; порожньо — шукати автоматично (мета й атрибути HivePress)</span></td></tr>
        <tr><th>Очищення назв</th><td><label><input type="checkbox" name="<?php echo $o; ?>[clean_titles]" value="1" <?php checked($s['clean_titles'], 1); ?>> Прибирати «Продам», «б/у», стан, рік із назв оголошень і виділяти автора («Кобзар — Т. Шевченко»)</label></td></tr>
        <tr><th>Автосинхронізація</th><td><label><input type="checkbox" name="<?php echo $o; ?>[auto_sync]" value="1" <?php checked($s['auto_sync'], 1); ?>> Повна перевірка двічі на добу (нові оголошення обробляються одразу після публікації)</label></td></tr>
        <tr><th>Автонаповнення</th><td><label><input type="checkbox" name="<?php echo $o; ?>[auto_generate]" value="1" <?php checked($s['auto_generate'], 1); ?>> Автоматично створювати енциклопедичні сторінки для нових книг</label>
            <p>Книг за один фоновий прохід: <input type="number" min="1" max="10" name="<?php echo $o; ?>[batch_size]" value="<?php echo absint($s['batch_size']); ?>" style="width:60px"> <span class="description">на слабкому хостингу — 1–2</span></p></td></tr>
        <tr><th>Внутрішня перелінковка</th><td><label><input type="checkbox" name="<?php echo $o; ?>[auto_link_titles]" value="1" <?php checked($s['auto_link_titles'], 1); ?>> Автоматично робити посиланнями назви інших книг енциклопедії в текстах</label></td></tr>
        <tr><th>UA Category Posts Grid</th><td><input type="number" min="0" name="<?php echo $o; ?>[grid_preset_id]" value="<?php echo absint($s['grid_preset_id']); ?>"> <span class="description">ID пресета для <code>[ua_book_grid]</code>; 0 — вбудований каталог</span></td></tr>
        </table>
        <?php submit_button('Зберегти налаштування'); ?>
        </form>

        <h2>🧪 Тест генерації</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="uabe_test_ai"><?php wp_nonce_field('uabe_test_ai'); ?>
            <select name="mode"><option value="auto">Поточний режим (<?php echo esc_html(UABE_AI::mode_label($mode)); ?>)</option><option value="paid" <?php disabled(empty($s['ai_api_key'])); ?>>Платний AI</option><option value="free">Безкоштовний AI</option><option value="sources">Лише відкриті джерела</option></select>
            <button class="button" type="submit">Згенерувати тест: «Кобзар» — Тарас Шевченко</button>
        </form>
        <?php
        $t = get_option('uabe_ai_test_result', array());
        if ($t) {
            echo '<div class="notice ' . (!empty($t['status']) ? 'notice-success' : 'notice-error') . ' inline" style="margin-top:10px"><p><strong>' . esc_html($t['label'] ?? '') . ':</strong> ' . esc_html($t['message'] ?? '') . ' <em>(' . esc_html(wp_date('d.m H:i', $t['time'] ?? time())) . ')</em></p></div>';
            if (!empty($t['preview']) && is_array($t['preview'])) {
                echo '<details open style="margin:12px 0;padding:12px;border:1px solid #ccd0d4;background:#fff;max-width:960px"><summary><strong>Результат</strong></summary>';
                foreach (UABE_Render::LABELS as $f => $l) {
                    if (!empty($t['preview'][$f])) { echo '<h3>' . esc_html($l) . '</h3><p style="white-space:pre-wrap">' . esc_html($t['preview'][$f]) . '</p>'; }
                }
                if (!empty($t['preview']['quotes'])) {
                    echo '<h3>Цитати</h3>';
                    foreach ($t['preview']['quotes'] as $q) { echo '<blockquote>«' . esc_html($q['text']) . '»' . (!empty($q['meaning']) ? '<br><small>' . esc_html($q['meaning']) . '</small>' : '') . '</blockquote>'; }
                }
                echo '</details>';
            }
        }
        ?>
        <h2>Шорткоди</h2>
        <p><code>[ua_book_catalog]</code> каталог з пошуком (назва, автор, зміст) · <code>[ua_book_catalog columns="3" count="24" author="slug" theme="slug"]</code> · <code>[ua_book_grid]</code> через UA Category Posts Grid · <code>[ua_winged_phrases]</code> крилаті фрази · <code>[ua_book_link]</code> посилання з оголошення на сторінку книги.</p>
        <p>Сторінки: <a href="<?php echo esc_url(home_url('/encyclopedia/')); ?>" target="_blank">/encyclopedia/</a> · <a href="<?php echo esc_url(home_url('/winged-phrases/')); ?>" target="_blank">/winged-phrases/</a> · книги: <code>/book/назва/</code> · автори: <code>/book-author/…</code> · теми: <code>/book-theme/…</code></p>
        </div>
        <script>
        (function(){var p=document.getElementById('uabe-provider');if(!p)return;var ep=document.querySelector('input[name="<?php echo $o; ?>[ai_endpoint]"]');function u(){var o=p.options[p.selectedIndex];if(ep)ep.placeholder=o.getAttribute('data-endpoint')||'https://…/v1/chat/completions';}p.addEventListener('change',u);u();})();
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

    public static function action_run_batch() {
        self::guard('uabe_run_batch');
        delete_transient('uabe_batch_lock');
        $n = UABE_Core::generate_batch();
        self::back(array('uabe_batch'=>$n));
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
            $r = $src ? $prev : new WP_Error('x', 'Відкриті джерела не відповіли (перевір вихідні HTTP-запити з сервера).');
            $label = 'Відкриті джерела';
            $msg = $src ? 'Знайдено: ' . implode(', ', $names) : '';
        } else {
            $mode = in_array($m, array('paid','free'), true) ? $m : UABE_AI::mode();
            $label = UABE_AI::mode_label($mode);
            $r = $mode === 'none' ? new WP_Error('x', 'AI вимкнено — працюють лише відкриті джерела.') : UABE_AI::test($mode);
            $msg = 'Підключення успішне, розділи згенеровано.';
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
        if (!$id || !current_user_can('edit_post', $id)) { wp_die('Недостатньо прав.'); }
        check_admin_referer('uabe_generate_' . $id);
        UABE_Core::queue_book($id);
        spawn_cron();
        $referer = wp_get_referer();
        $target = ($referer && strpos($referer, admin_url()) !== 0) ? $referer : get_permalink($id);
        $target = remove_query_arg(array('uabe_generation','uabe_generated','uabe_msg'), $target);
        wp_safe_redirect(add_query_arg('uabe_generation', 'queued', $target));
        exit;
    }

    /* ---------------- Список книг ---------------- */

    public static function columns($cols) {
        $new = array();
        foreach ($cols as $k => $v) {
            $new[$k] = $v;
            if ($k === 'title') { $new['uabe_listings'] = 'Оголошення'; $new['uabe_status'] = 'Наповнення'; }
        }
        return $new;
    }

    public static function column($col, $id) {
        if ($col === 'uabe_listings') { $ids = get_post_meta($id, '_uabe_listing_ids', true); echo is_array($ids) ? count($ids) : 0; }
        if ($col === 'uabe_status') {
            $st = (string)get_post_meta($id, '_uabe_generation_status', true);
            echo esc_html(self::STATUS[$st] ?? ($st ?: '—'));
            $err = get_post_meta($id, '_uabe_ai_error', true);
            if ($err) { echo '<br><small style="color:#b32d2e" title="' . esc_attr($err) . '">AI: помилка</small>'; }
        }
    }

    public static function row_actions($actions, $post) {
        if ($post->post_type === UABE_Core::CPT && current_user_can('edit_post', $post->ID)) {
            $actions['uabe_gen'] = '<a href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=uabe_generate&book_id=' . $post->ID), 'uabe_generate_' . $post->ID)) . '">Наповнити</a>';
        }
        return $actions;
    }

    /* ---------------- Ручне редагування ---------------- */

    public static function meta_boxes() {
        add_meta_box('uabe-book-data', 'Енциклопедична сторінка книги', array(__CLASS__, 'book_box'), UABE_Core::CPT, 'normal', 'high');
        add_meta_box('uabe-book-listings', 'Оголошення продавців', array(__CLASS__, 'listings_box'), UABE_Core::CPT, 'side', 'default');
        add_meta_box('uabe-listing-book', 'Книга в енциклопедії', array(__CLASS__, 'listing_box'), sanitize_key(UABE_Core::settings()['listing_post_type']), 'side', 'default');
    }

    public static function book_box($post) {
        wp_nonce_field('uabe_book_meta', 'uabe_book_meta_nonce');
        $id = $post->ID;
        $manual = (array)get_post_meta($id, '_uabe_manual_fields', true);
        $rows = array('author'=>array('Автор', 1)) + array_map(function ($l) { return array($l, 6); }, UABE_Render::LABELS);
        $rows['plot'][1] = 12;
        foreach ($rows as $k => $r) {
            $val = $k === 'author' ? get_post_meta($id, '_uabe_author', true) : get_post_meta($id, '_uabe_' . $k, true);
            $badge = in_array($k, $manual, true) ? ' <span style="color:#2271b1;font-weight:400">✎ ручна правка (AI не перезапише)</span>' : '';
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
        echo '<p><label><strong>Крилаті фрази</strong> — одна на рядок: <code>фраза | пояснення значення | хто/де сказав | URL джерела</code>' . (in_array('phrases', $manual, true) ? ' <span style="color:#2271b1">✎ ручна правка</span>' : '') . '<br><textarea class="widefat" rows="7" name="uabe_phrases">' . esc_textarea(implode("\n", $lines)) . '</textarea></label></p>';

        $films = get_post_meta($id, '_uabe_films', true);
        $fl = array();
        foreach ((is_array($films) ? $films : array()) as $f) { if (!empty($f['url'])) { $fl[] = ($f['title'] ?? '') . ' | ' . $f['url'] . (!empty($f['image']) ? ' | ' . $f['image'] : ''); } }
        echo '<p><label><strong>Екранізації та відео</strong> — <code>назва | URL | URL прев’ю</code> (автоматично лише з bookmarket.pp.ua/films/)<br><textarea class="widefat" rows="4" name="uabe_films">' . esc_textarea(implode("\n", $fl)) . '</textarea></label></p>';

        $src = get_post_meta($id, '_uabe_sources', true);
        echo '<p><label><strong>Джерела</strong> — URL, по одному на рядок<br><textarea class="widefat" rows="3" name="uabe_sources">' . esc_textarea(implode("\n", is_array($src) ? $src : array())) . '</textarea></label></p>';
        echo '<p><label><strong>Обкладинка за URL</strong> (якщо немає «Зображення запису»)<br><input class="widefat" type="url" name="uabe_cover_url" value="' . esc_attr(get_post_meta($id, '_uabe_cover_url', true)) . '"></label></p>';
        echo '<p><label><input type="checkbox" name="uabe_cover_manual" value="1" ' . checked((bool)get_post_meta($id, '_uabe_cover_manual', true), true, false) . '> Не замінювати обкладинку фото з нових оголошень</label></p>';

        $st = (string)get_post_meta($id, '_uabe_generation_status', true);
        $err = get_post_meta($id, '_uabe_ai_error', true);
        echo '<hr><p><strong>Статус:</strong> ' . esc_html(self::STATUS[$st] ?? ($st ?: '—')) . ' · <strong>Режим:</strong> ' . esc_html(UABE_AI::mode_label()) . ($err ? '<br><span style="color:#b32d2e">Остання помилка AI: ' . esc_html($err) . '</span>' : '') . '</p>';
        $gen = admin_url('admin-post.php?action=uabe_generate&book_id=' . $id);
        echo '<p><a class="button button-primary" href="' . esc_url(wp_nonce_url($gen, 'uabe_generate_' . $id)) . '">Дозаповнити порожні розділи</a> ';
        echo '<a class="button" href="' . esc_url(wp_nonce_url($gen . '&force=1', 'uabe_generate_' . $id)) . '" onclick="return confirm(\'Перегенерувати всі автоматичні розділи? Ручні правки збережуться.\')">Перегенерувати</a></p>';
        echo '<p class="description">Поле, змінене вручну, позначається «ручна правка» і більше не перезаписується автоматично. Щоб повернути автогенерацію — очисти поле й збережи. Теми, жанри й персонажі редагуються в бічних панелях.</p>';
    }

    public static function listings_box($post) {
        $ls = UABE_Render::listings($post->ID);
        if (!$ls) { echo '<p>Немає опублікованих оголошень.</p>'; return; }
        echo '<ul>';
        foreach ($ls as $l) { echo '<li><a href="' . esc_url(get_edit_post_link($l['id'])) . '">' . esc_html($l['title']) . '</a> — ' . esc_html($l['price'] ?: '—') . '</li>'; }
        echo '</ul>';
    }

    public static function listing_box($post) {
        $sel = absint(get_post_meta($post->ID, '_uabe_book_id', true));
        wp_nonce_field('uabe_listing_book', 'uabe_listing_book_nonce');
        echo '<p><label for="uabe_book_id">ID книги енциклопедії (0 — автоматично)</label></p>';
        echo '<input type="number" min="0" class="widefat" name="uabe_book_id" id="uabe_book_id" value="' . absint($sel) . '">';
        if ($sel && get_post_type($sel) === UABE_Core::CPT) {
            echo '<p>Зараз: <a href="' . esc_url(get_edit_post_link($sel)) . '">' . esc_html(get_the_title($sel)) . '</a></p>';
        }
        echo '<p class="description">Вкажи ID вручну, якщо оголошення прив’язалося не до тієї книги. ID видно в списку книг (наведи на назву).</p>';
    }

    public static function save_listing($post_id, $post) {
        if (!$post || wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('edit_post', $post_id)) { return; }
        if ($post->post_type !== sanitize_key(UABE_Core::settings()['listing_post_type'])) { return; }
        if (!isset($_POST['uabe_book_id'], $_POST['uabe_listing_book_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['uabe_listing_book_nonce'])), 'uabe_listing_book')) { return; }
        $new = absint($_POST['uabe_book_id']);
        if ($new && get_post_type($new) !== UABE_Core::CPT) { $new = 0; }
        $old = absint(get_post_meta($post_id, '_uabe_book_id', true));
        if ($old && $old !== $new) {
            $ids = get_post_meta($old, '_uabe_listing_ids', true);
            if (is_array($ids)) { update_post_meta($old, '_uabe_listing_ids', array_values(array_diff(array_map('intval', $ids), array((int)$post_id)))); }
        }
        if ($new) { update_post_meta($post_id, '_uabe_book_id', $new); } else { delete_post_meta($post_id, '_uabe_book_id'); }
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
    }
}
