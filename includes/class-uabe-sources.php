<?php
if (!defined('ABSPATH')) { exit; }

/** Безкоштовні відкриті джерела без ключів: Вікіпедія (UK/EN), Вікіцитати (UK/EN), Google Books, Open Library. */
final class UABE_Sources {

    const UA = 'UA-Book-Encyclopedia/1.5 (+https://bookmarket.pp.ua/)';

    private static $network_errors = array();

    /** Зібрати все, що вдасться знайти про книгу. */
    public static function research($title, $author) {
        self::$network_errors = array();
        $out = array();

        $wiki = self::wikipedia($title, $author, 'uk');
        if ($wiki) {
            $out[] = $wiki;
        }
        // Якщо в українській Вікіпедії немає статті або бракує сюжету — добираємо з англійської Вікіпедії
        if (!$wiki || empty($wiki['sections']['plot'])) {
            $en_wiki = self::wikipedia($title, $author, 'en');
            if ($en_wiki) {
                $out[] = $en_wiki;
            }
        }

        $quotes = self::wikiquote_uk($title, $author);
        if ($quotes) {
            $out[] = $quotes;
        } else {
            $en_quotes = self::wikiquote_en($title, $author);
            if ($en_quotes) {
                $out[] = $en_quotes;
            }
        }

        foreach (self::google_books($title, $author) as $g) { $out[] = $g; }
        foreach (self::open_library($title, $author) as $o) { $out[] = $o; }
        return $out;
    }

    public static function network_errors() {
        return self::$network_errors;
    }

    public static function had_network_error() {
        return !empty(self::$network_errors);
    }

    private static function get_json($url) {
        $res = wp_remote_get($url, array('timeout'=>12, 'headers'=>array('User-Agent'=>self::UA, 'Accept'=>'application/json')));
        if (is_wp_error($res)) {
            self::$network_errors[] = $res->get_error_message();
            return null;
        }
        $code = (int)wp_remote_retrieve_response_code($res);
        if ($code === 429 || $code >= 500) {
            self::$network_errors[] = 'HTTP ' . $code;
            return null;
        }
        if (200 !== $code) { return null; }
        $d = json_decode(wp_remote_retrieve_body($res), true);
        return is_array($d) ? $d : null;
    }

    /** Чи стосується знайдена назва нашої книги. */
    public static function title_matches($found, $wanted) {
        $clean_found = preg_replace('/\s*\([^)]*\)\s*/u', ' ', (string)$found);
        $clean_found = UABE_Core::utrim($clean_found);
        $f = UABE_Core::normalize($clean_found);
        $w = UABE_Core::normalize(UABE_Core::utrim((string)$wanted));
        if ($f === '' || $w === '') { return false; }
        if ($f === $w || strpos($f, $w) === 0 || (mb_strlen($w) >= 5 && strpos($f, $w) !== false)) {
            return true;
        }
        $base = preg_split('/\s*[:—–]\s*/u', $clean_found, 2);
        if (!empty($base[0])) {
            $fb = UABE_Core::normalize($base[0]);
            if ($fb !== '' && ($fb === $w || (mb_strlen($w) >= 5 && strpos($fb, $w) !== false))) {
                return true;
            }
        }
        return false;
    }

    /** Вікіпедія (uk або en): вступ, розділи та цитати. */
    public static function wikipedia($title, $author, $lang = 'uk') {
        $host = $lang === 'en' ? 'en.wikipedia.org' : 'uk.wikipedia.org';
        $queries = $lang === 'en'
            ? array_filter(array('"' . $title . '" ' . ($author !== '' ? $author : 'novel book'), '"' . $title . '"'))
            : array_filter(array('"' . $title . '" ' . ($author !== '' ? $author : 'книга'), '"' . $title . '"'));

        $page = '';
        foreach ($queries as $q) {
            $search = self::get_json('https://' . $host . '/w/api.php?' . http_build_query(array(
                'action'=>'query','list'=>'search','format'=>'json','srlimit'=>8,'srsearch'=>$q,
            )));
            $hits = (array)($search['query']['search'] ?? array());
            $disamb = $lang === 'en'
                ? '/\((novel|book|novella|play|poem|story|memoir|series|trilogy|non-fiction)/i'
                : '/\((роман|повість|книга|збірка|п.єса|поема|твір|цикл|оповідання|трилогія)/iu';
            foreach ($hits as $h) {
                if (preg_match($disamb, $h['title']) && self::title_matches($h['title'], $title)) { $page = $h['title']; break 2; }
            }
            foreach ($hits as $h) {
                if (self::title_matches($h['title'], $title)) { $page = $h['title']; break 2; }
            }
        }
        if ($page === '') { return null; }

        $d = self::get_json('https://' . $host . '/w/api.php?' . http_build_query(array(
            'action'=>'query','prop'=>'extracts|info|pageimages','titles'=>$page,'explaintext'=>1,'exsectionformat'=>'wiki',
            'inprop'=>'url','piprop'=>'original','format'=>'json','redirects'=>1,
        )));
        $p = $d ? current((array)($d['query']['pages'] ?? array())) : null;
        if (!$p || empty($p['extract'])) { return null; }
        $text = (string)$p['extract'];

        $parts = preg_split('/^(={2,4})\s*(.+?)\s*\1\s*$/mu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $intro = trim($parts[0] ?? '');
        $sections = array();
        $wiki_quotes = array();

        for ($i = 1; $i + 2 < count($parts); $i += 3) {
            $heading = UABE_Core::normalize($parts[$i + 1] ?? '');
            $body = trim($parts[$i + 2] ?? '');
            if ($body === '') { continue; }

            if ($lang === 'uk' && preg_match('/цитат|крилат|вислов/u', $heading)) {
                foreach (self::extract_quotes_from_lines(preg_split('/\r\n|\r|\n/u', $body), esc_url_raw($p['fullurl'] ?? ''), 'Вікіпедія') as $q) {
                    $wiki_quotes[] = $q;
                }
                continue;
            }
            if (mb_strlen($body) < 120) { continue; }

            $field = '';
            if ($lang === 'en') {
                if (preg_match('/background|history|origin|creation|context|composition/i', $heading)) { $field = 'background'; }
                elseif (preg_match('/plot|synopsis|summary|story/i', $heading)) { $field = 'plot'; }
                elseif (preg_match('/character/i', $heading)) { $field = 'characters'; }
                elseif (preg_match('/ending|conclusion/i', $heading)) { $field = 'ending'; }
            } else {
                if (preg_match('/історія створення|передумов|історія написання|написання|публікац|історія видання|створення|контекст/u', $heading)) { $field = 'background'; }
                elseif (preg_match('/сюжет|зміст|переказ|фабула/u', $heading)) { $field = 'plot'; }
                elseif (preg_match('/персонаж|дійові особи|головні герої|герої|образи/u', $heading)) { $field = 'characters'; }
                elseif (preg_match('/основні події|ключові події|хронолог|розвиток подій/u', $heading)) { $field = 'events'; }
                elseif (preg_match('/фінал|кінцівк|розв.язк|епілог/u', $heading)) { $field = 'ending'; }
            }
            if ($field !== '' && empty($sections[$field])) { $sections[$field] = sanitize_textarea_field($body); }
        }

        $image = $p['original']['source'] ?? '';
        return array(
            'source'   => $lang === 'en' ? 'English Wikipedia' : 'Українська Вікіпедія',
            'lang'     => $lang,
            'title'    => $p['title'] ?? $page,
            'extract'  => sanitize_textarea_field($intro),
            'sections' => $sections,
            'quotes'   => $wiki_quotes,
            'image'    => $image ? esc_url_raw($image) : '',
            'url'      => esc_url_raw($p['fullurl'] ?? ''),
        );
    }

    /** Українські Вікіцитати: сторінка твору АБО розділ твору на сторінці автора. */
    public static function wikiquote_uk($title, $author = '') {
        $queries = array('"' . $title . '"');
        if ($author !== '') { $queries[] = '"' . $title . '" ' . $author; }

        $page = '';
        foreach ($queries as $q) {
            $search = self::get_json('https://uk.wikiquote.org/w/api.php?' . http_build_query(array(
                'action'=>'query','list'=>'search','format'=>'json','srlimit'=>8,'srsearch'=>$q,
            )));
            foreach ((array)($search['query']['search'] ?? array()) as $h) {
                if (self::title_matches($h['title'], $title)) { $page = $h['title']; break 2; }
            }
        }

        if ($page !== '') {
            $d = self::get_json('https://uk.wikiquote.org/w/api.php?' . http_build_query(array(
                'action'=>'query','prop'=>'extracts|info','titles'=>$page,'explaintext'=>1,'inprop'=>'url','format'=>'json','redirects'=>1,
            )));
            $p = $d ? current((array)($d['query']['pages'] ?? array())) : null;
            if ($p && !empty($p['extract'])) {
                $url = esc_url_raw($p['fullurl'] ?? '');
                $quotes = self::extract_quotes_from_lines(preg_split('/\r\n|\r|\n/u', (string)$p['extract']), $url, 'Вікіцитати');
                if ($quotes) {
                    return array('source'=>'Українські Вікіцитати', 'lang'=>'uk', 'title'=>$p['title'] ?? $page, 'quotes'=>$quotes, 'url'=>$url);
                }
            }
        }

        // Якщо окремої сторінки книги немає — шукаємо сторінку автора і беремо саме розділ цієї книги
        if ($author !== '') {
            $search = self::get_json('https://uk.wikiquote.org/w/api.php?' . http_build_query(array(
                'action'=>'query','list'=>'search','format'=>'json','srlimit'=>5,'srsearch'=>$author,
            )));
            $author_page = '';
            foreach ((array)($search['query']['search'] ?? array()) as $h) {
                if (UABE_Core::authors_match(UABE_Core::normalize($h['title']), UABE_Core::normalize($author))) {
                    $author_page = $h['title'];
                    break;
                }
            }
            if ($author_page !== '') {
                $d = self::get_json('https://uk.wikiquote.org/w/api.php?' . http_build_query(array(
                    'action'=>'query','prop'=>'extracts|info','titles'=>$author_page,'explaintext'=>1,'exsectionformat'=>'wiki','inprop'=>'url','format'=>'json','redirects'=>1,
                )));
                $p = $d ? current((array)($d['query']['pages'] ?? array())) : null;
                if ($p && !empty($p['extract'])) {
                    $parts = preg_split('/^(={2,4})\s*(.+?)\s*\1\s*$/mu', (string)$p['extract'], -1, PREG_SPLIT_DELIM_CAPTURE);
                    for ($i = 1; $i + 2 < count($parts); $i += 3) {
                        $heading = trim($parts[$i + 1] ?? '');
                        if (self::title_matches($heading, $title)) {
                            $url = esc_url_raw($p['fullurl'] ?? '');
                            $quotes = self::extract_quotes_from_lines(preg_split('/\r\n|\r|\n/u', (string)($parts[$i + 2] ?? '')), $url, 'Вікіцитати');
                            if ($quotes) {
                                return array('source'=>'Українські Вікіцитати', 'lang'=>'uk', 'title'=>$p['title'] ?? $author_page, 'quotes'=>$quotes, 'url'=>$url);
                            }
                        }
                    }
                }
            }
        }
        return null;
    }

    /** English Wikiquote fallback (передається AI для перекладу/пошуку канонічних фраз українською). */
    public static function wikiquote_en($title, $author = '') {
        $q = '"' . $title . '"' . ($author !== '' ? ' ' . $author : '');
        $search = self::get_json('https://en.wikiquote.org/w/api.php?' . http_build_query(array(
            'action'=>'query','list'=>'search','format'=>'json','srlimit'=>5,'srsearch'=>$q,
        )));
        $page = '';
        foreach ((array)($search['query']['search'] ?? array()) as $h) {
            if (self::title_matches($h['title'], $title)) { $page = $h['title']; break; }
        }
        if ($page === '') { return null; }
        $d = self::get_json('https://en.wikiquote.org/w/api.php?' . http_build_query(array(
            'action'=>'query','prop'=>'extracts|info','titles'=>$page,'explaintext'=>1,'inprop'=>'url','format'=>'json','redirects'=>1,
        )));
        $p = $d ? current((array)($d['query']['pages'] ?? array())) : null;
        if (!$p || empty($p['extract'])) { return null; }
        $url = esc_url_raw($p['fullurl'] ?? '');
        $quotes = self::extract_quotes_from_lines(preg_split('/\r\n|\r|\n/u', (string)$p['extract']), $url, 'Wikiquote EN', 10);
        if (!$quotes) { return null; }
        return array('source'=>'English Wikiquote', 'lang'=>'en', 'title'=>$p['title'] ?? $page, 'quotes'=>$quotes, 'url'=>$url);
    }

    private static function extract_quotes_from_lines($lines, $source_url, $ctx_label, $limit = 15) {
        $quotes = array();
        foreach ((array)$lines as $i => $line) {
            $line = trim((string)$line);
            if ($line === '' || preg_match('/^=+/', $line)) { continue; }
            $line = trim((string)preg_replace('/^[*#:;•\-]+\s*/u', '', $line));
            if ($line === '') { continue; }
            $text = '';
            if (preg_match('/[«“"]([^»”"]{18,380})[»”"]/u', $line, $m)) { $text = $m[1]; }
            elseif (mb_strlen($line) >= 20 && mb_strlen($line) <= 360 && !preg_match('/^(див\.|джерела|посилання|примітки|категорія|see also|references|external links|sources)/iu', $line)) { $text = $line; }
            if ($text === '') { continue; }
            $ctx = '';
            if (!empty($lines[$i + 1]) && preg_match('/^\s*[—–-]\s*(.{3,160})$/u', trim((string)$lines[$i + 1]), $cm)) { $ctx = $cm[1]; }
            $quotes[] = array(
                'text'       => sanitize_text_field($text),
                'meaning'    => '',
                'context'    => sanitize_text_field(trim($ctx_label . ($ctx ? ': ' . $ctx : ''))),
                'source_url' => $source_url,
            );
            if (count($quotes) >= $limit) { break; }
        }
        return $quotes;
    }

    public static function google_books($title, $author) {
        $out = array();
        $queries = array('intitle:' . $title . ($author !== '' ? ' inauthor:' . $author : ''));
        if ($author !== '') { $queries[] = $title . ' ' . $author; }
        foreach ($queries as $q) {
            $d = self::get_json('https://www.googleapis.com/books/v1/volumes?' . http_build_query(array('q'=>$q, 'maxResults'=>8, 'printType'=>'books')));
            foreach ((array)($d['items'] ?? array()) as $item) {
                $v = $item['volumeInfo'] ?? array();
                if (!self::title_matches($v['title'] ?? '', $title)) { continue; }
                $img = $v['imageLinks']['thumbnail'] ?? ($v['imageLinks']['smallThumbnail'] ?? '');
                $out[] = array(
                    'source'=>'Google Books','title'=>$v['title'] ?? '','authors'=>(array)($v['authors'] ?? array()),
                    'description'=>sanitize_textarea_field(wp_strip_all_tags($v['description'] ?? '')),
                    'publishedDate'=>$v['publishedDate'] ?? '','publisher'=>$v['publisher'] ?? '','pages'=>$v['pageCount'] ?? '',
                    'categories'=>(array)($v['categories'] ?? array()),
                    'image'=>$img ? esc_url_raw(str_replace('http://', 'https://', $img)) : '','url'=>esc_url_raw($v['infoLink'] ?? ''),
                );
                if (count($out) >= 3) { break 2; }
            }
            if ($out) { break; }
        }
        return $out;
    }

    public static function open_library($title, $author) {
        $out = array();
        $d = self::get_json('https://openlibrary.org/search.json?' . http_build_query(array_filter(array('title'=>$title, 'author'=>$author, 'limit'=>5))));
        foreach ((array)($d['docs'] ?? array()) as $item) {
            if (!self::title_matches($item['title'] ?? '', $title)) { continue; }
            $out[] = array(
                'source'=>'Open Library','title'=>$item['title'] ?? '','authors'=>(array)($item['author_name'] ?? array()),
                'first_publish_year'=>$item['first_publish_year'] ?? '',
                'subjects'=>array_slice((array)($item['subject'] ?? array()), 0, 6),
                'image'=>!empty($item['cover_i']) ? 'https://covers.openlibrary.org/b/id/' . absint($item['cover_i']) . '-L.jpg' : '',
                'url'=>!empty($item['key']) ? 'https://openlibrary.org' . $item['key'] : '',
            );
            if (count($out) >= 2) { break; }
        }
        return $out;
    }
}
