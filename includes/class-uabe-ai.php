<?php
if (!defined('ABSPATH')) { exit; }

/**
 * AI layer. OpenAI-compatible providers require their own API key.
 * Supports free-tier AI (e.g., Gemini free quota) and paid PRO AI.
 */
final class UABE_AI {

    const FIELDS = array('about','synopsis','background','plot','characters','events','ending');

    public static function providers() {
        return array(
            'openai'      => array('label'=>'OpenAI',                    'endpoint'=>'https://api.openai.com/v1/chat/completions',                               'models'=>array('gpt-4.1-mini','gpt-4o-mini','gpt-4.1','gpt-5-mini')),
            'pollinations'=> array('label'=>'Pollinations AI',           'endpoint'=>'https://gen.pollinations.ai/v1/chat/completions',                            'models'=>array('openai/gpt-5.4-nano','openai/gpt-4o-mini')),
            'anthropic'   => array('label'=>'Anthropic Claude',          'endpoint'=>'https://api.anthropic.com/v1/messages',                                     'models'=>array('claude-haiku-5-5','claude-sonnet-5-5')),
            'gemini'      => array('label'=>'Google Gemini',             'endpoint'=>'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', 'models'=>array('gemini-2.5-flash','gemini-2.5-pro')),
            'openrouter'  => array('label'=>'OpenRouter',                'endpoint'=>'https://openrouter.ai/api/v1/chat/completions',                             'models'=>array('openai/gpt-4o-mini','anthropic/claude-haiku-5-5','google/gemini-2.5-flash')),
            'groq'        => array('label'=>'Groq',                      'endpoint'=>'https://api.groq.com/openai/v1/chat/completions',                           'models'=>array('llama-3.3-70b-versatile')),
            'custom'      => array('label'=>__('Інший OpenAI-сумісний', 'ua-book-encyclopedia'), 'endpoint'=>'', 'models'=>array()),
        );
    }

    /** Який режим буде використано зараз: paid | free | none */
    public static function mode() {
        $s = UABE_Core::settings();
        if (!empty($s['ai_enabled']) && trim((string)$s['ai_api_key']) !== '') { return 'paid'; }
        $free_endpoint = trim((string)$s['free_ai_endpoint']);
        $free_key = trim((string)($s['free_ai_api_key'] ?? ''));
        if (!empty($s['free_ai_enabled']) && $free_endpoint !== '') {
            if (strpos($free_endpoint, 'generativelanguage.googleapis.com') !== false && $free_key === '') { return 'none'; }
            return 'free';
        }
        return 'none';
    }

    public static function mode_label($mode = null) {
        $mode = $mode ?: self::mode();
        if ($mode === 'paid') { return __('Платний AI (ключ)', 'ua-book-encyclopedia'); }
        if ($mode === 'free') { return __('Безкоштовний AI (free-tier)', 'ua-book-encyclopedia'); }
        return __('Лише відкриті джерела', 'ua-book-encyclopedia');
    }

    public static function is_transient_error($err) {
        if (!is_wp_error($err)) { return false; }
        $code = $err->get_error_code();
        return in_array($code, array('uabe_ai_http', 'uabe_ai_transient'), true);
    }

    /**
     * Згенерувати розділи книги та крилаті фрази.
     * @return array|WP_Error
     */
    public static function generate($title, $author, $sources = array(), $known_quotes = array(), $mode = null, $ref_quotes = array()) {
        $mode = $mode ?: self::mode();
        if ($mode === 'none') { return new WP_Error('uabe_ai_off', __('AI не налаштовано.', 'ua-book-encyclopedia')); }
        if (!defined('UABE_EDITION')) {
            return new WP_Error('uabe_edition', __('Не вдалося визначити редакцію плагіна.', 'ua-book-encyclopedia'));
        }
        if (UABE_EDITION === 'wporg' && $mode === 'paid') {
            return new WP_Error('uabe_pro_required', __('Платний AI доступний лише у PRO-версії плагіна.', 'ua-book-encyclopedia'));
        }
        if ($mode === 'paid' && (!class_exists('UABE_PayBox') || !UABE_PayBox::is_pro())) {
            return new WP_Error('uabe_pro_required', __('Для платного AI потрібна активна PRO-ліцензія через UA Project Manager → Pay Box. Безкоштовний endpoint працює без PRO-ліцензії.', 'ua-book-encyclopedia'));
        }

        $notes = array();
        foreach ((array)$sources as $src) {
            $txt = $src['extract'] ?? ($src['description'] ?? '');
            $line = trim(($src['source'] ?? '') . ' — ' . ($src['title'] ?? '') . ': ' . wp_strip_all_tags((string)$txt));
            if (strlen($line) > 20) { $notes[] = self::cut($line, 2500); }
            if (!empty($src['sections']) && is_array($src['sections'])) {
                foreach ($src['sections'] as $k => $v) { $notes[] = ($src['source'] ?? 'Джерело') . ', розділ ' . $k . ': ' . self::cut($v, 2000); }
            }
        }
        $quotes_txt = array();
        foreach ((array)$known_quotes as $q) { if (!empty($q['text'])) { $quotes_txt[] = '- ' . $q['text']; } }
        $ref_txt = array();
        foreach ((array)$ref_quotes as $q) { if (!empty($q['text'])) { $ref_txt[] = '- ' . $q['text']; } }

        $system = 'Ти — редактор української книжкової енциклопедії. Пиши українською, грамотно, своїми словами. '
            . 'Не вигадуй фактів, дат, персонажів чи подій. Спочатку використовуй надані джерела (зокрема англомовну Вікіпедію/Вікіцитати, перекладаючи зміст українською); якщо їх недостатньо, використовуй лише достовірні відомості, які точно відомі про цей твір. '
            . 'Не відтворюй текст книги дослівно; переказ — зв’язний огляд своїми словами. '
            . 'Для масиву quotes: обов’язково включи знайдені українські цитати, якщо вони передані; якщо є англійські цитати з Wikiquote — наведи їх у канонічному українському перекладі; якщо переданих цитат обмаль або немає, але цей твір має широко відомі справжні крилаті фрази чи афоризми — додай 3–8 точних відомих фраз українською. Якщо тобі невідомі точні крилаті фрази з цієї книги (напр., маловідомий довідник), поверни порожній масив quotes: [] — ніколи не вигадуй фраз. '
            . 'Відповідай ЛИШЕ валідним JSON-об’єктом без Markdown.';

        $user = "Книга: {$title}\nАвтор: " . ($author !== '' ? $author : 'невідомо') . "\n\n";
        if ($notes) { $user .= "Довідкові матеріали з відкритих джерел (можуть бути українською чи англійською):\n" . implode("\n\n", array_slice($notes, 0, 12)) . "\n\n"; }
        if ($quotes_txt) { $user .= "Знайдені українські цитати (збережи й поясни їх значення):\n" . implode("\n", array_slice($quotes_txt, 0, 10)) . "\n\n"; }
        if ($ref_txt) { $user .= "Цитати з English Wikiquote (переклади канонічно українською):\n" . implode("\n", array_slice($ref_txt, 0, 8)) . "\n\n"; }
        $user .= "Поверни JSON з ключами:\n"
            . "author — повне ім’я автора (якщо відоме),\n"
            . "about — про твір: жанр, рік, місце у творчості автора (2–4 абзаци),\n"
            . "synopsis — коротка анотація (3–5 речень),\n"
            . "background — передумови написання, історичний контекст (2–4 абзаци),\n"
            . "plot — повний переказ сюжету від початку до фіналу (5–10 абзаців),\n"
            . "characters — головні персонажі та їхні ролі (кожен з нового рядка: Ім’я — опис),\n"
            . "events — ключові події по порядку (кожна з нового рядка),\n"
            . "ending — фінал і його значення (зі спойлерами),\n"
            . "quotes — масив об’єктів {text, meaning, context}: реальні крилаті фрази з твору українською, meaning — коротке пояснення значення, context — хто й коли каже,\n"
            . "themes — масив 3–8 тем/жанрів одним-двома словами українською,\n"
            . "character_names — масив імен головних персонажів.\n"
            . "ОБОВ’ЯЗКОВО заповни кожен із 7 текстових ключів (about, synopsis, background, plot, characters, events, ending) змістовним українським текстом, не залишай їх порожніми. Розділи не повинні повторювати один одного. Абзаци розділяй порожнім рядком.";

        $raw = self::request($user, $system, $mode);
        if (is_wp_error($raw)) { return $raw; }
        return self::parse($raw);
    }

    /** Простий тест підключення. */
    public static function test($mode = null) {
        return self::generate('Кобзар', 'Тарас Шевченко', array(), array(), $mode);
    }

    private static function request($user, $system, $mode) {
        $s = UABE_Core::settings();
        $providers = self::providers();

        if ($mode === 'free') {
            $provider = 'custom';
            $endpoint = trim((string)$s['free_ai_endpoint']);
            $model    = trim((string)$s['free_ai_model']) ?: 'gemini-2.5-flash';
            $key      = trim((string)($s['free_ai_api_key'] ?? ''));
        } else {
            $provider = isset($providers[$s['ai_provider']]) ? $s['ai_provider'] : 'openai';
            $endpoint = trim((string)$s['ai_endpoint']) !== '' ? trim((string)$s['ai_endpoint']) : $providers[$provider]['endpoint'];
            $model    = trim((string)$s['ai_model']);
            $key      = trim((string)$s['ai_api_key']);
            if ($model === '' && !empty($providers[$provider]['models'][0])) { $model = $providers[$provider]['models'][0]; }
        }
        if ($endpoint === '' || wp_parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
            return new WP_Error('uabe_ai_endpoint', __('Потрібен HTTPS endpoint AI API.', 'ua-book-encyclopedia'));
        }
        $max_tokens = max(1200, min(16000, absint($s['ai_max_tokens'])));
        $temp       = max(0, min(1, (float)$s['ai_temperature']));
        $timeout    = max(20, min(240, absint($s['ai_timeout'])));
        $headers    = array('Content-Type'=>'application/json', 'Accept'=>'application/json');

        if ($provider === 'anthropic' || strpos($endpoint, 'api.anthropic.com') !== false) {
            $headers['x-api-key'] = $key;
            $headers['anthropic-version'] = '2023-06-01';
            $body = array(
                'model'      => $model,
                'max_tokens' => $max_tokens,
                'system'     => $system,
                'messages'   => array(array('role'=>'user','content'=>$user)),
                'temperature'=> $temp,
            );
        } else {
            if ($key !== '') { $headers['Authorization'] = 'Bearer ' . $key; }
            if ($provider === 'openrouter' || strpos($endpoint, 'openrouter.ai') !== false) {
                $headers['HTTP-Referer'] = home_url('/');
                $headers['X-Title'] = 'UA Book Encyclopedia';
            }
            $body = array(
                'model'    => $model,
                'messages' => array(array('role'=>'system','content'=>$system), array('role'=>'user','content'=>$user)),
            );
            if (preg_match('/^(gpt-5|o\d)/i', $model)) {
                $body['max_completion_tokens'] = $max_tokens;
            } else {
                $body['max_tokens']  = $max_tokens;
                $body['temperature'] = $temp;
            }
            $supports_json_mode = in_array($provider, array('openai','gemini','groq','pollinations'), true)
                || strpos($endpoint, 'generativelanguage.googleapis.com') !== false
                || strpos($endpoint, 'api.openai.com') !== false
                || strpos($endpoint, 'api.groq.com') !== false;
            if ($supports_json_mode) {
                $body['response_format'] = array('type'=>'json_object');
            }
        }

        $res = wp_remote_post($endpoint, array(
            'timeout'     => $timeout,
            'redirection' => 2,
            'headers'     => $headers,
            'body'        => wp_json_encode($body),
            'data_format' => 'body',
        ));
        if (is_wp_error($res)) { return new WP_Error('uabe_ai_http', 'AI: ' . $res->get_error_message()); }
        $code = (int)wp_remote_retrieve_response_code($res);
        $raw  = (string)wp_remote_retrieve_body($res);
        $data = json_decode($raw, true);
        if ($code < 200 || $code >= 300) {
            $msg = '';
            if (is_array($data)) { $msg = $data['error']['message'] ?? ($data['error'] ?? ($data['message'] ?? '')); }
            if (is_array($msg)) { $msg = wp_json_encode($msg); }
            if ($msg === '') { $msg = self::cut(wp_strip_all_tags($raw), 200); }
            $err_code = ($code === 429 || $code >= 500) ? 'uabe_ai_transient' : 'uabe_ai_api';
            return new WP_Error($err_code, 'Помилка AI API (HTTP ' . $code . '): ' . sanitize_text_field((string)$msg));
        }
        if (isset($data['content']) && is_array($data['content'])) {
            $parts = array();
            foreach ($data['content'] as $p) { if (is_array($p) && ($p['type'] ?? '') === 'text') { $parts[] = $p['text']; } }
            return implode("\n", $parts);
        }
        if (isset($data['choices'][0]['message']['content'])) {
            $c = $data['choices'][0]['message']['content'];
            if (is_array($c)) {
                $parts = array();
                foreach ($c as $p) { if (is_array($p) && isset($p['text'])) { $parts[] = $p['text']; } }
                $c = implode("\n", $parts);
            }
            return (string)$c;
        }
        if (!is_array($data) && $raw !== '') { return $raw; }
        return new WP_Error('uabe_ai_format', __('AI API повернув відповідь у невідомому форматі.', 'ua-book-encyclopedia'));
    }

    private static function parse($text) {
        $text = trim((string)$text);
        $text = preg_replace('/^\x60{3}(?:json)?\s*|\s*\x60{3}$/i', '', $text);
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            $start = strpos($text, '{'); $end = strrpos($text, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
            }
        }
        if (!is_array($decoded)) { return new WP_Error('uabe_ai_json', __('AI повернув невалідний JSON (можливо, відповідь обрізана — збільш max tokens).', 'ua-book-encyclopedia')); }

        $out = array();
        foreach (self::FIELDS as $f) {
            $v = $decoded[$f] ?? '';
            if (is_array($v)) { $v = implode("\n", array_map(function ($x) { return is_scalar($x) ? (string)$x : wp_json_encode($x, JSON_UNESCAPED_UNICODE); }, $v)); }
            $v = trim((string)$v);
            if ($v !== '') { $out[$f] = sanitize_textarea_field($v); }
        }
        if (!empty($decoded['author']) && is_scalar($decoded['author'])) { $out['author'] = sanitize_text_field($decoded['author']); }
        $out['quotes'] = array();
        $raw_quotes = !empty($decoded['quotes']) ? $decoded['quotes'] : ($decoded['phrases'] ?? array());
        foreach ((array)$raw_quotes as $q) {
            if (is_string($q)) { $q = array('text'=>$q); }
            if (!is_array($q) || empty($q['text']) || !is_scalar($q['text'])) { continue; }
            $t = sanitize_text_field(UABE_Core::utrim((string)$q['text']));
            if (mb_strlen($t) < 10 || mb_strlen($t) > 400) { continue; }
            $out['quotes'][] = array(
                'text'    => $t,
                'meaning' => sanitize_textarea_field((string)($q['meaning'] ?? '')),
                'context' => sanitize_text_field((string)($q['context'] ?? '')),
            );
        }
        foreach (array('themes','character_names') as $list) {
            $out[$list] = array();
            foreach ((array)($decoded[$list] ?? array()) as $item) {
                if (is_scalar($item)) {
                    $item = trim(sanitize_text_field((string)$item));
                    if ($item !== '' && mb_strlen($item) <= 60) { $out[$list][] = $item; }
                }
            }
            $out[$list] = array_slice(array_values(array_unique($out[$list])), 0, 12);
        }
        $has = false;
        foreach (self::FIELDS as $f) { if (!empty($out[$f])) { $has = true; break; } }
        if (!$has && !$out['quotes']) { return new WP_Error('uabe_ai_empty', __('AI не повернув жодного заповненого розділу.', 'ua-book-encyclopedia')); }
        return $out;
    }

    public static function cut($str, $len) {
        $str = (string)$str;
        return function_exists('mb_substr') ? mb_substr($str, 0, $len) : substr($str, 0, $len);
    }
}
