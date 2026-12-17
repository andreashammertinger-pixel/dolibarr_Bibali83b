# Eingangsrechnungen aus moj-eRačun

Das Modul **moj-eRačun** holt neue eRačuni automatisch aus dem Posteingang von [moj-eRačun](https://www.moj-eracun.hr/) und legt sie in Dolibarr als **Lieferantenrechnung (Entwurf)** an. Das Herunterladen und Umbenennen von Hand entfällt.

## Was passiert bei jedem Abholen?

1. Der Posteingang bei moj-eRačun wird abgefragt – **täglich um 06:00** (einstellbar) über den geplanten Job **moj-eRačun: Posteingang abholen** oder jederzeit mit **Jetzt abholen**.
2. Für jedes neue Dokument wird der **Lieferant** über OIB bzw. USt-IdNr. (auch ohne „HR“) gesucht, sonst über den gleichen Namen (ohne Rechtsform wie d.o.o., auch Alias). Fehlt beim gefundenen Lieferanten die OIB, wird sie ergänzt. Ist er unbekannt, wird er mit Adresse und IBAN aus dem eRačun angelegt. Gibt es einen Lieferanten mit gleichem Namen, aber anderer OIB, wird ein neuer angelegt und mit *Bitte prüfen* markiert.
3. Die **Lieferantenrechnung** wird als Entwurf angelegt: Rechnungsnummer des Lieferanten, Rechnungsdatum, Fälligkeit, Positionen mit MwSt-Satz, Reverse Charge, Nachlässe und Zuschläge (z. B. Porez na potrošnju). Poziv na broj, IBAN und Leistungszeitraum stehen in der privaten Notiz.
4. **PDF und XML** werden bei der Rechnung abgelegt (Reiter *Verknüpfte Dateien*). Der Dateiname beginnt mit dem Rechnungsdatum:
   `2026-11-03_HEP-Opskrba_12345-1-1.pdf` und `2026-11-03_HEP-Opskrba_12345-1-1.xml`.
5. Bei moj-eRačun wird das Dokument als **übernommen** gekennzeichnet (einstellbar). Im Portal bleibt es sichtbar.

Gibt es beim Lieferanten schon dieselbe Rechnung (gleiche Rechnungsnummer, früher als Rechnungsnummer erfasster Poziv na broj oder gleiche Nummernfolge mit gleichem Betrag), wird **keine zweite Rechnung** angelegt: PDF und XML werden an die vorhandene Rechnung angehängt.

Wurde eine importierte Rechnung gelöscht, steht im Posteingang *Rechnung gelöscht* – mit **Erneut abholen** wird das Dokument noch einmal verarbeitet.

## Posteingang moj-eRačun

*Rechnung | Zahlung → Lieferantenrechnungen → Posteingang moj-eRačun*

| Status | Bedeutung | Was tun? |
|---|---|---|
| Angelegt | Entwurf angelegt, Summen stimmen mit dem eRačun überein | prüfen, Projekt/Kostengruppe ergänzen, freigeben |
| Bitte prüfen | angelegt, aber mit Hinweis (Spalte *Anmerkungen*) | Hinweis beachten, dann freigeben |
| Bereits vorhanden | Rechnung gab es schon, Dateien wurden angehängt | nichts |
| Übersprungen | kein Rechnungsdokument (z. B. andere Dokumentart) oder ignoriert | bei Bedarf *Erneut abholen* |
| Fehler | Abholen oder Anlegen fehlgeschlagen | wird beim nächsten Lauf automatisch erneut versucht (max. 5×); sonst *Erneut abholen* oder *Ignorieren* |

Typische Hinweise bei **Bitte prüfen**:

- *Lieferant neu angelegt* – Stammdaten des neuen Lieferanten kontrollieren.
- *Rundungsdifferenz … als eigene Position* – Dolibarr rechnet die MwSt je Position, der eRačun je Steuersatz; die Differenz von wenigen Cent steht als eigene Position, damit der Betrag mit dem eRačun übereinstimmt.
- *Vorauszahlung … laut eRačun* – Schlussrechnung nach Anzahlung: die Anzahlungsrechnung verrechnen.
- *Gutschrift/Storno* – als Gutschrift angelegt; mit der Ursprungsrechnung verknüpfen.
- *Rechnung ist an OIB … adressiert* – eRačun ist an eine andere Firma gerichtet.
- *kein PDF im eRačun enthalten* – der Lieferant hat keine Ansicht als PDF mitgeschickt; das XML liegt bei der Rechnung.

!!! tip "Freigeben"
    Die Rechnungen bleiben Entwurf, bis sie freigegeben werden. So können Projekt und Kostengruppe noch ergänzt werden. Wer das nicht braucht, stellt **Rechnungen gleich freigeben** auf *Ja* – dann werden nur Rechnungen ohne Hinweis sofort freigegeben.

## Einrichten

*Start → Einstellungen → Module → moj-eRačun → Einstellungen* (je Firma)

| Einstellung | Inhalt |
|---|---|
| Benutzername, Passwort | Zugang des API-Benutzers bei moj-eRačun; das Passwort wird verschlüsselt gespeichert |
| OIB der Firma | Empfänger der eRačuni (Vorschlag aus den Firmendaten) |
| Organisationseinheit | nur bei poslovne jedinice in moj-eRačun |
| SoftwareId | Kennung der Buchhaltungssoftware – bei moj-eRačun anfordern: integracije@moj-eracun.hr |
| Testumgebung verwenden | *Ja* = demo.moj-eracun.hr zum Ausprobieren |
| Abholen | **täglich um 06:00** (Standard, kroatische Zeit) – andere Uhrzeit oder *stündlich* wählbar. Fällt der Lauf aus, wird er zur nächsten vollen Stunde nachgeholt. |
| Abholen ab | Dokumente ab diesem Datum werden übernommen |
| Unbekannte Lieferanten anlegen | *Ja* (Standard) |
| Projekt für neue Rechnungen | optional, z. B. Büro allgemein |
| Rechnungen gleich freigeben | *Nein* (empfohlen) |
| Bei moj-eRačun als übernommen kennzeichnen | *Ja* (Standard) |

Mit **Verbindung testen** wird geprüft, ob Anmeldung und SoftwareId stimmen und wie viele Dokumente in den letzten 30 Tagen im Posteingang liegen.

!!! warning "Geplante Jobs"
    Das automatische Abholen setzt voraus, dass die **geplanten Jobs** von Dolibarr auf dem Server regelmäßig (mindestens stündlich) ausgeführt werden (Cron des Webhosters, z. B. alle 15 Minuten `scripts/cron/cron_run_jobs.php`). Ob die Aufgabe läuft, zeigt *Start → Einstellungen → Geplante Jobs* (Spalte *Startdatum der letzten Ausführung*).

## Mehrere Firmen

Jede Firma (z. B. Green Resorts und die Eigentümergemeinschaft) hat ihre eigenen Zugangsdaten und ihren eigenen Posteingang. Das Modul in jeder Firma aktivieren und einrichten.
