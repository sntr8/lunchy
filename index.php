<?php
date_default_timezone_set('Europe/Helsinki');
define('CACHE', sys_get_temp_dir() . '/lunchy');
define('TTL', 7200);
define('STALE_MAX', 4 * 24 * 3600); // don't serve a failed-refetch fallback older than this

$today_dow = (int)date('N');
$offset    = ($today_dow < 5 && isset($_GET['d'])) ? 1 : 0; // only allow +1 on Mon–Thu
$target_ts = mktime(0, 0, 0, (int)date('n'), (int)date('j') + $offset, (int)date('Y'));
$dow       = (int)date('N', $target_ts);
$day_s     = ['','ma','ti','ke','to','pe','la','su'][$dow];
$day_l     = ['','maanantai','tiistai','keskiviikko','torstai','perjantai','lauantai','sunnuntai'][$dow];
$weekday   = ['','Maanantai','Tiistai','Keskiviikko','Torstai','Perjantai','Lauantai','Sunnuntai'][$dow];
$date_str  = date('j.n.Y', $target_ts);
$is_wd     = $dow >= 1 && $dow <= 5;
$refresh   = isset($_GET['r']);
$show_nav  = $today_dow >= 1 && $today_dow <= 4; // Mon–Thu only

if (isset($_GET['city']) && in_array($_GET['city'], ['turku', 'helsinki'], true)) {
    setcookie('lunchy_city', $_GET['city'], time() + 365 * 24 * 3600, '/');
    header('Location: ' . ($offset ? '?d=1' : '?'));
    exit;
}
$city = $_COOKIE['lunchy_city'] ?? 'turku';
header('Cache-Control: no-store');

// Fetch all sources in parallel, going through the cache. Returns per URL:
//   html  page body, or null when there is nothing usable
//   time  when that copy was actually fetched
//   stale true when the refetch failed and an old copy is standing in
function fetch_all(array $sources, bool $force = false): array {
    @mkdir(CACHE, 0755, true);
    $out = []; $handles = [];
    $mh = curl_multi_init();
    foreach ($sources as $src) {
        $url = $src['fetch'];
        $f = CACHE . '/' . md5($url);
        if (!$force && is_file($f) && (time() - filemtime($f)) < TTL) {
            $out[$url] = ['html' => file_get_contents($f) ?: null, 'time' => filemtime($f), 'stale' => false];
            continue;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Linux) AppleWebKit/537.36 Chrome/125.0 Safari/537.36',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => $src['ssl_verify'] ?? true,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$url] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running && curl_multi_select($mh, 1.0) === -1) usleep(10000);
    } while ($running && $status === CURLM_OK);

    foreach ($handles as $url => $ch) {
        $f    = CACHE . '/' . md5($url);
        $html = curl_multi_getcontent($ch);
        $ok   = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && curl_errno($ch) === 0;
        curl_multi_remove_handle($mh, $ch);
        if ($ok && $html && strlen($html) > 500) {
            @file_put_contents($f, $html, LOCK_EX);
            $out[$url] = ['html' => $html, 'time' => time(), 'stale' => false];
        } elseif (is_file($f) && (time() - filemtime($f)) < STALE_MAX) {
            $out[$url] = ['html' => file_get_contents($f) ?: null, 'time' => filemtime($f), 'stale' => true];
        } else {
            $out[$url] = ['html' => null, 'time' => null, 'stale' => false];
        }
    }
    curl_multi_close($mh);
    return $out;
}

// Squarespace menu-block parser (Blanko, Nera)
function parse_menu_block(string $html, string $day): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp  = new DOMXPath($dom);
    $els = $xp->query('//*[contains(@class,"menu-item")]');
    $out = []; $active = false;
    foreach ($els as $el) {
        $tn = $xp->query('.//*[contains(@class,"menu-item-title")]', $el);
        $dn = $xp->query('.//*[contains(@class,"menu-item-description")]', $el);
        if (!$tn->length) continue;
        $t = trim(preg_replace('/\s+/', ' ', $tn->item(0)->textContent));
        if (mb_strlen($t) <= 2 && preg_match('/^[a-zA-Z]+$/', $t)) {
            $active = mb_strtolower($t) === $day;
            continue;
        }
        if ($active) {
            $d = $dn->length ? trim(preg_replace('/\s+/', ' ', $dn->item(0)->textContent)) : '';
            $out[] = ['title' => $t, 'desc' => $d];
        }
    }
    return $out;
}

// Tinta parser (sqs-html-content paragraph blocks)
function parse_tinta(string $html, string $day): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($dom);
    $blocks = $xp->query('//*[contains(@class,"sqs-html-content")]');
    foreach ($blocks as $blk) {
        $bt = $blk->textContent;
        if (!preg_match('/viikko|\bma\b|\bti\b|\bke\b|\bto\b|\bpe\b/iu', $bt) || strlen($bt) < 80) continue;
        $paras = $xp->query('.//p', $blk);
        $out = []; $active = false; $cur = null;
        foreach ($paras as $p) {
            $t = html_entity_decode($p->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $t = preg_replace('/\xc2\xa0|\x{00A0}/u', '', $t);
            $t = trim(preg_replace('/\s+/', ' ', $t));
            if (!$t) continue;
            if (mb_strlen($t) === 2 && preg_match('/^(ma|ti|ke|to|pe|la|su)$/iu', $t)) {
                if ($active && $cur) { $out[] = ['title' => $cur, 'desc' => '']; $cur = null; }
                $active = mb_strtolower($t) === $day;
                continue;
            }
            if (!$active) continue;
            $has_price = preg_match('/\d{2},\d{2}/', $t) || preg_match('/\d+\s*[€e]/u', $t);
            if ($has_price) {
                if ($cur) $out[] = ['title' => $cur, 'desc' => ''];
                $cur = $t;
            } elseif ($cur && strlen($t) > 2) {
                $out[] = ['title' => $cur, 'desc' => $t];
                $cur = null;
            }
        }
        if ($cur) $out[] = ['title' => $cur, 'desc' => ''];
        return $out;
    }
    return [];
}

// Strip scripts/styles and return cleaned HTML, cached per page
function strip_page(string $html): string {
    return preg_replace('/<(script|style)[^>]*>.*?<\/\1>/is', '', $html) ?? $html;
}

// Generic day-section parser for sites using {prefix}-{day} element IDs (Fontana, Tårget)
function parse_day_id(string $html, string $prefix, string $day_s, string $day_l): array {
    $clean = strip_page($html);
    $pos = strpos($clean, 'id="' . $prefix . '-' . $day_s . '"');
    if ($pos === false) return [];
    $chunk = substr($clean, strpos($clean, '>', $pos) + 1, 6000);
    $next = strpos($chunk, '"' . $prefix . '-');
    if ($next !== false) $chunk = substr($chunk, 0, $next);
    $lines = html_to_lines($chunk);
    $has_d = false;
    $dl = lines_for_day($lines, $day_l, $has_d);
    return lines_to_items($has_d ? $dl : $lines);
}

// Tårget: a buffet, so every line under the day is a dish of its own, with no prices
function parse_target(string $html, string $day_s, string $day_l): array {
    $clean = strip_page($html);
    $pos = strpos($clean, 'id="matbar-' . $day_s . '"');
    if ($pos === false) return [];
    $chunk = substr($clean, strpos($clean, '>', $pos) + 1, 6000);
    $next = strpos($chunk, '"matbar-');
    if ($next !== false) $chunk = substr($chunk, 0, $next);
    $has_d = false;
    $items = [];
    foreach (lines_for_day(html_to_lines($chunk), $day_l, $has_d) as $l) {
        if (preg_match('/^etkö löytänyt/iu', $l) || is_allergen_key($l)) break;
        if (mb_strlen($l) < 4 || str_ends_with($l, ':') || preg_match('/salaattipöytä|^talon jälkiruoka/iu', $l)) continue;
        $items[] = ['title' => $l, 'desc' => ''];
    }
    return $items;
}

// di Trevi: combines trevi-viikon weekly items with today's ditrevi-{day} section
function parse_ditrevi(string $html, string $day_s, string $day_l): array {
    $clean = strip_page($html);
    $pos = strpos($clean, 'id="trevi-viikon"');
    if ($pos === false) return [];
    $chunk = substr($clean, strpos($clean, '>', $pos) + 1, 15000);
    $lines = html_to_lines($chunk);
    $has_d = false;
    $dl = lines_for_day($lines, $day_l, $has_d);
    return lines_to_items($has_d ? $dl : $lines);
}

// Agnes: weekly menu from the text-editor widget, stops before set-menu section
function parse_agnes(string $html): array {
    $clean = strip_page($html);
    // Scope to the agnes-viikon columns before looking for a priced widget. The
    // page-wide scan used to fall through to the footer on any week without a
    // normal dish list, and the footer's phone rate ("0,34 €/min") reads as a
    // price, so the card filled up with the copyright line and contact details.
    $start = strpos($clean, 'agnes-viikon');
    if ($start === false) return [];
    $start = strpos($clean, '>', $start); // the match is inside the column's class attribute
    if ($start === false) return [];
    $start++;
    $end   = strpos($clean, 'elementor-location-footer', $start);
    $scope = $end !== false ? substr($clean, $start, $end - $start) : substr($clean, $start, 12000);
    $pos = 0;
    while (($wpos = strpos($scope, 'data-widget_type="text-editor.default"', $pos)) !== false) {
        // Skip past the closing > of the opening div tag
        $tag_end = strpos($scope, '>', $wpos);
        if ($tag_end === false) break;
        $chunk = substr($scope, $tag_end + 1, 4000);
        if (preg_match('/\d+\s*€/', $chunk)) {
            $stop = strpos($chunk, 'LOUNASMENU');
            if ($stop !== false) $chunk = substr($chunk, 0, $stop);
            return agnes_items(html_to_lines($chunk));
        }
        $pos = $wpos + 1;
    }
    // No priced dish list this week (holiday menu, a link to a separate page).
    // Render whatever the section does say rather than dropping the card.
    return agnes_items(html_to_lines($scope));
}

// The dish list is followed by a set menu: "Lounasmenu 35", then its courses
// separated by "· · ·" lines. Keep that as one dish with a plain line per course.
function agnes_items(array $lines): array {
    foreach ($lines as $i => $l) {
        if (!preg_match('/^lounasmenu\s+\d+/iu', $l)) continue;
        $courses = [[]];
        foreach (array_slice($lines, $i + 1) as $c) {
            if (is_allergen_key($c)) break;
            if (preg_match('/^[·•\s]+$/u', $c)) $courses[] = [];
            else $courses[count($courses) - 1][] = $c;
        }
        $items = lines_to_items(array_slice($lines, 0, $i));
        $items[] = ['title' => $l, 'desc' => ''];
        foreach (array_filter($courses) as $c) $items[] = ['title' => '', 'desc' => implode(' – ', $c)];
        return $items;
    }
    return lines_to_items($lines);
}

// "L = Laktoositon, VL = ..." closes the menu on most of these sites
function is_allergen_key(string $line): bool {
    return (bool)preg_match('/^(M|L|VL|G|V|VE)\s*=\s*\pL/iu', $line);
}

// Nobi: nobi-viikon section — weekly items (pre-day) + today's day-specific item
function parse_nobi(string $html, string $day_l): array {
    $clean = strip_page($html);
    $pos = strpos($clean, 'id="nobi-viikon"');
    if ($pos === false) return [];
    $chunk = substr($clean, strpos($clean, '>', $pos) + 1, 8000);
    $lines = html_to_lines($chunk);
    $has_d = false;
    $dl = lines_for_day($lines, $day_l, $has_d);
    return lines_to_items($has_d ? $dl : $lines);
}

function html_to_lines(string $html): array {
    $t = preg_replace('/<(h[1-6]|p|li|br|\/p|\/h[1-6])[^>]*>/i', "\n", $html);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace('/\xc2\xa0|\x{00A0}/u', ' ', $t);
    $t = preg_replace('/[^\S\n]+/', ' ', $t);
    return array_values(array_filter(array_map('trim', explode("\n", $t))));
}

function lines_for_day(array $lines, string $day_l, bool &$has_days): array {
    $all = ['maanantai','tiistai','keskiviikko','torstai','perjantai','lauantai'];
    $has_days = false;
    foreach ($lines as $l) {
        $ll = mb_strtolower($l);
        foreach ($all as $d)
            if ($ll === $d || str_starts_with($ll, $d . ' ') || str_starts_with($ll, $d . '.')) { $has_days = true; break 2; }
    }
    if (!$has_days) return $lines;

    $pre = []; $out = []; $active = false; $seen_day = false;
    foreach ($lines as $l) {
        $ll = mb_strtolower($l);
        $matched = null; $rest = '';
        foreach ($all as $d) {
            if ($ll === $d)                       { $matched = $d; $rest = '';                              break; }
            if (str_starts_with($ll, $d . ' '))  { $matched = $d; $rest = trim(substr($l, mb_strlen($d))); break; }
            if (str_starts_with($ll, $d . '.'))  { $matched = $d; $rest = trim(substr($l, mb_strlen($d))); break; }
        }
        if ($matched !== null) {
            $seen_day = true;
            $active   = ($matched === mb_strtolower($day_l));
            if ($active && $rest) $out[] = $rest;
            continue;
        }
        if (!$seen_day) $pre[] = $l;
        elseif ($active) $out[] = $l;
    }
    return array_merge($pre, $out);
}

function lines_to_items(array $lines): array {
    $skip = '/^(viikko|viikon (lounas|alkuruoka|p)|tarjolla|lounas ?pöytä|take away|menu du jour|päivän lounas|koko viikon lista|lounasmenu|business lunch|etkö löytänyt|tutustu|turun lounaat|\*{3}|[LGVM]+ *= |lounaspöytään|talon (leip|jälki)|\bklo \d|\d+ ruokalajia|www\.|lounas tarjolla|lounaalla|lounas tarjoillaan|lounas sisältää|huom|nobi business|mystery of|à la carte|a la carte|lounasaikaan)/iu';
    $out = []; $cur = null;
    foreach ($lines as $l) {
        if (is_allergen_key($l)) break; // only page furniture follows it
        if (strlen($l) < 3 || mb_stripos($l, 'salaattipöytä') !== false || preg_match($skip, $l)) continue;
        // \d{2},\d{2} = Finnish price (14,90); \d+\s*€ = with euro sign; \s\d{1,3}$ = bare number at end
        $has_price = preg_match('/\d{2},\d{2}/', $l) || preg_match('/\d+\s*€/u', $l) || preg_match('/\s\d{1,3}$/', $l);
        if ($has_price) {
            if ($cur !== null) $out[] = ['title' => $cur, 'desc' => ''];
            $cur = $l;
        } elseif ($cur !== null && strlen($l) > 3) {
            if (str_starts_with($l, '(') && str_ends_with(rtrim($l), ')')) {
                $cur .= ' ' . $l; // parenthetical allergy note: merge into title
            } else {
                $out[] = ['title' => $cur, 'desc' => $l];
                $cur = null;
            }
        } elseif (strlen($l) > 3 && str_ends_with($l, ':')) {
            if ($cur !== null) $out[] = ['title' => $cur, 'desc' => ''];
            $cur = $l;
        } else {
            if ($cur !== null) $out[] = ['title' => $cur, 'desc' => ''];
            $cur = $l;
        }
    }
    if ($cur !== null) $out[] = ['title' => $cur, 'desc' => ''];
    return $out;
}

// Roots Kitchen parser — one lunch-row div per day, headed "To 31.12.". Match on that
// date: the page also marks today with id="tanaan", but it is served from a cache,
// so the marker can sit on yesterday, and it can never point at tomorrow.
function parse_roots(string $html, int $ts): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($dom);
    $row = null;
    foreach ($xp->query('//div[contains(concat(" ", normalize-space(@class), " "), " lunch-row ")]') as $r) {
        $head = $xp->query('.//*[contains(@class,"lunch-row__day")]', $r);
        if ($head->length && preg_match('/(\d{1,2})\.\s*(\d{1,2})\./', $head->item(0)->textContent, $m)
            && (int)$m[1] === (int)date('j', $ts) && (int)$m[2] === (int)date('n', $ts)) { $row = $r; break; }
    }
    if (!$row) return [];

    // Extract per-category prices from h4 headers — !isset() stops at first match per category
    $cat_prices = [];
    foreach ($xp->query('//h4') as $h4) {
        $t = $h4->textContent;
        if (!isset($cat_prices['lämmin'])   && preg_match('/\blämmin ruoka\s+(\d+[,.]\d+|\d+)\s*€/iu', $t, $m)) $cat_prices['lämmin'] = $m[1] . ' €';
        if (!isset($cat_prices['salaatti']) && preg_match('/\bsalaatti\s+(\d+[,.]\d+|\d+)\s*€/iu', $t, $m))     $cat_prices['salaatti'] = $m[1] . ' €';
        if (!isset($cat_prices['keitto'])   && preg_match('/\bkeitto\s+(\d+[,.]\d+|\d+)\s*€/iu', $t, $m))       $cat_prices['keitto'] = $m[1] . ' €';
        if (!isset($cat_prices['burger'])   && preg_match('/\bburger\s+(\d+[,.]\d+|\d+)\s*€/iu', $t, $m))        $cat_prices['burger'] = $m[1] . ' €';
    }

    $items = [];
    // Dish categories, matched as a substring of the label before the colon so
    // the page's own variants work: it writes "Salaatti" some days and
    // "Caesarsalaatti" others, "Viikon keitto" for the soup, "Burger" on
    // Fridays. Value = price key from the h4 headers, null = no listed price.
    // Keys are tried in order, so put the more specific word first.
    $cat_defs = [
        'lisäke'     => null,
        'lämmin'     => 'lämmin',
        'kasvis'     => null,
        'kylmä'      => null,
        'salaatti'   => 'salaatti',
        'keitto'     => 'keitto',
        'burger'     => 'burger',
        'jälkiruoka' => null,
    ];
    $pairs = [];
    // Some days are plain <p> lines, others dir="auto" divs, so take both.
    // Leaf nodes only. The page wraps each day's dishes in a chain
    // of nested dir="auto" divs (pasted from a social post), so matching every
    // dir="auto" node also matched ~7 wrappers per day, each of whose
    // textContent is the whole day's menu concatenated. That rendered the full
    // menu over and over above the real per-dish rows.
    foreach ($xp->query('.//*[self::p or @dir="auto"][not(.//*[self::p or @dir="auto"])]', $row) as $el) {
        $t = trim(preg_replace('/\s+/', ' ', $el->textContent));
        if (!$t) continue;
        $colon = strpos($t, ':');
        $cat = '';
        if ($colon !== false) {
            $before = trim(substr($t, 0, $colon));
            $after  = trim(substr($t, $colon + 1));
            // A category label is short; a dish sentence that happens to hold a colon is not
            if ($after !== '' && mb_strlen($before) <= 30)
                foreach ($cat_defs as $w => $_)
                    if (mb_stripos($before, $w) !== false) { $cat = $w; break; }
        }
        if ($cat !== '') $pairs[] = ['cat' => $cat, 'label' => $before, 'dish' => $after];
        else             $pairs[] = ['cat' => '', 'label' => '', 'dish' => $t];
    }
    // Pass 1: assemble titles and descs without prices so continuation checks work
    foreach ($pairs as $p) {
        $last = count($items) - 1;
        if ($p['cat'] === '' && preg_match('/^[-–—•*·]\s*\S/u', $p['dish'])) {
            // A bulleted line (set menus, e.g. the joululounas course list) is a
            // plain line under the heading above it, not a dish title of its own
            $items[] = ['title' => '', 'desc' => $p['dish']];
        } elseif ($p['cat'] === '' && preg_match('/^olemme auki/iu', $p['dish'])) {
            $items[] = ['title' => '', 'desc' => $p['dish']]; // exceptional opening hours
        } elseif ($p['cat'] === 'lisäke' && $last >= 0) {
            // Append side to previous item's desc
            $items[$last]['desc'] .= ($items[$last]['desc'] ? ', ' : '') . $p['dish'];
        } elseif ($p['cat'] === '' && $last >= 0 && str_ends_with(rtrim($items[$last]['desc']), ',')) {
            // Continuation of split dish text
            $items[$last]['desc'] .= ' ' . $p['dish'];
        } elseif ($p['cat'] !== '') {
            // Category item: the page's own label plus price as title, dish as desc
            $price = isset($cat_defs[$p['cat']]) ? ($cat_prices[$cat_defs[$p['cat']]] ?? '') : '';
            $label = mb_strtoupper(mb_substr($p['label'], 0, 1, 'UTF-8')) . mb_substr($p['label'], 1, null, 'UTF-8');
            $items[] = ['title' => $label . ($price ? ' ' . $price : ''), 'desc' => $p['dish']];
        } else {
            $items[] = ['title' => $p['dish'], 'desc' => ''];
        }
    }
    return $items;
}

// Brahen Kellari: custom CMS, day sections by id="{day_l}" with .nimi.fi dish divs
function parse_brahenkellari(string $html, string $day_l): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($dom);
    $day_div = $xp->query('//*[@id="' . mb_strtolower($day_l) . '"]');
    if (!$day_div->length) return [];
    $items = [];
    foreach ($xp->query('.//*[contains(@class,"nimi")]', $day_div->item(0)) as $el) {
        $title = html_entity_decode(trim(preg_replace('/\s+/', ' ', $el->textContent)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = trim(preg_replace('/[\xc2\xa0\x{00A0}]/u', ' ', $title));
        $title = trim(preg_replace('/\s+/', ' ', $title));
        if (strlen($title) > 3 && preg_match('/\d+[,.]\d+\s*€/', $title))
            $items[] = ['title' => $title, 'desc' => ''];
    }
    return $items;
}

// Koulu: Elementor text-editor post listing, day headers include date (e.g. "Keskiviikko 24.6.")
function parse_koulu(string $html, string $day_s, string $day_l): array {
    $clean = strip_page($html);
    $all_days = ['maanantai','tiistai','keskiviikko','torstai','perjantai'];
    $pos = 0;
    while (($wpos = strpos($clean, 'data-widget_type="text-editor.default"', $pos)) !== false) {
        $tag_end = strpos($clean, '>', $wpos);
        if ($tag_end === false) break;
        $chunk = substr($clean, $tag_end + 1, 8000);
        if (!preg_match('/maanantai|tiistai|keskiviikko|torstai|perjantai/i', $chunk)) {
            $pos = $wpos + 1; continue;
        }
        $lines = html_to_lines($chunk);
        // Only collect lines belonging to today — skip boilerplate $pre and date rests
        $out = []; $active = false;
        foreach ($lines as $l) {
            $ll = mb_strtolower($l);
            $is_day = false;
            foreach ($all_days as $d) {
                if ($ll === $d || str_starts_with($ll, $d . ' ') || str_starts_with($ll, $d . '.')) {
                    $is_day = true; $active = ($d === mb_strtolower($day_l)); break;
                }
            }
            if ($is_day) continue;
            if ($active) {
                if (preg_match('/^(lounaan voit|voit hakea|meiltä saat|alkuperämaat|pidätämme|tervetuloa|olemme auki|keittiömme|kysy lisää|panimoravintola)/iu', $l)) break;
                $out[] = $l;
            }
        }
        if (!$out) { $pos = $wpos + 1; continue; }
        $skip = '/^(keittolounas|noutopöytä|koko lounas|molemmat|lounasbuffet|lounaalla|klo |arkisin|€|www\.|^\d+\.\d+\.)/iu';
        $items = [];
        foreach ($out as $l) {
            if (strlen($l) < 4 || mb_stripos($l, 'salaattipöytä') !== false || preg_match($skip, $l)) continue;
            $items[] = ['title' => $l, 'desc' => ''];
        }
        return $items;
    }
    return [];
}

// Lounastaja JSON parser — used for Roslund (Teurastamon Portti)
function parse_lounastaja_json(string $json, int $dow): array {
    $data = json_decode($json, true);
    if (!$data || empty($data['success']) || !isset($data['data']['week']['days'])) return [];
    foreach ($data['data']['week']['days'] as $day) {
        if (($day['dayNumber'] ?? 0) !== $dow) continue;
        if (!empty($day['isClosed'])) return [];
        $items = [];
        foreach ($day['lunches'] ?? [] as $lunch) {
            $title = trim($lunch['title']['fi'] ?? '');
            if (!$title) continue;
            $allergens = implode(', ', array_map(fn($a) => $a['abbreviation']['fi'], $lunch['allergens'] ?? []));
            if ($allergens) $title .= ' (' . $allergens . ')';
            $price = $lunch['normalPrice']['price'] ?? '';
            $unit  = $lunch['normalPrice']['unit']['fi'] ?? '€';
            if ($price) $title .= ' ' . $price . ' ' . $unit;
            $desc = trim($lunch['description']['fi'] ?? '');
            $items[] = ['title' => $title, 'desc' => $desc];
        }
        return $items;
    }
    return [];
}

// Lime Leaf parser — WordPress, days grouped in <strong> headings
function parse_lime_leaf(string $html, string $day_l): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($dom);
    $day_lc = mb_strtolower($day_l);
    $paras = [];
    foreach ($xp->query('//div[contains(@class,"entry-content")]//p') as $p) $paras[] = $p;
    $found = null;
    for ($i = 0; $i < count($paras); $i++) {
        $strongs = $xp->query('.//strong', $paras[$i]);
        if (!$strongs->length) continue;
        if (str_contains(mb_strtolower($strongs->item(0)->textContent), $day_lc)) { $found = $i; break; }
    }
    if ($found === null) return [];
    $items = [];
    for ($i = $found + 1; $i < count($paras); $i++) {
        $p = $paras[$i];
        $strongs = $xp->query('.//strong', $p);
        if ($strongs->length && preg_match('/maanantai|tiistai|keskiviikko|torstai|perjantai|lauantai|sunnuntai/iu', $strongs->item(0)->textContent)) break;
        $lines = html_to_lines($dom->saveHTML($p));
        foreach ($lines as $l) {
            if (strlen($l) < 4) continue;
            if (mb_stripos($l, 'salaattipöytä') !== false) continue;
            if (preg_match('/^(jäätelö|kahvi|tee\b)/iu', $l)) continue;
            $items[] = ['title' => $l, 'desc' => ''];
        }
    }
    return $items;
}

// Briossi: GoDaddy site, weekly soup list in a single description block with Ma/Ti/Ke/To/Pe headers
function parse_briossi(string $html, string $day_s): array {
    $clean = strip_page($html);
    $pos = strpos($clean, 'LOUNASKEITOT');
    if ($pos === false) return [];
    $chunk = substr($clean, $pos, 6000);
    $hr = strpos($chunk, '<hr');
    if ($hr !== false) $chunk = substr($chunk, 0, $hr);
    $lines = html_to_lines($chunk);
    $out = []; $active = false;
    foreach ($lines as $l) {
        $ll = mb_strtolower($l);
        if (mb_strlen($ll) === 2 && preg_match('/^(ma|ti|ke|to|pe|la|su)$/u', $ll)) {
            $active = ($ll === $day_s);
            continue;
        }
        if ($active && strlen($l) > 2 && !preg_match('/^(lounassuosituksiin|keitto tarjoillaan)/iu', $l)) {
            $out[] = ['title' => $l, 'desc' => ''];
        }
    }
    return $out;
}

// Pizzeria 450: Elementor accordion on the front page. The page carries three
// "Katso lounasmenu tästä" blocks, the first two abandoned leftovers (one still
// dated 25.3.), so take the last day-bearing one — that is the one being edited.
function parse_p450(string $html, string $day_l): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp    = new DOMXPath($dom);
    $days  = 'maanantai|tiistai|keskiviikko|torstai|perjantai';
    $block = null;
    foreach ($xp->query('//div[contains(@class,"elementor-tab-content")]') as $div)
        if (preg_match_all('/\b(' . $days . ')\b/iu', $div->textContent) >= 4) $block = $div;
    if (!$block) return [];

    $items = []; $active = false;
    foreach ($xp->query('.//p', $block) as $p) {
        $txt = trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $p->textContent)));
        if ($txt === '') continue;
        if (preg_match('/^(' . $days . ')\b/iu', $txt, $m)) {
            $active = mb_strtolower($m[1]) === mb_strtolower($day_l);
            continue;
        }
        if (!$active) continue;
        // Footer below the last day: allergen note, gluten-free surcharge, meat origin
        if (preg_match('/^(\*|pastat|pizzat|gluteenit|naudanlihan)/iu', $txt)) break;
        foreach (p450_dishes($p) as $d) $items[] = $d;
    }
    return $items;
}

// Collect (bold?, text) runs in document order. Bold is <b>, <strong> or an
// inline font-weight — the menu mixes all three, and "font-weight: inherit"
// must not count.
function p450_runs(DOMNode $node, bool $bold, array &$runs): void {
    foreach ($node->childNodes as $c) {
        if ($c->nodeType === XML_TEXT_NODE) { $runs[] = [$bold, $c->textContent]; continue; }
        if ($c->nodeType !== XML_ELEMENT_NODE) continue;
        $n = strtolower($c->nodeName);
        $b = $bold || $n === 'b' || $n === 'strong'
             || (bool)preg_match('/font-weight\s*:\s*(bold|[6-9]00)/i', $c->getAttribute('style'));
        p450_runs($c, $b, $runs);
    }
}

// One <p> can hold two dishes (bold name, description, bold name, description),
// so start a new item whenever a bold run follows description text.
function p450_dishes(DOMNode $p): array {
    $runs = []; p450_runs($p, false, $runs);
    $out = []; $title = ''; $desc = '';
    $flush = function () use (&$out, &$title, &$desc) {
        // The asterisk is the site's footnote marker for "saatavana vegaanisena"
        $t = trim($title, " \t\n\r*"); $d = trim($desc, " \t\n\r,*");
        if ($t !== '' || $d !== '')
            $out[] = $t !== '' ? ['title' => $t, 'desc' => $d] : ['title' => $d, 'desc' => ''];
        $title = $desc = '';
    };
    foreach ($runs as [$b, $t]) {
        $t = preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $t));
        if (trim($t) === '') { // keep one space so words either side don't glue together
            if ($desc !== '') $desc .= ' '; elseif ($title !== '') $title .= ' ';
            continue;
        }
        if ($b) {
            if (trim($desc) !== '') $flush();
            $title .= $t;
        } else {
            $desc .= $t;
        }
    }
    $flush();
    return $out;
}

// Some sites list bare prices ("Paistettua lohta 17", "Risotto 14,90"), others
// write the € themselves. Give every price in a dish title the same "14,90 €" form.
function add_euro(string $title): string {
    // Decimal price anywhere in the title, unless it is a quantity ("0,33 l")
    $title = preg_replace('/(?<![\d,.])(\d{1,2},\d{2})(?!\d)(?!\s*(?:[cdm]?l|k?g|%)(?!\pL))(?:\s*(?:€|e(?!\pL)))?/iu', '$1 €', $title) ?? $title;
    $title = preg_replace('/(\d)€/u', '$1 €', $title) ?? $title;
    // Whole-euro price at the end, or just before a closing "(L, G)" note; not a week number
    return preg_replace('/(?<!viikko|viikolla|viikon|vko)\s(\d{2})(?=(?:\s*\([^)]*\))?\s*$)/iu', ' $1 €', $title) ?? $title;
}

// Drop leftovers no parser should have to know about: allergen keys and separator lines
function clean_items(array $items): array {
    $out = [];
    foreach ($items as $it) {
        if (is_allergen_key($it['title'])) continue;
        if (is_allergen_key($it['desc'])) $it['desc'] = '';
        if (!preg_match('/[\pL\pN]/u', $it['title'])) $it['title'] = '';
        if ($it['title'] === '' && $it['desc'] === '') continue;
        $it['title'] = add_euro($it['title']);
        $out[] = $it;
    }
    return $out;
}

// True when the menu says there is no lunch on the day. Whole lines only, so a
// notice about some other day does not hide a real menu.
function says_closed(array $items, int $week): bool {
    foreach ($items as $it)
        foreach ([$it['title'], $it['desc']] as $t)
            if (preg_match('/^(?:(?:viikolla|viikko|vko) (\d+) )?ei lounasta[.!]?$/iu', trim($t), $m)) {
                if (!isset($m[1]) || (int)$m[1] === $week) return true;
            } elseif (preg_match('/^(?:olemme )?suljettu(?: \pL+)?[.!]?$/iu', trim($t))) return true;
    return false;
}

// First capture of $re in $text as "14,90 €", or ''
function price_of(string $re, string $text): string {
    return preg_match($re, $text, $m) ? $m[1] . ' €' : '';
}

// --- Sources ---
// fetch = URL to download, url = link on the card when it differs,
// parse = html -> items, price = html -> one price for the whole card
$all_sources = [
    'turku' => [
        ['name' => 'Agnes', 'hours' => '11–14', 'fetch' => 'https://www.ravintolaagnes.fi/lounas/',
         'parse' => fn($h) => parse_agnes($h)],
        ['name' => 'Nobi', 'hours' => '11–14', 'fetch' => 'https://www.ravintolanobi.fi/lounas/',
         'parse' => fn($h) => parse_nobi($h, $day_l)],
        ['name' => 'Fontana', 'hours' => '11–14', 'fetch' => 'https://fontana.fi/lunch/',
         'parse' => fn($h) => parse_day_id($h, 'fontana', $day_s, $day_l)],
        ['name' => 'Tårget', 'hours' => '11–15', 'fetch' => 'https://www.matbar.fi/lounas/',
         'parse' => fn($h) => parse_target($h, $day_s, $day_l),
         'price' => fn($h) => price_of('/Lounaspöydän hinta (\d+[,.]\d+|\d+)\s*€/iu', $h)],
        ['name' => 'di Trevi', 'hours' => '11–14', 'fetch' => 'https://ditrevi.fi/lounas/',
         'parse' => fn($h) => parse_ditrevi($h, $day_s, $day_l)],
        ['name' => 'Brahen Kellari', 'hours' => '11–14', 'fetch' => 'https://www.brahenkellari.fi/fi/menu/lounas/lounaslista',
         'ssl_verify' => false,
         'parse' => fn($h) => parse_brahenkellari($h, $day_l)],
        ['name' => 'Blanko', 'hours' => '11–15', 'fetch' => 'https://blanko.net/lounas',
         'parse' => fn($h) => parse_menu_block($h, $day_s)],
        ['name' => 'Nerå', 'hours' => '11–14:30', 'fetch' => 'https://www.nera.fi/lounas',
         'parse' => fn($h) => parse_menu_block($h, $day_s)],
        ['name' => 'Tintå', 'hours' => '11–15', 'fetch' => 'https://www.tinta.fi/lounas',
         'parse' => fn($h) => parse_tinta($h, $day_s)],
        ['name' => 'Roots', 'hours' => '11–14', 'fetch' => 'https://rootskitchen.fi/kasvisruokalounas-turku/',
         'parse' => fn($h) => parse_roots($h, $target_ts)],
        ['name' => 'Pizzeria 450', 'hours' => '11–15', 'fetch' => 'https://pizzeria450.fi/',
         'parse' => fn($h) => parse_p450($h, $day_l),
         'price' => fn($h) => price_of('/Hinta (\d+(?:[,.]\d+)?)\s*€/u', $h)],
        ['name' => 'Koulu', 'hours' => '11–14', 'fetch' => 'https://www.panimoravintolakoulu.fi/lounas/',
         'parse' => fn($h) => parse_koulu($h, $day_s, $day_l),
         'price' => fn($h) => price_of('/KOKO NOUTOPÖYTÄ (\d+[,.]\d+|\d+)\s*€/iu', $h)],
    ],
    'helsinki' => [
        ['name' => 'Roslund', 'hours' => '11–15', 'url' => 'https://roslund.fi/pages/ravintola',
         'fetch' => 'https://lounastaja.app/api/v1/widget/6caa04b4-245e-483a-a36d-55f7b2a2ddd1/ufCi2XUGEyE20Owmd4nt',
         'parse' => fn($h) => parse_lounastaja_json($h, $dow)],
        ['name' => 'Lime Leaf', 'hours' => '11–15', 'fetch' => 'https://limerestaurants.fi/lime-leaf-lounas/',
         'parse' => fn($h) => parse_lime_leaf($h, $day_l),
         'price' => fn($h) => price_of('/Arkisin[^€<]*?(\d+[,.]\d+)\s*€/iu', strip_tags($h))],
        ['name' => 'Briossi', 'hours' => '11–15', 'fetch' => 'https://briossi.com/',
         'parse' => fn($h) => parse_briossi($h, $day_s),
         'price' => fn($h) => ($p = strpos($h, 'LOUNASKEITOT')) !== false
             ? price_of('/(\d+,\d{2})\s*€/u', substr($h, $p, 100)) : ''],
    ],
];

// --- Build cards ---
// Every source gets a card: a missing menu says why instead of vanishing.
$cards = [];
$fetched_ts = null; // oldest up-to-date copy on the page; old stand-ins are flagged on their card
if ($is_wd) {
    $sources = $all_sources[$city === 'helsinki' ? 'helsinki' : 'turku'];
    $pages   = fetch_all($sources, $refresh);
    foreach ($sources as $src) {
        $page = $pages[$src['fetch']];
        $card = ['name' => $src['name'], 'url' => $src['url'] ?? $src['fetch'], 'hours' => $src['hours'],
                 'items' => [], 'price' => '', 'note' => '', 'old' => ''];
        if ($page['html'] === null) {
            $card['note'] = 'Haku epäonnistui';
        } else {
            $items = clean_items($src['parse']($page['html']));
            if (says_closed($items, (int)date('W', $target_ts))) {
                $card['note'] = 'Ei lounasta';
            } elseif (!$items) {
                $card['note'] = $offset ? 'Ei listaa huomiselle' : 'Ei listaa tänään';
            } else {
                $card['items'] = $items;
                $card['price'] = isset($src['price']) ? $src['price']($page['html']) : '';
            }
            if ($page['stale']) $card['old'] = 'Päivitys epäonnistui, lista haettu ' . date('j.n. H:i', $page['time']);
            elseif ($fetched_ts === null || $page['time'] < $fetched_ts) $fetched_ts = $page['time'];
        }
        $cards[] = $card;
    }
}

// Alphabetical, with the cards that have no menu last
usort($cards, fn($a, $b) => [!$a['items'], mb_strtolower($a['name'])] <=> [!$b['items'], mb_strtolower($b['name'])]);
?><!DOCTYPE html>
<html lang="fi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Lunchy</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{background:#fff;color:#111;font-family:ui-monospace,'Cascadia Code','Courier New',monospace;font-size:14px;line-height:1.65;max-width:800px;margin:0 auto;padding:20px 16px 60px}
.page-header{display:flex;align-items:baseline;justify-content:space-between;border-bottom:2px solid #111;padding-bottom:8px;margin-bottom:28px}
h1{font-size:15px;font-weight:bold;text-transform:uppercase;letter-spacing:.08em}
.city-toggle{font-size:12px;white-space:nowrap;padding-left:16px}
.city-toggle a{color:#111;text-decoration:none;border-bottom:1px solid #111}
.city-toggle a:hover{color:#555;border-color:#555}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:24px}
.card{border-left:3px solid #111;padding-left:12px}
.card-name{font-size:12px;font-weight:bold;text-transform:uppercase;letter-spacing:.1em;margin-bottom:8px}
.card-name a{color:#111;text-decoration:none}
.card-name a:hover{text-decoration:underline}
.weekly-tag{font-weight:normal;text-transform:none;letter-spacing:0;color:#888;margin-left:4px}
.card-price{font-weight:bold;font-size:13px;margin-bottom:6px}
.card-old{color:#b00;font-size:12px;margin-bottom:6px}
.dish{margin-bottom:6px}
.dish-title{font-weight:bold}
.dish-desc{color:#555;font-size:13px}
.no-lunch{color:#666;font-style:italic}
footer{margin-top:40px;padding-top:10px;border-top:1px solid #ddd;font-size:11px;color:#aaa}
footer a{color:#aaa}
.day-nav{margin-bottom:24px;font-size:12px}
.day-nav a{color:#111;text-decoration:none;border-bottom:1px solid #111}
.day-nav a:hover{color:#555;border-color:#555}
@media(max-width:500px){body{font-size:13px}.grid{grid-template-columns:1fr}}
</style>
</head>
<body>
<?php
$other_city  = $city === 'turku' ? 'helsinki' : 'turku';
$toggle_label = $city === 'turku' ? 'Helsinki' : 'Turku';
$toggle_url   = '?city=' . $other_city . ($offset ? '&d=1' : '');
?>
<div class="page-header">
  <h1>Lunchy &mdash; <?= ucfirst($city) ?> &mdash; <?= htmlspecialchars($weekday) ?> <?= $date_str ?></h1>
  <div class="city-toggle"><a href="<?= $toggle_url ?>"><?= $toggle_label ?> &rarr;</a></div>
</div>

<?php if ($show_nav): ?>
<div class="day-nav">
  <?php if ($offset === 0): ?>
    <a href="?d=1">Huominen &rarr;</a>
  <?php else: ?>
    <a href="?">Tänään</a>
  <?php endif ?>
</div>
<?php endif ?>

<?php if (!$is_wd): ?>
<p class="no-lunch">Viikonloppu &mdash; useimmilla ravintoloilla ei lounasta.</p>
<?php else: ?>
<div class="grid">
<?php foreach ($cards as $c): ?>
<div class="card">
  <div class="card-name">
    <a href="<?= htmlspecialchars($c['url']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($c['name']) ?></a><?php if (!empty($c['hours'])): ?><span class="weekly-tag"><?= htmlspecialchars($c['hours']) ?></span><?php endif ?>
  </div>
  <?php if (!empty($c['price'])): ?><div class="card-price"><?= htmlspecialchars($c['price']) ?></div><?php endif ?>
  <?php if ($c['old'] !== ''): ?><div class="card-old"><?= htmlspecialchars($c['old']) ?></div><?php endif ?>
  <?php if ($c['note'] !== ''): ?><div class="no-lunch"><?= htmlspecialchars($c['note']) ?></div><?php endif ?>
  <?php foreach ($c['items'] as $it): ?>
  <div class="dish">
    <?php if ($it['title'] !== ''): ?><div class="dish-title"><?= htmlspecialchars($it['title']) ?></div><?php endif ?>
    <?php if ($it['desc']): ?><div class="dish-desc"><?= htmlspecialchars($it['desc']) ?></div><?php endif ?>
  </div>
  <?php endforeach ?>
</div>
<?php endforeach ?>
</div>
<?php endif ?>

<footer>
  <?php if ($fetched_ts): ?>Haettu <?= date('H:i', $fetched_ts) ?> &nbsp;&middot;&nbsp; <?php endif ?><a href="?r=1">Päivitä</a>
</footer>
</body>
</html>
