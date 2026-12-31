# projekt_gutenberg_combiner

Macht aus den kapitelweisen HTML-Dateien von Projekt Gutenberg-DE **ein EPUB 3 pro Buch**, für Calibre, KOReader und (über Calibre) Kindle.

## Voraussetzungen

PHP 8.1 oder neuer mit den Erweiterungen `dom`, `mbstring` und `zip`. Composer ist nicht nötig.

## Aufruf

```sh
php gutenberg2epub.php [--force] <Eingabeordner> [Ausgabeordner]
```

Der Eingabeordner kann die ganze Sammlung, ein Autor oder ein einzelnes Buch sein. Er wird nur gelesen. Ohne zweite Angabe landen die Bücher in `./epub`, sortiert nach Autor:

```
epub/Claude Anet/Claude Anet - Ariane.epub
epub/protokoll.txt
```

- Ein abgebrochener Lauf lässt sich einfach neu starten: Unveränderte Bücher werden übersprungen. `--force` erzeugt alles neu.

### Direkt vom NAS

Die Sammlung muss nicht kopiert werden, ein Netzwerkpfad reicht:

```sh
php gutenberg2epub.php "\\NAS\freigabe\gutenberg" "D:\Buecher\Gutenberg"
```

- Die ganze Sammlung (rund 2.400 Autorenordner) braucht so mehrere Stunden. Fortschritt und Restzeit stehen in der Ausgabe. Der Rechner darf dabei nicht in den Ruhezustand gehen.
- Kurze Netzwerkaussetzer werden wiederholt. Ist das NAS länger weg, wartet das Skript bis zu 30 Minuten und bricht dann mit einer Meldung ab.
- Haben zwei Bücher denselben Autor und Titel, bekommt das zweite den Ordnernamen angehängt.

## Was das Skript macht

- Übernimmt den gesamten Text zwischen den Navigationsleisten und vergleicht ihn danach Zeichen für Zeichen mit dem fertigen EPUB.
- Baut ein gegliedertes Inhaltsverzeichnis aus den Überschriften.
- Macht aus Fußnoten und Tooltip-Übersetzungen antippbare Anmerkungen am Kapitelende.
- Setzt Verse zeilenweise mit hängendem Einzug und Dramen mit abgesetzten Sprechern.
- Blendet die Seitenzahlen der Druckausgabe aus, die sonst mitten im Satz stünden.
- Übernimmt Bilder. Ein echtes Titelbild wird zum Cover; ohne (oder nur mit Verlagslogo) wird ein Cover mit Autor und Titel erzeugt. Dafür braucht PHP die Erweiterung `gd`.
- Vereinheitlicht die Schreibweise der Autorennamen (siehe unten).
- Übernimmt Autor, Titel, Übersetzer, Verlag, Jahr und Gattung.

## Autorennamen

Die Quelle schreibt manche Autoren uneinheitlich („F. M. Dostojewskij“, „Fjodor Dostojewski“). Über die Autorenseite in `autoren/namen/` erkennt das Skript, welche Schreibweisen dieselbe Person meinen, und nimmt die häufigste. Im Zweifel bleibt der Name, wie er ist: Pseudonyme (Klabund), mehrere Autoren und Herausgeber werden nicht angetastet. Der Text der Bücher ändert sich nicht. Fehlt `autoren/namen/`, bleiben alle Namen unverändert.

## Protokoll

`protokoll.txt` wird laufend geschrieben, jeder Lauf hängt einen Abschnitt an. Übersprungene Bücher melden ihre Warnungen nicht erneut, sie stehen im früheren Abschnitt. Wichtig sind:

- `TEXTABWEICHUNG`: Text im EPUB weicht von der Quelle ab, bitte prüfen.
- `Navigationsleiste nicht erkannt`: Das Kapitel ist anders aufgebaut, möglicherweise steht etwas Navigation im Text.
- `Kapitel fehlt`, `Bild fehlt`, `Kapitel ist leer`: Lücken in der Sammlung selbst. Fehlende Bilder und leere Seiten sind auch im EPUB mit einem kurzen Hinweis markiert.
- `gibt es nicht, stattdessen verwendet`: Der Bildverweis war falsch geschrieben, das passende Bild wurde gefunden.
- `steht nicht im Inhaltsverzeichnis`: Die Seite hat eigenen Text und wurde als Titelseite oder am Ende eingefügt.
- `AUTOR`: Der Autorenname wurde vereinheitlicht oder ergänzt, mit alter und neuer Schreibweise.
- `KEIN BUCH`: Ordner mit `index.html`, der übersprungen wurde.

## Tests

```sh
php tests/run.php
```
