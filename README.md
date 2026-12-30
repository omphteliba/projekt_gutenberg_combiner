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
- Haben zwei Bücher denselben Autor und Titel, bekommt das zweite den Ordnernamen angehängt.

## Was das Skript macht

- Übernimmt den gesamten Text zwischen den Navigationsleisten und vergleicht ihn danach Zeichen für Zeichen mit dem fertigen EPUB.
- Baut ein gegliedertes Inhaltsverzeichnis aus den Überschriften.
- Macht aus Fußnoten und Tooltip-Übersetzungen antippbare Anmerkungen am Kapitelende.
- Übernimmt Bilder; das erste Bild der Titelseite wird zum Cover.
- Übernimmt Autor, Titel, Übersetzer, Verlag, Jahr und Gattung.

## Protokoll

`protokoll.txt` beschreibt immer den letzten Lauf. Wichtig sind:

- `TEXTABWEICHUNG`: Text im EPUB weicht von der Quelle ab, bitte prüfen.
- `Navigationsleiste nicht erkannt`: Das Kapitel ist anders aufgebaut, möglicherweise steht etwas Navigation im Text.
- `Kapitel fehlt`, `Bild fehlt`, `steht nicht im Inhaltsverzeichnis`: Lücken in der Sammlung selbst.
- `KEIN BUCH`: Ordner mit `index.html`, der übersprungen wurde.

## Tests

```sh
php tests/run.php
```

## Ältere Skripte

`combine2HTML.php` und `combine2epub.php` sind die ersten Versuche. Sie verlieren Text nach einem `<hr>` im Kapitel und sind durch `gutenberg2epub.php` ersetzt.
