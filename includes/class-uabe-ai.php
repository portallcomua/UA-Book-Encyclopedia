<?php
if (!defined('ABSPATH')) { exit; }

/**
 * AI layer. OpenAI-compatible providers require their own API key. Pollinations now requires a key too.
 * If no AI key is configured, generation uses verified public sources only.
 */
final class UABE_AI {

    const FIELDS = array('about','synopsis','background','plot','characters','events','ending');

    public static function providers() {
        return array(
            'openai'     => array('label'=>'OpenAI',                    'endpoint'=>'https://api.openai.com/v1/chat/completions',                               'models'=>array('gpt-4.1-mini','gpt-4o-mini','gpt-4.1','gpt-5-mini')),
            'pollinations'=>array('label'=>'Pollinations AI',           'endpoint'=>'https://gen.pollinations.ai/v1/chat/completions',                            'models'=>array('openai/gpt-5.4-nano','openai/gpt-4o-mini')),
            'anthropic'  => array('label'=>'Anthropic Claude',          'endpoint'=>'https://api.anthropic.com/v1/messages',                                     'models'=>array('claude-haiku-5-5','claude-sonnet-5-5')),
            'gemini'     => array('label'=>'Google Gemini',             'endpoint'=>'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', 'models'=>array('gemini-2.5-flash','gemini-2.5-pro')),
            'openrouter' => array('label'=>'OpenRouter',                'endpoint'=>'https://openrouter.ai/api/v1/chat/completions',                             'models'=>array('openai/gpt-4o-mini','anthropic/claude-haiku-5-5','google/gemini-2.5-flash')),
            'groq'       => array('label'=>'Groq',                      'endpoint'=>'https://api.groq.com/openai/v1/chat/completions',                           'models'=>array('llama-3.3-70b-versatile')),
            'custom'     => array('label'=>'Інший OpenAI-сумісний',     'endpoint'=>'',                                                                          'models'=>array()),
        );
    }

    /** Який режим буде використано зараз: paid | free | none */
    public static function mode() {
        $s = UABE_Core::settings();
        if (!empty($s['ai_enabled']) && trim((string)$s['ai_api_key']) !== '') { return 'paid'; }
        $free_endpoint = trim((string)$s['free_ai_endpoint']);
        $free_key = trim((string)($s['free_ai_api_key'] ?? ''));
        if (!empty($s['free_ai_enabled']) && $free_endpoint !== '') {
            // Google Gemini's OpenAI-compatible endpoint requires an API key, even on its free quota.
            if (strpos($free_endpoint, 'generativelanguage.googleapis.com') !== false && $free_key === '') { return 'none'; }
            return 'free';
        }
        return 'none';
    }

    public static function mode_label($mode = null) {
        $mode = $mode ?: self::mode();
        if ($mode === 'paid') { return 'Платний AI (ключ)'; }
        if ($mode === 'free') { return 'Безкоштовний AI (free-tier)'; }
        return 'Лише відкриті джерела';
    }

    /**
     * Згенерувати розділи книги.
     * @return array|WP_Error  ['about'=>..,'quotes'=>[...],'themes'=>[...],'character_names'=>[...]]
     */
    public static function generate($title, $author, $sources = array(), $known_quotes = array(), $mode = null) {
        $mode = $mode ?: self::mode();
        if ($mode === 'none') { return new WP_Error('uabe_ai_off', 'AI не налаштовано.'); }
        if (!defined('UABE_EDITION')) {
            return new WP_Error('uabe_edition', 'Не вдалося визначити редакцію плагіна.');
        }
        // The WordPress.org edition may use the separately configured free-tier endpoint.
        // Only paid AI is restricted to the PRO edition and an active Pay Box license.
        if (UABE_EDITION === 'wporg' && $mode === 'paid') {
            return new WP_Error('uabe_pro_required', 'Платний AI доступний лише у PRO-версії плагіна.');
        }
        if ($mode === 'paid' && (!class_exists('UABE_PayBox') || !UABE_PayBox::is_pro())) {
            return new WP_Error('uabe_pro_required', 'Для платного AI потрібна активна PRO-ліцензія через UA Project Manager → Pay Box. Безкоштовний endpoint працює без PRO-ліцензії.');
        }

        $notes = array();
        foreach ((array)$sources as $src) {
            $txt = $src['extract'] ?? ($src['description'] ?? '');
            $line = trim(($src['source'] ?? '') . ' — ' . ($src['title'] ?? '') . ': ' . wp_strip_all_tags((string)$txt));
            if (strlen($line) > 20) { $notes[] = self::cut($line, 2500); }
            if (!empty($src['sections']) && is_array($src['sections'])) {
                foreach ($src['sections'] as $k => $v) { $notes[] = 'Вікіпедія, розділ ' . $k . ': ' . self::cut($v, 2000); }
            }
        }
        $quotes_txt = array();
        foreach ((array)$known_quotes as $q) { if (!empty($q['text'])) { $quotes_txt[] = '- ' . $q['text']; } }

        $system = 'Ти — редактор української книжкової енциклопедії. Пиши українською, грамотно, своїми словами. '
            . 'Не вигадуй фактів, дат, персонажів чи подій. Спочатку використовуй надані джерела; якщо їх недостатньо, використовуй лише достовірні відомості, які точно відомі про цей твір. Не підмінюй факти припущеннями. '
            . 'Не відтворюй текст книги дослівно; переказ — зв’язний огляд своїми словами. '
            . 'Не вигадуй і не додавай нових цитат. Масив quotes має містити лише дослівні фрази з переданого списку «Знайдені цитати», без зміни тексту; якщо список порожній — поверни порожній масив. Для наявних фраз поясни значення й контекст, не домислюй джерело. '
            . 'Відповідай ЛИШЕ валідним JSON-об’єктом без Markdown.';

        $user = "Книга: {$title}\nАвтор: " . ($author !== '' ? $author : 'невідомо') . "\n\n";
        if ($notes) { $user .= "Довідкові матеріали з відкритих джерел (можуть бути неповними):\n" . implode("\n\n", array_slice($notes, 0, 10)) . "\n\n"; }
        if ($quotes_txt) { $user .= "Знайдені цитати (поясни їх значення):\n" . implode("\n", array_slice($quotes_txt, 0, 10)) . "\n\n"; }
        $user .= "Поверни JSON з ключами:\n"
            . "author — повне ім’я автора (якщо відоме),\n"
            . "about — про твір: жанр, рік, місце у творчості автора (2–4 абзаци),\n"
            . "synopsis — коротка анотація (3–5 речень),\n"
            . "background — передумови написання, історичний контекст (2–4 абзаци),\n"
            . "plot — повний переказ сюжету від початку до фіналу (5–10 абзаців),\n"
            . "characters — головні персонажі та їхні ролі (кожен з нового рядка: Ім’я — опис),\n"
            . "events — ключові події по порядку (кожна з нового рядка),\n"
            . "ending — фінал і його значення (зі спойлерами),\n"
            . "quotes — масив об’єктів {text, meaning, context}: крилаті фрази з твору, meaning — пояснення значення, context — хто й коли каже,\n"
            . "themes — масив 3–8 тем/жанрів одним-двома словами українською,\n"
            . "character_names — масив імен головних персонажів.\n"
            . "Розділи не повинні повторювати один одного. Абзаци розділяй порожнім рядком.";

        $raw = self::request($user, $system, $mode);
        if (is_wp_error($raw)) { return $raw; }
        return self::parse($raw);
    }

    /** Простий тест підключення. */
    public static function test($mode = null) {
        $r = self::generate('Кобзар', 'Тарас Шевченко', array(), array(), $mode);
        return $r;
    }

    private static function request($user, $system, $mode) {
        $s = UABE_Core::settings();
        $providers = self::providers();

        if ($mode === 'free') {
            $provider = 'custom';
            $endpoint = trim((string)$s['free_ai_endpoint']);
            $model    = trim((string)$s['free_ai_model']) ?: 'openai';
            $key      = trim((string)($s['free_ai_api_key'] ?? ''));
        } else {
            $provider = isset($providers[$s['ai_provider']]) ? $s['ai_provider'] : 'openai';
            $endpoint = trim((string)$s['ai_endpoint']) !== '' ? trim((string)$s['ai_endpoint']) : $providers[$provider]['endpoint'];
            $model    = trim((string)$s['ai_model']);
            $key      = trim((string)$s['ai_api_key']);
            if ($model === '' && !empty($providers[$provider]['models'][0])) { $model = $providers[$provider]['models'][0]; }
        }
        if ($endpoint === '' || wp_parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
            return new WP_Error('uabe_ai_endpoint', 'Потрібен HTTPS endpoint AI API.');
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
            if ($provider === 'openrouter') { $headers['HTTP-Referer'] = home_url('/'); $headers['X-Title'] = 'UA Book Encyclopedia'; }
            $body = array(
                'model'    => $model,
                'messages' => array(array('role'=>'system','content'=>$system), array('role'=>'user','content'=>$user)),
            );
            if (preg_match('/^(gpt-5|o\d)/i', $model)) {
                $body['max_completion_tokens'] = $max_tokens; // нові моделі OpenAI не приймають temperature/max_tokens
            } else {
                $body['max_tokens']  = $max_tokens;
                $body['temperature'] = $temp;
            }
            if (in_array($provider, array('openai','gemini','groq','pollinations'), true)) {
                $body['response_format'] = array('type'=>'json_object');
            }
            // Keep the request compatible with standard OpenAI-compatible endpoints (including Gemini).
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
            return new WP_Error('uabe_ai_api', 'Помилка AI API (HTTP ' . $code . '): ' . sanitize_text_field((string)$msg));
        }
        // Anthropic
        if (isset($data['content']) && is_array($data['content'])) {
            $parts = array();
            foreach ($data['content'] as $p) { if (is_array($p) && ($p['type'] ?? '') === 'text') { $parts[] = $p['text']; } }
            return implode("\n", $parts);
        }
        // OpenAI-сумісні
        if (isset($data['choices'][0]['message']['content'])) {
            $c = $data['choices'][0]['message']['content'];
            if (is_array($c)) {
                $parts = array();
                foreach ($c as $p) { if (is_array($p) && isset($p['text'])) { $parts[] = $p['text']; } }
                $c = implode("\n", $parts);
            }
            return (string)$c;
        }
        // Деякі безкоштовні endpoint-и повертають чистий текст
        if (!is_array($data) && $raw !== '') { return $raw; }
        return new WP_Error('uabe_ai_format', 'AI API повернув відповідь у невідомому форматі.');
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
        if (!is_array($decoded)) { return new WP_Error('uabe_ai_json', 'AI повернув невалідний JSON (можливо, відповідь обрізана — збільш max tokens).'); }

        $out = array();
        foreach (self::FIELDS as $f) {
            $v = $decoded[$f] ?? '';
            if (is_array($v)) { $v = implode("\n", array_map(function ($x) { return is_scalar($x) ? (string)$x : wp_json_encode($x, JSON_UNESCAPED_UNICODE); }, $v)); }
            $v = trim((string)$v);
            if ($v !== '') { $out[$f] = sanitize_textarea_field($v); }
        }
        if (!empty($decoded['author']) && is_scalar($decoded['author'])) { $out['author'] = sanitize_text_field($decoded['author']); }
        $out['quotes'] = array();
        foreach ((array)($decoded['quotes'] ?? array()) as $q) {
            if (is_string($q)) { $q = array('text'=>$q); }
            if (!is_array($q) || empty($q['text']) || !is_scalar($q['text'])) { continue; }
            $out['quotes'][] = array(
                'text'    => sanitize_text_field(UABE_Core::utrim((string)$q['text'])),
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
        if (!$has && !$out['quotes']) { return new WP_Error('uabe_ai_empty', 'AI не повернув жодного заповненого розділу.'); }
        return $out;
    }

    public static function cut($str, $len) {
        $str = (string)$str;
        return function_exists('mb_substr') ? mb_substr($str, 0, $len) : substr($str, 0, $len);
    }
}
