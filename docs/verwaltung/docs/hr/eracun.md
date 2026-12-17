# Ulazni računi iz moj-eRačun

Modul **moj-eRačun** automatski preuzima nove eRačune iz ulaznog sandučića [moj-eRačun](https://www.moj-eracun.hr/) i u Dolibarru ih otvara kao **ulazni račun dobavljača (skica)**. Ručno preuzimanje i preimenovanje datoteka više nije potrebno.

## Što se događa pri svakom preuzimanju?

1. Provjerava se ulazni sandučić u moj-eRačun – **dnevno u 06:00** (podesivo) putem planiranog zadatka **moj-eRačun: preuzimanje ulaznih računa** ili bilo kada gumbom **Preuzmi sada**.
2. Za svaki novi dokument **dobavljač** se traži po OIB-u odnosno PDV ID broju (i bez „HR“), inače po istom nazivu (bez pravnog oblika kao d.o.o., i po aliasu). Ako pronađenom dobavljaču nedostaje OIB, dopunjuje se. Ako ne postoji, otvara se s adresom i IBAN-om iz eRačuna. Ako postoji dobavljač istog naziva, ali s drugim OIB-om, otvara se novi i označava s *Provjeriti*.
3. **Ulazni račun** otvara se kao skica: broj računa dobavljača, datum računa, dospijeće, stavke sa stopom PDV-a, prijenos porezne obveze, popusti i dodaci (npr. porez na potrošnju). Poziv na broj, IBAN i razdoblje isporuke upisuju se u privatnu bilješku.
4. **PDF i XML** spremaju se uz račun (kartica *Povezane datoteke i dokumenti*). Naziv datoteke počinje datumom računa:
   `2026-11-03_HEP-Opskrba_12345-1-1.pdf` i `2026-11-03_HEP-Opskrba_12345-1-1.xml`.
5. U moj-eRačun dokument se označava kao **preuzet** (podesivo). U portalu ostaje vidljiv.

Ako kod dobavljača već postoji isti račun (isti broj, ranije kao broj računa unesen poziv na broj ili isti niz brojeva uz isti iznos), **ne otvara se drugi račun**: PDF i XML prilažu se postojećem računu.

Ako je uvezeni račun obrisan, u ulaznom sandučiću piše *Račun obrisan* – gumbom **Ponovno preuzmi** dokument se ponovno obrađuje.

## Ulazni sandučić moj-eRačun

*Računi | Plaćanja → Ulazni računi → Ulazni sandučić moj-eRačun*

| Status | Značenje | Što učiniti? |
|---|---|---|
| Otvoren | skica otvorena, iznosi se slažu s eRačunom | provjeriti, dopuniti projekt/skupinu troškova, potvrditi |
| Provjeriti | otvoren, ali s napomenom (stupac *Napomena*) | uzeti u obzir napomenu, zatim potvrditi |
| Već postoji | račun je već postojao, datoteke su priložene | ništa |
| Preskočeno | nije račun (druga vrsta dokumenta) ili zanemareno | po potrebi *Ponovno preuzmi* |
| Greška | preuzimanje ili otvaranje nije uspjelo | automatski se ponavlja pri sljedećem pokretanju (najviše 5×); inače *Ponovno preuzmi* ili *Zanemari* |

Uobičajene napomene kod statusa **Provjeriti**:

- *Lieferant neu angelegt* (dobavljač je novo otvoren) – provjeriti podatke dobavljača.
- *Rundungsdifferenz … als eigene Position* (razlika zaokruživanja) – Dolibarr računa PDV po stavci, eRačun po stopi; razlika od nekoliko centi upisuje se kao zasebna stavka kako bi iznos odgovarao eRačunu.
- *Vorauszahlung … laut eRačun* (predujam) – konačni račun nakon predujma: zatvoriti račun za predujam.
- *Gutschrift/Storno* (odobrenje/storno) – otvoreno kao odobrenje; povezati s izvornim računom.
- *Rechnung ist an OIB … adressiert* – eRačun je upućen drugoj tvrtki.
- *kein PDF im eRačun enthalten* – dobavljač nije poslao PDF vizualizaciju; XML je priložen računu.

!!! tip "Potvrđivanje"
    Računi ostaju skice dok se ne potvrde, kako bi se mogli dopuniti projekt i skupina troškova. Tko to ne treba, postavlja **Odmah potvrdi račune** na *Da* – tada se odmah potvrđuju samo računi bez napomene.

## Postavljanje

*Početna → Postavke → Moduli → moj-eRačun → Postavke* (za svaku tvrtku)

| Postavka | Sadržaj |
|---|---|
| Korisničko ime, lozinka | pristup API korisnika u moj-eRačun; lozinka se sprema šifrirano |
| OIB tvrtke | primatelj eRačuna (prijedlog iz podataka o tvrtki) |
| Poslovna jedinica | samo ako postoje poslovne jedinice u moj-eRačun |
| SoftwareId | oznaka knjigovodstvenog softvera – zatražiti od moj-eRačun: integracije@moj-eracun.hr |
| Koristi testno okruženje | *Da* = demo.moj-eracun.hr za isprobavanje |
| Preuzimanje | **dnevno u 06:00** (zadano, hrvatsko vrijeme) – moguće odabrati drugo vrijeme ili *svakih sat vremena*. Ako pokretanje izostane, nadoknađuje se sljedećeg punog sata. |
| Preuzimati od | preuzimaju se dokumenti od ovog datuma |
| Otvori nepoznate dobavljače | *Da* (zadano) |
| Projekt za nove račune | neobavezno, npr. opći troškovi ureda |
| Odmah potvrdi račune | *Ne* (preporučeno) |
| Označi u moj-eRačun kao preuzeto | *Da* (zadano) |

Gumbom **Provjeri vezu** provjerava se jesu li prijava i SoftwareId ispravni te koliko je dokumenata u ulaznom sandučiću u zadnjih 30 dana.

!!! warning "Planirani poslovi"
    Automatsko preuzimanje pretpostavlja da se **planirani poslovi** Dolibarra redovito (najmanje svakih sat vremena) izvode na poslužitelju (cron kod pružatelja hostinga, npr. svakih 15 minuta `scripts/cron/cron_run_jobs.php`). Izvodi li se zadatak, vidi se u *Početna → Postavke → Planirani poslovi* (stupac *Početni datum zadnjeg pokretanja*).

## Više tvrtki

Svaka tvrtka (npr. Green Resorts i zajednica suvlasnika) ima vlastite pristupne podatke i vlastiti ulazni sandučić. Modul treba aktivirati i postaviti u svakoj tvrtki.
