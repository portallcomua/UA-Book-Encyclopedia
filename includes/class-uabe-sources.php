<?php
if (!defined('ABSPATH')) { exit; }

/** Безкоштовні відкриті джерела без ключів. */
final class UABE_Sources {

    const UA = 'UA-Book-Encyclopedia/1.3 (+https://bookmarket.pp.ua/)';

    /** Зібрати все, що вдасться знайти про книгу. */
    public static function research($title, $author) {
        $out = array();
        $wiki = self::wikipedia($title, $author);
        if ($wiki) { $out[] = $wiki; }
        $quotes = self::wikiquote($title);
        if ($quotes) { $out[] = $quotes; }
        foreach (self::google_books($title, $author) as $g) { $out[] = $g; }
        foreach (self::open_library($title, $author) as $o) { $out[] = $o; }
        return $out;
    }

    private static function get_json($url) {
        $res = wp_remote_get($url, array('timeout'=>20, 'headers'=>array('User-Agent'=>self::UA, 'Accept'=>'application/json')));
        if (is_wp_error($res) || 200 !== (int)wp_remote_retrieve_response_code($res)) { return null; }
        $d = json_decode(wp_remote_retrieve_body($res), true);
        return is_array($d) ? $d : null;
    }

    /** Чи стосується знайдена назва нашої книги. */
    public static function title_matches($found, $wanted) {
        $f = UABE_Core::normalize(preg_replace('/\s*\([^)]*\)\s*/u', ' ', (string)$found));
        $w = UABE_Core::normalize($wanted);
        if ($f === '' || $w === '') { return false; }
        return $f === $w || ($w !== '' && strpos($f, $w) === 0) || (mb_strlen($w) >= 6 && strpos($f, $w) !== false);
    }

    /** Українська Вікіпедія: вступ + розділи «Сюжет», «Персонажі», «Історія створення» тощо. */
    public static function wikipedia($title, $author) {
        $search = self::get_json('https://uk.wikipedia.org/w/api.php?' . http_build_query(array(
            'action'=>'query','list'=>'search','format'=>'json','srlimit'=>8,
            'srsearch'=> '"' . $title . '" ' . ($author !== '' ? $author : 'книга'),
        )));
        $page = '';
        $hits = (array)($search['query']['search'] ?? array());
        // Пріоритет: «Назва (роман/повість/книга…)», далі точна назва
        foreach ($hits as $h) {
            if (preg_match('/\((роман|повість|книга|збірка|п.єса|поема|твір|цикл)/iu', $h['title']) && self::title_matches($h['title'], $title)) { $page = $h['title']; break; }
        }
        if ($page === '') {
            foreach ($hits as $h) { if (self::title_matches($h['title'], $title)) { $page = $h['title']; break; } }
        }
        if ($page === '') { return null; }

        $d = self::get_json('https://uk.wikipedia.org/w/api.php?' . http_build_query(array(
            'action'=>'query','prop'=>'extracts|info|pageimages','titles'=>$page,'explaintext'=>1,'exsectionformat'=>'wiki',
            'inprop'=>'url','piprop'=>'original','format'=>'json','redirects'=>1,
        )));
        $p = $d ? current((array)($d['query']['pages'] ?? array())) : null;
        if (!$p || empty($p['extract'])) { return null; }
        $text = (string)$p['extract'];

        // Розбити на вступ і розділи
        $parts = preg_split('/^(={2,4})\s*(.+?)\s*\1\s*$/mu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $intro = trim($parts[0] ?? '');
        $sections = array();
        for ($i = 1; $i + 2 < count($parts); $i += 3) {
            $heading = UABE_Core::normalize($parts[$i + 1] ?? '');
            $body = trim($parts[$i + 2] ?? '');
            if ($body === '' || mb_strlen($body) < 120) { continue; }
            $field = '';
            if (preg_match('/історія створення|передумов|історія написання|написання|публікац|історія видання|створення|контекст/u', $heading)) { $field = 'background'; }
            elseif (preg_match('/сюжет|зміст|переказ|фабула/u', $heading)) { $field = 'plot'; }
            elseif (preg_match('/персонаж|дійові особи|головні герої|герої|образи/u', $heading)) { $field = 'characters'; }
            elseif (preg_match('/основні події|ключові події|хронолог|розвиток подій/u', $heading)) { $field = 'events'; }
            elseif (preg_match('/фінал|кінцівк|розв.язк|епілог/u', $heading)) { $field = 'ending'; }
            if ($field !== '' && empty($sections[$field])) { $sections[$field] = sanitize_textarea_field($body); }
        }
        $image = $p['original']['source'] ?? '';
        return array(
            'source'   => 'Українська Вікіпедія',
            'title'    => $p['title'] ?? $page,
            'extract'  => sanitize_textarea_field($intro),
            'sections' => $sections,
            'image'    => $image ? esc_url_raw($image) : '',
            'url'      => esc_url_raw($p['fullurl'] ?? ''),
        );
    }

    /** Українські Вікіцитати: лише сторінка самого твору. */
    public static function wikiquote($title) {
        $search = self::get_json('https://uk.wikiquote.org/w/api.php?' . http_build_query(array(
            'action'=>'query','list'=>'search','format'=>'json','srlimit'=>5,'srsearch'=>'"' . $title . '"',
        )));
        $page = '';
        foreach ((array)($search['query']['search'] ?? array()) as $h) {
            if (self::title_matches($h['title'], $title)) { $page = $h['title']; break; }
        }
        if ($page === '') { return null; }
        $d = self::get_json('https://uk.wikiquote.org/w/api.php?' . http_build_query(array(
            'action'=>'query','prop'=>'extracts|info','titles'=>$page,'explaintext'=>1,'inprop'=>'url','format'=>'json',
        )));
        $p = $d ? current((array)($d['query']['pages'] ?? array())) : null;
        if (!$p || empty($p['extract'])) { return null; }
        $lines = preg_split('/\r\n|\r|\n/u', (string)$p['extract']);
        $quotes = array();
        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^=+/', $line)) { continue; }
            $text = '';
            if (preg_match('/[«“"]([^»”"]{20,400})[»”"]/u', $line, $m)) { $text = $m[1]; }
            elseif (mb_strlen($line) >= 30 && mb_strlen($line) <= 400 && !preg_match('/^(див\.|джерела|посилання|примітки)/iu', $line)) { $text = $line; }
            if ($text === '') { continue; }
            $ctx = '';
            if (!empty($lines[$i + 1]) && preg_match('/^\s*[—–-]\s*(.{3,160})$/u', trim($lines[$i + 1]), $cm)) { $ctx = $cm[1]; }
            $quotes[] = array('text'=>sanitize_text_field($text), 'meaning'=>'', 'context'=>sanitize_text_field(trim('Вікіцитати' . ($ctx ? ': ' . $ctx : ''))));
            if (count($quotes) >= 15) { break; }
        }
        if (!$quotes) { return null; }
        $source_url = esc_url_raw($p['fullurl'] ?? '');
        foreach ($quotes as &$quote) { $quote['source_url'] = $source_url; }
        unset($quote);
        return array('source'=>'Українські Вікіцитати', 'title'=>$p['title'] ?? $page, 'quotes'=>$quotes, 'url'=>$source_url);
    }

    public static function google_books($title, $author) {
        $out = array();
        $q = 'intitle:' . $title . ($author !== '' ? ' inauthor:' . $author : '');
        $d = self::get_json('https://www.googleapis.com/books/v1/volumes?' . http_build_query(array('q'=>$q, 'maxResults'=>8, 'printType'=>'books')));
        foreach ((array)($d['items'] ?? array()) as $item) {
            $v = $item['volumeInfo'] ?? array();
            if (!self::title_matches($v['title'] ?? '', $title)) { continue; }
            $img = $v['imageLinks']['thumbnail'] ?? ($v['imageLinks']['smallThumbnail'] ?? '');
            $out[] = array(
                'source'=>'Google Books','title'=>$v['title'] ?? '','authors'=>(array)($v['authors'] ?? array()),
                'description'=>sanitize_textarea_field(wp_strip_all_tags($v['description'] ?? '')),
                'publishedDate'=>$v['publishedDate'] ?? '','publisher'=>$v['publisher'] ?? '','pages'=>$v['pageCount'] ?? '',
                'image'=>$img ? esc_url_raw(str_replace('http://', 'https://', $img)) : '','url'=>esc_url_raw($v['infoLink'] ?? ''),
            );
            if (count($out) >= 3) { break; }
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
                'image'=>!empty($item['cover_i']) ? 'https://covers.openlibrary.org/b/id/' . absint($item['cover_i']) . '-L.jpg' : '',
                'url'=>!empty($item['key']) ? 'https://openlibrary.org' . $item['key'] : '',
            );
            if (count($out) >= 2) { break; }
        }
        return $out;
    }
}
