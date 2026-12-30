<?php
declare(strict_types=1);

// Aufruf: php tests/run.php   (braucht nur PHP; schreibt ausschließlich in einen Temp-Ordner)

require __DIR__ . '/../gutenberg2epub.php';

$failures = 0;
function check(string $name, bool $ok, mixed $info = null): void
{
    global $failures;
    echo $ok ? '  ok    ' : '  FEHLER ', $name, "\n";
    if (!$ok) {
        $failures++;
        if ($info !== null) {
            echo '         ', is_string($info) ? $info : json_encode($info, JSON_UNESCAPED_UNICODE), "\n";
        }
    }
}

function removeTree(string $dir): void
{
    foreach (scandir($dir) as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$dir/$f") ? removeTree("$dir/$f") : unlink("$dir/$f");
        }
    }
    rmdir($dir);
}

const BAR = '<hr size="1" color="#808080">&nbsp;<a href="x.html">&lt;&lt;&nbsp;zur&uuml;ck</a>&nbsp;</hr>';

function page(string $body, string $meta = '', bool $bars = true): string
{
    $bar = $bars ? BAR : '';
    return "<HTML lang=\"de\"><head><title>T</title>$meta</head>\n<body> <div class=\"navi-gb\"><table><tr><td>Autoren</td></tr></table>\n"
        . "<p><h5>Autor</h5><div class=\"dropdown\"><ul><li>Inhalt</li></ul></div>$bar\n$body\n$bar<div class=\"bottomnavi-gb\">Impressum</div></body></html>";
}

function makeBook(string $dir, array $pages, string $title = 'Test', string $author = 'Erika Muster'): void
{
    mkdir($dir, 0777, true);
    $links = '';
    foreach ($pages as $name => $html) {
        file_put_contents("$dir/$name", $html);
        $links .= "<li><a href=\"$name\">Eintrag $name</a></li>";
    }
    file_put_contents("$dir/index.html", "<html><head><meta name=\"title\" content=\"$title\"/><meta name=\"author\" content=\"$author\"/></head>"
        . "<body><a href=\"../../autoren/namen/muster.html\">x</a><ul>$links</ul></body></html>");
}

function entry(string $epub, string $name): string
{
    $zip = new ZipArchive();
    $zip->open($epub);
    $s = (string) $zip->getFromName("OEBPS/$name");
    $zip->close();
    return $s;
}

$tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/g2e-test-' . bin2hex(random_bytes(4));
mkdir($tmp);
try {
    echo "Textumfang\n";
    $w = [];
    $body = extractBody(page('<p>Vorspann</p><h3>Eins</h3><p>A</p><hr class="short"/><p>B</p><hr size="1" color="#808080"><p>C</p>'), $w, 'x');
    check('alles zwischen den Leisten, auch nach <hr> und vor der Überschrift', plainText($body) === 'VorspannEinsABC' && !$w, plainText($body));
    $body = extractBody(page('<h3>Eins</h3><p>A</p><p>B</p>', '', false), $w, 'x');
    // Die Kopfzeile mit dem Autor darf hier stehen bleiben: lieber zu viel Text als zu wenig.
    check('ohne Leisten: Text da, Navigation weg, Warnung', plainText($body) === 'AutorEinsAB' && count($w) === 1, plainText($body));

    echo "Umwandlung\n";
    $nasty = [
        'Tabelle im Absatz' => '<p>a<table><tr><td>b</td></tr></table>c</p>',
        'Absatz in span und i' => '<span class="x"><p>a</p><i><p>b</p></i></span>',
        'Absatz in Überschrift' => '<h3><p>a</p><center>b</center></h3>',
        'falsch geschachtelt' => '<b>a<i>b</b>c</i><p>d<div>e</p>f</div></div></div>g',
        'Liste ohne li' => '<ul>a<li>b</li><p>c</p></ul><li>d</li>',
        'kaputte Tabelle' => '<table>a<tbody><tr>b<td>c</td><p>d</p></tr></tbody><td>e</td><caption>f</caption></table>',
        'dl' => '<dl><dt>a</dt><p>b</p><dd>c</dd></dl>',
        'Link in Link, Fußnote im Link' => '<a href="http://example.org/">a<a href="#n">b</a><span class="footnote">c</span></a>',
        'Fußnote mit Block und Fußnote' => '<p>a<span class="footnote">b<table><tr><td>c</td></tr></table>d<span class="footnote">e</span>f</span>g</p>',
        'Tooltip' => '<p>a <span class="tooltip" title="Übersetzung">lat</span> b</p>',
        'Fußnote in Überschrift' => '<h3>a<span class="footnote">b</span></h3>',
        'Sonderzeichen' => "<p>&auml;&#150;&hellip;&#x1D11E;&lt;b&gt; &amp;amp; \u{B}x</p>",
        'unbekannte Tags' => '<blink>a<foo:bar>b</foo:bar></blink><!-- weg --><script>if (a<b) x();</script>',
        'pre' => "<pre>a\n  b<p>c</p></pre>",
        'IDs' => '<a name="1 a">a</a><p id="1 a">b</p><a id="y" name="z">c</a>',
        'leer' => '<p> </p><ul></ul><table></table>',
    ];
    $dom = new DOMDocument();
    foreach ($nasty as $name => $html) {
        file_put_contents("$tmp/n.html", page($html));
        $src = extractBody(readText("$tmp/n.html"), $w, 'x');
        $conv = new ChapterConverter($src, fn () => null);
        $conv->resolveLinks(fn () => null);
        $out = $conv->toXhtml('t', 'de');
        $diff = compareText(plainText($src), $out);
        $dom->loadXML($out);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('h', XHTML_NS);
        $bad = $xp->query('//h:p//h:p | //h:p//h:div | //h:p//h:table | //h:span//h:p | //h:span//h:div | //h:h3//h:p | //h:h3//h:div | //h:a//h:a'
            . ' | //h:ul/*[not(self::h:li)] | //h:tr/*[not(self::h:td)] | //h:table/*[not(self::h:tr or self::h:caption)]')->length;
        $ids = array_map(fn ($a) => $a->value, iterator_to_array($xp->query('//@id'), false));
        check($name, $diff === null && $bad === 0 && count($ids) === count(array_unique($ids)), $diff ?? $out);
    }
    $conv = new ChapterConverter('<h2>Erster Teil</h2><h3>I<span class="footnote">n</span></h3><h3>Die Ankunft</h3><p>x</p><h3>II</h3>', fn () => null);
    check('Überschriften', array_map(fn ($h) => $h['level'] . $h['text'], $conv->headings()) === ['2Erster Teil', '3I – Die Ankunft', '3II']);

    echo "Textprüfung schlägt an\n";
    check('fehlender Text', compareText('AB', xhtmlPage('t', 'de', '<body><p>A</p></body>')) !== null);
    check('vertauschter Text', compareText('AB', xhtmlPage('t', 'de', '<body><p>B</p><p>A</p></body>')) !== null);

    echo "Sammlung\n";
    makeBook("$tmp/in/muster/eins", [
        'kap1.html' => page('<h2>Teil 1</h2><h3>I</h3><p>Siehe <a href="#kap2">zwei</a>, <a href="kap2.html#ziel">Ziel</a>, <a href="../../weg.html">weg</a></p><img src="b/Bild.png" alt="B"><img src="b/fehlt.gif" alt="F">'),
        'kap2.html' => page('<h3>II</h3><p><a name="ziel"></a>Text</p>'),
        'kap3.html' => mb_convert_encoding(page('<p>Größe „alt“</p>'), 'Windows-1252', 'UTF-8'),
    ], 'Fragen: Ja/Nein?');
    mkdir("$tmp/in/muster/eins/b");
    file_put_contents("$tmp/in/muster/eins/b/Bild.png", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    file_put_contents("$tmp/in/muster/eins/extra.html", page('<p>Nicht verlinkt</p>'));
    makeBook("$tmp/in/muster/zwei", ['a.html' => page('<h3>A</h3><p>x</p>')], 'Fragen: Ja/Nein?');
    mkdir("$tmp/in/autoren");
    file_put_contents("$tmp/in/autoren/index.html", '<html><body><a href="../x/y.html">y</a></body></html>');

    $stats = convertCollection("$tmp/in", "$tmp/out");
    check('zwei Bücher, Autorenliste ignoriert', $stats === ['ok' => 2, 'skipped' => 0, 'warned' => 1, 'failed' => 0], $stats);
    $a = "$tmp/out/Erika Muster/Erika Muster - Fragen - Ja-Nein.epub";
    $b = "$tmp/out/Erika Muster/Erika Muster - Fragen - Ja-Nein (zwei).epub";
    check('gleicher Titel überschreibt nichts', is_file($a) && is_file($b), glob("$tmp/out/*/*"));
    $k1 = entry($a, 'text/0001.xhtml');
    check('Verweise', str_contains($k1, 'href="0002.xhtml">zwei') && str_contains($k1, 'href="0002.xhtml#ziel"') && !str_contains($k1, 'weg.html'), $k1);
    check('Bild übernommen, fehlendes benannt', str_contains($k1, 'src="../images/img0001.png"') && str_contains($k1, '[Bild fehlt: F]'));
    check('Windows-1252', str_contains(entry($a, 'text/0003.xhtml'), 'Größe „alt“'));
    $log = file_get_contents("$tmp/out/protokoll.txt");
    check('Protokoll nennt Bild und unverlinkte Datei', str_contains($log, 'b/fehlt.gif') && str_contains($log, 'extra.html'), $log);
    check('Autorensortierung', str_contains(entry($a, 'content.opf'), '>Muster, Erika<'));

    $stats = convertCollection("$tmp/in", "$tmp/out");
    check('zweiter Lauf überspringt', $stats['skipped'] === 2 && $stats['ok'] === 0, $stats);
    file_put_contents("$tmp/in/muster/zwei/a.html", page('<h3>A</h3><p>geändert</p>'));
    $stats = convertCollection("$tmp/in/muster/zwei", "$tmp/out");
    check('Einzelbuch: aktualisiert die richtige Datei', $stats['ok'] === 1 && str_contains(entry($b, 'text/0001.xhtml'), 'geändert') && str_contains(entry($a, 'text/0001.xhtml'), 'Teil 1'), $stats);
    file_put_contents($a, 'fremde Datei');
    convertCollection("$tmp/in", "$tmp/out");
    check('fremde Datei bleibt unangetastet', file_get_contents($a) === 'fremde Datei');

    echo "Beispielbücher\n";
    $stats = convertCollection(__DIR__ . '/../gutenberg', "$tmp/samples");
    check('fünf Bücher ohne Warnung', $stats === ['ok' => 5, 'skipped' => 0, 'warned' => 0, 'failed' => 0], file_get_contents("$tmp/samples/protokoll.txt"));

    check('Autor: Beiname bleibt', authorSort('Abraham a Sancta Clara', 'abraham') === 'Abraham a Sancta Clara');
    check('Autor: von', authorSort('Johann Wolfgang von Goethe', 'goethe') === 'Goethe, Johann Wolfgang von');
} finally {
    removeTree($tmp);
}
echo $failures ? "\n$failures Prüfung(en) fehlgeschlagen\n" : "\nAlles in Ordnung\n";
exit($failures ? 1 : 0);
