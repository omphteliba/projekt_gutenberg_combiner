<?php
declare(strict_types=1);

/**
 * Erzeugt aus den kapitelweisen HTML-Dateien von Projekt Gutenberg-DE ein EPUB 3 pro Buch.
 *
 *   php gutenberg2epub.php [--force] <Eingabeordner> [Ausgabeordner]
 *
 * Die Eingabe wird nur gelesen. Aufbau der Datei: Einlesen, Umwandeln, EPUB schreiben,
 * Textprüfung, Sammlung verarbeiten.
 */

// Erhöhen, wenn sich die Ausgabe ändert: Vorhandene EPUBs werden dann neu erzeugt.
const G2E_VERSION = '7';
const XHTML_NS = 'http://www.w3.org/1999/xhtml';
const EPUB_NS = 'http://www.idpf.org/2007/ops';

const BLOCK_TAGS = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table',
    'caption', 'tbody', 'thead', 'tfoot', 'tr', 'td', 'th', 'blockquote', 'pre', 'hr', 'center', 'address',
    'section', 'article', 'aside', 'figure', 'figcaption', 'form', 'fieldset'];
const DROP_TAGS = ['script', 'style', 'noscript', 'head', 'title', 'link', 'meta', 'iframe', 'object', 'input',
    'select', 'button', 'textarea', 'col', 'colgroup'];

const STYLESHEET = <<<'CSS'
body { margin: 0 3%; line-height: 1.4; }
h1, h2, h3, h4, h5, h6 { text-align: center; margin: 1.5em 0 1em; line-height: 1.2; page-break-after: avoid; break-after: avoid; }
p { margin: 0 0 .6em; text-align: justify; orphans: 2; widows: 2; }
p.leer { margin: 0; line-height: .6; }
img { max-width: 100%; height: auto; }
hr { width: 30%; margin: 1.2em 35%; border: 0; border-top: 1px solid; }
blockquote { margin: 1em 2em; }
table { margin: 1em auto; border-collapse: collapse; }
td, th { padding: .1em .4em; vertical-align: top; }
ul.toc, .toc ul { list-style: none; padding-left: 0; }
.block { display: block; }
.author, .title, .subtitle { text-align: center; }
.center, .centersml, .centerbig, p.center, p.centersml, p.centerbig { text-align: center; }
.left, p.left { text-align: left; }
.right, p.right, .signature, p.signature { text-align: right; }
.justify { text-align: justify; }
.centersml, .small { font-size: .85em; }
.centerbig, .big { font-size: 1.25em; }
.vers, p.vers, .poem p, .poem td { text-align: left; }
.vers, p.vers { margin: 1em 0 1em 1em; }
.verse { text-align: left; margin-top: .6em; margin-bottom: .6em; }
.zeile { margin: 0 0 0 2em; text-indent: -2em; text-align: left; }
.upper { text-transform: uppercase; }
.smallcaps { font-variant: small-caps; }
.spaced, .gesperrt, .wide { letter-spacing: .15em; }
.tt { font-family: sans-serif; }
hr.short { width: 20%; margin: 2em 40%; }
.pageref, .tooltip, .footnote, .true, .real, .prosa, .drama, .chapter { color: inherit; }
.figure, .figcaption, .titlepage, .dedication, p.figure, p.figcaption, p.dedication { text-align: center; }
.figcaption, .epigraph, .regie, .action, .stage, .abstract, .address, .date { font-style: italic; }
.dedication { font-size: 1.15em; margin: 2em 15%; }
.abstract { font-size: .9em; margin-left: 2em; margin-right: 2em; }
p.date, p.address, p.epigraph, p.signatur, .signatur { text-align: right; }
.signatur, .signature { margin-right: 1.5em; }
.motto { margin: 1em 0 1em 30%; }
.motto p { text-align: right; }
p.initial:first-letter { font-size: 1.5em; }
img.initial, img.left { float: left; margin: 0 .5em .3em 0; }
img.right { float: right; margin: 0 0 .3em .5em; }
.leftmarg, p.leftmarg { margin-left: 2em; }
p.leftjust { text-indent: 0; }
.dblmarg { margin-left: 10%; margin-right: 10%; }
.box { margin: 1.5em 10%; padding: .8em; border: 1px solid; }
.letter { margin: 1em 0 1em 1.5em; }
.poem { margin-bottom: 1.5em; text-align: left; }
.line, p.line, .vers p { margin: 0; text-align: left; }
.stars, p.stars { text-align: center; font-size: 1.5em; letter-spacing: .3em; margin: .5em 0; }
hr.star { width: 20%; margin: 1em 40%; }
.speaker { font-weight: bold; }
.scene, p.scene, .translator, p.translator { text-align: center; }
.lektorat, .fract { font-size: .8em; }
.hidden, .hide, .online, .impressum { display: none; }
.g-i { font-style: italic; }
.g-b { font-weight: bold; }
.missing-image { font-style: italic; }
a.noteref { font-size: .75em; vertical-align: super; line-height: 0; text-decoration: none; }
aside.note { font-size: .9em; margin: .5em 0; }
.style-drama p { margin-left: 2em; text-indent: -2em; text-align: left; }
.style-drama .verse { margin-left: 2em; }
.style-drama .zeile:first-child { text-indent: -4em; }
.style-drama td .zeile:first-child { text-indent: -2em; }
.style-drama p.center, .style-drama p.centerbig, .style-drama p.centersml, .style-drama p.left, .style-drama p.right, .style-drama p.leftjust, .style-drama p.leer,
.style-drama p.scene, .style-drama p.signature, .style-drama p.date, .style-drama p.figure, .style-drama p.prosa, .style-drama aside p { margin-left: 0; text-indent: 0; }
.style-drama p.center, .style-drama p.centerbig, .style-drama p.centersml, .style-drama p.scene, .style-drama p.figure { text-align: center; }
.style-drama p.right, .style-drama p.signature, .style-drama p.date { text-align: right; }
.style-drama p.leftmarg, .style-drama p.stage, .style-drama p.abstract { margin-left: 2em; text-indent: 0; }
.style-drama .vers .zeile:first-child { text-indent: -2em; }
CSS;

class BookException extends RuntimeException
{
}

/** Die Quelle ist dauerhaft weg (z. B. NAS aus): Der ganze Lauf endet, nicht nur ein Buch. */
class SourceGoneException extends RuntimeException
{
}

// ---------------------------------------------------------------- Zugriff auf die Quelle

/**
 * Alle Lesezugriffe auf die Sammlung. Sie liegt oft auf einem Netzlaufwerk, deshalb gilt:
 * Ein Zugriffsfehler ist nie dasselbe wie „Datei gibt es nicht". Kurze Aussetzer werden
 * wiederholt, bei längeren wird gewartet, bis die Quelle wieder da ist.
 */
class Source
{
    public static string $root = '';
    /** So lange wird auf eine verschwundene Quelle gewartet (Sekunden). */
    public static int $maxWait = 1800;
    /** @var ?callable(string): void */
    public static $say = null;

    /** @param callable(): mixed $read liefert false bei einem Fehler */
    public static function attempt(callable $read, string $what): mixed
    {
        for ($try = 0; $try < 4; $try++) {
            if ($try > 0) {
                self::waitUntilOnline();
                sleep($try);
            }
            error_clear_last();
            $result = @$read();
            // Bricht die Verbindung mitten in der Datei ab, liefert PHP den Anfang und nur einen Hinweis.
            if ($result !== false && error_get_last() === null) {
                return $result;
            }
        }
        self::waitUntilOnline();
        throw new BookException("Nicht lesbar: $what");
    }

    public static function read(string $path): string
    {
        return self::attempt(fn () => file_get_contents($path), $path);
    }

    /** @return string[] */
    public static function list(string $dir): array
    {
        return array_values(array_diff(self::attempt(fn () => scandir($dir), $dir), ['.', '..']));
    }

    /** Wie is_dir(), aber ein Netzwerkfehler gilt nicht als „kein Ordner". $path muss existieren. */
    public static function isDir(string $path): bool
    {
        return is_dir($path) || (self::attempt(fn () => stat($path), $path)['mode'] & 0170000) === 0040000;
    }

    /**
     * Tatsächlicher Pfad (Groß-/Kleinschreibung egal) oder null. null heißt sicher „gibt es
     * nicht": Das wird über das Verzeichnis geprüft, nicht über einen gescheiterten Zugriff.
     */
    public static function find(string $path): ?string
    {
        if (file_exists($path)) {
            return $path;
        }
        $parent = dirname($path);
        if (self::$root === '' || !str_starts_with("$parent/", self::$root . '/')) {
            return null;
        }
        $parent = $parent === self::$root ? $parent : self::find($parent);
        if ($parent === null || !self::isDir($parent)) {
            return null;
        }
        $name = mb_strtolower(basename($path));
        foreach (self::list($parent) as $entry) {
            if (mb_strtolower($entry) === $name) {
                return "$parent/$entry";
            }
        }
        return null;
    }

    private static function waitUntilOnline(): void
    {
        if (self::$root === '') {
            return;
        }
        $since = time();
        $told = false;
        while (true) {
            clearstatcache(true);
            if (@scandir(self::$root) !== false) {
                if ($told && self::$say) {
                    (self::$say)('    Quelle ist wieder da, es geht weiter.');
                }
                return;
            }
            if (time() - $since >= self::$maxWait) {
                throw new SourceGoneException('Quelle nicht mehr erreichbar: ' . self::$root);
            }
            if (!$told && self::$say) {
                (self::$say)('    Quelle nicht erreichbar, warte ' . date('(H:i)') . ' …');
                $told = true;
            }
            sleep(min(10, max(1, self::$maxWait)));
        }
    }
}

function normalizePath(string $path): string
{
    $out = [];
    foreach (explode('/', $path) as $i => $part) {
        if ($part === '..' && $out && end($out) !== '..' && end($out) !== '') {
            array_pop($out);
        } elseif ($part !== '.' && ($part !== '' || $i < 2)) {
            $out[] = $part;
        }
    }
    return implode('/', $out);
}

// ---------------------------------------------------------------- Einlesen

/** Liest eine Datei als sauberes UTF-8, auch wenn sie in Windows-1252 vorliegt. */
function readText(string $path): string
{
    $s = Source::read($path);
    if (str_starts_with($s, "\xEF\xBB\xBF")) {
        $s = substr($s, 3);
    }
    if (!mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
    // &#150; u. ä. meinen in altem HTML Windows-1252-Zeichen, in XML wären es Steuerzeichen.
    $s = preg_replace_callback('/&#(1[2-5]\d);/', function ($m) {
        $n = (int) $m[1];
        return $n >= 128 && $n <= 159 ? mb_convert_encoding(chr($n), 'UTF-8', 'Windows-1252') : $m[0];
    }, $s);
    return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
}

function parseHtml(string $html): DOMDocument
{
    $dom = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>',
        LIBXML_NONET | LIBXML_PARSEHUGE | LIBXML_COMPACT
    );
    libxml_clear_errors();
    libxml_use_internal_errors($old);
    return $dom;
}

/** @return array<string, string[]> alle <meta name=… content=…>, Namen kleingeschrieben */
function readMeta(string $html): array
{
    $meta = [];
    $head = preg_split('/<body\b/i', $html, 2)[0];
    preg_match_all('/<meta\b[^>]*>/i', $head, $tags);
    foreach ($tags[0] as $tag) {
        if (preg_match('/\bname\s*=\s*(["\'])(.*?)\1/is', $tag, $n) && preg_match('/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $c)) {
            $value = cleanLine(html_entity_decode($c[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($value !== '') {
                $meta[strtolower(trim($n[2]))][] = $value;
            }
        }
    }
    return $meta;
}

function cleanLine(string $s): string
{
    return trim(preg_replace('/[\s\x{A0}]+/u', ' ', $s));
}

/** Entfernt HTML-Kommentare, auch solche, die nie geschlossen werden. */
function stripComments(string $html): string
{
    // Jedes --> gehört zum nächsten <!-- davor. Ein vergessenes --> verschluckt so keinen Text.
    $from = 0;
    while (($end = strpos($html, '-->', $from)) !== false) {
        $start = strrpos(substr($html, 0, $end), '<!--');
        if ($start === false) {
            $from = $end + 3;
            continue;
        }
        $html = substr_replace($html, '', $start, $end + 3 - $start);
        $from = $start;
    }
    return preg_replace('/<!--[^>]*>?/', '', $html);
}

/**
 * Schneidet den Buchtext aus einer Kapitelseite: alles zwischen der oberen und der unteren
 * zurück/weiter-Leiste. Ein <hr> im Text selbst beendet den Text nicht.
 */
function extractBody(string $html, array &$warnings, string $file): string
{
    $html = stripComments($html);
    $bar = '~<hr\b[^>]*#808080[^>]*>(?:&nbsp;|\s|\x{A0}|<a\b[^>]*>[^<]*</a>)*</hr>~iu';
    preg_match_all($bar, $html, $m, PREG_OFFSET_CAPTURE);
    $bars = $m[0];
    $bottom = preg_match('/<div\b[^>]*class\s*=\s*"bottomnavi[^>]*>/i', $html, $b, PREG_OFFSET_CAPTURE)
        ? $b[0][1]
        : (($p = strripos($html, '</body>')) === false ? strlen($html) : $p);

    if ($bars) {
        $start = $bars[0][1] + strlen($bars[0][0]);
        $end = $bottom;
        if (count($bars) > 1) {
            $last = $bars[count($bars) - 1];
            $after = $last[1] + strlen($last[0]);
            if (plainText(substr($html, $after, max(0, $bottom - $after))) === '') {
                $end = $last[1];
            } else {
                $warnings[] = "$file: Text nach der unteren Navigation, wurde mit übernommen";
            }
        }
        return substr($html, $start, max(0, $end - $start));
    }

    // Bücher aus einem einzigen Kapitel haben keine Leisten, dort beginnt der Text nach dem Autorenlink.
    if (preg_match('~<a style="float: right;" href="[^"]*autoren/namen/[^"]*">[^<]*</a>\s*<br\s*/?>~i', $html, $m, PREG_OFFSET_CAPTURE)
        && $m[0][1] < $bottom) {
        $start = $m[0][1] + strlen($m[0][0]);
        return substr($html, $start, $bottom - $start);
    }

    $warnings[] = "$file: Navigationsleiste nicht erkannt, bitte Anfang und Ende des Kapitels prüfen";
    $dom = parseHtml(preg_match('/<body\b[^>]*>(.*)/is', substr($html, 0, $bottom), $b) ? $b[1] : $html);
    $nav = (new DOMXPath($dom))->query('//div[starts-with(@class,"navi") or starts-with(@class,"bottomnavi") or @class="dropdown"]');
    foreach (iterator_to_array($nav) as $node) {
        // Bei fehlendem </div> steckt der Buchtext mit in der Navigation, dann nur die Tabelle entfernen.
        if ($node->getElementsByTagName('p')->length > 2) {
            $node = $node->getElementsByTagName('table')->item(0);
        }
        $node?->parentNode?->removeChild($node);
    }
    $out = '';
    foreach ($dom->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $child) {
        $out .= $dom->saveHTML($child);
    }
    return $out;
}

/** Text ohne Tags und ohne jeden Leerraum, Grundlage der Vollständigkeitsprüfung. */
function plainText(string $html): string
{
    $html = preg_replace('~<(script|style|noscript|title|select|textarea|button|iframe|object)\b.*?</\1\s*>~is', '', stripComments($html));
    $html = html_entity_decode(preg_replace('/<[^>]*>/', '', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return squash($html);
}

function squash(string $s): string
{
    return preg_replace('/[\s\p{Z}\p{C}]+/u', '', $s);
}

/** Liest Metadaten und Kapitelliste. null = Ordner ist kein Buch (z. B. Autorenverzeichnis). */
function readBook(string $dir): ?array
{
    $html = readIndex($dir);
    $meta = readMeta($html);
    $dom = parseHtml(preg_match('/<body\b[^>]*>(.*)/is', $html, $b) ? $b[1] : $html);

    $chapters = [];
    $missing = [];
    foreach ($dom->getElementsByTagName('a') as $a) {
        $href = rawurldecode(preg_replace('/[#?].*$/s', '', trim($a->getAttribute('href'))));
        if (!preg_match('~^[^/\\\\:]+\.html?$~i', $href) || strcasecmp($href, 'index.html') === 0) {
            continue;
        }
        $found = isset($chapters[strtolower($href)]) || isset($missing[$href]) ? null
            : (Source::find("$dir/$href") ?? Source::find("$dir/ $href")); // Es gibt Dateinamen mit Leerzeichen am Anfang.
        if (isset($chapters[strtolower($href)])) {
            continue;
        }
        if ($found === null) {
            $missing[$href] = true;
        } else {
            $chapters[strtolower($href)] = ['file' => basename($found), 'label' => cleanLine($a->textContent)];
        }
    }
    $titlepage = Source::find("$dir/titlepage.html");
    $noMeta = !isset($meta['title']) && !isset($meta['author']) && !isset($meta['booktitle']) && !$titlepage;
    // Autoren- und Infoseiten der Sammlung haben auch ein index.html mit Verweisen.
    if ((!$chapters && !$missing) || ($noMeta && (!str_contains($html, 'Inhaltsverzeichnis') || preg_match('~/(autoren|info)/[^/]+$~i', $dir)))) {
        return null;
    }
    // Titelseite gehört an den Anfang, auch wenn sie im Verzeichnis fehlt.
    if ($titlepage) {
        $title = ['titlepage.html' => $chapters['titlepage.html'] ?? ['file' => basename($titlepage), 'label' => 'Titelseite']];
        $chapters = $title + $chapters;
    }

    $title = $meta['title'][0] ?? null;
    $author = tidyAuthor($meta['author'][0] ?? '');
    if ((!$title || !$author) && isset($chapters['titlepage.html'])) {
        $xp = new DOMXPath(parseHtml(readText($titlepage)));
        $title = $title ?: cleanLine($xp->evaluate('string(//*[@class="title"][1])'));
        $author = $author ?: tidyAuthor($xp->evaluate('string(//*[@class="author"][1])'));
    }
    $title = $title ?: ($meta['booktitle'][0] ?? null);
    if (!$title) {
        // Letzte Möglichkeit: Titel oder erste große Überschrift auf der nach dem Ordner benannten Seite, sonst im ersten Kapitel.
        $first = Source::find("$dir/" . basename($dir) . '.html') ?? ($chapters ? "$dir/" . reset($chapters)['file'] : null);
        if ($first !== null) {
            $ignore = [];
            $xp = new DOMXPath(parseHtml(extractBody(readText($first), $ignore, '')));
            $title = cleanLine($xp->evaluate('string((//*[@class="title"]|//h2)[1])'));
        }
    }
    $slug = '';
    if (preg_match('~"([^"]*autoren/namen/([\w-]+)\.html)"~i', $html, $m)) {
        $slug = $m[2];
        $page = authorPageName(normalizePath("$dir/$m[1]"));
        if ($page !== '') {
            $author = !$author ? $page : (samePerson($author, $page) ? commonName(authorVariants(dirname($dir)), $page) : $author);
        }
    }
    return [
        'dir' => $dir,
        'title' => $title ?: basename($dir),
        'author' => $author ?: 'Unbekannt',
        'authorInSource' => $meta['author'][0] ?? '',
        'authorSort' => authorSort($author ?: '', $slug),
        'lang' => preg_match('/<html\b[^>]*\blang\s*=\s*"([a-z]{2,3}(?:-[a-z0-9]+)*)"/i', $html, $m) ? $m[1] : 'de',
        'meta' => $meta,
        'chapters' => array_values($chapters),
        'missing' => array_keys($missing),
    ];
}

/** Einheitlicher Name von der Autorenseite der Sammlung, '' wenn es keinen eindeutigen gibt. */
function authorPageName(string $path): string
{
    static $cache = [];
    if (!isset($cache[$path])) {
        $file = Source::find($path);
        if ($file === null && Source::$root !== '') {
            Source::list(Source::$root); // Erst sicherstellen, dass die Quelle erreichbar ist.
            $file = Source::find($path);
        }
        $names = [];
        if ($file !== null) {
            preg_match_all('~<h2 class="name">(.*?)</h2>~s', readText($file), $names);
            $names = $names[1];
        }
        $cache[$path] = count($names) === 1
            ? cleanAuthor(cleanLine(html_entity_decode(strip_tags($names[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8')))
            : '';
    }
    return $cache[$path];
}

/** index.html eines Buchs. Gemerkt wird jeweils ein Autorenordner, damit keine Datei zweimal gelesen wird. */
function readIndex(string $dir): string
{
    static $cache = [];
    static $parent = '';
    if (dirname($dir) !== $parent) {
        $cache = [];
        $parent = dirname($dir);
    }
    return $cache[$dir] ??= readText(Source::find("$dir/index.html") ?? "$dir/index.html");
}

/** @return array<string, int> Autorennamen aller Bücher im Autorenordner mit ihrer Häufigkeit */
function authorVariants(string $authorDir): array
{
    static $cache = [];
    if (!isset($cache[$authorDir])) {
        $names = [];
        foreach (subDirs($authorDir) as $dir) {
            if (Source::find("$dir/index.html") !== null) {
                $name = tidyAuthor(readMeta(readIndex($dir))['author'][0] ?? '');
                if ($name !== '') {
                    $names[$name] = ($names[$name] ?? 0) + 1;
                }
            }
        }
        $cache = [$authorDir => $names];
    }
    return $cache[$authorDir];
}

/** Häufigste Schreibweise unter denen, die dieselbe Person meinen; bei Gleichstand die Autorenseite, dann die längere. */
function commonName(array $variants, string $page): string
{
    $best = $page;
    $bestRank = [0, 0, 0];
    foreach ($variants as $name => $count) {
        $name = (string) $name;
        $rank = [$count, (int) ($name === $page), mb_strlen($name)];
        if ($rank > $bestRank && samePerson($name, $page)) {
            [$best, $bestRank] = [$name, $rank];
        }
    }
    // Zwei Fälle, in denen die häufigste Schreibweise der Sammlung ungünstig ist.
    return ['Jean Jaques Rousseau' => 'Jean Jacques Rousseau', 'Casanova' => 'Giacomo Casanova'][$best] ?? $best;
}

/** Behebt Tippreste der Quelle: „Selma Lagerlöf<", „Schiller, Friedrich", „andreas gryphius" */
function tidyAuthor(string $name): string
{
    $name = trim(cleanLine($name), ' <>],');
    if (preg_match('/^([^ ,]+), ([^,]+)$/u', $name, $m) && preg_match('/^\p{Lu}/u', $m[2])
        && !preg_match('/^(der|die|duc|marquis|graf|kronprinz|prinz|könig)\b/iu', $m[2])) {
        $name = "$m[2] $m[1]";
    }
    return $name;
}

/** „Auguste (Luise) Supper geb. Schmitz" → „Auguste Supper", „Weiß, Ferdl" → „Ferdl Weiß" */
function cleanAuthor(string $name): string
{
    $name = preg_replace(['/\([^)]*\)/u', '/(?<=\pL)\[([^]]*)\]/u', '/\[[^]]*\]/u', '/^Dr\. (med|phil|jur)\. /u'], ['', '$1', '', ''], $name);
    $name = trim(cleanLine(preg_replace('/,?\s+(geb|gen)\.\s.*$/u', '', $name)), ' ,');
    return tidyAuthor($name);
}

function foldName(string $s): string
{
    $s = mb_strtolower($s);
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'ø' => 'oe', 'æ' => 'ae', 'å' => 'a', 'é' => 'e', 'è' => 'e',
        'ê' => 'e', 'ë' => 'e', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ç' => 'c', 'č' => 'c', 'ć' => 'c', 'ô' => 'o', 'ó' => 'o', 'ò' => 'o',
        'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ñ' => 'n', 'ń' => 'n', 'š' => 's', 'ś' => 's', 'ž' => 'z',
        'ř' => 'r', 'ł' => 'l', 'ý' => 'y']);
    return trim(preg_replace('/[^a-z]+/', ' ', $s));
}

/**
 * Vorsichtiger Vergleich: true nur, wenn der Nachname passt und die Vornamen sich nicht
 * widersprechen. Pseudonyme, Mitautoren und Herausgeber ergeben false und bleiben so erhalten.
 */
function samePerson(string $book, string $page): bool
{
    // Verschiedene Personen mit fast gleichem Namen, geprüft an der Sammlung.
    if (in_array($book, ['Paul Oskar Höcker', 'Hans Hyan', 'Carl Jakob Burckhardt'], true) && $book !== $page) {
        return false;
    }
    if (preg_match('~[/;&+(),]| [-–] |\b(und|u\.|and|et|hrsg|herausgegeben|bearbeitet|nach|verschiedene)\b~iu', $book)) {
        return false;
    }
    // Vater und Sohn: nur ein ausdrücklicher Widerspruch trennt.
    $suffix = '/,?\s+(d\. ?Ä\w*\.?|d\. ?J\w*\.?|der Ältere|der Jüngere|Vater|père|Sohn|fils)$/iu';
    $gen = fn (string $n) => preg_match($suffix, $n, $m) ? (preg_match('/Ä|Vater|père/iu', $m[1]) ? 1 : 2) : 0;
    if ($gen($book) !== 0 && $gen($book) !== $gen($page)) {
        return false;
    }
    [$book, $page] = preg_replace($suffix, '', [$book, $page]);
    $split = function (string $name): array {
        $words = preg_split('/[\s.]+/u', cleanAuthor($name), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_map(foldName(...), $words);
        $skip = ['', 'von', 'van', 'vom', 'zu', 'zur', 'zum', 'de', 'der', 'den', 'du', 'des', 'la', 'le', 'd', 'graf', 'graefin', 'freiherr', 'freiherrn', 'freyherr',
            'freiin', 'freifrau', 'baron', 'baronin', 'ritter', 'edler', 'fuerst', 'dr', 'prof', 'sir', 'lord', 'lady'];
        $words = array_values(array_filter($words, fn ($w) => !in_array($w, $skip, true)));
        $last = array_pop($words) ?? '';
        return [$last, $words ? explode(' ', implode(' ', $words)) : []];
    };
    [$lastA, $firstA] = $split($book);
    [$lastB, $firstB] = $split($page);
    // Ähnlich geschrieben: Dostojewski/Dostojewskij, Rudolph/Rudolf, Carl/Karl.
    $norm = fn (string $w) => strtr($w, ['ph' => 'f', 'th' => 't', 'ck' => 'k', 'c' => 'k', 'y' => 'i', 'j' => 'i', ' ' => '']);
    $like = function (string $a, string $b) use ($norm): bool {
        [$a, $b] = [$norm($a), $norm($b)];
        $len = min(strlen($a), strlen($b));
        foreach ([['leo', 'lew', 'lev'], ['iulius', 'iules'], ['iohann', 'iohannes', 'ioh'], ['nikolaus', 'nikolai']] as $same) {
            if (in_array($a, $same, true) && in_array($b, $same, true)) {
                return true;
            }
        }
        return $a === $b || ($len >= 4 && $a[0] === $b[0] && levenshtein($a, $b) <= ($len >= 8 ? 2 : 1));
    };
    if ($lastA === '' || $lastB === '') {
        return false;
    }
    $partOf = fn (string $a, string $b) => str_contains($b, ' ') && in_array($a, explode(' ', $b), true) && strlen($a) >= 4;
    if (!$like($lastA, $lastB) && !($firstA && $firstB && ($partOf($lastA, $lastB) || $partOf($lastB, $lastA)))) {
        return false;
    }
    // Jeder Vorname der kürzeren Liste muss der Reihe nach in der längeren vorkommen, ein Kürzel genügt.
    [$short, $long] = count($firstA) <= count($firstB) ? [$firstA, $firstB] : [$firstB, $firstA];
    $pos = 0;
    foreach ($short as $w) {
        while ($pos < count($long)) {
            $o = $long[$pos++];
            if ($like($w, $o) || ((strlen($w) === 1 || strlen($o) === 1 || strlen($w) === 2 || strlen($o) === 2)
                && (str_starts_with($norm($o), $norm($w)) || str_starts_with($norm($w), $norm($o))))) {
                continue 2;
            }
        }
        return false;
    }
    return true;
}

/**
 * „Claude Anet" + Autorenseite „anet" → „Anet, Claude". „Abraham a Sancta Clara" + „abraham"
 * bleibt unverändert. Ohne eindeutigen Treffer null, dann entscheidet Calibre selbst.
 */
function authorSort(string $author, string $slug): ?string
{
    if ($slug === '' || $author === '' || preg_match('~[,/;&]| und ~u', $author)) {
        return null;
    }
    $fold = fn (string $s) => str_replace(' ', '', foldName($s));
    $slug = $fold($slug);
    $words = explode(' ', $author);
    foreach ($words as $i => $word) {
        $w = $fold($word);
        if (strlen($w) >= 3 && strlen($slug) >= 3 && (str_starts_with($slug, $w) || str_starts_with($w, $slug))) {
            return $i === 0 ? $author : implode(' ', array_slice($words, $i)) . ', ' . implode(' ', array_slice($words, 0, $i));
        }
    }
    return null;
}

// ---------------------------------------------------------------- Umwandeln

/** Wandelt den Text eines Kapitels in gültiges XHTML um. */
class ChapterConverter
{
    public DOMDocument $doc;
    public DOMElement $body;
    /** @var array<string, string> ursprüngliche Sprungmarke => ID im EPUB */
    public array $ids = [];
    /** @var array<string, true> */
    public array $classes = [];
    private array $usedIds = [];
    private array $notes = [];

    /** @param callable(string): ?string $image liefert zum src den Pfad im EPUB oder null */
    public function __construct(string $html, private $image, private string $style = 'prosa')
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->body = $this->el('body');
        $this->doc->appendChild($this->body);
        foreach (iterator_to_array(parseHtml($html)->getElementsByTagName('body')) as $body) {
            $this->children($body, $this->body, false, false);
        }
        $this->wrapLooseText();
        // Schleife statt foreach: Anmerkungen können selbst Anmerkungen enthalten.
        for ($i = 0; $i < count($this->notes); $i++) {
            $this->body->appendChild($this->notes[$i]);
        }
        if ($style !== 'prosa') {
            $this->body->setAttribute('class', "style-$style");
        }
        $this->splitVerses();
    }

    /**
     * Jede Verszeile wird ein eigener Block mit hängendem Einzug. Passt sie nicht auf den
     * Bildschirm, ist die Fortsetzung eingerückt und nicht mit einem neuen Vers zu verwechseln.
     */
    private function splitVerses(): void
    {
        $xp = new DOMXPath($this->doc);
        $query = '//*[(local-name()="p" or local-name()="td" or local-name()="div") and .//*[local-name()="br"]]';
        foreach (iterator_to_array($xp->query($query), false) as $e) {
            if (self::hasBlock($e) || !$this->isVerse($e)) {
                continue;
            }
            $original = $e->cloneNode(true);
            $lines = $this->splitAtBreaks($e);
            while ($lines && $this->isBlank(end($lines))) {
                array_pop($lines);
            }
            while ($lines && $this->isBlank($lines[0])) {
                array_shift($lines);
            }
            if (count($lines) < 2) {
                // Das Teilen hat den Inhalt schon herausgelöst, also den Absatz wiederherstellen.
                $e->parentNode->replaceChild($original, $e);
                continue;
            }
            $out = $this->el($e->tagName === 'td' ? 'td' : 'div');
            foreach (iterator_to_array($e->attributes, false) as $attr) {
                $out->setAttribute($attr->nodeName, $attr->nodeValue);
            }
            $out->setAttribute('class', trim($e->getAttribute('class') . ' verse'));
            foreach ($lines as $nodes) {
                $line = $this->el('div', 'zeile');
                $line->append(...($this->isBlank($nodes) ? [$this->doc->createTextNode("\u{A0}")] : $nodes));
                $out->append($line, "\n");
            }
            $e->parentNode->replaceChild($out, $e);
        }
    }

    private function isVerse(DOMElement $e): bool
    {
        $verse = '/(^|\s)(vers|poem|line)(\s|$)/';
        // In Dramen und auf Gedichtseiten sind auch Absätze ohne eigene Klasse Verse.
        if ($this->style !== 'prosa' && $e->tagName !== 'div' && in_array($e->getAttribute('class'), ['', 'left', 'leftmarg'], true)) {
            return true;
        }
        if (preg_match('/(^|\s)(center\w*|right|figure|figcaption|signatur|signature|date|address)(\s|$)/', $e->getAttribute('class'))) {
            return false;
        }
        for ($n = $e; $n instanceof DOMElement && $n !== $this->body; $n = $n->parentNode) {
            if (preg_match($verse, $n->getAttribute('class'))) {
                return true;
            }
        }
        return false;
    }

    /** Hinweis des Konverters. Die Klasse nimmt ihn vom Textvergleich mit der Quelle aus. */
    public function addNotice(string $text): void
    {
        $p = $this->el('p', 'missing-image');
        $p->appendChild($this->doc->createTextNode($text));
        $this->body->appendChild($p);
    }

    /** @param DOMNode[] $nodes */
    private function isBlank(array $nodes): bool
    {
        foreach ($nodes as $n) {
            if (cleanLine($n->textContent) !== '') {
                return false;
            }
            if ($n instanceof DOMElement && ($n->tagName === 'img' || $n->hasAttribute('id') || $n->hasAttribute('title') || $n->getElementsByTagName('*')->length)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Teilt den Inhalt an den <br>. Reicht z. B. eine Kursivstelle über mehrere Zeilen, wird sie mitgeteilt.
     *
     * @return array<DOMNode[]>
     */
    private function splitAtBreaks(DOMElement $e): array
    {
        $lines = [[]];
        foreach (iterator_to_array($e->childNodes, false) as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'br') {
                $lines[] = [];
            } elseif ($child instanceof DOMElement && $child->getElementsByTagName('br')->length) {
                foreach ($this->splitAtBreaks($child) as $i => $part) {
                    $copy = $child->cloneNode(false);
                    if ($i > 0) {
                        $copy->removeAttribute('id');
                        $lines[] = [];
                    }
                    $copy->append(...$part);
                    $lines[count($lines) - 1][] = $copy;
                }
            } else {
                $lines[count($lines) - 1][] = $child;
            }
        }
        return $lines;
    }

    /** Text, der in der Quelle in keinem Absatz steht, bekommt einen. */
    private function wrapLooseText(): void
    {
        $run = [];
        foreach ([...iterator_to_array($this->body->childNodes, false), null] as $node) {
            $inline = $node instanceof DOMText || ($node instanceof DOMElement && !in_array($node->tagName, BLOCK_TAGS, true) && !self::hasBlock($node));
            if ($inline) {
                $run[] = $node;
                continue;
            }
            if (cleanLine(implode('', array_map(fn ($n) => $n->textContent, $run))) !== '') {
                $p = $this->el('p');
                $this->body->insertBefore($p, $run[0]);
                array_map(fn ($n) => $p->appendChild($n), $run);
            }
            $run = [];
        }
    }

    private function el(string $tag, string $class = ''): DOMElement
    {
        $e = $this->doc->createElementNS(XHTML_NS, $tag);
        if ($class !== '') {
            $e->setAttribute('class', $class);
        }
        return $e;
    }

    private function children(DOMNode $from, DOMElement $to, bool $phrasing, bool $inLink): void
    {
        foreach ($from->childNodes as $child) {
            if ($child instanceof DOMText) {
                $to->appendChild($this->doc->createTextNode($child->data));
            } elseif ($child instanceof DOMElement) {
                $this->element($child, $to, $phrasing, $inLink);
            }
        }
    }

    private static function isFootnote(DOMElement $e): bool
    {
        return (bool) preg_match('/(^|\s)footnote(\s|$)/i', $e->getAttribute('class'));
    }

    private static function hasBlock(DOMElement $e): bool
    {
        foreach ($e->childNodes as $c) {
            if ($c instanceof DOMElement && !self::isFootnote($c)
                && (in_array($c->tagName, BLOCK_TAGS, true) || self::hasBlock($c))) {
                return true;
            }
        }
        return false;
    }

    /** @param bool $phrasing true: Umgebung (z. B. Überschrift) erlaubt keine Blockelemente */
    private function element(DOMElement $src, DOMElement $parent, bool $phrasing, bool $inLink): void
    {
        $tag = strtolower($src->tagName);
        if (in_array($tag, DROP_TAGS, true)) {
            return;
        }
        if (self::isFootnote($src)) {
            $this->note($parent, $inLink, 'footnote', fn (DOMElement $to) => $this->children($src, $to, false, false));
            return;
        }
        // Seitenzahlen der Druckausgabe blendet das Original per CSS aus. Hier bleiben sie als
        // unsichtbare Marke erhalten, sonst stünden sie mitten im Satz.
        if ($tag === 'a' && $src->getAttribute('class') === 'pageref' && mb_strlen($page = squash($src->textContent)) <= 12) {
            $mark = $this->el('span');
            $parent->appendChild($mark);
            $this->attributes($src, $mark, '');
            if ($page !== '') {
                $mark->setAttribute('title', $page);
                $mark->setAttributeNS(EPUB_NS, 'epub:type', 'pagebreak');
                $mark->setAttribute('role', 'doc-pagebreak');
            }
            return;
        }
        if ($tag === 'img') {
            $this->img($src, $parent);
            return;
        }
        if ($tag === 'br' || ($tag === 'hr' && $phrasing)) {
            $parent->appendChild($this->el('br'));
            return;
        }

        $map = ['center' => ['div', 'center'], 'font' => ['span', ''], 'nobr' => ['span', ''], 'big' => ['span', 'big'],
            'tt' => ['span', 'tt'], 'strike' => ['s', ''], 'acronym' => ['abbr', ''], 'form' => ['div', ''],
            'fieldset' => ['div', ''], 'address' => ['div', '']];
        $known = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'caption',
            'tr', 'td', 'th', 'blockquote', 'pre', 'hr', 'section', 'article', 'figure', 'figcaption', 'a', 'span', 'i',
            'b', 'em', 'strong', 'u', 's', 'sup', 'sub', 'small', 'code', 'cite', 'q', 'abbr', 'del', 'ins', 'dfn', 'var', 'kbd', 'samp'];
        [$name, $extra] = $map[$tag] ?? [in_array($tag, $known, true) ? $tag : '', ''];
        $block = in_array($tag, BLOCK_TAGS, true);
        $hasBlock = self::hasBlock($src);

        if (in_array($tag, ['tbody', 'thead', 'tfoot'], true) && !$phrasing) {
            $this->structure($src, $parent, 'table', $inLink);
            return;
        }
        if ($name === '') {
            $name = $hasBlock ? 'div' : 'span';
        }
        if ($phrasing && $block) {
            [$name, $extra] = ['span', 'block'];
        } elseif (!$phrasing && $hasBlock && ($name === 'p' || (!$block && $name !== 'a'))) {
            $extra = trim($extra . (in_array($name, ['i', 'em'], true) ? ' g-i' : (in_array($name, ['b', 'strong'], true) ? ' g-b' : '')));
            $name = 'div';
        }

        // Ein Listen- oder Tabellenteil ohne passende Umgebung wird zum einfachen Block.
        $needs = ['li' => ['ul', 'ol'], 'tr' => ['table'], 'td' => ['tr'], 'th' => ['tr'], 'caption' => ['table'],
            'dt' => ['dl'], 'dd' => ['dl'], 'figcaption' => ['figure']];
        if (isset($needs[$name]) && !in_array($parent->tagName, $needs[$name], true)) {
            $name = 'div';
        }

        $href = '';
        if ($tag === 'a') {
            $href = trim($src->getAttribute('href'));
            if ($href === '' || $inLink) {
                $href = '';
                $name = $hasBlock && !$phrasing ? 'div' : 'span';
            }
        }

        $out = $this->el($name);
        $parent->appendChild($out);
        $this->attributes($src, $out, $extra);
        if ($href !== '') {
            $out->setAttribute('href', $href);
            $inLink = true;
        }

        if (in_array($name, ['ul', 'ol', 'dl', 'table', 'tr'], true)) {
            $this->structure($src, $out, $name, $inLink);
        } elseif ($name !== 'hr') {
            $inner = $phrasing || in_array($name, ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre'], true) || (!$block && $name !== 'div' && $name !== 'a');
            $this->children($src, $out, $inner, $inLink);
        }
        if ($name === 'p' && !$out->getElementsByTagName('*')->length && cleanLine($out->textContent) === '') {
            $out->textContent = "\u{A0}";
            $out->setAttribute('class', trim($out->getAttribute('class') . ' leer'));
        }

        // Übersetzungen, die am PC nur als Tooltip erscheinen, werden zu Anmerkungen.
        $title = cleanLine($src->getAttribute('title'));
        if ($title !== '' && ($tag === 'span' || stripos($src->getAttribute('class'), 'tooltip') !== false)) {
            $target = $name === 'span' || !$block ? $parent : $out;
            if (!in_array($target->tagName, ['ul', 'ol', 'dl', 'table', 'tr'], true)) {
                $this->note($target, $inLink && $tag !== 'a', 'tooltip', fn (DOMElement $to) => $to->appendChild($this->doc->createTextNode($title)));
            }
        }
    }

    /** Listen und Tabellen: Kinder, die dort nicht stehen dürfen, bekommen eine passende Hülle. */
    private function structure(DOMElement $src, DOMElement $out, string $type, bool $inLink): void
    {
        $allowed = ['ul' => ['li'], 'ol' => ['li'], 'dl' => ['dt', 'dd'], 'table' => ['tr', 'tbody', 'thead', 'tfoot'], 'tr' => ['td', 'th']][$type];
        $wrapper = null;
        foreach ($src->childNodes as $child) {
            if ($child instanceof DOMText && trim($child->data) === '') {
                if ($wrapper) {
                    $wrapper->appendChild($this->doc->createTextNode($child->data));
                } else {
                    $out->appendChild($this->doc->createTextNode("\n"));
                }
                continue;
            }
            if (!($child instanceof DOMText) && !($child instanceof DOMElement)) {
                continue;
            }
            if ($child instanceof DOMElement) {
                if (in_array($child->tagName, DROP_TAGS, true)) {
                    continue;
                }
                $caption = $type === 'table' && $child->tagName === 'caption' && !$out->getElementsByTagName('*')->length;
                if ($caption || in_array($child->tagName, $allowed, true)) {
                    $wrapper = null;
                    $this->element($child, $out, false, $inLink);
                    continue;
                }
            }
            if (!$wrapper) {
                $wrapper = $this->el(['ul' => 'li', 'ol' => 'li', 'dl' => 'dd', 'table' => 'tr', 'tr' => 'td'][$type]);
                $out->appendChild($wrapper);
                if ($type === 'table') {
                    $wrapper = $wrapper->appendChild($this->el('td'));
                }
            }
            if ($child instanceof DOMText) {
                $wrapper->appendChild($this->doc->createTextNode($child->data));
            } else {
                $this->element($child, $wrapper, false, $inLink);
            }
        }
    }

    private function attributes(DOMElement $src, DOMElement $out, string $extra): void
    {
        $classes = preg_split('/\s+/', $src->getAttribute('class') . ' ' . $extra, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($classes as $c) {
            $this->classes[$c] = true;
        }
        $align = strtolower($src->getAttribute('align'));
        if (in_array($align, ['left', 'right', 'center', 'justify'], true)) {
            $classes[] = $align;
        }
        if ($classes) {
            $out->setAttribute('class', implode(' ', array_unique($classes)));
        }

        // id und name können verschieden sein, beide müssen als Sprungziel erhalten bleiben.
        $names = array_unique(array_filter([$src->getAttribute('id'), $src->tagName === 'a' ? $src->getAttribute('name') : '']));
        foreach ($names as $name) {
            $id = $this->ids[$name] ?? null;
            if ($id === null) {
                $id = preg_replace('/[^A-Za-z0-9_.-]/', '_', $name);
                if (!preg_match('/^[A-Za-z]/', $id)) {
                    $id = "x$id";
                }
                if (!$out->hasAttribute('id')) {
                    $out->setAttribute('id', $id = $this->uniqueId($id));
                } else {
                    $id = $out->getAttribute('id');
                }
                $this->ids[$name] = $id;
            }
        }

        $css = [];
        preg_match_all('/(?:^|;)\s*(text-align|text-indent|font-style|font-weight|font-variant|margin-left|letter-spacing)\s*:\s*(-?[a-z0-9.%-]+)\s*(?=;|$)/i', $src->getAttribute('style'), $m, PREG_SET_ORDER);
        foreach ($m as [, $prop, $value]) {
            $css[] = strtolower("$prop: $value");
        }
        if ($css) {
            $out->setAttribute('style', implode('; ', $css));
        }
        foreach (['colspan', 'rowspan'] as $attr) {
            if (in_array($out->tagName, ['td', 'th'], true) && preg_match('/^[1-9]\d{0,2}$/', $src->getAttribute($attr))) {
                $out->setAttribute($attr, $src->getAttribute($attr));
            }
        }
        if ($out->tagName === 'ol' && preg_match('/^\d+$/', $src->getAttribute('start'))) {
            $out->setAttribute('start', $src->getAttribute('start'));
        }
        if (preg_match('/^[a-z]{2,3}(-[a-z0-9]+)*$/i', $lang = $src->getAttribute('lang'))) {
            $out->setAttribute('lang', $lang);
            $out->setAttribute('xml:lang', $lang);
        }
    }

    public function uniqueId(string $id): string
    {
        $try = $id;
        for ($i = 2; isset($this->usedIds[$try]); $i++) {
            $try = "$id-$i";
        }
        $this->usedIds[$try] = true;
        return $try;
    }

    private function img(DOMElement $src, DOMElement $parent): void
    {
        $alt = cleanLine($src->getAttribute('alt'));
        $path = ($this->image)($src->getAttribute('src'));
        if ($path === null) {
            $out = $this->el('span', 'missing-image');
            $out->appendChild($this->doc->createTextNode($alt === '' ? '[Bild fehlt]' : "[Bild fehlt: $alt]"));
        } else {
            $out = $this->el('img');
            $out->setAttribute('src', "../$path");
            $out->setAttribute('alt', $alt);
        }
        $parent->appendChild($out);
    }

    private function note(DOMElement $parent, bool $inLink, string $kind, callable $fill): void
    {
        $n = count($this->notes) + 1;
        $ref = $this->el($inLink ? 'span' : 'a', "noteref $kind");
        $ref->setAttribute('id', $refId = $this->uniqueId("g2e-ref$n"));
        $noteId = $this->uniqueId("g2e-note$n");
        if (!$inLink) {
            $ref->setAttribute('href', "#$noteId");
            $ref->setAttributeNS(EPUB_NS, 'epub:type', 'noteref');
            $ref->setAttribute('role', 'doc-noteref');
        }
        $ref->appendChild($this->doc->createTextNode("[$n]"));
        $parent->appendChild($ref);

        $aside = $this->el('aside', "note $kind");
        $aside->setAttribute('id', $noteId);
        $aside->setAttributeNS(EPUB_NS, 'epub:type', 'footnote');
        $this->notes[] = $aside;
        $back = $this->el('a', 'backlink');
        $back->setAttribute('href', "#$refId");
        $back->appendChild($this->doc->createTextNode("[$n]"));
        $aside->appendChild($back);
        $aside->appendChild($this->doc->createTextNode(' '));
        $content = $this->el('div', 'note-text');
        $content->setAttribute('style', 'display: inline');
        $aside->appendChild($content);
        $fill($content);
    }

    /**
     * Überschriften h1–h3 für das Inhaltsverzeichnis. Direkt aufeinanderfolgende gleicher Stufe
     * („Erstes Kapitel" / „Die Ankunft") werden zu einem Eintrag.
     *
     * @return array<array{level: int, text: string, id: string}>
     */
    public function headings(): array
    {
        $found = [];
        $prev = null;
        $xp = new DOMXPath($this->doc);
        foreach ($xp->query('//*[local-name()="h1" or local-name()="h2" or local-name()="h3"]') as $h) {
            if (preg_match('/(^|\s)(author|subtitle)(\s|$)/', $h->getAttribute('class'))) {
                continue;
            }
            $text = '';
            foreach ($xp->query('.//text()[not(ancestor::*[contains(@class,"noteref")])] | .//*[local-name()="br"]', $h) as $t) {
                $text .= $t instanceof DOMText ? $t->data : ' ';
            }
            $text = cleanLine($text);
            if ($text === '') {
                continue;
            }
            $level = (int) substr($h->tagName, 1);
            $before = $h->previousSibling;
            while ($before instanceof DOMText && trim($before->data) === '') {
                $before = $before->previousSibling;
            }
            if ($prev && $before === $prev && $found[count($found) - 1]['level'] === $level) {
                $found[count($found) - 1]['text'] .= " – $text";
            } else {
                if (!$h->hasAttribute('id')) {
                    $h->setAttribute('id', $this->uniqueId('g2e-h' . (count($found) + 1)));
                }
                $found[] = ['level' => $level, 'text' => $text, 'id' => $h->getAttribute('id')];
            }
            $prev = $h;
        }
        return $found;
    }

    /** @param callable(string): ?string $resolve */
    public function resolveLinks(callable $resolve): void
    {
        foreach (iterator_to_array($this->doc->getElementsByTagName('a')) as $a) {
            if (preg_match('/(^|\s)(noteref|backlink)(\s|$)/', $a->getAttribute('class'))) {
                continue;
            }
            $href = $resolve($a->getAttribute('href'));
            if ($href !== null) {
                $a->setAttribute('href', $href);
                continue;
            }
            // Ziel gibt es im EPUB nicht: Text behalten, Verweis entfernen.
            while ($a->firstChild) {
                $a->parentNode->insertBefore($a->firstChild, $a);
            }
            if ($a->hasAttribute('id')) {
                $mark = $this->el('span');
                $mark->setAttribute('id', $a->getAttribute('id'));
                $a->parentNode->insertBefore($mark, $a);
            }
            $a->parentNode->removeChild($a);
        }
    }

    public function toXhtml(string $title, string $lang): string
    {
        return xhtmlPage($title, $lang, $this->doc->saveXML($this->body));
    }
}

function xhtmlPage(string $title, string $lang, string $body): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<!DOCTYPE html>\n"
        . '<html xmlns="' . XHTML_NS . '" xmlns:epub="' . EPUB_NS . '" lang="' . x($lang) . '" xml:lang="' . x($lang) . '">'
        . '<head><title>' . x($title) . '</title><link rel="stylesheet" type="text/css" href="../style.css"/></head>'
        . "\n$body\n</html>\n";
}

function x(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** Sammelt die Bilder eines Buchs. */
class ImageStore
{
    /** @var array<string, array{path: string, mime: string, data: string}> */
    public array $images = [];

    public function __construct(private string $dir, private array &$warnings)
    {
    }

    public function add(string $src): ?string
    {
        $file = str_replace('\\', '/', rawurldecode(preg_replace('/[?#].*$/s', '', trim($src))));
        $real = $file === '' || preg_match('~^([a-z]+:|/)~i', $file) ? null : Source::find(normalizePath("$this->dir/$file"));
        if ($real === null && ($real = $this->similar($file)) !== null) {
            if (!isset($this->images[$real])) {
                $this->warnings[] = "Bild $src gibt es nicht, stattdessen verwendet: " . basename($real);
            }
        }
        if ($real === null || Source::isDir($real)) {
            $this->warnings[] = "Bild fehlt: $src";
            return null;
        }
        if (isset($this->images[$real])) {
            return $this->images[$real]['path'];
        }
        $data = Source::read($real);
        $info = @getimagesizefromstring($data) ?: [0, 0];
        $mime = $info['mime'] ?? '';
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mime] ?? null;
        if ($ext === null && function_exists('imagecreatefromstring') && ($gd = @imagecreatefromstring($data))) {
            ob_start();
            imagepng($gd);
            [$data, $mime, $ext] = [ob_get_clean(), 'image/png', 'png'];
        }
        if ($ext === null) {
            $this->warnings[] = "Bildformat nicht unterstützt: $src";
            return null;
        }
        $path = sprintf('images/img%04d.%s', count($this->images) + 1, $ext);
        $this->images[$real] = ['path' => $path, 'mime' => $mime, 'data' => $data,
            'size' => [$info[0], $info[1]], 'name' => basename($real)];
        return $path;
    }

    /**
     * Falsch geschriebene Bildverweise der Sammlung: gleicher Name mit anderer Endung, mit anderer
     * Anzahl führender Nullen oder im Bilderordner des Buchs statt in einem anderen Buch.
     */
    private function similar(string $file): ?string
    {
        if ($file === '' || preg_match('~^([a-z]+:|/)~i', $file)) {
            return null;
        }
        $key = fn (string $name): string => preg_replace('/(?<!\d)0+(?=\d)/', '', mb_strtolower(pathinfo($name, PATHINFO_FILENAME)));
        foreach (array_unique([dirname(normalizePath("$this->dir/$file")), "$this->dir/bilder"]) as $dir) {
            $dir = Source::find($dir);
            if ($dir === null || !Source::isDir($dir)) {
                continue;
            }
            $hits = array_filter(Source::list($dir), fn ($n) => preg_match('/\.(gif|jpe?g|png|webp)$/i', $n) && $key($n) === $key(basename($file)));
            if (count($hits) === 1) {
                return "$dir/" . reset($hits);
            }
        }
        return null;
    }

    /**
     * Erstes echtes Titelbild. Verlagslogos und Zierlinien sind zu klein oder quer. Ohne eigene
     * Titelseite zählt nur ein Bild, das auch so heißt, sonst würde eine Illustration zum Cover.
     */
    public function findCover(bool $isTitlepage): ?string
    {
        foreach ($this->images as $img) {
            [$w, $h] = $img['size'];
            if ($w >= 150 && $h >= 250 && $h > $w && $h < 3 * $w && ($isTitlepage || preg_match('/titel|title|cover|front|umschlag/i', $img['name']))) {
                return $img['path'];
            }
        }
        return null;
    }
}

// ---------------------------------------------------------------- Cover

/** Schriftdatei für erzeugte Cover, null wenn keine gefunden wird. */
function coverFont(bool $bold): ?string
{
    $windows = str_replace('\\', '/', getenv('SystemRoot') ?: 'C:/Windows') . '/Fonts';
    $fonts = $bold
        ? ["$windows/georgiab.ttf", "$windows/timesbd.ttf", '/usr/share/fonts/truetype/dejavu/DejaVuSerif-Bold.ttf', '/usr/share/fonts/dejavu/DejaVuSerif-Bold.ttf',
            '/usr/local/share/fonts/dejavu/DejaVuSerif-Bold.ttf', '/System/Library/Fonts/Supplemental/Georgia Bold.ttf']
        : ["$windows/georgia.ttf", "$windows/times.ttf", '/usr/share/fonts/truetype/dejavu/DejaVuSerif.ttf', '/usr/share/fonts/dejavu/DejaVuSerif.ttf',
            '/usr/local/share/fonts/dejavu/DejaVuSerif.ttf', '/System/Library/Fonts/Supplemental/Georgia.ttf'];
    foreach ($fonts as $font) {
        if (is_file($font)) {
            return $font;
        }
    }
    return null;
}

function canMakeCovers(): bool
{
    return function_exists('imagettftext') && coverFont(true) !== null && coverFont(false) !== null;
}

/**
 * Bricht Text um und wählt die größte Schrift, mit der er in das Feld passt.
 *
 * @return array{0: string[], 1: int} Zeilen und Schriftgröße
 */
function fitText(string $text, string $font, int $width, int $height, int $max, int $min): array
{
    $measure = function (string $s, int $size) use ($font): int {
        $box = imagettfbbox($size, 0, $font, $s);
        return $box[2] - $box[0];
    };
    for ($size = $max; ; $size -= 2) {
        $lines = [];
        $line = '';
        $fits = true;
        // Nach Bindestrichen darf umbrochen werden.
        foreach (preg_split('/ |(?<=\pL-)(?=\pL)/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) as [$word, $offset]) {
            $glue = $offset > 0 && $text[$offset - 1] === ' ' ? ' ' : '';
            if ($line !== '' && $measure($line . $glue . $word, $size) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $line === '' ? $word : $line . $glue . $word;
            }
            $fits = $fits && $measure($line, $size) <= $width;
        }
        $lines[] = $line;
        if ($fits && count($lines) * $size * 1.5 <= $height) {
            return [$lines, $size];
        }
        if ($size <= $min) {
            break;
        }
    }
    // Überlange Titel: kürzen, einzelne überlange Wörter hart kürzen.
    $keep = max(1, (int) floor($height / ($size * 1.5)));
    if (count($lines) > $keep) {
        $lines = array_slice($lines, 0, $keep);
        $lines[$keep - 1] .= ' …';
    }
    foreach ($lines as &$l) {
        while (mb_strlen($l) > 2 && $measure($l, $size) > $width) {
            $l = rtrim(mb_substr($l, 0, -2), ' …') . '…';
        }
    }
    return [$lines, $size];
}

/** Schlichtes Cover: Autor und Titel auf hellem Feld, Rahmenfarbe je Autor. Auch in Graustufen gut lesbar. */
function makeCover(string $author, string $title): ?string
{
    if (!canMakeCovers()) {
        return null;
    }
    [$w, $h] = [900, 1350];
    $img = imagecreatetruecolor($w, $h);
    $palette = [[38, 70, 83], [94, 48, 35], [52, 78, 65], [88, 47, 74], [40, 54, 98], [112, 66, 20], [70, 70, 70], [110, 30, 40]];
    [$r, $g, $b] = $palette[crc32($author) % count($palette)];
    $frame = imagecolorallocate($img, $r, $g, $b);
    $paper = imagecolorallocate($img, 247, 243, 233);
    $ink = imagecolorallocate($img, 25, 25, 25);
    imagefilledrectangle($img, 0, 0, $w, $h, $frame);
    imagefilledrectangle($img, 60, 60, $w - 61, $h - 61, $paper);
    imagesetthickness($img, 4);
    imagerectangle($img, 82, 82, $w - 83, $h - 83, $frame);

    $draw = function (array $lines, int $size, string $font, int $top, int $height, int $color) use ($img, $w): void {
        $step = $size * 1.5;
        $y = $top + ($height - count($lines) * $step) / 2 + $size * 1.2;
        foreach ($lines as $line) {
            $box = imagettfbbox($size, 0, $font, $line);
            imagettftext($img, $size, 0, (int) (($w - ($box[2] - $box[0])) / 2 - $box[0]), (int) $y, $color, $font, $line);
            $y += $step;
        }
    };
    $regular = coverFont(false);
    $bold = coverFont(true);
    if ($author !== 'Unbekannt') {
        [$lines, $size] = fitText($author, $regular, 640, 230, 44, 20);
        $draw($lines, $size, $regular, 130, 230, $ink);
        imagefilledrectangle($img, $w / 2 - 70, 385, $w / 2 + 70, 389, $frame);
    }
    [$lines, $size] = fitText($title, $bold, 660, 640, 68, 24);
    $draw($lines, $size, $bold, 420, 640, $ink);
    imagettftext($img, 20, 0, (int) (($w - (imagettfbbox(20, 0, $regular, 'Projekt Gutenberg-DE')[2])) / 2), $h - 130, $frame, $regular, 'Projekt Gutenberg-DE');

    imagetruecolortopalette($img, false, 32);
    ob_start();
    imagepng($img, null, 9);
    return ob_get_clean();
}

/**
 * HTML-Dateien mit eigenem Text, die in keinem Verzeichnis stehen. Kopien der Titelseite und
 * anderer Kapitel sind in der Sammlung normal und fallen weg.
 *
 * @param array<string, true> $bodies Texte der verzeichneten Kapitel
 * @return array<array{file: string, label: string, front: bool}>
 */
function unlistedPages(array $book, array $bodies): array
{
    $listed = array_map(fn ($c) => strtolower($c['file']), $book['chapters']);
    $hasTitle = in_array('titlepage.html', array_map(trim(...), $listed), true);
    $pages = [];
    foreach (Source::list($book['dir']) as $name) {
        if (!preg_match('/\.html$/i', $name) || strcasecmp($name, 'index.html') === 0 || str_contains($name, '_-_') || in_array(strtolower($name), $listed, true)) {
            continue;
        }
        $page = readText("{$book['dir']}/$name");
        $ignore = [];
        $text = plainText(extractBody($page, $ignore, $name));
        if ($text === '' || isset($bodies[$text])) {
            continue;
        }
        $bodies[$text] = true;
        // Die Seite mit dem Namen des Ordners ist der Einstieg ins Buch, also seine Titelseite.
        $next = preg_match('~href="([^"]+)">weiter~i', $page, $m) ? strtolower($m[1]) : '';
        $front = (!$hasTitle || $next === 'titlepage.html') && strcasecmp($name, basename($book['dir']) . '.html') === 0;
        $pages[strtolower($name)] = ['file' => $name, 'label' => $front ? 'Titelseite' : (readMeta($page)['title'][0] ?? ''), 'front' => $front, 'next' => $next];
    }
    // Zusammengehörige Seiten in Lesereihenfolge: Wer auf eine andere „weiter" zeigt, steht vor ihr.
    $sorted = [];
    $visit = function (string $key) use (&$visit, &$sorted, &$pages): void {
        $p = $pages[$key];
        unset($pages[$key]);
        foreach ($pages as $k => $other) {
            if ($other['next'] === $key && isset($pages[$k])) {
                $visit($k);
            }
        }
        unset($p['next']);
        $sorted[] = $p;
    };
    while ($pages) {
        $visit(array_key_first($pages));
    }
    return $sorted;
}

// ---------------------------------------------------------------- EPUB schreiben

/**
 * Wandelt ein Buch um und schreibt es nach $target.
 *
 * @return string[] Warnungen
 */
function convertBook(array $book, string $target, string $signature): array
{
    $warnings = array_map(fn ($f) => "Kapitel fehlt in der Sammlung: $f", $book['missing']);
    $images = new ImageStore($book['dir'], $warnings);
    $chapters = [];
    $byName = [];
    $cover = null;
    $bodies = [];
    $load = function (array $info) use ($book, &$warnings, $images): array {
        $page = readText("{$book['dir']}/{$info['file']}");
        $source = extractBody($page, $warnings, $info['file']);
        // Projekt Gutenberg unterscheidet Prosa-, Gedicht- und Dramenseiten nur über das Stylesheet.
        $style = preg_match('~css/(poem|drama)\.css~i', $page, $m) ? strtolower($m[1]) : 'prosa';
        $conv = new ChapterConverter($source, $images->add(...), $style);
        $isTitle = !empty($info['front']) || strcasecmp(trim($info['file']), 'titlepage.html') === 0;
        return $info + ['conv' => $conv, 'source' => plainText($source), 'isTitle' => $isTitle, 'headings' => $isTitle ? [] : $conv->headings()];
    };

    foreach ($book['chapters'] as $i => $info) {
        $chapters[] = $load($info);
        if ($i === 0) {
            $cover = $images->findCover($chapters[0]['isTitle']);
        }
        $bodies[$chapters[$i]['source']] = true;
        if ($chapters[$i]['source'] === '' && !$chapters[$i]['conv']->body->getElementsByTagName('img')->length) {
            $warnings[] = "{$info['file']}: Kapitel ist leer";
            $chapters[$i]['conv']->addNotice('[Diese Seite ist in der Sammlung leer.]');
        }
    }

    foreach (unlistedPages($book, $bodies) as $info) {
        if ($info['front']) {
            array_unshift($chapters, $load($info));
            $cover ??= $images->findCover(true);
        } else {
            $chapters[] = $load($info);
        }
        $warnings[] = "{$info['file']} steht nicht im Inhaltsverzeichnis, wurde " . ($info['front'] ? 'als Titelseite' : 'am Ende') . ' eingefügt';
    }
    foreach ($chapters as $i => $ch) {
        $chapters[$i]['path'] = sprintf('text/%04d.xhtml', $i + 1);
        $byName[strtolower(pathinfo(trim($ch['file']), PATHINFO_FILENAME))] = $i;
    }

    $files = [];
    $toc = [];
    $level = 3;
    foreach ($chapters as $i => $ch) {
        /** @var ChapterConverter $conv */
        $conv = $ch['conv'];
        $conv->resolveLinks(function (string $href) use ($chapters, $byName, $i): ?string {
            if (preg_match('~^(https?://|mailto:)~i', $href)) {
                return filter_var($href, FILTER_VALIDATE_URL) ? $href : null;
            }
            [$file, $anchor] = array_pad(explode('#', $href, 2), 2, '');
            $anchor = rawurldecode($anchor);
            if ($file === '') {
                if (isset($chapters[$i]['conv']->ids[$anchor])) {
                    return '#' . $chapters[$i]['conv']->ids[$anchor];
                }
                // Projekt Gutenberg verweist teils mit „#fabpar21" auf die Datei fabpar21.html.
                $t = $byName[strtolower($anchor)] ?? null;
                return $t === null ? null : basename($chapters[$t]['path']);
            }
            if (!preg_match('~^[^/\\\\:]+\.html?$~i', $file)) {
                return null;
            }
            $t = $byName[strtolower(pathinfo(rawurldecode($file), PATHINFO_FILENAME))] ?? null;
            if ($t === null) {
                return null;
            }
            $id = $chapters[$t]['conv']->ids[$anchor] ?? '';
            return basename($chapters[$t]['path']) . ($id === '' ? '' : "#$id");
        });

        $entries = $ch['headings'];
        $label = $ch['isTitle'] ? 'Titelseite' : ($ch['label'] ?: 'Ohne Titel');
        if ($entries) {
            $level = $entries[count($entries) - 1]['level'];
        } else {
            $entries = [['level' => $ch['isTitle'] ? 1 : $level, 'text' => $label, 'id' => '']];
        }
        foreach ($entries as $k => $entry) {
            $toc[] = ['level' => $ch['isTitle'] ? 99 : $entry['level'], 'text' => $entry['text'],
                'href' => $ch['path'] . ($k === 0 ? '' : '#' . $entry['id'])];
        }

        $files[$ch['path']] = $conv->toXhtml($entries[0]['text'], $book['lang']);
        if (($error = compareText($ch['source'], $files[$ch['path']])) !== null) {
            $warnings[] = "{$ch['file']}: TEXTABWEICHUNG, $error";
        }
        foreach (array_keys($conv->classes) as $class) {
            if (!preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', STYLESHEET)) {
                $GLOBALS['g2eUnknownClasses'][$class] = ($GLOBALS['g2eUnknownClasses'][$class] ?? 0) + 1;
            }
        }
    }

    if ($cover === null && ($data = makeCover($book['author'], $book['title'])) !== null) {
        $cover = 'images/cover.png';
        $images->images['cover'] = ['path' => $cover, 'mime' => 'image/png', 'data' => $data];
    }
    writeEpub($target, $book, $files, $images->images, $cover, nestToc($toc), $signature);
    return $warnings;
}

/** Verschachtelt die flache Liste anhand der Überschriftenstufen. */
function nestToc(array $flat): array
{
    $root = ['children' => []];
    $stack = [[0, &$root]];
    foreach ($flat as $item) {
        while (count($stack) > 1 && $stack[count($stack) - 1][0] >= $item['level']) {
            array_pop($stack);
        }
        $parent = &$stack[count($stack) - 1][1];
        $parent['children'][] = ['text' => $item['text'], 'href' => $item['href'], 'children' => []];
        $node = &$parent['children'][count($parent['children']) - 1];
        $stack[] = [$item['level'], &$node];
        unset($parent, $node);
    }
    return $root['children'];
}

function navList(array $nodes): string
{
    $out = '<ol>';
    foreach ($nodes as $n) {
        $out .= "\n<li><a href=\"../" . x($n['href']) . '">' . x($n['text']) . '</a>' . ($n['children'] ? navList($n['children']) : '') . '</li>';
    }
    return $out . '</ol>';
}

function ncxPoints(array $nodes, int &$n): string
{
    $out = '';
    foreach ($nodes as $node) {
        $n++;
        $out .= "\n<navPoint id=\"n$n\" playOrder=\"$n\"><navLabel><text>" . x($node['text']) . '</text></navLabel><content src="' . x($node['href']) . '"/>'
            . ncxPoints($node['children'], $n) . '</navPoint>';
    }
    return $out;
}

function writeEpub(string $target, array $book, array $files, array $images, ?string $cover, array $toc, string $signature): void
{
    $meta = $book['meta'];
    $hash = sha1($book['author'] . "\n" . $book['title'] . "\n" . sourceName($book['dir']));
    $uuid = sprintf('urn:uuid:%s-%s-5%s-a%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), substr($hash, 17, 3), substr($hash, 20, 12));
    $lang = $book['lang'];

    $md = '<dc:identifier id="uid">' . $uuid . '</dc:identifier>'
        . "\n<dc:title>" . x($book['title']) . '</dc:title>'
        . "\n<dc:language>" . x($lang) . '</dc:language>'
        . "\n<dc:creator id=\"author\">" . x($book['author']) . '</dc:creator>'
        . '<meta refines="#author" property="role" scheme="marc:relators">aut</meta>';
    if ($book['authorSort']) {
        $md .= '<meta refines="#author" property="file-as">' . x($book['authorSort']) . '</meta>';
    }
    foreach ($meta['translator'] ?? [] as $i => $name) {
        $md .= "\n<dc:contributor id=\"trl$i\">" . x($name) . "</dc:contributor><meta refines=\"#trl$i\" property=\"role\" scheme=\"marc:relators\">trl</meta>";
    }
    if (isset($meta['publisher'])) {
        $md .= "\n<dc:publisher>" . x($meta['publisher'][0]) . '</dc:publisher>';
    }
    if (preg_match('/\b(1[4-9]|20)\d\d\b/', $meta['year'][0] ?? $meta['firstpub'][0] ?? '', $y)) {
        $md .= "\n<dc:date>$y[0]</dc:date>";
    }
    if (isset($meta['type'])) {
        $types = ['fable' => 'Fabel', 'fiction' => 'Belletristik', 'tractate' => 'Traktat', 'sketch' => 'Skizze', 'poem' => 'Lyrik',
            'poetry' => 'Lyrik', 'drama' => 'Drama', 'comedy' => 'Komödie', 'tragedy' => 'Tragödie', 'novelette' => 'Novelle',
            'narrative' => 'Erzählung', 'fairy' => 'Märchen', 'legend' => 'Sage', 'essay' => 'Essay', 'letter' => 'Brief',
            'autobio' => 'Autobiographie', 'biography' => 'Biographie', 'aphorism' => 'Aphorismen', 'anthology' => 'Anthologie'];
        foreach (array_unique($meta['type']) as $type) {
            $md .= "\n<dc:subject>" . x($types[strtolower($type)] ?? $type) . '</dc:subject>';
        }
    }
    $md .= "\n<dc:source>Projekt Gutenberg-DE</dc:source>";
    if (isset($meta['firstpub'])) {
        $md .= "\n<dc:description>Zuerst erschienen: " . x($meta['firstpub'][0]) . '</dc:description>';
    }
    $md .= "\n<meta property=\"dcterms:modified\">" . gmdate('Y-m-d\TH:i:s\Z') . '</meta>';

    $manifest = '<item id="nav" href="text/nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>'
        . '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/><item id="css" href="style.css" media-type="text/css"/>';
    $spine = '';
    foreach (array_keys($files) as $i => $path) {
        $manifest .= "\n<item id=\"c$i\" href=\"$path\" media-type=\"application/xhtml+xml\"/>";
        $spine .= "<itemref idref=\"c$i\"/>";
    }
    foreach (array_values($images) as $i => $img) {
        $isCover = $img['path'] === $cover;
        $manifest .= "\n<item id=\"img$i\" href=\"{$img['path']}\" media-type=\"{$img['mime']}\"" . ($isCover ? ' properties="cover-image"' : '') . '/>';
        if ($isCover) {
            $md .= "\n<meta name=\"cover\" content=\"img$i\"/>";
        }
    }
    $opf = '<?xml version="1.0" encoding="UTF-8"?>' . "\n<!-- $signature -->\n"
        . '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">'
        . "\n<metadata xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\n$md\n</metadata>\n<manifest>\n$manifest\n</manifest>\n<spine toc=\"ncx\">$spine</spine>\n</package>\n";

    $n = 0;
    $points = ncxPoints($toc, $n);
    $ncx = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1"><head><meta name="dtb:uid" content="' . $uuid . '"/></head>'
        . '<docTitle><text>' . x($book['title']) . "</text></docTitle><navMap>$points</navMap></ncx>";
    $nav = xhtmlPage('Inhaltsverzeichnis', $lang, '<body><nav epub:type="toc" id="toc"><h2>Inhaltsverzeichnis</h2>' . navList($toc) . '</nav></body>');
    $container = '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
        . '<rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>';

    if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0777, true)) {
        throw new BookException('Ordner nicht anlegbar: ' . dirname($target));
    }
    // Erst nebenan fertig schreiben: Ein Abbruch hinterlässt so kein halbes EPUB.
    $tmp = "$target.tmp";
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new BookException("EPUB nicht schreibbar: $tmp");
    }
    $zip->addFromString('mimetype', 'application/epub+zip');
    $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
    $zip->addFromString('META-INF/container.xml', $container);
    $zip->addFromString('OEBPS/content.opf', $opf);
    $zip->addFromString('OEBPS/toc.ncx', $ncx);
    $zip->addFromString('OEBPS/style.css', STYLESHEET);
    $zip->addFromString('OEBPS/text/nav.xhtml', $nav);
    foreach ($files as $path => $data) {
        $zip->addFromString("OEBPS/$path", $data);
    }
    foreach ($images as $img) {
        $zip->addFromString("OEBPS/{$img['path']}", $img['data']);
        $zip->setCompressionName("OEBPS/{$img['path']}", ZipArchive::CM_STORE);
    }
    if (!$zip->close() || !rename($tmp, $target)) {
        @unlink($tmp);
        throw new BookException("EPUB nicht schreibbar: $target");
    }
}

// ---------------------------------------------------------------- Textprüfung

/**
 * Vergleicht den Quelltext Zeichen für Zeichen mit dem fertigen Kapitel. Fußnoten werden dafür
 * an ihre ursprüngliche Stelle zurückgesetzt, ergänzte Teile (Nummern, Tooltips) ausgeblendet.
 *
 * @return ?string null, wenn alles übereinstimmt
 */
function compareText(string $expected, string $xhtml): ?string
{
    $dom = new DOMDocument();
    if (!@$dom->loadXML($xhtml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
        return 'erzeugtes XHTML ist ungültig';
    }
    $xp = new DOMXPath($dom);
    $notes = [];
    foreach ($xp->query('//*[local-name()="aside" and starts-with(@class,"note ")]') as $aside) {
        $notes[str_replace('note', 'ref', $aside->getAttribute('id'))] = $aside;
    }
    $walk = function (DOMNode $node) use (&$walk, $notes): string {
        $out = '';
        foreach ($node->childNodes as $c) {
            if ($c instanceof DOMText) {
                $out .= $c->data;
            } elseif ($c instanceof DOMElement) {
                $class = $c->getAttribute('class');
                if ($class === 'pageref' && $c->hasAttribute('title')) {
                    $out .= $c->getAttribute('title');
                } elseif (str_starts_with($class, 'noteref ')) {
                    $out .= $class === 'noteref footnote' ? $walk($notes[$c->getAttribute('id')]->lastChild) : '';
                } elseif ($class !== 'missing-image' && !($c->tagName === 'aside' && str_starts_with($class, 'note '))) {
                    $out .= $walk($c);
                }
            }
        }
        return $out;
    };
    $actual = squash($walk($dom->getElementsByTagName('body')->item(0)));
    if ($actual === $expected) {
        return null;
    }
    $pos = strspn($actual ^ $expected, "\0");
    return sprintf('Quelle %d Zeichen, EPUB %d Zeichen, ab „%s"', mb_strlen($expected), mb_strlen($actual), mb_strcut($expected, $pos, 60));
}

// ---------------------------------------------------------------- Sammlung

/**
 * Unterordner. Namen mit bekannter Dateiendung werden gar nicht erst abgefragt.
 *
 * @return string[]
 */
function subDirs(string $dir): array
{
    $dirs = [];
    foreach (Source::list($dir) as $name) {
        if ($name[0] !== '.' && !preg_match('/\.(html?|gif|jpe?g|png|css|js|epub|mobi|pdf|txt|zip|ico)$/i', $name) && Source::isDir("$dir/$name")) {
            $dirs[] = "$dir/$name";
        }
    }
    return $dirs;
}

/** Kurzname wie „abraham/fabeln", unabhängig davon, mit welchem Oberordner gestartet wurde. */
function sourceName(string $dir): string
{
    $real = str_replace('\\', '/', realpath($dir) ?: $dir);
    return implode('/', array_slice(explode('/', $real), -2));
}

function safeName(string $s, int $max = 90): string
{
    $s = strtr($s, ['/' => '-', '\\' => '-', ':' => ' -', '"' => "'", '*' => '', '?' => '', '<' => '', '>' => '', '|' => '-']);
    $s = rtrim(trim(mb_substr(cleanLine($s), 0, $max)), '. ');
    if ($s === '' || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $s)) {
        $s = "_$s";
    }
    return $s;
}

function signature(array $book): string
{
    $state = G2E_VERSION;
    $files = [];
    $stack = [''];
    while ($stack) {
        $sub = array_pop($stack);
        foreach (Source::list($book['dir'] . $sub) as $name) {
            if (str_contains($name, '_-_')) {
                continue; // Ausgabe der älteren Skripte
            }
            $path = "{$book['dir']}$sub/$name";
            $stat = Source::attempt(fn () => stat($path), $path);
            if (($stat['mode'] & 0170000) === 0040000) {
                $stack[] = "$sub/$name";
            } else {
                $files[] = "$sub/$name|{$stat['size']}|{$stat['mtime']}";
            }
        }
    }
    sort($files);
    return 'gutenberg2epub source=' . sha1(sourceName($book['dir'])) . ' state=' . sha1($state . implode("\n", $files));
}

/** Signatur eines vorhandenen EPUBs, '' wenn es nicht von diesem Skript stammt. */
function existingSignature(string $path): string
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        return '';
    }
    $opf = (string) $zip->getFromName('OEBPS/content.opf', 400);
    $zip->close();
    return preg_match('/<!-- (gutenberg2epub source=\w+ state=\w+) -->/', $opf, $m) ? $m[1] : '';
}

/** Sucht einen freien oder schon zu diesem Buch gehörenden Dateinamen. */
function chooseTarget(array $book, string $output, string $signature, array $taken): string
{
    [, $source] = explode(' ', $signature);
    $base = "$output/" . safeName($book['author'], 60) . '/' . safeName($book['author'] . ' - ' . $book['title']);
    // Gleicher Autor und Titel, anderes Buch: Ordnername anhängen statt überschreiben.
    foreach (['', ' (' . safeName(basename($book['dir'])) . ')', ' (' . safeName(str_replace('/', '-', sourceName($book['dir']))) . ')'] as $suffix) {
        $try = "$base$suffix.epub";
        if (!isset($taken[mb_strtolower($try)]) && (!is_file($try) || str_contains(existingSignature($try), " $source "))) {
            return $try;
        }
    }
    throw new BookException("Dateiname schon durch eine fremde Datei belegt: $base.epub");
}

function duration(float $seconds): string
{
    $min = (int) ceil($seconds / 60);
    return $min < 60 ? "$min min" : intdiv($min, 60) . ' h ' . $min % 60 . ' min';
}

/**
 * Arbeitet die Sammlung Ordner für Ordner ab. Das Protokoll wird laufend fortgeschrieben, damit
 * nach einem Abbruch nichts fehlt; ein neuer Lauf hängt einen neuen Abschnitt an.
 *
 * @return array{ok: int, skipped: int, warned: int, failed: int}
 */
function convertCollection(string $input, string $output, bool $force = false, ?callable $say = null): array
{
    $say ??= function (string $line): void {
    };
    $stats = ['ok' => 0, 'skipped' => 0, 'warned' => 0, 'failed' => 0];
    $GLOBALS['g2eUnknownClasses'] = [];
    if (!is_dir($output) && !@mkdir($output, 0777, true)) {
        throw new BookException("Ausgabeordner nicht anlegbar: $output");
    }
    $logFile = "$output/protokoll.txt";
    $log = function (string $text) use ($logFile): void {
        file_put_contents($logFile, "$text\n", FILE_APPEND);
    };
    $log((is_file($logFile) ? "\n" : '') . '=== Lauf vom ' . date('d.m.Y H:i') . "  $input");

    Source::$root = $input;
    Source::$say = $say;
    $taken = [];
    $aborted = null;
    $workTime = 0.0;
    $workedDirs = 0;
    try {
        // Der Startordner selbst kann ein Buch sein, sonst zählt jeder Unterordner als ein Schritt.
        $steps = array_merge([$input], subDirs($input));
        $isRoot = true;
        foreach ($steps as $i => $step) {
            $started = microtime(true);
            $before = $stats['ok'];
            $stack = [$step];
            while ($stack) {
                $dir = array_pop($stack);
                $book = null;
                try {
                    $index = Source::find("$dir/index.html");
                    $book = $index ? readBook($dir) : null;
                    if ($book === null) {
                        if ($index) {
                            $log("KEIN BUCH  $dir");
                        }
                        if (!$isRoot) {
                            array_push($stack, ...array_reverse(subDirs($dir)));
                        }
                        continue;
                    }
                    $signature = signature($book);
                    $target = chooseTarget($book, $output, $signature, $taken);
                    $taken[mb_strtolower($target)] = true;
                    if (!$force && is_file($target) && existingSignature($target) === $signature) {
                        $stats['skipped']++;
                        continue;
                    }
                    $warnings = convertBook($book, $target, $signature);
                    if ($book['author'] !== $book['authorInSource']) {
                        $log("AUTOR      $dir\n           " . ($book['authorInSource'] ?: '(leer)') . " → {$book['author']}");
                    }
                    $stats['ok']++;
                    $eta = $workedDirs >= 5 ? ', noch ca. ' . duration($workTime / $workedDirs * (count($steps) - $i)) : '';
                    $say('[Ordner ' . max(1, $i) . '/' . max(1, count($steps) - 1) . "$eta] " . basename($target, '.epub'));
                    if ($warnings) {
                        $stats['warned']++;
                        $log("WARNUNG    $dir\n           " . implode("\n           ", $warnings));
                        foreach ($warnings as $w) {
                            $say("    Warnung: $w");
                        }
                    }
                } catch (SourceGoneException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    $stats['failed']++;
                    $log("FEHLER     $dir\n           " . $e->getMessage());
                    $say("    FEHLER $dir: " . $e->getMessage());
                }
            }
            if ($isRoot && $book !== null) {
                break;
            }
            $isRoot = false;
            if ($stats['ok'] > $before) {
                $workTime += microtime(true) - $started;
                $workedDirs++;
            }
        }
    } catch (SourceGoneException $e) {
        $aborted = $e;
        $stats['failed']++;
    }

    $summary = "{$stats['ok']} erzeugt (davon {$stats['warned']} mit Warnungen), {$stats['skipped']} unverändert übersprungen, {$stats['failed']} fehlgeschlagen";
    if ($aborted) {
        $summary = 'ABGEBROCHEN, ' . $aborted->getMessage() . "\nEinfach denselben Befehl neu starten, fertige Bücher werden übersprungen.\n$summary";
    }
    $text = $summary;
    if ($GLOBALS['g2eUnknownClasses']) {
        arsort($GLOBALS['g2eUnknownClasses']);
        $text .= "\nCSS-Klassen ohne eigene Gestaltung (Anzahl Kapitel):";
        foreach ($GLOBALS['g2eUnknownClasses'] as $class => $n) {
            $text .= "\n  $class: $n";
        }
    }
    $log($text);
    $say("\n$summary\nProtokoll: $logFile");
    return $stats;
}

function main(array $argv): int
{
    $args = array_slice($argv, 1);
    $force = in_array('--force', $args, true);
    $args = array_values(array_diff($args, ['--force']));
    if (count($args) < 1 || count($args) > 2 || str_starts_with($args[0], '-')) {
        fwrite(STDERR, "Aufruf: php gutenberg2epub.php [--force] <Eingabeordner> [Ausgabeordner]\n\n"
            . "Ausgabeordner ist ohne Angabe ./epub. --force erzeugt auch unveränderte Bücher neu.\n");
        return 2;
    }
    foreach (['dom', 'mbstring', 'zip'] as $ext) {
        if (!extension_loaded($ext)) {
            fwrite(STDERR, "PHP-Erweiterung fehlt: $ext\n");
            return 2;
        }
    }
    $input = rtrim(str_replace('\\', '/', $args[0]), '/');
    if (!is_dir($input)) {
        fwrite(STDERR, "Ordner nicht gefunden: $input\n");
        return 2;
    }
    if (!canMakeCovers()) {
        echo "Hinweis: PHP-Erweiterung gd oder eine Schriftart fehlt, Bücher ohne Titelbild bekommen kein Cover.\n";
    }
    ini_set('memory_limit', '1G');
    date_default_timezone_set('Europe/Berlin');
    $output = rtrim(str_replace('\\', '/', $args[1] ?? 'epub'), '/');
    try {
        $stats = convertCollection($input, $output, $force, function (string $line): void {
            echo $line, "\n";
        });
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 1;
    }
    return $stats['failed'] ? 1 : 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(main($argv));
}
