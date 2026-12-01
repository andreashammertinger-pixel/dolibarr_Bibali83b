# Changelog moj-eRačun

## 1.1.1
- Posteingang wird in 7-Tage-Abschnitten abgefragt; bei Zeitüberschreitung oder Serverfehler wird der Abschnitt automatisch tageweise wiederholt (Empfehlung moj-eRačun)

## 1.1.0
- **Abholzeit einstellbar**: Standard täglich um 06:00 (kroatische Zeit, Sommer-/Winterzeit automatisch), andere Uhrzeit oder stündlich wählbar; ein ausgefallener Lauf wird zur nächsten vollen Stunde nachgeholt
- Posteingang zeigt die eingestellte Abholzeit, Einstellungen zeigen die aktuelle Uhrzeit
- Gutschriften im Protokoll mit negativem Betrag

## 1.0.0
- Posteingang von moj-eRačun (API v2) automatisch abholen: stündlich als geplanter Job oder mit „Jetzt abholen“
- eRačun (UBL 2.1, HR CIUS 2025: Rechnung, Gutschrift, Storno, Vorausrechnung) → Lieferantenrechnung als Entwurf mit Positionen, MwSt-Sätzen, Reverse Charge, Nachlässen/Zuschlägen (Porez na potrošnju u. a.), Rundung, Fälligkeit, Zahlungsart; Poziv na broj, IBAN, Leistungszeitraum in der Notiz
- Lieferant über OIB/USt-IdNr. finden oder mit Adresse und IBAN anlegen
- PDF, weitere Anlagen und XML bei der Rechnung, Dateiname beginnt mit dem Rechnungsdatum (`JJJJ-MM-TT_Lieferant_Nummer.pdf`)
- Doppelte Rechnungen (gleiche Nummer beim Lieferanten) werden nicht neu angelegt, nur die Dateien angehängt
- Seite „Posteingang moj-eRačun“ mit Status (Angelegt, Bitte prüfen, Bereits vorhanden, Übersprungen, Fehler), erneut abholen, ignorieren
- Einstellungen je Firma: Zugang (Passwort verschlüsselt), OIB, Organisationseinheit, SoftwareId, Testumgebung, Startdatum, Lieferanten anlegen, Standardprojekt, sofort freigeben, bei moj-eRačun als übernommen kennzeichnen, Verbindungstest
- Sprachen: de, hr, en
