# Entwurf: Dokumente im Mitgliederportal (Satzung, Protokolle, Unterlagen)

Ausgangslage: Unter Service → Unterlagen → „Dokumente“ steht heute nur ein fester Platzhaltertext. Es gibt keine Möglichkeit, dort Dateien hinzuzufügen.

Vorschlag (Pflege in der Redaktion, keine Code-Änderung pro Dokument):

## Für Mitglieder (Service → Dokumente)

- Drei feste Bereiche: **Satzung**, **Protokolle**, **Weitere Unterlagen**. Leere Bereiche werden ausgeblendet.
- Die gültige Satzung steht hervorgehoben oben. Ältere Fassungen liegen eingeklappt unter „Frühere Fassungen“.
- Protokolle und Unterlagen sind nach Datum sortiert, die neuesten zuerst. Zu jedem Eintrag werden Datum und Dateigröße angezeigt.
- Ein Klick öffnet das PDF im Browser.
- Die Dateien öffnen sich nur für angemeldete Mitglieder, auch wenn jemand einen direkten Link weitergibt (Auslieferung über das Portal wie bei der Mitgliedsurkunde, Dateien in einem gesperrten Ordner).

## Für die Redaktion (Redaktion → Unterlagen → Dokumente pflegen)

- Neuer Bereich „Unterlagen“ auf der Redaktionsseite, Zugang wie bei Vereinsinfos und Terminen.
- Formular direkt im Portal, nicht im WordPress-Backend: Art, Datum, Titel und PDF-Datei. Ein Knopf: „Hochladen und freigeben“.
- Nur PDF, höchstens 10 MB.
- Eine neue Satzung wird automatisch zur gültigen Fassung, die bisherige wandert unter „Frühere Fassungen“.
- Die Liste aller hinterlegten Dokumente bietet „Ersetzen“ (neue Datei, gleicher Eintrag) und „Entfernen“ (mit Rückfrage). Jede Änderung wird im Änderungsprotokoll festgehalten.

## Bilder (lokales Testportal, Beispielinhalte)

- `1280-1-mitglieder-dokumente.png`, `390-1-mitglieder-dokumente.png`: Ansicht für Mitglieder
- `1280-2-redaktion.png`: Redaktionsseite mit dem neuen Bereich „Unterlagen“
- `1280-3-dokumente-pflegen.png`, `390-3-dokumente-pflegen.png`: Dokumente hinzufügen und verwalten
- Die HTML-Dateien daneben zeigen dieselben Seiten zum Anklicken. Sie benötigen einen lokalen Webserver im Projektordner.

Alle Titel, Daten und Dateigrößen sind Beispiele. Echte Dokumente wurden nicht verwendet.

## Offene Fragen zur Freigabe

1. Wer darf Dokumente pflegen: alle mit Redaktionszugang oder nur der Vorstand?
2. Soll die Satzung zusätzlich öffentlich auf der Website stehen? Sie ist über das Vereinsregister ohnehin öffentlich.
3. Sollen Mitglieder per Vereinsinfo oder Newsletter auf neue Protokolle hingewiesen werden, oder reicht es, wenn sie im Portal erscheinen?
