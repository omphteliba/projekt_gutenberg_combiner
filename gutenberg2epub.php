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
const G2E_VERSION = '1';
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
p { margin: 0 0 .6em; text-align: justify; }
p.leer { margin: 0; line-height: .6; }
img { max-width: 100%; height: auto; }
hr { width: 30%; margin: 1.2em auto; border: 0; border-top: 1px solid; }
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
p.vers { margin: 1em 0 1em 2em; }
.upper { text-transform: uppercase; }
.smallcaps { font-variant: small-caps; }
.spaced, .gesperrt { letter-spacing: .15em; }
.g-i { font-style: italic; }
.g-b { font-weight: bold; }
.missing-image { font-style: italic; }
a.noteref { font-size: .75em; vertical-align: super; line-height: 0; text-decoration: none; }
aside.note { font-size: .9em; margin: .5em 0; }
CSS;

class BookException extends RuntimeException
{
}

// ---------------------------------------------------------------- Einlesen

/** Liest eine Datei als sauberes UTF-8, auch wenn sie in Windows-1252 vorliegt. */
function readText(string $path): string
{
    $s = @file_get_contents($path);
    if ($s === false) {
        throw new BookException("Datei nicht lesbar: $path");
    }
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

/**
 * Schneidet den Buchtext aus einer Kapitelseite: alles zwischen der oberen und der unteren
 * zurück/weiter-Leiste. Ein <hr> im Text selbst beendet den Text nicht.
 */
function extractBody(string $html, array &$warnings, string $file): string
{
    $html = preg_replace('/<!--.*?-->/s', '', $html);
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
    $html = preg_replace('~<!--.*?-->|<(script|style|noscript|title|select|textarea|button|iframe|object)\b.*?</\1\s*>~is', '', $html);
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
    $html = readText("$dir/index.html");
    $meta = readMeta($html);
    $dom = parseHtml(preg_match('/<body\b[^>]*>(.*)/is', $html, $b) ? $b[1] : $html);

    $chapters = [];
    $missing = [];
    foreach ($dom->getElementsByTagName('a') as $a) {
        $href = rawurldecode(preg_replace('/[#?].*$/s', '', trim($a->getAttribute('href'))));
        if (!preg_match('~^[^/\\\\:]+\.html?$~i', $href) || strcasecmp($href, 'index.html') === 0) {
            continue;
        }
        if (!is_file("$dir/$href")) {
            $missing[$href] = true;
        } elseif (!isset($chapters[strtolower($href)])) {
            $chapters[strtolower($href)] = ['file' => $href, 'label' => cleanLine($a->textContent)];
        }
    }
    if ((!$chapters && !$missing) || (!isset($meta['title']) && !isset($meta['author']) && !is_file("$dir/titlepage.html"))) {
        return null;
    }
    // Titelseite gehört an den Anfang, auch wenn sie im Verzeichnis fehlt.
    if (is_file("$dir/titlepage.html")) {
        $title = ['titlepage.html' => $chapters['titlepage.html'] ?? ['file' => 'titlepage.html', 'label' => 'Titelseite']];
        $chapters = $title + $chapters;
    }

    $title = $meta['title'][0] ?? null;
    $author = $meta['author'][0] ?? null;
    if ((!$title || !$author) && isset($chapters['titlepage.html'])) {
        $xp = new DOMXPath(parseHtml(readText("$dir/titlepage.html")));
        $title = $title ?: cleanLine($xp->evaluate('string(//*[@class="title"][1])'));
        $author = $author ?: cleanLine($xp->evaluate('string(//*[@class="author"][1])'));
    }
    $slug = preg_match('~autoren/namen/([\w-]+)\.html~i', $html, $m) ? $m[1] : '';
    return [
        'dir' => $dir,
        'title' => $title ?: basename($dir),
        'author' => $author ?: 'Unbekannt',
        'authorSort' => authorSort($author ?: '', $slug),
        'lang' => preg_match('/<html\b[^>]*\blang\s*=\s*"([a-z]{2,3}(?:-[a-z0-9]+)*)"/i', $html, $m) ? $m[1] : 'de',
        'meta' => $meta,
        'chapters' => array_values($chapters),
        'missing' => array_keys($missing),
    ];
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
    $fold = fn (string $s) => preg_replace('/[^a-z]/', '', strtolower(strtr($s, [
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'á' => 'a', 'à' => 'a', 'ç' => 'c', 'ô' => 'o', 'ó' => 'o',
    ])));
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
    public function __construct(string $html, private $image)
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->body = $this->el('body');
        $this->doc->appendChild($this->body);
        foreach (iterator_to_array(parseHtml($html)->getElementsByTagName('body')) as $body) {
            $this->children($body, $this->body, false, false);
        }
        // Schleife statt foreach: Anmerkungen können selbst Anmerkungen enthalten.
        for ($i = 0; $i < count($this->notes); $i++) {
            $this->body->appendChild($this->notes[$i]);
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
        if ($tag === 'img') {
            $this->img($src, $parent);
            return;
        }
        if ($tag === 'br' || ($tag === 'hr' && $phrasing)) {
            $parent->appendChild($this->el('br'));
            return;
        }

        $map = ['center' => ['div', 'center'], 'font' => ['span', ''], 'nobr' => ['span', ''], 'big' => ['span', 'big'],
            'tt' => ['code', ''], 'strike' => ['s', ''], 'acronym' => ['abbr', ''], 'form' => ['div', ''],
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
                if (!preg_match('/^[A-Za-z_]/', $id)) {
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
        $real = $file === '' || preg_match('~^([a-z]+:|/)~i', $file) ? false : realpath("$this->dir/$file");
        if ($real === false || !is_file($real)) {
            $this->warnings[] = "Bild fehlt: $src";
            return null;
        }
        if (isset($this->images[$real])) {
            return $this->images[$real]['path'];
        }
        $data = file_get_contents($real);
        $mime = @getimagesizefromstring($data)['mime'] ?? '';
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
        $this->images[$real] = ['path' => $path, 'mime' => $mime, 'data' => $data];
        return $path;
    }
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

    foreach ($book['chapters'] as $i => $info) {
        $source = extractBody(readText("{$book['dir']}/{$info['file']}"), $warnings, $info['file']);
        $conv = new ChapterConverter($source, $images->add(...));
        $isTitle = strcasecmp($info['file'], 'titlepage.html') === 0;
        if ($isTitle && $images->images) {
            $cover = reset($images->images)['path'];
        }
        $chapters[] = $info + ['conv' => $conv, 'source' => plainText($source), 'isTitle' => $isTitle,
            'path' => sprintf('text/%04d.xhtml', $i + 1), 'headings' => $isTitle ? [] : $conv->headings()];
        $bodies[$chapters[$i]['source']] = true;
        $byName[strtolower(pathinfo($info['file'], PATHINFO_FILENAME))] = $i;
        if ($chapters[$i]['source'] === '' && !$conv->body->getElementsByTagName('img')->length) {
            $warnings[] = "{$info['file']}: Kapitel ist leer";
        }
    }

    // HTML-Dateien, die in keinem Verzeichnis stehen. Kopien der Titelseite sind normal.
    foreach (glob(globEscape($book['dir']) . '/*.html') ?: [] as $file) {
        $name = basename($file);
        if (strcasecmp($name, 'index.html') === 0 || str_contains($name, '_-_') || isset($byName[strtolower(basename($name, '.html'))])) {
            continue;
        }
        $ignore = [];
        $text = plainText(extractBody(readText($file), $ignore, $name));
        if ($text !== '' && !isset($bodies[$text])) {
            $warnings[] = "$name steht nicht im Inhaltsverzeichnis und fehlt im EPUB";
        }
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

    writeEpub($target, $book, $files, $images->images, $cover, nestToc($toc), $signature);
    return $warnings;
}

function globEscape(string $path): string
{
    return preg_replace('/[\[\]*?{}]/', '[$0]', $path);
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
                if (str_starts_with($class, 'noteref ')) {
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

/** @return string[] alle Ordner mit index.html */
function findBookDirs(string $root): array
{
    $found = [];
    $stack = [$root];
    while ($stack) {
        $dir = array_pop($stack);
        if (is_file("$dir/index.html")) {
            $found[] = $dir;
        }
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name[0] !== '.' && is_dir("$dir/$name") && !is_link("$dir/$name")) {
                $stack[] = "$dir/$name";
            }
        }
    }
    sort($found);
    return $found;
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
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($book['dir'], FilesystemIterator::SKIP_DOTS));
    $files = [];
    foreach ($it as $f) {
        $files[] = $it->getSubPathname() . '|' . $f->getSize() . '|' . $f->getMTime();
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

/** @return array{ok: int, skipped: int, warned: int, failed: int} */
function convertCollection(string $input, string $output, bool $force = false, ?callable $say = null): array
{
    $say ??= function (string $line): void {
    };
    $stats = ['ok' => 0, 'skipped' => 0, 'warned' => 0, 'failed' => 0];
    $log = [];
    $GLOBALS['g2eUnknownClasses'] = [];
    if (!is_dir($output) && !@mkdir($output, 0777, true)) {
        throw new BookException("Ausgabeordner nicht anlegbar: $output");
    }

    $dirs = findBookDirs($input);
    $total = count($dirs);
    $taken = [];
    foreach ($dirs as $i => $dir) {
        $prefix = sprintf('[%d/%d] ', $i + 1, $total);
        try {
            $book = readBook($dir);
            if ($book === null) {
                $log[] = "KEIN BUCH  $dir";
                continue;
            }
            $signature = signature($book);
            $source = strtok($signature, ' ') . ' ' . strtok(' ');
            $base = "$output/" . safeName($book['author'], 60) . '/' . safeName($book['author'] . ' - ' . $book['title']);
            // Gleicher Autor und Titel, anderes Buch: Ordnername anhängen statt überschreiben.
            $target = null;
            foreach (['', ' (' . safeName(basename($dir)) . ')', ' (' . safeName(str_replace('/', '-', sourceName($dir))) . ')'] as $suffix) {
                $try = "$base$suffix.epub";
                $old = is_file($try) ? existingSignature($try) : null;
                if (!isset($taken[mb_strtolower($try)]) && ($old === null || str_starts_with($old, "$source "))) {
                    $target = $try;
                    break;
                }
            }
            if ($target === null) {
                throw new BookException("Dateiname schon durch eine fremde Datei belegt: $base.epub");
            }
            $taken[mb_strtolower($target)] = true;
            if (!$force && $old === $signature) {
                $stats['skipped']++;
                continue;
            }
            $warnings = convertBook($book, $target, $signature);
            $stats['ok']++;
            $say($prefix . substr($target, strlen($output) + 1));
            if ($warnings) {
                $stats['warned']++;
                $log[] = "WARNUNG    $dir";
                foreach ($warnings as $w) {
                    $log[] = "           $w";
                    $say("    Warnung: $w");
                }
            }
        } catch (Throwable $e) {
            $stats['failed']++;
            $log[] = "FEHLER     $dir\n           " . $e->getMessage();
            $say("{$prefix}FEHLER $dir: " . $e->getMessage());
        }
    }

    $summary = "{$stats['ok']} erzeugt (davon {$stats['warned']} mit Warnungen), {$stats['skipped']} unverändert übersprungen, {$stats['failed']} fehlgeschlagen";
    $text = date('Y-m-d H:i') . "  $input\n$summary\n\n" . implode("\n", $log) . "\n";
    if ($GLOBALS['g2eUnknownClasses']) {
        arsort($GLOBALS['g2eUnknownClasses']);
        $text .= "\nCSS-Klassen ohne eigene Gestaltung (Anzahl Kapitel):\n";
        foreach ($GLOBALS['g2eUnknownClasses'] as $class => $n) {
            $text .= "  $class: $n\n";
        }
    }
    file_put_contents("$output/protokoll.txt", $text);
    $say("\n$summary\nProtokoll: $output/protokoll.txt");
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
    ini_set('memory_limit', '1G');
    $output = rtrim(str_replace('\\', '/', $args[1] ?? 'epub'), '/');
    $stats = convertCollection($input, $output, $force, function (string $line): void {
        echo $line, "\n";
    });
    return $stats['failed'] ? 1 : 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(main($argv));
}
