# Treppenhaussteuerung

Schaltet Treppenlicht für eine einstellbare Zeit. Ausgelöst wird durch Schalter oder Bewegungsmelder. Vor dem Ende blinkt oder dimmt das Licht kurz als Hinweis.

## Funktionen

- **Dauer** des Lichts in Sekunden.
- **Auslöser:** beliebig viele Schalter (steigende Flanke wechselt das Licht) und Bewegungsmelder (boolesch, ja = Auslöser).
- **Öffner:** Ein Schalter-Eintrag kann als „Öffner (invertiert)“ markiert werden. Dann zählt die fallende Flanke.
- **Neustart der Zeit:** Ein Auslöser startet die Zeit nur neu, wenn die Restzeit unter der Schwelle liegt. Sonst läuft die Zeit unverändert weiter.
- **Schalter bei laufendem Licht:** wechselt das Licht (Ausschalten).
- **Ausgänge:** bis zu 8 Variablen, je Ausgang Schalter (An/Aus) oder Dimmer (Helligkeit in Prozent). Schalter und Dimmer dürfen gemischt werden.
- **Vorwarnung:** in den letzten Sekunden vor dem Ende blinken die Ausgänge im einstellbaren Takt, oder Dimmer dimmen auf einen Vorwert. Die Vorwarnzeit ist einstellbar, 0 schaltet sie ab.
- **Nachlauf-Taste:** verlängert die laufende Zeit um einen einstellbaren Wert.
- **Helligkeitsfenster (Lux):** Auslöser wirken nur, wenn der Lux-Wert zwischen Minimum und Maximum liegt. Ein laufendes Licht endet regulär. Ohne Lux-Sensor gilt keine Bedingung.
- **Dauerlicht:** bleibt an, bis es ausgeschaltet wird. Es umgeht das Lux-Fenster; Bewegung wird dabei ignoriert.

## Variablen

| Ident | Name | Bedeutung |
| --- | --- | --- |
| `Automatic` | Automatik | Schaltbar. Aus = keine neuen Auslöser |
| `PermanentLight` | Dauerlicht | Schaltbar. An = Dauerlicht |
| `LightState` | Licht-Status | 0 Aus, 1 Timer läuft, 2 Vorwarnung, 3 Dauerlicht |
| `Countdown` | Sekunden bis Aus | Restzeit in Sekunden |
| `ConditionsMet` | Bedingungen | Aktiv, wenn Automatik an und Lux im Fenster |
| `ModuleVersion` | Modulversion | Versionsangabe |

## Kachel

Die IP-Symcon-Kachel (WebFront) zeigt Lampe, Phase, Countdown mit Fortschrittsbalken, Bedingungs-Status und Helligkeit. Schaltflächen: Licht ein oder nachtriggern, Nachlauf, Aus, Dauerlicht und Automatik.

## Tests

```
php tests/treppenhaus_test.php
```

Die Tests prüfen die Rechenregeln in `libs/StaircaseLogic.php` ohne IP-Symcon.

## Offen

- Die Anzeige auf dem HomeDisplay (ESP32-Firmware, Verwaltung, E-Ink) ist noch nicht umgesetzt.
