# Rolladensteuerung

Steuert die Rollläden eines Raums. Je Rollladen gibt es zwei Schaltausgänge: einen **Richtungsschalter** (wählt Auf oder Ab) und einen **Stromschalter** (schaltet den Motor ein oder aus). Eine Instanz pro Raum, darin beliebig viele Rollläden. Die Position wird über die Laufzeit gerechnet; das Modul fährt in fünf Stufen: **Offen, 75 %, 50 %, 25 %, Zu**.

## Einrichtung

1. Instanz **Rolladensteuerung** anlegen (Hersteller MM-Modules), z. B. „Wohnzimmer“.
2. Unter **Rollläden** je Rollladen eintragen:
   - **Name**
   - **Richtung (Auf/Ab)**: Schaltvariable des Richtungsrelais (Boolean).
   - **Richtung EIN = Auf**: Haken setzen, wenn das Richtungsrelais im EIN-Zustand Auf fährt. Ohne Haken fährt EIN den Rollladen ab. Das lässt sich bei der Inbetriebnahme einmal prüfen.
   - **Strom (Motor)**: Schaltvariable des Relais, das den Motor mit Spannung versorgt (Boolean).
   - Hat eine Variable eine Aktion, schaltet das Modul per `RequestAction`, sonst per `SetValue`.
   - **Laufzeit je Stufe**: Zeit für 25 %, z. B. 2,5 s. Ein voller Lauf von Zu nach Offen dauert dann 10 s.
   - **Nachlauf Endlage**: zusätzliche Zeit, wenn der Rollladen ganz auf oder ganz zu fährt, damit er sicher anschlägt und die Position danach wieder stimmt.
3. **Übernehmen**. Je Rollladen entstehen die Variablen **Position** (`Pos1`, `Pos2`, …, Profil `RLS.Position`), **Fahrt** (`Motion1`, …, Profil `RLS.Motion`) und **Automatik** (`Auto1`, …, Schalter, neue Rollläden starten mit Aus). Eine frühere Raum-Variable „Automatik“ entfällt; ihr Stand geht beim Übernehmen auf die neuen Variablen über.

Die Reihenfolge der Liste bestimmt die Nummer des Rollladens. Wird ein Eintrag mittendrin gelöscht, rücken die folgenden nach und übernehmen die Variablen ihres neuen Platzes.

## Fahren

- Position setzen: Variable `Pos<n>` schalten (0, 25, 50, 75, 100) oder `RLS_Move($id, n, Position)`.
- Anhalten: `RLS_Stop($id, n)` bzw. `RLS_Move($id, n, -1)`; alle Rollläden: `RLS_StopAll($id)`.
- Alle Rollläden: `RLS_MoveAll($id, Position)`.

### Kalibrierung

Das Modul bekommt keine Rückmeldung vom Motor. Es kennt die Position nur aus seinen eigenen Fahrten und muss sie einmal gesetzt bekommen. Dafür gibt es im Konfigurationsformular unter **Kalibrierung** die Knöpfe **Hoch**, **Runter**, **Stopp**, **Jetzt ist es offen** und **Jetzt ist es zu**:

1. Rollladen wählen, mit **Hoch** ganz öffnen, dann **Jetzt ist es offen** drücken. Das Modul hält den Motor an und merkt sich 100 %.
2. **Runter** drücken. Sobald der Rollladen ganz zu ist, **Jetzt ist es zu** drücken. Das Modul hält an, merkt sich 0 % und rechnet aus der gestoppten Zeit die **Laufzeit je Stufe** (voller Weg geteilt durch 4). Der Wert steht danach in der Liste.
3. Entsprechend funktioniert es auch umgekehrt (erst zu setzen, dann Hoch, bei ganz offen **Jetzt ist es offen**). Die zuletzt gemessene Laufzeit gilt.

Eine Messung entsteht nur, wenn die Fahrt an der Gegen-Endlage begonnen hat und „Jetzt ist es …“ gedrückt wird, während der Rollladen noch fährt. Wer vorher **Stopp** drückt, setzt nur die Position (die ist dann unbekannt). Eine Handfahrt endet nach 2 Minuten von selbst. Die Messung enthält die Reaktionszeit beim Drücken; wenn der Rollladen danach zu kurz oder zu lang fährt, den **Nachlauf Endlage** anpassen.

Kennt das Modul die Position noch nicht (neu angelegt oder nach **Positionen neu einlernen**), macht der erste Befehl eine Referenzfahrt: Zu und Offen fahren die volle Laufzeit plus Nachlauf bis zum Anschlag, eine Zwischenstufe fährt erst ganz auf und dann auf die Stufe. Im Debug der Instanz steht jede Fahrt („Fahrt“) und jedes Schalten von Strom und Richtung („Schalter“).

Die Richtung wird nur ohne Strom umgeschaltet. Vor jedem Richtungswechsel geht daher zuerst der Strom aus, dann 0,4 s Pause, Richtungsrelais umschalten, 0,2 s Wartezeit und zuletzt der Strom wieder an. Beim Übernehmen der Konfiguration schaltet das Modul alle Strom-Schalter aus, außer bei Rollläden, die gerade fahren. Ein Stopp schaltet nur den Strom ab; die Richtung bleibt stehen. Ein neuer Befehl während der Fahrt startet von der geschätzten aktuellen Position aus; ohne Richtungswechsel läuft der Motor einfach weiter. Während der Fahrt aktualisiert das Modul die Position jede Sekunde, damit Kachel und Hausanzeige mitlaufen.

## Automatik

Je Raum ein Modus. Ob ein Rollladen ihm folgt, schaltet je Rollladen die Variable **Automatik** (in der Kachel der Schalter **A**):

| Modus | Öffnen | Schließen |
|-------|--------|-----------|
| Aus | – | – |
| Zeit | feste Uhrzeit | feste Uhrzeit |
| Sonnenstand | Sonnenaufgang + Versatz, nicht vor „Frühestens öffnen“ | Sonnenuntergang + Versatz |
| Helligkeitssensor | Wert über „Öffnen ab“ für die Haltezeit, nicht vor „Frühestens öffnen“ | Wert unter „Schließen unter“ für die Haltezeit |

Ziel beim Öffnen und Schließen ist jeweils eine der fünf Stufen (z. B. abends nur auf 25 %). Für den Sonnenstand wird die Standort-Instanz von IP-Symcon verwendet. Der Helligkeitssensor schaltet je Richtung höchstens einmal am Tag; geschlossen wird erst nach dem Öffnen am selben Tag oder ab Mittag, damit ein dunkler Morgen die Rollläden nicht schließt. Nach einem Neustart holt die Automatik Zeitpunkte der letzten 15 Minuten nach.

**Nächste Fahrt** und **Letzte Fahrt** zeigen, was die Automatik vorhat und zuletzt getan hat.

## Kachel in der Visualisierung

Die Instanz bringt eine eigene HTML-Kachel im Stil der Hausanzeige mit, ohne Kopfzeile. Je Rollladen gibt es ein Fensterbild, das die Position zeigt, Tippzonen und Knöpfe für die fünf Stufen, darunter **Stopp** und den Schalter **A** (On/Off) für die Automatik dieses Rollladens. Ein Rollladen belegt die halbe Breite der Kachel, zwei stehen nebeneinander, weitere rutschen in die nächste Zeile. Die Instanz dazu als Kachel in die Visualisierung aufnehmen (nicht die einzelnen Variablen). Der Schalter A ist nur aktiv, wenn im Formular ein Automatik-Modus gewählt ist.

## Hausanzeige

Im Editor der Hausanzeige gibt es die Kachel **Rollladen** (hochkant, mindestens zwei Kachelzeilen). Als Variable die Position `Pos<n>` eines Rollladens wählen. Die Anzeige setzt nur diese Variable; Fahrt, Verriegelung und Laufzeit übernimmt dieses Modul. Antippen wählt die Stufe nach der Höhe im Bild, während der Fahrt hält ein Tippen den Rollladen an. Bestätigung und PIN-Schutz sind wie bei Szenen einstellbar. Ab Firmware 0.6.89.

## Tests

`php tests/rolladen_test.php` prüft Laufzeiten, Unterbrechung, Endlagen, die Schaltfolge (Richtung nie unter Strom), Zeitplan, Helligkeit und die Wertprüfung der Hausanzeige ohne IP-Symcon.
