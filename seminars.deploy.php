<?php
/**
 * seminaris.php - personalised calendar feed of the UAB Mathematics seminars.
 *
 *   seminaris.php
 *       a web page that explains the feed, lists every seminar with its talks
 *       and builds the subscription URL from the seminars the visitor ticks
 *   seminaris.php?topic=Geometria Tropical&Topologia&Analisi
 *       one iCalendar feed with the talks of these seminars, and no others
 *   seminaris.php?all
 *       one iCalendar feed with all seminars
 *   seminaris.php?list
 *       JSON list of the available topics, with a ready-made URL for each
 *
 * Topic names are compared ignoring case, accents, spaces and punctuation,
 * so "Analisi" = "Anàlisi" and "teoria-danells" = "Teoria d'Anells". The
 * usual form topic=A&topic=B also works. Unknown topics are skipped (and
 * listed in the X-Seminaris-Unknown-Topics header). If none of the requested
 * topics exists, the answer is 404 with the list of available topics.
 *
 * The per-seminar calendars and their index.json are written by
 * `python3 seminaris.py build|update` (option --calendars-dir). CALENDARS_DIR
 * below, or the SEMINARIS_CALENDARS_DIR environment variable, must point to
 * that directory.
 *
 * Needs PHP >= 7.4 and no extensions.
 *
 * It can also be run from the command line, to build a static copy of the
 * site (for GitHub Pages, which cannot run PHP):
 *
 *   SEMINARIS_STATIC=1 php seminaris.php > index.html   # the page, static mode
 *   php seminaris.php all > calendars/all.ics            # any query string
 *
 * In static mode the page links to the per-seminar calendars
 * (calendars/<seminar>.ics) and calendars/all.ics instead of ?topic=... URLs,
 * since combining calendars needs a server.
 */

declare(strict_types=1);

const CALENDARS_DIR = '/home/masdeu/sem-calendars';
const CACHE_SECONDS = 900;


function main(): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        fail(405, 'Only GET requests are supported.');
    }

    $dir = getenv('SEMINARIS_CALENDARS_DIR') ?: CALENDARS_DIR;
    $index = load_index($dir);
    $query = PHP_SAPI === 'cli' ? (string) ($GLOBALS['argv'][1] ?? '') : ($_SERVER['QUERY_STRING'] ?? '');
    [$requested, $flags] = parse_query($query);

    if (!$requested) {
        if (in_array('list', $flags, true)) {
            send_list($index);
        } elseif (in_array('all', $flags, true)) {
            send_calendar($dir, $index, $index['topics'], [], true);
        } else {
            send_page($dir, $index, (bool) getenv('SEMINARIS_STATIC'));
        }
        return;
    }

    [$selected, $unknown] = select_topics($index['topics'], $requested);
    if (!$selected) {
        $names = array_map(function (array $t): string { return '  ' . $t['name']; }, $index['topics']);
        fail(404, 'Unknown topic(s): ' . implode(', ', $unknown) . "\n\n"
            . "Available topics:\n" . implode("\n", $names) . "\n\n"
            . 'Example: ' . script_name() . '?topic=Geometria%20Tropical&Topologia&Analisi');
    }
    send_calendar($dir, $index, $selected, $unknown, false);
}

/**
 * Split the raw query string. PHP's own $_GET can't be used here, because
 * "topic=A&B&C" would give topic=A plus two empty parameters named B and C.
 *
 * After "topic=..." every bare word is another topic. Bare words before it
 * are flags, such as "list". Other key=value parameters are ignored.
 *
 * @return array{0: string[], 1: string[]} [topics, flags]
 */
function parse_query(string $query): array
{
    $topics = [];
    $flags = [];
    $in_topics = false;
    foreach (explode('&', $query) as $part) {
        if ($part === '') {
            continue;
        }
        $eq = strpos($part, '=');
        if ($eq === false) {
            $word = trim(urldecode($part));
            if ($in_topics) {
                $topics[] = $word;
            } else {
                $flags[] = strtolower($word);
            }
            continue;
        }
        $key = strtolower(trim(urldecode(substr($part, 0, $eq))));
        $in_topics = ($key === 'topic' || $key === 'topics');
        if ($in_topics) {
            $topics[] = trim(urldecode(substr($part, $eq + 1)));
        }
    }
    return [array_values(array_filter($topics, 'strlen')), $flags];
}

/** "Anàlisi" -> "analisi", "Teoria d'Anells" -> "teoriadanells", "Col·loqui" -> "colloqui" */
function topic_key(string $name): string
{
    static $accents = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
        'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ä' => 'a', 'Ã' => 'a',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
        'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Ö' => 'o', 'Õ' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'ç' => 'c', 'Ç' => 'c', 'ñ' => 'n', 'Ñ' => 'n',
    ];
    // Anything else that isn't a-z/0-9 (spaces, punctuation, the "·" of "l·l",
    // combining accents of decomposed text) is dropped.
    return preg_replace('/[^a-z0-9]/', '', strtolower(strtr($name, $accents)));
}

function load_index(string $dir): array
{
    $raw = @file_get_contents($dir . '/index.json');
    if ($raw === false) {
        fail(503, 'The calendars have not been generated yet.');
    }
    $index = json_decode($raw, true);
    if (!is_array($index) || !is_array($index['topics'] ?? null)) {
        fail(500, 'The calendar index is not valid.');
    }
    // Only accept plain file names, whatever index.json says.
    $index['topics'] = array_values(array_filter($index['topics'], function ($t): bool {
        return is_array($t) && is_string($t['name'] ?? null) && is_string($t['file'] ?? null)
            && preg_match('/^[a-z0-9-]+\.ics$/', $t['file']) === 1;
    }));
    return $index;
}

/** @return array{0: array[], 1: string[]} [selected index entries, unknown names] */
function select_topics(array $topics, array $requested): array
{
    if (!$requested) {
        return [$topics, []];
    }
    $by_key = [];
    foreach ($topics as $t) {
        $by_key[topic_key($t['name'])][] = $t;
    }
    $selected = [];
    $unknown = [];
    foreach ($requested as $name) {
        $key = topic_key($name);
        if ($key !== '' && isset($by_key[$key])) {
            foreach ($by_key[$key] as $t) {
                $selected[$t['file']] = $t;
            }
        } else {
            $unknown[] = $name;
        }
    }
    return [array_values($selected), $unknown];
}

function send_calendar(string $dir, array $index, array $selected, array $unknown, bool $all): void
{
    $events = [];
    $mtime = 0;
    foreach ($selected as $t) {
        $path = $dir . '/' . $t['file'];
        $ics = @file_get_contents($path);
        if ($ics === false) {
            fail(500, 'Missing calendar file ' . $t['file'] . '.');
        }
        $mtime = max($mtime, (int) filemtime($path));
        if (preg_match_all('/^BEGIN:VEVENT\r?$.*?^END:VEVENT\r?$/ms', $ics, $m)) {
            foreach ($m[0] as $event) {
                $events[] = preg_replace('/\r?\n/', "\r\n", rtrim($event));
            }
        }
    }

    $etag = '"' . md5(implode('|', array_column($selected, 'file')) . "|$mtime|" . implode('|', $unknown)) . '"';
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Cache-Control: max-age=' . CACHE_SECONDS);
    if (etag_matches($etag)) {
        http_response_code(304);
        return;
    }

    $title = (string) ($index['calendar'] ?? 'Seminaris');
    if (!$all) {
        $title .= ': ' . implode(', ', array_column($selected, 'name'));
    }
    $head = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//seminaris-ics//mat.uab.cat//CA',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'X-WR-CALNAME:' . ics_escape($title),
        'X-WR-TIMEZONE:Europe/Madrid',
        'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
        'X-PUBLISHED-TTL:PT1H',
    ];
    $body = implode("\r\n", array_map('ics_fold', $head)) . "\r\n";
    foreach ($events as $event) {
        $body .= $event . "\r\n";
    }
    $body .= "END:VCALENDAR\r\n";

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="seminaris.ics"');
    header('Content-Length: ' . strlen($body));
    header('X-Content-Type-Options: nosniff');
    if ($unknown) {
        header('X-Seminaris-Unknown-Topics: ' . rawurlencode(implode(', ', $unknown)));
    }
    echo $body;
}

/**
 * Talks of one calendar file, read back from its VEVENTs.
 *
 * @return array<int, array{start: DateTimeImmutable, end: DateTimeImmutable, speaker: string, title: string, location: string}>
 */
function read_events(string $path): array
{
    $ics = @file_get_contents($path);
    if ($ics === false) {
        return [];
    }
    $ics = preg_replace('/\r?\n[ \t]/', '', $ics);   // unfold long lines
    $tz = new DateTimeZone('Europe/Madrid');
    $events = [];
    if (!preg_match_all('/^BEGIN:VEVENT\r?$(.*?)^END:VEVENT\r?$/ms', $ics, $blocks)) {
        return [];
    }
    $parse = function (string $value) use ($tz): DateTimeImmutable {
        return strlen($value) === 8
            ? new DateTimeImmutable($value, $tz)
            : (new DateTimeImmutable($value))->setTimezone($tz);
    };
    foreach ($blocks[1] as $block) {
        $p = [];
        foreach (preg_split('/\r?\n/', $block) as $line) {
            if (preg_match('/^([A-Z-]+)(?:;[^:]*)?:(.*)$/', $line, $m)) {
                $p[$m[1]] = strtr($m[2], ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\;' => ';', '\\\\' => '\\']);
            }
        }
        if (!isset($p['DTSTART'])) {
            continue;
        }
        try {
            $start = $parse($p['DTSTART']);
            $end = isset($p['DTEND']) ? $parse($p['DTEND']) : $start->modify('+1 hour');
        } catch (Exception $e) {
            continue;
        }
        $summary = preg_replace('/^\[[^\]]*\]\s*/u', '', $p['SUMMARY'] ?? '');   // drop "[Seminar] "
        $colon = strpos($summary, ': ');
        // DESCRIPTION is "header lines \n\n abstract \n\n link" (see talk_description in seminaris.py).
        $parts = explode("\n\n", $p['DESCRIPTION'] ?? '');
        $events[] = [
            'abstract' => count($parts) >= 3 ? trim(implode("\n\n", array_slice($parts, 1, -1))) : '',
            'start'    => $start,
            'end'      => $end,
            'speaker'  => $colon === false ? '' : substr($summary, 0, $colon),
            'title'    => $colon === false ? $summary : substr($summary, $colon + 2),
            'location' => $p['LOCATION'] ?? '',
        ];
    }
    return $events;
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** "dl. 9 nov. 2026, 15:00" (no intl extension needed) */
function cat_date(DateTimeImmutable $d, bool $with_time = true): string
{
    static $days = ['dg.', 'dl.', 'dt.', 'dc.', 'dj.', 'dv.', 'ds.'];
    static $months = ['gen.', 'febr.', 'març', 'abr.', 'maig', 'juny', 'jul.', 'ag.', 'set.', 'oct.', 'nov.', 'des.'];
    $out = $days[(int) $d->format('w')] . ' ' . $d->format('j') . ' ' . $months[(int) $d->format('n') - 1]
        . ' ' . $d->format('Y');
    return $with_time ? $out . ', ' . $d->format('H:i') : $out;
}

/**
 * The colour of each seminar. It depends only on the seminar's name (not on its
 * position in the list), so it never changes when seminars are added or removed.
 * Keys are topic_key() of the name. A seminar that is not listed here gets a
 * colour derived from its name.
 */
const SEMINAR_COLORS = [
    'analisi'                          => '#1565c0',
    'colloqui'                         => '#37474f',
    'estadistica'                      => '#b71c1c',
    'geometria'                        => '#2e7d32',
    'geometriageneralitzada'           => '#00838f',
    'geometriatropical'                => '#d84315',
    'modelsestocasticsideterministes'  => '#6a1b9a',
    'sistemesdinamics'                 => '#c2185b',
    'teoriadanells'                    => '#9e7700',
    'teoriadenombres'                  => '#5d4037',
    'topologia'                        => '#3949ab',
    'seminaridedoctorands'             => '#880e4f',
    'categoriesuabuma'                 => '#558b2f',
    'altres'                           => '#78909c',
];

function seminar_color(string $name): string
{
    $key = topic_key($name);
    return SEMINAR_COLORS[$key] ?? sprintf('hsl(%d, 55%%, 36%%)', crc32($key) % 360);
}

function event_html(array $e): string
{
    $out = '<li><time datetime="' . h($e['start']->format('c')) . '">'
        . h(cat_date($e['start'])) . '</time> ';
    if ($e['speaker'] !== '') {
        $out .= '<strong>' . h($e['speaker']) . '</strong>: ';
    }
    $out .= h($e['title']);
    if ($e['location'] !== '') {
        $out .= ' <span class="where">' . h($e['location']) . '</span>';
    }
    return $out . '</li>';
}

function send_page(string $dir, array $index, bool $static = false): void
{
    $tz = new DateTimeZone('Europe/Madrid');
    $today = new DateTimeImmutable('today', $tz);
    $rows = '';
    $chips = '';
    $calendar_events = [];
    $colors = [];
    $weekends = false;
    foreach ($index['topics'] as $i => $t) {
        $color = seminar_color($t['name']);
        $colors[$t['name']] = $color;
        $upcoming = [];
        $past = [];
        foreach (read_events($dir . '/' . $t['file']) as $e) {
            if ($e['start'] >= $today) {
                $upcoming[] = $e;
            } else {
                $past[] = $e;
            }
            if ((int) $e['start']->format('N') >= 6) {
                $weekends = true;
            }
            $calendar_events[] = [
                'title' => $e['speaker'] !== '' ? $e['speaker'] . ': ' . $e['title'] : $e['title'],
                'start' => $e['start']->format('c'),
                'end' => $e['end']->format('c'),
                'color' => $color,
                'extendedProps' => [
                    'seminar' => $t['name'],
                    'speaker' => $e['speaker'],
                    'talk' => $e['title'],
                    'abstract' => $e['abstract'],
                    'location' => $e['location'],
                    'when' => cat_date($e['start']) . ' – ' . $e['end']->format('H:i'),
                ],
            ];
        }
        usort($upcoming, function (array $a, array $b): int { return $a['start'] <=> $b['start']; });
        usort($past, function (array $a, array $b): int { return $b['start'] <=> $a['start']; });

        $id = 'sem' . $i;
        $count = count($upcoming) === 0
            ? 'cap xerrada propera'
            : count($upcoming) . (count($upcoming) === 1 ? ' xerrada propera' : ' xerrades properes');
        $chips .= '<span class="chip" data-seminar="' . h($t['name']) . '" style="--c:' . h($color) . '">'
            . h($t['name']) . '</span>';
        $rows .= '<li class="sem" style="--c:' . h($color) . '"><div class="sem-head">'
            . '<input type="checkbox" name="seminar" id="' . $id . '" value="' . h($t['name']) . '"'
            . ' data-file="calendars/' . h($t['file']) . '">'
            . '<label for="' . $id . '"><span class="swatch"></span>' . h($t['name']) . '</label>'
            . '<span class="count">' . h($count) . '</span></div>';
        if ($upcoming || $past) {
            $rows .= '<details><summary>Mostra les xerrades</summary>';
            if ($upcoming) {
                $rows .= '<h3>Properes</h3><ul class="events">'
                    . implode('', array_map('event_html', $upcoming)) . '</ul>';
            }
            if ($past) {
                $rows .= '<details class="past"><summary>Xerrades passades (' . count($past) . ')</summary>'
                    . '<ul class="events">' . implode('', array_map('event_html', $past)) . '</ul></details>';
            }
            $rows .= '</details>';
        }
        $rows .= '</li>';
    }

    $title = h((string) ($index['calendar'] ?? 'Seminaris'));
    $updated = '';
    if (!empty($index['updated']) && strtotime((string) $index['updated']) !== false) {
        $u = new DateTimeImmutable((string) $index['updated']);
        $updated = cat_date($u->setTimezone($tz));
    }
    $data = json_encode(['events' => $calendar_events, 'weekends' => $weekends, 'static' => $static],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: max-age=300');
    header('X-Content-Type-Options: nosniff');
    echo '<!DOCTYPE html><html lang="ca"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $title . '</title><style>' . PAGE_CSS . '</style></head><body>'
        . '<h1>' . $title . '</h1>'
        . '<p class="lead">Xerrades dels seminaris del Departament de Matemàtiques. Subscriu-te als que t\'interessin '
        . 'des de la teva aplicació de calendari: s\'actualitzarà sol quan s\'afegeixin o es modifiquin xerrades.</p>'
        . '<section class="box"><div id="calendar"></div>'
        . '<div class="legend" id="legend">' . $chips . '</div>'
        . '<p class="note" id="filter-note"></p></section>'
        . '<h2>Com afegir-ho al teu calendari</h2><ol class="steps">'
        . '<li>Marca a sota els seminaris que vols seguir.</li>'
        . ($static
            ? '<li>Copia l\'enllaç de cada seminari que apareix (cada seminari és un calendari a part), '
              . 'o fes servir els botons que té al costat.</li>'
            : '<li>Copia l\'enllaç que apareix, o fes servir un dels botons que té al costat.</li>')
        . '<li>A la teva aplicació de calendari, afegeix un calendari <em>des d\'una URL</em> (<em>Subscriu-te a un calendari</em>) i enganxa-hi l\'enllaç. '
        . 'A Google Calendar: <em>Altres calendaris</em> &rarr; <em>+</em> &rarr; <em>Des d\'un URL</em>. '
        . 'A Outlook: <em>Afegeix un calendari</em> &rarr; <em>Subscriu-te des del web</em>. '
        . 'Al Calendari d\'Apple: <em>Arxiu</em> &rarr; <em>Nova subscripció a calendari</em>.</li></ol>'
        . '<p class="note">Subscriure\'s no és el mateix que importar un fitxer: un calendari subscrit es manté al dia sol '
        . '(algunes aplicacions, com Google Calendar, poden trigar hores a actualitzar-lo).</p>'
        . '<h2>Seminaris</h2>'
        . '<div class="tools"><button type="button" id="all">Marca\'ls tots</button>'
        . '<button type="button" id="none">Desmarca\'ls tots</button></div>'
        . '<div class="picker"><ul class="sems">' . $rows . '</ul>'
        . '<section class="feed" aria-live="polite"><h2>L\'enllaç del teu calendari</h2>'
        . '<p id="hint" class="hint">Marca almenys un seminari de la llista.</p>'
        . ($static ? '<div id="static-links"></div>' : '')
        . '<div id="result" hidden><div class="url-row"><input type="text" id="feed-url" readonly aria-label="URL del calendari">'
        . '<button type="button" id="copy">Copia</button></div>'
        . '<p class="links"><a id="webcal" href="#">Obre a l\'aplicació de calendari</a> &middot; '
        . '<a id="gcal" href="#" target="_blank" rel="noopener">Afegeix a Google Calendar</a></p></div>'
        . ($static ? static_noscript($index) :
          '<noscript><p>Aquesta pàgina necessita JavaScript per construir l\'enllaç. Pots escriure\'l a mà: '
        . '<code>' . h(script_name()) . '?topic=Geometria%20Tropical&amp;Topologia</code> (noms de seminari separats per '
        . '<code>&amp;</code>).</p></noscript>') . '</section></div>'
        . '<dialog id="detail"><div class="d-bar"></div><p class="d-sem" id="d-sem"></p><h3 id="d-title"></h3>'
        . '<p id="d-speaker"></p><p class="d-meta" id="d-when"></p><p class="d-meta" id="d-where"></p>'
        . '<div class="d-abstract" id="d-abstract"></div>'
        . '<form method="dialog"><button>Tanca</button></form></dialog>'
        . ($static
            ? '<footer>Tots els seminaris: <a href="calendars/all.ics">calendars/all.ics</a>'
              . ' &middot; Llista en JSON: <a href="calendars/index.json">calendars/index.json</a>'
            : '<footer>Enllaç amb tots els seminaris: <code>' . h(script_name()) . '?all</code>'
              . ' &middot; Llista en JSON: <code>' . h(script_name()) . '?list</code>')
        . ($updated !== '' ? ' &middot; Actualitzat ' . h($updated) : '') . '</footer>'
        . '<script type="application/json" id="page-data">' . $data . '</script>'
        . '<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.20/index.global.min.js"></script>'
        . '<script src="https://cdn.jsdelivr.net/npm/@fullcalendar/core@6.1.20/locales/ca.global.min.js"></script>'
        . '<script>' . PAGE_JS . '</script></body></html>';
}

/** Static page without JavaScript: plain links to every seminar's calendar. */
function static_noscript(array $index): string
{
    $items = '';
    foreach ($index['topics'] as $t) {
        $items .= '<li><a href="calendars/' . h($t['file']) . '">' . h($t['name']) . '</a></li>';
    }
    return '<noscript><p>Enllaços dels calendaris (un per seminari):</p><ul>' . $items
        . '<li><a href="calendars/all.ics">Tots els seminaris</a></li></ul></noscript>';
}

/* Look and feel taken from the department's teaching-calendar page (UAB green). */
const PAGE_CSS = <<<'CSS'
:root{--primary:hsl(146,100%,25%);--primary-dark:hsl(146,100%,15%);--primary-soft:hsla(146,100%,35%,.18);--link:hsl(220,70%,45%);--link-hover:hsl(220,80%,30%);--text:hsl(0,0%,7%);--muted:hsl(215,13%,40%);--border:hsl(216,13%,85%);--bg-soft:hsl(220,11%,95%);--focus:hsl(52,100%,85%)}
*{box-sizing:border-box}
body{margin:0 auto;max-width:1250px;padding:1.1rem 1.1rem 0;border-top:8px solid var(--primary);color:var(--text);background:var(--bg-soft) linear-gradient(180deg,#fff 0,#fff 260px,var(--bg-soft) 100%);font:18px/1.5 "Mona Sans",-apple-system,BlinkMacSystemFont,"Segoe UI","Noto Sans",Helvetica,Arial,sans-serif;overflow-wrap:break-word}
h1{font-size:1.9rem;line-height:1.25;margin:.4rem 0 .5rem;color:var(--primary);border-bottom:3px solid var(--primary);padding-bottom:.3rem}
h2{font-size:1.4rem;line-height:1.3;margin:2rem 0 .9rem;color:var(--primary);border-bottom:3px solid var(--primary);font-weight:700}
h3{font-size:.8rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);margin:.8rem 0 .3rem}
a{color:var(--link)}a:hover{color:var(--link-hover)}
.lead{margin:.3rem 0 1rem}
.box,.picker .sems,dialog{background:#fff;border:2px solid var(--border);border-left:6px solid var(--primary);border-radius:0}
.box{padding:.9rem}
.steps{padding-left:1.3rem;margin:0}.steps li{margin:.35rem 0}
.note,.hint,footer{color:var(--muted);font-size:.9rem}
button{font:inherit;font-size:.9rem;font-weight:550;background:var(--text);color:#fff;border:2px solid transparent;border-radius:999px;padding:.35rem .95rem;cursor:pointer}
button:hover{background:#fff;border-color:var(--text);color:var(--text)}
.tools{display:flex;gap:.5rem;margin-bottom:.7rem}
.legend{display:flex;flex-wrap:wrap;gap:.4rem .9rem;margin:.9rem 0 0;font-size:.85rem}
.chip{display:inline-flex;align-items:center;gap:.4rem;transition:opacity .15s}
.chip:before{content:"";width:.85rem;height:.85rem;border-radius:3px;background:var(--c)}
.chip.dim{opacity:.35}
.box .note{margin:.5rem 0 0}
.sems{list-style:none;margin:0;padding:0}
.sem{padding:.7rem 1rem;border-top:1px solid var(--border)}.sem:first-child{border-top:0}
.sem-head{display:flex;align-items:center;gap:.6rem}
.sem-head input{width:1.15rem;height:1.15rem;accent-color:var(--primary);flex:none}
.sem-head label{font-weight:600;cursor:pointer;flex:1;display:flex;align-items:center;gap:.5rem}
.swatch{width:.9rem;height:.9rem;border-radius:3px;background:var(--c);flex:none}
.count{color:var(--muted);font-size:.85rem}
details{margin:.4rem 0 0 1.75rem}
summary{cursor:pointer;color:var(--link);font-size:.9rem}
.events{list-style:none;margin:.2rem 0;padding:0;font-size:.92rem}
.events li{padding:.25rem 0;border-top:1px dotted var(--border)}.events li:first-child{border-top:0}
.events time{color:var(--muted);white-space:nowrap;margin-right:.3rem}
.where{display:block;color:var(--muted);font-size:.85rem}
details.past{margin-left:0}
.feed{position:sticky;bottom:0;margin-top:1rem;padding:0 1rem 1rem;background:#fff;border:2px solid var(--border);border-left:6px solid var(--primary);box-shadow:0 -6px 12px -8px rgba(0,0,0,.35)}
.feed h2{margin-top:.8rem;font-size:1.15rem}
.url-row{display:flex;gap:.5rem}
.url-row input{flex:1;min-width:0;font:.9rem ui-monospace,Menlo,Consolas,monospace;padding:.5rem .6rem;border:2px solid var(--muted);border-radius:0;background:#fff;color:var(--text)}
.url-row input:focus{background:var(--focus);border-color:var(--text);box-shadow:0 0 0 2px var(--text);outline:none}
.links{margin:.5rem 0 0;font-size:.9rem}
.link-row{padding:.6rem 0;border-top:1px solid var(--border)}.link-row:first-child{border-top:0;padding-top:0}
.link-label{margin:0 0 .3rem;font-weight:600;display:flex;align-items:center;gap:.5rem}
code{background:var(--bg-soft);padding:.1rem .3rem;font-size:.85em}
footer{margin:2rem -1.1rem 0;padding:1rem;background:var(--text);border-top:4px solid var(--primary);color:#fff;text-align:center}
footer code{background:#2a2a2a;color:#fff}
dialog{padding:0 1.2rem 1rem;max-width:42rem;width:calc(100% - 2rem);border-left-color:var(--c,var(--primary))}
dialog::backdrop{background:rgba(0,0,0,.45)}
.d-bar{height:6px;margin:0 -1.2rem 1rem;background:var(--c,var(--primary))}
.d-sem{margin:0;font-size:.8rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);font-weight:700}
dialog h3{font-size:1.15rem;text-transform:none;letter-spacing:0;color:var(--text);margin:.2rem 0 .5rem}
dialog p{margin:.2rem 0}.d-meta{color:var(--muted);font-size:.92rem}
dialog form{margin-top:1rem}
.d-abstract{margin-top:.8rem;padding-top:.7rem;border-top:1px solid var(--border);max-height:50vh;overflow:auto;white-space:pre-line;font-size:.92rem;line-height:1.55}
.d-abstract:empty{display:none}
.fc{font-size:.9rem}
.fc .fc-button-primary{background:var(--text);border-color:var(--text)}
.fc .fc-button-primary:hover,.fc .fc-button-primary:focus{background:#fff;border-color:var(--text);color:var(--text)}
.fc .fc-button-primary:not(:disabled).fc-button-active,.fc .fc-button-primary:not(:disabled):active{background:var(--primary);border-color:var(--primary);color:#fff}
.fc .fc-toolbar-title{color:var(--primary-dark);font-weight:700;font-size:1.3rem}
.fc .fc-toolbar>*>button~h2{margin:0 .75em}
.fc-event{cursor:pointer}
.fc-event-title,.fc-event-time{font-size:.78rem}
.fc-daygrid-event .fc-event-time{flex:none;overflow:visible;text-overflow:clip;margin-right:.3em}
.fc .fc-list-event-title a{color:inherit;text-decoration:none}
@media (max-width:768px){body{padding:.85rem .7rem 0;font-size:16px}footer{margin:2rem -.7rem 0}.fc .fc-toolbar{flex-direction:column;gap:.5rem}}
CSS;

const PAGE_JS = <<<'JS'
(function () {
  var data = JSON.parse(document.getElementById('page-data').textContent);
  var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name=seminar]'));
  var chips = Array.prototype.slice.call(document.querySelectorAll('.chip'));
  var note = document.getElementById('filter-note');
  var base = location.origin + location.pathname;
  var calendar = null;

  function selected() {
    return boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
  }

  // ---- calendar: everything, or only the ticked seminars -------------------
  var calEl = document.getElementById('calendar');
  if (window.FullCalendar) {
    calendar = new FullCalendar.Calendar(calEl, {
      locale: 'ca',
      firstDay: 1,
      initialView: window.innerWidth < 700 ? 'listMonth' : 'dayGridMonth',
      headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,listMonth' },
      buttonText: { today: 'avui', month: 'mes', week: 'setmana', list: 'llista' },
      weekends: data.weekends,
      height: 'auto',
      slotMinTime: '08:00:00',
      slotMaxTime: '20:00:00',
      eventDisplay: 'block',
      displayEventEnd: false,
      eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
      noEventsText: 'No hi ha xerrades en aquest període',
      events: function (info, ok) {
        var sel = selected();
        ok(sel.length ? data.events.filter(function (e) { return sel.indexOf(e.extendedProps.seminar) >= 0; }) : data.events);
      },
      eventDidMount: function (i) { i.el.title = i.event.extendedProps.seminar + '\n' + i.event.title; },
      eventClick: function (i) { i.jsEvent.preventDefault(); showDetail(i.event); }
    });
    calendar.render();
  } else {
    calEl.textContent = 'No s\'ha pogut carregar el calendari. Pots fer servir igualment la llista de seminaris de sota.';
  }

  var dlg = document.getElementById('detail');
  var mathEls = [document.getElementById('d-title'), document.getElementById('d-abstract')];

  // Titles and abstracts contain LaTeX ($...$): typeset it with MathJax, which
  // is only downloaded the first time a talk is opened.
  var mathjax = null;
  function typeset() {
    if (!mathjax) {
      mathjax = new Promise(function (resolve) {
        window.MathJax = {
          tex: { inlineMath: [['$', '$'], ['\\(', '\\)']] },
          startup: { typeset: false, ready: function () { MathJax.startup.defaultReady(); resolve(); } }
        };
        var s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/mathjax@3.2.2/es5/tex-chtml.js';
        s.async = true;
        s.onerror = function () { resolve(); };
        document.head.appendChild(s);
      });
    }
    mathjax.then(function () { if (window.MathJax && MathJax.typesetPromise) MathJax.typesetPromise(mathEls); });
  }

  function showDetail(ev) {
    var p = ev.extendedProps;
    if (window.MathJax && MathJax.typesetClear) MathJax.typesetClear(mathEls);
    dlg.style.setProperty('--c', ev.backgroundColor);
    document.getElementById('d-sem').textContent = p.seminar;
    document.getElementById('d-title').textContent = p.talk;
    document.getElementById('d-speaker').textContent = p.speaker;
    document.getElementById('d-when').textContent = p.when;
    document.getElementById('d-where').textContent = p.location;
    document.getElementById('d-abstract').textContent = p.abstract || '';
    document.getElementById('d-abstract').scrollTop = 0;
    if (dlg.showModal) dlg.showModal();
    typeset();
  }
  dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });

  // ---- tick boxes -> filter + subscription URL -----------------------------
  var hint = document.getElementById('hint'), result = document.getElementById('result');
  var field = document.getElementById('feed-url'), copy = document.getElementById('copy');
  var staticLinks = document.getElementById('static-links');
  function feedUrl(names) { return base + '?topic=' + names.map(encodeURIComponent).join('&'); }
  function webcalOf(url) { return 'webcal://' + url.replace(/^https?:\/\//, ''); }
  function gcalOf(url) { return 'https://calendar.google.com/calendar/r?cid=' + encodeURIComponent(webcalOf(url)); }
  function copyText(input, button) {
    input.select();
    var done = function () { button.textContent = 'Copiat!'; };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
    } else { document.execCommand('copy'); done(); }
  }

  // Static site: one calendar per seminar (or all.ics when every seminar is ticked).
  function linkRow(label, color, url) {
    var row = document.createElement('div');
    row.className = 'link-row';
    row.innerHTML = '<p class="link-label"><span class="swatch"></span><span></span></p>'
      + '<div class="url-row"><input type="text" readonly><button type="button">Copia</button></div>'
      + '<p class="links"><a>Obre a l\'aplicació de calendari</a> &middot; '
      + '<a target="_blank" rel="noopener">Afegeix a Google Calendar</a></p>';
    row.querySelector('.link-label span:last-child').textContent = label;
    if (color) row.style.setProperty('--c', color); else row.querySelector('.swatch').remove();
    var input = row.querySelector('input'), button = row.querySelector('button'), a = row.querySelectorAll('a');
    input.value = url;
    input.setAttribute('aria-label', 'URL del calendari: ' + label);
    a[0].href = webcalOf(url);
    a[1].href = gcalOf(url);
    input.addEventListener('focus', function () { input.select(); });
    button.onclick = function () { copyText(input, button); };
    return row;
  }
  function showStaticLinks() {
    staticLinks.textContent = '';
    var ticked = boxes.filter(function (b) { return b.checked; });
    if (ticked.length && ticked.length === boxes.length) {
      staticLinks.appendChild(linkRow('Tots els seminaris', '', new URL('calendars/all.ics', location.href).href));
      return;
    }
    ticked.forEach(function (b) {
      var color = b.closest('.sem').style.getPropertyValue('--c');
      staticLinks.appendChild(linkRow(b.value, color, new URL(b.getAttribute('data-file'), location.href).href));
    });
  }

  function update() {
    var names = selected();
    chips.forEach(function (c) { c.classList.toggle('dim', names.length > 0 && names.indexOf(c.getAttribute('data-seminar')) < 0); });
    note.textContent = names.length
      ? 'El calendari mostra només els seminaris marcats (' + names.length + ').'
      : 'El calendari mostra tots els seminaris. Marca\'n alguns a sota per veure\'ls sols.';
    if (calendar) calendar.refetchEvents();
    hint.hidden = names.length > 0;
    if (data.static) { showStaticLinks(); return; }
    result.hidden = names.length === 0;
    if (!names.length) return;
    var url = feedUrl(names);
    field.value = url;
    document.getElementById('webcal').href = webcalOf(url);
    document.getElementById('gcal').href = gcalOf(url);
    copy.textContent = 'Copia';
  }
  boxes.forEach(function (b) { b.addEventListener('change', update); });
  document.getElementById('all').onclick = function () { boxes.forEach(function (b) { b.checked = true; }); update(); };
  document.getElementById('none').onclick = function () { boxes.forEach(function (b) { b.checked = false; }); update(); };
  field.addEventListener('focus', function () { field.select(); });
  copy.onclick = function () { copyText(field, copy); };
  update();
})();
JS;

function send_list(array $index): void
{
    $topics = array_map(function (array $t): array {
        return [
            'name' => $t['name'],
            'events' => (int) ($t['events'] ?? 0),
            'url' => script_name() . '?topic=' . rawurlencode($t['name']),
        ];
    }, $index['topics']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: max-age=' . CACHE_SECONDS);
    echo json_encode(['updated' => $index['updated'] ?? null, 'topics' => $topics],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

function etag_matches(string $etag): bool
{
    $header = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
    foreach (explode(',', $header) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '*' || preg_replace('#^W/#', '', $candidate) === $etag) {
            return true;
        }
    }
    return false;
}

function ics_escape(string $s): string
{
    return str_replace(["\\", ';', ',', "\r\n", "\n"], ["\\\\", '\\;', '\\,', '\\n', '\\n'], $s);
}

/** Fold a content line at 75 octets without splitting UTF-8 characters (RFC 5545 3.1). */
function ics_fold(string $line): string
{
    if (strlen($line) <= 75) {
        return $line;
    }
    $parts = [];
    $cur = '';
    $limit = 75;
    foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
        if (strlen($cur) + strlen($ch) > $limit) {
            $parts[] = $cur;
            $cur = '';
            $limit = 74;
        }
        $cur .= $ch;
    }
    $parts[] = $cur;
    return implode("\r\n ", $parts);
}

function script_name(): string
{
    return basename($_SERVER['SCRIPT_NAME'] ?? 'seminars.php');
}

function fail(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo $message, "\n";
    exit;
}

main();
