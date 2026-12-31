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

    $w = [];
    $body = extractBody(str_replace('<h5>Autor</h5>', '<h5>Autor</h5><a style="float: right;" href="../../autoren/namen/x.html">Autor</a><br/>', page('<h3>Eins</h3><p>A</p>', '', false)), $w, 'x');
    check('Buch aus einem Kapitel: beginnt nach dem Autorenlink, keine Warnung', str_ends_with(plainText($body), 'EinsA') && !$w, plainText($body));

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
        'Text ohne Absatz' => 'lose <i>Worte</i><h3>A</h3><a name="_x"></a>noch <b>mehr</b><p>x</p>Ende',
        'Verse' => '<p class="vers">a <i>b<br/>c<a name="z"></a></i><span class="footnote">n<br/>m</span><br/><br/>d</p><table class="poem"><tr><td>e<br/>f</td></tr></table>',
        'Seitenzahl' => '<p>Hallen <a name="page010"></a><a class="pageref">10</a> gegangen</p>',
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
    $conv = new ChapterConverter('<p>Hallen <a class="pageref">10</a> gegangen</p>', fn () => null);
    check('Seitenzahl steht nicht im Lesetext', squash($conv->body->textContent) === 'Hallengegangen');
    $conv = new ChapterConverter('<h2>Erster Teil</h2><h3>I<span class="footnote">n</span></h3><h3>Die Ankunft</h3><p>x</p><h3>II</h3>', fn () => null);
    $conv = new ChapterConverter('lose <i>Worte</i><p>x</p>', fn () => null);
    check('loser Text bekommt einen Absatz', $conv->body->firstChild->tagName === 'p' && $conv->body->firstChild->textContent === 'lose Worte');
    $conv = new ChapterConverter('<h2>Erster Teil</h2><h3>I<span class="footnote">n</span></h3><h3>Die Ankunft</h3><p>x</p><h3>II</h3>', fn () => null);
    $lines = function (string $html, string $style = 'prosa'): array {
        $conv = new ChapterConverter($html, fn () => null, $style);
        return array_map(fn ($n) => cleanLine($n->textContent), iterator_to_array((new DOMXPath($conv->doc))->query('//*[@class="zeile"]'), false));
    };
    check('Verse: jede Zeile ein Block', $lines('<p class="vers">Kühn hab ich,<br/> Sind es <i>Blätter<br/>auch</i> nur</p>') === ['Kühn hab ich,', 'Sind es Blätter', 'auch nur']);
    check('Gedichttabelle', $lines('<table class="poem"><tr><td>a<br/>b</td></tr></table>') === ['a', 'b']);
    check('Prosa und Zentriertes bleiben unberührt', $lines('<p>a<br/>b</p><p class="center">c<br/>d</p>') === []);
    check('Drama: Absatz ohne Klasse ist Vers', $lines('<p>FAUST: a<br/>b</p><p class="center">c<br/>d</p>', 'drama') === ['FAUST: a', 'b']);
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
    check('unverlinkte Datei steht am Ende im Buch', str_contains(entry($a, 'text/0004.xhtml'), 'Nicht verlinkt'));

    echo "Lücken in der Sammlung\n";
    check('Kommentare', stripComments('a<!--x-->b<!--A HREF="y">c</a> d<!-- z -->e') === 'abc</a> de', stripComments('a<!--x-->b<!--A HREF="y">c</a> d<!-- z -->e'));
    $conv = new ChapterConverter('<p class="vers"><i>Pupillarische Sicherheit<br/> </i></p>', fn () => null);
    check('Vers mit nur einer Zeile bleibt erhalten', cleanLine($conv->body->textContent) === 'Pupillarische Sicherheit');
    makeBook("$tmp/luecke/muster/bummel", ['k.html' => page('<h3>Achtes Kapitel</h3><p>x</p>')], '', '');
    file_put_contents("$tmp/luecke/muster/bummel/index.html", '<h3>Inhaltsverzeichnis</h3><a href="k.html">Achtes</a>');
    file_put_contents("$tmp/luecke/muster/bummel/bummel.html", page('<h2 class="title">Bummel</h2>'));
    makeBook("$tmp/luecke/info/texte", ['k.html' => page('<p>x</p>')], '', '');
    $stats = convertCollection("$tmp/luecke", "$tmp/lueckeout");
    $c = "$tmp/lueckeout/Unbekannt/Unbekannt - Bummel.epub";
    check('Buch ohne Metadaten wird erkannt, Infoseite nicht', $stats['ok'] === 1 && is_file($c), $stats);
    check('Einstiegsseite wird Titelseite', str_contains(entry($c, 'text/0001.xhtml'), 'Bummel') && str_contains(entry($c, 'text/0002.xhtml'), 'Achtes'));
    check('Autorensortierung', str_contains(entry($a, 'content.opf'), '>Muster, Erika<'));

    $stats = convertCollection("$tmp/in", "$tmp/out");
    check('zweiter Lauf überspringt', $stats['skipped'] === 2 && $stats['ok'] === 0, $stats);
    file_put_contents("$tmp/in/muster/zwei/a.html", page('<h3>A</h3><p>geändert</p>'));
    $stats = convertCollection("$tmp/in/muster/zwei", "$tmp/out");
    check('Einzelbuch: aktualisiert die richtige Datei', $stats['ok'] === 1 && str_contains(entry($b, 'text/0001.xhtml'), 'geändert') && str_contains(entry($a, 'text/0001.xhtml'), 'Teil 1'), $stats);
    file_put_contents($a, 'fremde Datei');
    convertCollection("$tmp/in", "$tmp/out");
    check('fremde Datei bleibt unangetastet', file_get_contents($a) === 'fremde Datei');

    makeBook("$tmp/leer/muster/x", ['a.html' => page('<h3>A</h3><p>x</p>'), 'b.html' => page('<p><a id="page8"></a></p>')], 'Leer');
    $stats = convertCollection("$tmp/leer", "$tmp/leerout");
    $c = "$tmp/leerout/Erika Muster/Erika Muster - Leer.epub";
    check('leere Seite bekommt einen Hinweis', str_contains(entry($c, 'text/0002.xhtml'), 'in der Sammlung leer') && !str_contains(entry($c, 'text/0001.xhtml'), 'Sammlung leer')
        && !str_contains(file_get_contents("$tmp/leerout/protokoll.txt"), 'TEXTABWEICHUNG'), $stats);

    echo "Falsche Bildverweise\n";
    $gif = base64_decode('R0lGODlhAQABAAAAACwAAAAAAQABAAACAkQBADs=');
    makeBook("$tmp/bild/muster/x", ['k.html' => page('<p><img src="bilder/0045.jpg"><img src="bilder/finis89.gif"><img src="../weg/bilder/s7.gif"><img src="bilder/s12.gif"></p><p>x</p>')], 'Bilder');
    mkdir("$tmp/bild/muster/x/bilder");
    foreach (['0045.gif', 'finis089.gif', 's7.gif', 's12a.gif', 's12b.gif'] as $name) {
        file_put_contents("$tmp/bild/muster/x/bilder/$name", $gif);
    }
    convertCollection("$tmp/bild", "$tmp/bildout");
    $k = entry("$tmp/bildout/Erika Muster/Erika Muster - Bilder.epub", 'text/0001.xhtml');
    check('Endung, Nullen und Ordner werden aufgelöst, Unklares nicht', substr_count($k, '<img') === 3 && substr_count($k, 'Bild fehlt') === 1, $k);

    echo "Autorennamen\n";
    foreach ([
        ['F. M. Dostojewskij', 'Fjodor Michailowitsch Dostojewski'], ['Dostojewski', 'Fjodor Michailowitsch Dostojewski'],
        ['Schiller, Friedrich', 'Friedrich Schiller'], ['Carl Gutzkow', 'Karl Gutzkow'], ['Graf Leo N.Tolstoi', 'Lew Tolstoi'],
        ['Edward Bulwer', 'Edward Bulwer-Lytton'], ['Alexander Dumas d. Ä.', 'Alexandre Dumas der Ältere'], ['Auguste Supper', 'Auguste (Luise) Supper geb. Schmitz'],
    ] as [$a, $b]) {
        check("gleich: $a", samePerson(tidyAuthor($a), $b));
    }
    foreach ([
        ['Klabund', 'Alfred Henschke'], ['George Eliot', 'Mary Anne Evans'], ['Achim von Arnim und Clemens Brentano', 'Achim von Arnim'],
        ['Arno Holz/Oskar Jerschke', 'Arno Holz'], ['Paul Oskar Höcker', 'Oskar Höcker'], ['Richard Schmidt', 'Johann Schmidt'],
        ['Leo Tolstoi Sohn', 'Lew Tolstoi'], ['Alexander Dumas fils', 'Alexandre Dumas der Ältere'], ['Verschiedene Autoren', 'Oscar Wilde'],
        ['Annette von Droste-Hülshoff, Levin Schücking', 'Levin Schücking'], ['von Stendhal - Henry Beyle', 'Henri Beyle'],
    ] as [$a, $b]) {
        check("verschieden: $a", !samePerson($a, $b));
    }
    check('häufigste Schreibweise gewinnt', commonName(['Friedrich Hebbel' => 3, 'Christian Friedrich Hebbel' => 1, 'Fremder' => 9], 'Christian Friedrich Hebbel') === 'Friedrich Hebbel');
    mkdir("$tmp/namen/autoren/namen", 0777, true);
    file_put_contents("$tmp/namen/autoren/namen/muster.html", '<h2 class="name">Erika Maria Muster</h2>');
    foreach (['Erika Muster', 'Erika Muster', 'E. Muster', 'Erika Muster und Max Beispiel', ''] as $i => $name) {
        makeBook("$tmp/namen/muster/b$i", ['k.html' => page('<h3>A</h3><p>x</p>')], "Buch $i", $name);
    }
    $stats = convertCollection("$tmp/namen", "$tmp/namenout");
    $files = array_map(fn ($f) => substr($f, strlen("$tmp/namenout/")), glob("$tmp/namenout/*/*.epub"));
    check('Bücher landen beim richtigen Autor', $files === ['Erika Maria Muster/Erika Maria Muster - Buch 4.epub', 'Erika Muster und Max Beispiel/Erika Muster und Max Beispiel - Buch 3.epub',
        'Erika Muster/Erika Muster - Buch 0.epub', 'Erika Muster/Erika Muster - Buch 1.epub', 'Erika Muster/Erika Muster - Buch 2.epub'], $files);
    check('Umbenennung steht im Protokoll', str_contains(file_get_contents("$tmp/namenout/protokoll.txt"), 'E. Muster → Erika Muster'));

    echo "Cover\n";
    if (canMakeCovers()) {
        $png = function (int $w, int $h): string {
            ob_start();
            imagepng(imagecreatetruecolor($w, $h));
            return ob_get_clean();
        };
        $img = '<p><img src="bild.png" alt=""></p><p>x</p>';
        foreach ([['Titelbild', 'titlepage.html', 300, 450, 'images/img0001.png'], ['Logo', 'titlepage.html', 90, 120, 'images/cover.png'],
            ['Querformat', 'titlepage.html', 500, 300, 'images/cover.png'], ['Illustration', 'kap.html', 300, 450, 'images/cover.png']] as [$name, $file, $w, $h, $want]) {
            makeBook("$tmp/cov/x/$name", [$file => page($img)], $name);
            file_put_contents("$tmp/cov/x/$name/bild.png", $png($w, $h));
            convertCollection("$tmp/cov/x/$name", "$tmp/covout");
            $epub = "$tmp/covout/Erika Muster/Erika Muster - $name.epub";
            preg_match('/href="([^"]+)"[^>]*cover-image/', entry($epub, 'content.opf'), $m);
            check($name, ($m[1] ?? '') === $want && getimagesizefromstring(entry($epub, $want)) !== false, $m);
        }
        foreach (['', '&', str_repeat('Langeswort', 30), str_repeat('viele Wörter ', 80), 'A-B-C', 'Ein  "Titel" – 𝄞'] as $t) {
            check('Cover für „' . mb_substr($t, 0, 12) . '“', getimagesizefromstring((string) makeCover('Erika Muster', $t)) !== false);
        }
    }

    echo "Netzwerkaussetzer\n";
    Source::$root = "$tmp/in";
    $n = 0;
    $got = Source::attempt(function () use (&$n) {
        return ++$n < 3 ? false : 'da';
    }, 'x');
    check('kurzer Fehler wird wiederholt', $got === 'da' && $n === 3);
    $n = 0;
    $got = Source::attempt(function () use (&$n) {
        if (++$n === 1) {
            trigger_error('read of 8192 bytes failed', E_USER_NOTICE);
            return 'halbe Da';
        }
        return 'ganze Datei';
    }, 'x');
    check('halb gelesene Datei wird verworfen', $got === 'ganze Datei', $got);
    check('fehlende Datei ist sicher null', Source::find("$tmp/in/muster/eins/nix/nix.gif") === null);
    check('Pfade', normalizePath('//NAS/a/b/../c/./d') === '//NAS/a/c/d' && normalizePath('a/../../b') === '../b');

    // Quelle verschwindet mitten im Lauf: nach dem ersten Buch wird der Ordner umbenannt.
    makeBook("$tmp/weg/a/eins", ['k.html' => page('<h3>A</h3><p>x</p>')], 'Eins');
    makeBook("$tmp/weg/b/zwei", ['k.html' => page('<h3>B</h3><p>x</p>')], 'Zwei');
    makeBook("$tmp/weg/c/drei", ['k.html' => page('<h3>C</h3><p>x</p>')], 'Drei');
    Source::$maxWait = 1;
    $stats = convertCollection("$tmp/weg", "$tmp/wegout", false, function (string $l) use ($tmp) {
        if (str_contains($l, 'Eins')) {
            rename("$tmp/weg", "$tmp/weg2");
        }
    });
    $log = file_get_contents("$tmp/wegout/protokoll.txt");
    check('Quelle weg: Lauf bricht mit Meldung ab', $stats['ok'] === 1 && $stats['failed'] === 1 && str_contains($log, 'ABGEBROCHEN'), $log);
    rename("$tmp/weg2", "$tmp/weg");
    $stats = convertCollection("$tmp/weg", "$tmp/wegout");
    check('Neustart macht weiter', $stats === ['ok' => 2, 'skipped' => 1, 'warned' => 0, 'failed' => 0], $stats);
    check('Protokoll enthält beide Läufe', substr_count(file_get_contents("$tmp/wegout/protokoll.txt"), '=== Lauf') === 2);
    Source::$maxWait = 60;
    makeBook("$tmp/weg/d/vier", ['k.html' => page('<h3>D</h3><p>x</p>')], 'Vier');
    makeBook("$tmp/weg/e/fuenf", ['k.html' => page('<h3>E</h3><p>x</p>')], 'Fünf');
    $stats = convertCollection("$tmp/weg", "$tmp/wegout", false, function (string $l) use ($tmp) {
        if (str_contains($l, 'Vier')) {
            rename("$tmp/weg", "$tmp/weg2");
        } elseif (str_contains($l, 'warte')) {
            rename("$tmp/weg2", "$tmp/weg");
        }
    });
    check('Quelle kommt zurück: kein Buch verloren', $stats === ['ok' => 2, 'skipped' => 3, 'warned' => 0, 'failed' => 0], $stats);

    // Echte Bücher liegen nicht im Repo. Wer welche in gutenberg/ ablegt, prüft sie hier mit.
    if (is_dir(__DIR__ . '/../gutenberg')) {
        echo "Eigene Beispielbücher\n";
        $stats = convertCollection(__DIR__ . '/../gutenberg', "$tmp/samples");
        check('alle ohne Warnung', $stats['ok'] > 0 && $stats['warned'] + $stats['failed'] === 0, file_get_contents("$tmp/samples/protokoll.txt"));
    }

    check('Autor: Beiname bleibt', authorSort('Abraham a Sancta Clara', 'abraham') === 'Abraham a Sancta Clara');
    check('Autor: von', authorSort('Johann Wolfgang von Goethe', 'goethe') === 'Goethe, Johann Wolfgang von');
} finally {
    removeTree($tmp);
}
echo $failures ? "\n$failures Prüfung(en) fehlgeschlagen\n" : "\nAlles in Ordnung\n";
exit($failures ? 1 : 0);
