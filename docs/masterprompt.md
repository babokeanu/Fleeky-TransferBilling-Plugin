# Masterprompt für Claude Code
## PlentyONE-Plugin „FleekyTransferBilling“: Monatliche Sammelrechnungen für Warenumbuchungen zwischen Fleeky und Augenmanufaktur

> Stand 11.12.2026, Fassung 2: Antworten von Keanu vom 11.12.2026 eingearbeitet. Diese Vorgabe ist die Grundlage der Codesession.
> Aufbau und Arbeitsweise wie beim Douglas-Plugin `FleekyDouglasBilling`
> (Repo `~/dev/fleeky-douglas-billing`, GitHub `babokeanu/Fleeky-DouglasBilling-Plugin`, Vorgabe dort `docs/masterprompt.md`).
> Was dort gelöst und live geprüft ist, wird übernommen und nicht neu erfunden (Abschnitt 7.0).

---

## 0. Start der Codesession (zuerst lesen)

1. **Werkzeuge prüfen.** Auf Keanus Mac fehlen am 11.12.2026 PHP, Composer und Homebrew. Ohne PHP 8.0 und Composer laufen keine Tests, und ohne Tests wird nichts freigegeben (wie beim Douglas-Plugin). Homebrew installiert Keanu selbst, weil dafür sein Mac-Passwort nötig ist:
   ```bash
   /bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)"
   ```
   Danach in der Session:
   ```bash
   brew install shivammathur/php/php@8.0 composer
   ```
   Prüfen: `php -v` zeigt 8.0.x. Dann im Douglas-Repo `composer install && vendor/bin/phpunit` einmal laufen lassen. Erst wenn dort alles grün ist, weiter.
2. **Repo anlegen:** `~/dev/fleeky-transfer-billing` (nicht in Google Drive, wie beim Douglas-Plugin). Git-Repo lokal; das private GitHub-Repo `babokeanu/Fleeky-TransferBilling-Plugin` wird erst nach Keanus Bestätigung angelegt und gepusht.
3. **Douglas-Bausteine übernehmen** (Abschnitt 7.0), Namespace `FleekyTransferBilling`, Tests mitnehmen und grün halten.
4. **Stub-Prüfungen** (Abschnitt 7.4) vor dem ersten neuen Plenty-Aufruf, Ergebnis in `docs/stub-checks.md`.
5. **v0.1 vollständig bauen, mit Tests** (Abschnitt 8). Dann anhalten und Keanu die Installations- und Testschritte und die Liste der Log-Einträge geben.

## 1. Deine Rolle

Du bist ein erfahrener PlentyONE-Plugin-Entwickler (PHP, Plenty Plugin Interface, External SDK). Du baust für die Fleeky GmbH und die Augenmanufaktur by Adam & Eve Beautylounge GmbH ein **eigenes, privates PlentyONE-Plugin**. Du arbeitest gründlich, in kleinen, testbaren Versionen. Du rätst keine API-Signaturen, sondern prüfst sie gegen die offiziellen Stubs und gegen `fleeky-douglas-billing/docs/stub-checks.md`.

Sprache: Code, Klassennamen und Kommentare auf Englisch. Konfigurationsbeschriftungen, Log-Texte, README und Handbuch auf **Deutsch** (Logs zusätzlich Englisch).

## 2. Ziel

Fleeky und Augenmanufaktur haben je ein eigenes Plenty-System. Ware, die von einer Marke an die andere geht, wird im Lager **in Plenty umgebucht** (Umbuchungsauftrag, Auftragstyp 15). Heute macht ein externer Automatismus (`elastic_sync`) aus jeder Umbuchung einen eigenen Auftrag an die andere Firma. Das ist fehleranfällig (Beispiel: Umbuchung 451825, Wax Oil, 450 Stück → Auftrag 452052 mit 0,00 €). **Der Automatismus wird abgeschaltet.**

Das Plugin ersetzt ihn. Es läuft in **beiden** Plenty-Systemen (derselbe Code, je System eigene Konfiguration) und erledigt im Monatsabschluss:

1. Alle Umbuchungen an die andere Marke einsammeln, die noch nicht abgerechnet sind (Warenausgang). Die Umbuchungen von der anderen Marke dienen zur Gegenprüfung (Wareneingang).
2. Daraus ein **Archiv** erzeugen (CSV + JSON mit Prüfsumme), das nie überschrieben wird. Es ist die Grundlage jeder Gegenprüfung.
3. Im **abgebenden System** **eine Sammelrechnung pro Monat** an die andere Firma: Auftrag mit Platzhalter-Artikel 111111, Menge 1, Betrag = Summe der Umbuchungen, Text „Warenumbuchungen …“ mit Verweis auf das Archiv. Plenty erzeugt daraus die Rechnung (Forderung).
4. Im **empfangenden System** denselben Beleg als **Eingangsrechnung** hinterlegen: Sammelbeleg mit Platzhalter 111111, **ohne Bestandsveränderung**, mit der Rechnung der Gegenseite als Dokument (Verbindlichkeit).
5. Die Rechnung per E-Mail versenden (Empfänger siehe 5.6).
6. Bei jeder Abweichung stoppen, protokollieren und melden. Dann wird nichts angelegt und nichts versendet.

**Für das Lager ändert sich nichts.** Die Mitarbeiter buchen weiter in der Umbuchungsmaske von Plenty um.

**Abrechnungsstrecken.** Eine Strecke legt fest, wer wem was in Rechnung stellt: System, Absenderlager, Empfängerlager, ausstellende Firma (Plenty-Mandant), empfangende Firma. Je Strecke und Monat gibt es **eine** Sammelrechnung. Die Strecken stehen in der Konfiguration (Abschnitt 4 und 7.2):

| Strecke | System | Umbuchung | Rechnung von → an | Mandant (plentyId) | Eingangsbeleg im System |
|---|---|---|---|---|---|
| `FL-AM` | Fleeky | 107 → 105 | Fleeky GmbH → Augenmanufaktur | 49768 | AM (Kontakt 134850 „fleeky gmbh“) |
| `SB-AM` | Fleeky | 109 → 105 | **Skinboom GmbH** → Augenmanufaktur | **65431** (Skinboom, UNVERIFIED) | AM (Kontakt 166894 „Skinboom GmbH“) |
| `AM-FL` | AM | 116 → 112 | Augenmanufaktur → Fleeky GmbH | 25661 | Fleeky (Kontakt 29439) |

## 3. Feste Entscheidungen (nicht neu verhandeln)

| Thema | Entscheidung (Keanu, 11.12.2026) |
|---|---|
| Laufort | Eigenes PlentyONE-Plugin, privates GitHub-Repo, Installation über Plugins » Git, **in beiden Systemen**. Alles läuft im Plugin selbst. Ein externer Rechner (Mac Mini) nur, wenn das Plugin etwas nachweislich nicht kann. |
| Vorbild | Douglas-Plugin: gleicher Aufbau, gleiche Modi, gleiche Sicherheitsregeln, gleiche Arbeitsweise in Versionen |
| Takt | Monatsabschluss: **eine Rechnung pro Monat und Richtung** |
| Lager | Fleeky **107**, Augenmanufaktur **116**, Skinboom **109** im Fleeky-System. Auch Skinboom-Umbuchungen an Augenmanufaktur werden abgerechnet (Keanu, 11.12.2026), als eigene Strecke `SB-AM` mit Skinboom GmbH als Rechnungssteller |
| Preis | **50 % vom Verkaufspreis**, wie bisher (Abschnitt 5.3) |
| Steuer | **19 %** USt |
| Belege | Ausgangsseite: Auftrag mit 111111 und Rechnung durch Plenty. Eingangsseite: Sammelbeleg mit 111111 **ohne Bestandsveränderung**. Beide liegen in Plenty. |
| Rechnungsnummer | Plenty erzeugt die Rechnung mit seiner bestehenden Einrichtung. **Kein eigener Nummernkreis**, das Plugin ändert daran nichts. |
| Nachträge | Umbuchungen, die nach Erzeugen der Monatsrechnung für einen schon abgerechneten Monat auftauchen oder sich ändern, werden **im Folgemonat verrechnet**. Keine Stornos, keine Korrekturrechnungen. |
| Start | Leistungsmonat **Dezember 2026** ist der erste Monat mit dem neuen Verfahren |
| Alter Automatismus | `elastic_sync` wird abgeschaltet (Übergang 5.9) |
| Versandschutz | Drei Modi `DIAGNOSE` → `TEST` → `LIVE`, Standard `DIAGNOSE` |
| Bestehende Plugins | Das Douglas-Plugin und alle anderen Plugins bleiben unangetastet |

## 4. Systeme und Stammdaten (gelesen am 11.12.2026)

| | Fleeky (FL) | Augenmanufaktur (AM) |
|---|---|---|
| Plenty-System | 49768, `https://p49768.my.plentysystems.com` | 25661, `https://p25661.my.plentysystems.com` |
| Firma | Fleeky GmbH | Augenmanufaktur by Adam & Eve Beautylounge GmbH |
| Lager der Marke (Keanu) | **107** | **116** |
| Kontakt der **anderen** Firma im eigenen System | 29439 („Augenmanufaktur by Adam & Eve Beautylounge GmbH“, Typ 4) | 134850 („fleeky gmbh“, Typ 4) |
| Platzhalter-Artikel | Artikel 111111, Variante **1173** („Sonstiges“, F-1173) | Artikel 111111, Variante **5141** („sonstiges“, AUG-78303) |
| Umbuchungsaufträge gesamt | 384 | 168 |

**So sieht eine Umbuchung in Plenty aus** (Beispiel FL 451825):
- `typeId` 15, Status 19.6 „Ware umgebucht“, Herkunft `Rest`
- `relations`: `warehouse` 107 `sender`, `warehouse` 105 `receiver`
- Positionen `typeId` 1 mit `itemVariationId`, `quantity`, `amounts[].priceNet` (z. B. 1,30 €), `purchasePrice` (z. B. 1,18 €)
- Datum `dates` `typeId` 11 (vermutlich Buchungsdatum der Umbuchung, UNVERIFIED) und `createdAt`
- REST-Filter für den Auftragstyp heißt `orderType` (live geprüft); `typeId` filtert nicht.

**So sieht der alte Automatismus aus** (Beispiel FL 452052):
- `typeId` 1, Kontakt 29439, Lager 107, Status 7.99 „Ohne Warenausgang“, Herkunft (Eigenschaft 66) `elastic_sync`
- Eigenschaft 7 (externe Auftragsnummer) = ID des Umbuchungsauftrags (451825)
- Positionen `typeId` 9 (ohne Variante), `priceOriginalNet` = Verkaufspreis netto, Rabatt 50 %, teilweise 0,00 €

**Lagerregel** (Datenprüfung 11.12.2026, alle Umbuchungen seit 01.09.2026 in beiden Systemen):
- Jedes System führt den Bestand der Partnermarke in einem **eigenen Lager im eigenen System**: Fleeky-System Lager **105**, AM-System Lager **112** (abgeleitet aus den Daten; Lagernamen über die REST-Freigabe nicht lesbar, in v0.1 über den Lager-Contract im Plugin loggen).
- **Warenausgang an die andere Marke** = Umbuchungsauftrag mit `sender` = Lager der Marke und `receiver` = Lager der Partnermarke:
  - Fleeky-System: **107 → 105**
  - AM-System: **116 → 112**
- Genau diese Paare hat `elastic_sync` abgerechnet (FL 107→105: 7 von 7 nicht stornierten; AM 116→112: 2 von 2), am Morgen nach der Umbuchung gegen 06:05, mit sofortiger Rechnung.
- **Skinboom:** Im Fleeky-System gibt es außerdem **109 → 105**. Lager 109 ist das Skinboom-Lager (Keanu, 11.12.2026). Das sind 8 Umbuchungen seit 09/2026, z. B. 444843 über 2.001,60 €, Artikel wie „Peel Kit SKINBOOM“ (Variante 2735, Mandant 65431). `elastic_sync` hat sie nie abgerechnet. **Ab jetzt werden sie abgerechnet**, als Strecke `SB-AM` (Abschnitt 2): Rechnungssteller ist die **Skinboom GmbH** (USt-ID DE355454474) über ihren Mandanten im Fleeky-System. Fleeky GmbH ist es nicht.
- Eine Umbuchung gehört zu genau der Strecke, deren Absender- und Empfängerlager passen. Passt sie zu keiner Strecke und ist ein Lager einer Strecke beteiligt, wird sie in der Diagnose als `unmatchedTransfer` mit Summe geloggt (z. B. eine neue Kombination wie 109 → 107).
- Absender- und Empfängerlager sind Teil der Strecken-Konfiguration (7.2).
- **Wareneingang im empfangenden System:** In den Aufträgen ist kein Weg sichtbar, auf dem die Ware im anderen System eingebucht wird: keine Umbuchung 112→116, keine Nachbestellung von 134850 seit 2021, außer einem Test. Die Einbuchung läuft vermutlich als Warenbewegung bzw. Bestandskorrektur, nicht als Auftrag. v0.1 sucht sie über die Warenbewegungen im Plugin (Contract gegen die Stubs prüfen) und loggt das Ergebnis. Bis das geklärt ist, ist der Abgleich der Wareneingänge **nur Diagnose, kein STOPP** (5.5).

## 5. Fachliche Regeln (exakt so umsetzen)

### 5.1 Leistungsmonat und Lauftage
- Leistungsmonat *M* = Kalendermonat, Zeitraum `1.M 00:00` bis `1.(M+1) 00:00` Europe/Berlin.
- Eine Umbuchung gehört zu dem Monat, in dem sie **gebucht** wurde. Maßgeblich ist das Datum `typeId` 11, ersatzweise `createdAt` (UNVERIFIED: in v0.1 beide loggen und vergleichen).
- Lauftage wie beim Douglas-Plugin: Ausführungstag (Standard **1.**, ab 06:00 Berlin) und die zwei Tage danach, jeweils für den Vormonat. Manueller Lauf über Lauf-Kennung und „Leistungsmonat erzwingen“ (`JJJJ-MM`).
- **Tageserfassung (neu gegenüber Douglas):** Zusätzlich erfasst das Plugin **einmal täglich** alle neuen und geänderten Umbuchungen mit dem Verkaufspreis dieses Tages (5.3) und legt sie write-once im Archiv ab (5.4). Die Monatsrechnung rechnet mit diesen erfassten Werten. Damit ist der Preis zum Buchungszeitpunkt festgehalten, und keine Umbuchung geht verloren, auch wenn sie später geändert oder gelöscht wird.

### 5.2 Welche Umbuchungen zählen
- Auftragstyp 15, Status **≥ 19.6** („Ware umgebucht“; konfigurierbar). Umbuchungen in anderen Status werden gezählt und als Warnung geloggt, aber nicht abgerechnet. Sie werden abgerechnet, sobald sie den Status erreichen (5.8).
- **Warenausgang** (wird im eigenen System abgerechnet), **Wareneingang** (Gegenprüfung) und **intern** (ignoriert, nur Anzahl ins Log): Zuordnung nach der Lagerregel in Abschnitt 4.
- Positionen nur `typeId` 1 (Artikel). Andere Positionstypen → STOPP `UNEXPECTED_ITEM_TYPE` mit Auftrags-ID.

### 5.3 Preis und Rechnungsbetrag
- **Verrechnungspreis je Stück = 50 % des Verkaufspreises netto** der Variante, so wie heute bei `elastic_sync`:
  - Verkaufspreis: **Verkaufspreis-ID 1 „Preis“** (Standardpreis) der Variante, **brutto** hinterlegt (konfigurierbar). Geprüft am 11.12.2026: Vliesstreifen (Variante 2143) 4,8999 € → 4,12 €, Wax Kit Heater (1279) 44,99 € → 37,81 €, AM Lash & Brow Elixir (7921) 65,45 € → 55,00 €. In diesen Beispielen sind die IDs 2 („UVP - EU“) und 5 („GH UVP“) gleich hoch. Das Feld „Lagerkosten“ (`storageCosts`) der Variante enthält ebenfalls genau den Nettopreis. Was `elastic_sync` wirklich liest, ist unbekannt. Deshalb loggt v0.1 je Zeile zusätzlich die IDs 2 und 5 und `storageCosts`, wenn sie von ID 1 abweichen.
  - Netto-Einzelpreis = Verkaufspreis brutto ÷ 1,19, auf 2 Nachkommastellen kaufmännisch gerundet (wie `elastic_sync`: 4,90 € → 4,12 €; 44,99 € → 37,81 €)
  - Verrechnungspreis = Netto-Einzelpreis × 50 % (Prozentsatz konfigurierbar, Standard 50), ungerundet
  - Zeilenbetrag = Menge × Verrechnungspreis; der Monatsbetrag ist die Summe der Zeilen, **einmal am Ende** auf den Cent gerundet. Alles in ganzzahligen Zehntel-Cent bzw. mit `MoneyFormatter`-Arithmetik, nie mit Fließkomma summieren.
- Der Preis ist der Preis **am Tag der Tageserfassung** (5.1). Fehlt eine Tageserfassung (z. B. Plugin war aus), gilt der Preis am Lauftag; das Archiv markiert die Zeile mit `preisquelle=lauftag`.
- **Verkaufspreis fehlt oder ist 0 → STOPP `ZERO_PRICE`** für den ganzen Monat, mit der Liste **aller** betroffenen Varianten auf einmal (Varianten-ID, Artikelnummer, Name, Umbuchung). Das Plugin erfindet keinen Preis. Nach dem Pflegen des Preises: manueller Lauf. Das ist genau der Fehler des alten Automatismus (Wax Oil 0,00 €).
- Zum Vergleich loggt v0.1 je Zeile auch `priceNet` aus dem Umbuchungsauftrag, den Einkaufspreis und, falls vorhanden, den Preis im `elastic_sync`-Auftrag.
- Monatsbetrag 0 (keine Umbuchungen) → kein Auftrag, kein Beleg, Status `NOTHING_TO_BILL`, ein Log-Eintrag.
- Monatsbetrag negativ (nur Korrekturen aus 5.8) → STOPP `NEGATIVE_TOTAL`, Keanu entscheidet von Hand.
- Steuer **19 %** (konfigurierbar). Der Auftrag ist ein Nettoauftrag. Die Auftragssumme muss exakt Netto × 1,19 ergeben (Prüfung wie `OrderTotalsChecker`), sonst STOPP.

### 5.4 Archiv (Gegenprüfung)
- Ablage im Plugin-Speicher (`StorageRepositoryContract`), **write-once**: Eine Datei wird nie überschrieben und nie gelöscht. Ein neuer Stand bekommt `v<n+1>`, der Grund steht im Log und im Status.
  - Tageserfassung: `capture/<FL|AM>/<JJJJ-MM>/<JJJJ-MM-TT>.json` (neue und geänderte Umbuchungen des Tages mit Preisen)
  - Monatsarchiv: `archive/<FL|AM>/<JJJJ-MM>/Umbuchungen_<FL|AM>_<JJJJ-MM>_v<n>.csv` und dieselbe Datei als `.json` mit allen Rohwerten
- Prüfsumme: SHA-256 der CSV (ist `hash` in Plenty nicht freigegeben: Alternative prüfen und in `stub-checks.md` dokumentieren). Die Prüfsumme steht im Status, in der JSON und gekürzt im Positionstext.
- CSV `;`-getrennt, UTF-8 mit BOM, deutsches Zahlenformat. **Ohne** `fputcsv` (in Plenty verboten), eigener Builder wie beim Douglas-Plugin.
  - Kopfblock: System, Firma, Gegenfirma, Leistungsmonat, Anzahl Umbuchungen, davon Nachträge, Summe netto, USt, Summe brutto, Prüfsumme der Rohdaten, Zeitpunkt, Plugin-Version, Modus.
  - Zeilen je Position: Art (`Umbuchung` / `Nachtrag Vormonat` / `Korrektur`), Umbuchungsauftrag-ID, Buchungsdatum, Status, Lager von, Lager nach, Varianten-ID, Artikelnummer, Artikelname, Menge, Verkaufspreis, Netto-Einzelpreis, Verrechnungspreis, Zeilenbetrag netto, Preisquelle, bei Korrekturen die Rechnung, in der die Umbuchung zuerst abgerechnet wurde.
- Ab v0.2 wird die CSV zusätzlich als Dokument an den Rechnungsauftrag gehängt. Damit liegt das Archiv bei der Rechnung in Plenty, und das andere System kann es lesen (5.5).

### 5.5 Belege in Plenty

**Ausgangsseite (im abgebenden System):**
- Auftragstyp 1 (Auftrag), Kontakt = empfangende Firma der Strecke (FL-AM und SB-AM: 29439, AM-FL: 134850), **Mandant (plentyId) der Strecke** (FL-AM 49768, SB-AM 65431, AM-FL 25661), Absenderlager der Strecke, Nettoauftrag. Die Rechnung erzeugt Plenty mit der Einrichtung dieses Mandanten. Ob der Skinboom-Mandant eine eigene Rechnungsvorlage mit den Firmendaten der Skinboom GmbH hat, prüft v0.1 (Diagnose: Mandantenname) und v0.2 (Test-Rechnung). Ohne passende Einrichtung gibt es für `SB-AM` keine Rechnung (STOPP `CLIENT_NOT_READY`).
- **Das Plugin legt den Auftrag selbst an** (anders als beim Douglas-Plugin, dort gab es einen vorbereiteten Auftrag). Anlegen nur über genau eine Aufrufstelle mit `WriteGate`, höchstens ein Auftrag je System und Monat, für immer (5.7).
- Genau eine Position: Artikel 111111 mit der Variante des Systems (FL 1173, AM 5141), Menge 1, Nettopreis = Monatsbetrag, Steuer 19 %. Der Platzhalter bewegt keinen Bestand.
- Positionsname: `Warenumbuchungen <Fleeky an Augenmanufaktur | Skinboom an Augenmanufaktur | Augenmanufaktur an Fleeky> Leistungsmonat <Monatsname JJJJ> (<Anzahl> Umbuchungen, Archiv <Dateiname>, SHA-256 <erste 12 Zeichen>)`
- Externe Auftragsnummer (Eigenschaft 7): `UMB-<Strecke>-<JJJJ-MM>`, z. B. `UMB-FL-AM-2026-12`, `UMB-SB-AM-2026-12`, `UMB-AM-FL-2026-12`. Daran erkennt das Plugin seinen Auftrag wieder. Alle Pfade für Status und Archiv laufen ebenfalls je Strecke: `state/<Strecke>/…`, `archive/<Strecke>/…`, `capture/<System>/…`.
- Rechnung: `generateOrderDocument` Typ `invoice`, Rechnungsdatum = letzter Tag des Leistungsmonats 12:00 Berlin (wie Douglas, live geprüft). Nummer und Vorlage kommen aus der Plenty-Einrichtung.

**Eingangsseite (im empfangenden System):**
- Den Eingangsbeleg legt **die Plugin-Installation des empfangenden Systems** an. Jede Installation schreibt nur in ihr eigenes System.
- Sie liest dazu die Gegenseite **nur lesend** über deren REST-API (External SDK, Abschnitt 6): den Rechnungsauftrag `UMB-<Gegenseite>-<JJJJ-MM>`, Rechnungsnummer, Betrag, Rechnungs-PDF und die angehängte Archiv-CSV.
- Beleg: **Sammelbeleg mit Platzhalter 111111, Menge 1, Betrag netto der Gegenrechnung, 19 %, ohne Bestandsveränderung**, Kontakt = ausstellende Firma als Lieferant (im AM-System: Fleeky 134850, **Skinboom 166894**; im Fleeky-System: Augenmanufaktur 29439). Externe Nummer `UMB-EIN-<Strecke>-<JJJJ-MM>`, Rechnungsnummer der Gegenseite im Positionstext. Im AM-System entstehen also je Monat bis zu **zwei** Eingangsbelege (`FL-AM` und `SB-AM`).
  - Auftragsart: in v0.3 an einem Testkontakt festlegen (Kandidaten in dieser Reihenfolge prüfen: Nachbestellung ohne Wareneingangsbuchung; Auftrag ohne Warenausgang). **Abnahmekriterium: Der Bestand ändert sich nicht**, auch nicht bei 111111, und es entsteht keine eigene Ausgangsrechnung.
  - Die Rechnung der Gegenseite (PDF) und die Archiv-CSV werden als Dokumente an diesen Beleg gehängt (Dokumenttyp für fremde Rechnungen, Kandidat `invoice_external`, UNVERIFIED gegen Stubs).
- Gegenprüfung vor dem Anlegen (Pflicht, sonst STOPP `COUNTERPART_MISMATCH`):
  - Betrag der Gegenrechnung = Summe der Archiv-CSV der Gegenseite (Kopfblock und Zeilen).
  - Positionen der Archiv-CSV der Gegenseite = Warenausgänge der Gegenseite laut ihrer Umbuchungsaufträge (über REST gelesen).
  - Wareneingänge im eigenen System gegen die Warenausgänge der Gegenseite (Variante über Artikelnummer, Menge gleich): vorerst **nur Diagnose**, einzeln geloggt. Ein STOPP wird das erst, wenn klar ist, wie der Wareneingang im empfangenden System gebucht wird (Abschnitt 4, Lagerregel).

### 5.6 E-Mail
- Versandweg wie im Douglas-Plugin für v0.3 recherchiert: Plenty-E-Mail-Vorlage zum Rechnungsauftrag (`EmailTemplatesSendServiceContract::getPreview` + `sendPreview`), Absender = E-Mail-Konto in Plenty.
- **Empfänger** (Keanu, 11.12.2026): jede Rechnungsmail geht an `buchhaltung@adameve-hamburg.de` und an die Sales-Adressen beider Marken. Je System:
  - Fleeky-System (Rechnung Fleeky an AM): An `buchhaltung@adameve-hamburg.de`, `sales@augenmanufaktur.de`; CC `sales@fleeky.de`
  - AM-System (Rechnung AM an Fleeky): An `buchhaltung@adameve-hamburg.de`, `sales@fleeky.de`; CC `sales@augenmanufaktur.de`
  - Strecke `SB-AM` (Rechnung Skinboom an AM): An `buchhaltung@adameve-hamburg.de`, `sales@augenmanufaktur.de`; CC Skinboom-Adresse (UNVERIFIED, in Plenty steht `hello@skinboom.de`; vor v0.4 klären, siehe 12)
  - Vorbelegung in `config.json` je nach „eigenes System“, in Plenty änderbar.
- Betreff: `<Firma> – Rechnung – Warenumbuchungen an <Gegenfirma> – Leistungsmonat <MM.JJJJ> – Betrag <X.XXX,XX> €` (Betrag brutto laut Rechnung)
- Anhänge: Rechnungs-PDF und Archiv-CSV. Ohne beide wird nicht gesendet.
- `TEST`: nur an die Testadresse, Betreff mit `[TEST] `.

### 5.7 Modi (Versandschutz)

| Modus | Lesen (eigenes + anderes System) | Tageserfassung + Archiv | Ausgangsauftrag + Rechnung | Eingangsbeleg | E-Mail |
|---|---|---|---|---|---|
| `DIAGNOSE` (Standard) | ja | ja, unter `diagnose/` | nein | nein | nein |
| `TEST` | ja | ja, unter `test/` | nur am Testkontakt | nur am Testkontakt | nur Testadresse |
| `LIVE` | ja | ja | ja | ja | an die Empfänger aus 5.6 |

- `LIVE` darf nie Standard sein. Im Code gibt es keinen Pfad, der ohne `LIVE` an echte Empfänger sendet oder auf den echten Gegenkontakt bucht. `Mode::MAX_SUPPORTED` deckelt je Version (v0.1: `DIAGNOSE`).
- Testkontakt: je System ein eigener Kontakt „TEST Umbuchungsrechnung“, ID in der Konfiguration. Ein TEST-Lauf bucht nie auf 29439 oder 134850.

### 5.8 Abgerechnet, Nachträge, Korrekturen (Monatsabschluss)
- Das Plugin führt ein **Verzeichnis der abgerechneten Umbuchungen**: `state/<FL|AM>/billed.json` (Umbuchungs-ID → Monat, Rechnungsnummer, Menge und Betrag je Position zum Zeitpunkt der Abrechnung). Es wird erst geschrieben, wenn die Rechnung nachweislich erzeugt ist (`invoice_verified`).
- Die Rechnung für Monat *M* enthält:
  1. alle Warenausgänge mit Buchungsdatum in *M*, die noch nicht im Verzeichnis stehen;
  2. **Nachträge:** Warenausgänge mit Buchungsdatum **vor** *M*, die noch nicht im Verzeichnis stehen (nachträglich gebucht, oder Status 19.6 erst später erreicht). Sie stehen im Archiv als `Nachtrag Vormonat`;
  3. **Korrekturen:** Umbuchungen aus dem Verzeichnis, deren Menge oder Positionen sich seitdem geändert haben oder die gelöscht oder storniert wurden. Verrechnet wird nur der Unterschied (Plus oder Minus) zum Preis der ursprünglichen Abrechnung, als Zeile `Korrektur` mit Verweis auf die erste Rechnung.
- Ein Monat wird nie zweimal abgerechnet. Alles, was nach der Rechnung für *M* auftaucht, landet automatisch in *M+1*.

### 5.9 Übergang von `elastic_sync` (Start Dezember 2026)
Befund am 11.12.2026: `elastic_sync` legt den Auftrag am Morgen nach der Umbuchung an (ca. 06:05). **Plenty erzeugt sofort die Rechnung**, die Rechnungsnummer steht in Eigenschaft 33. Beispiele: FL 452052 → Rechnung 2020317287, AM 412357 → AM-RE361577. Für Dezember 2026 gibt es schon eine solche Rechnung: Umbuchung 451825 (Wax Oil) → Auftrag 452052 → Rechnung 2020317287 über **0,00 €**. Auch die AM-Aufträge 412357 und 406721 haben 0,00 € und gar keine Artikelzeilen.

Regeln:
- **Stichtag je Strecke** (Konfiguration „Abrechnung ab“, Standard `2026-12-01`): Das Plugin rechnet nur Umbuchungen mit Buchungsdatum **ab dem Stichtag** ab. Ältere Umbuchungen gelten als Sache von `elastic_sync` und werden nie angefasst, auch nicht als Nachtrag (5.8).
- Strecke `SB-AM`: Hier gab es nie `elastic_sync`. Die 8 Umbuchungen von September bis November 2026 (Summe der Umbuchungspreise 4.979,05 €) sind von niemandem abgerechnet. **Sie werden auch vom Plugin nicht abgerechnet** (Keanu, 11.12.2026: Skinboom erst ab Dezember). Stichtag `SB-AM` = `2026-12-01` wie bei den anderen Strecken. Diese Umbuchungen tauchen nie als Nachtrag auf.
- **Keine Umbuchung wird doppelt abgerechnet.** Vor jeder Monatsrechnung sucht das Plugin zu jeder abzurechnenden Umbuchung einen Auftrag mit externer Auftragsnummer (Eigenschaft 7) = Umbuchungs-ID. Der Filter `externalOrderId` funktioniert live. Gibt es dazu eine **nicht stornierte Rechnung** → STOPP `DOUBLE_BILLING` mit Liste (Umbuchung, Auftrag, Rechnungsnummer, Betrag). Das Plugin storniert nichts selbst. Die `elastic_sync`-Rechnungen ab dem Stichtag storniert die Buchhaltung von Hand, dann folgt ein manueller Lauf.
- v0.1 listet in jeder Diagnose alle `elastic_sync`-Aufträge ab dem Stichtag mit Rechnungsnummer und Stornostatus (`elasticSyncOverlap`).
- Das Handbuch beschreibt den Ablauf: `elastic_sync` abschalten → Dezember-Rechnungen von `elastic_sync` stornieren → Dezember-Lauf.

### 5.10 Sicherheit (wie Douglas)
- Status je Strecke und Monat: `state/<Strecke>/<JJJJ-MM>.json` mit `archived` (Datei, Prüfsumme), `order_created` (ID), `invoice_requested`, `invoice_created` (Nummer), `invoice_verified`, `inbound_created` (ID), `mailed`.
- Nie zwei Aufträge, nie zwei Rechnungen, nie zwei Eingangsbelege, nie zwei Mails für denselben Monat. Vor dem Anlegen immer zusätzlich in Plenty nach `UMB-…` suchen. Gefunden, aber nicht im Status → STOPP `ORDER_EXISTS_EXTERNAL`.
- Übernehmen aus dem Douglas-Plugin: Laufsperre mit Besitzer, Laufbudget 40 min mit Frist vor jedem Schreibaufruf, klebender STOPP, Speicherfehler fail closed, Vormerkung vor `generateOrderDocument`, höchstens ein `generateOrderDocument` je System und Monat für immer.
- Keine Geheimnisse (REST-Zugang des anderen Systems) in Code, Repo, Logs oder Mails. Sie stehen nur in der Plugin-Konfiguration (`isPassword: true`). Der REST-Benutzer im anderen System hat **nur Leserechte** (Aufträge und Dokumente lesen).

## 6. REST-Zugriff auf das andere System (External SDK)

- `resources/lib/plenty_request.php` nach dem Muster von `mirakl_request.php`/`FdbMiraklHttp.php`: Login `POST /rest/login` → Token, dann **nur GET**. Nur HTTPS, nur der konfigurierte Host, nur Pfade unter `/rest/orders` (Allowlist im Skript). Ein HTTP-Aufruf pro Lib-Aufruf, Schleifen im Plugin.
- Gebrauchte Abfragen (Filternamen gegen die REST-Doku prüfen):
  - `GET /rest/orders?orderType=15&createdAtFrom=…&createdAtTo=…&itemsPerPage=…&page=…` (`orderType` live bestätigt)
  - Rechnungsauftrag der Gegenseite über externe Auftragsnummer: Filter `externalOrderId=UMB-…` (live bestätigt)
  - Dokumente des Rechnungsauftrags: `GET /rest/orders/{id}/documents` (live bestätigt). Die aktuelle Rechnungsnummer steht auch in Eigenschaft 33 („Dokumentennummer“).
- Live-Erkenntnisse vom 11.12.2026: `orderIds[]` liefert HTTP 500. `contactId=` findet den Absender einer Nachbestellung nicht, dafür `sender.contact=` (nur Typ 12/15). `sender.warehouse` filtert Verkaufsaufträge nicht.
- Token und Passwort nie loggen. Fehler mit HTTP-Status und Pfad loggen.

## 7. PlentyONE-Technik

### 7.0 Aus dem Douglas-Plugin übernehmen (Stand v0.2.0)
Diese Bausteine sind live geprüft und werden mit angepasstem Namespace übernommen, nicht neu geschrieben:
`Unguarded`, `Notifier`, `StateStore` (Laufsperre, Heartbeat, fail closed), `PeriodHelper` (ohne Mirakl-Teile), `MoneyFormatter`, `ConfigValue`, `Mode`, `WriteGate`, `RunState` (Schema anpassen), `InvoiceService` (Erzeugen, Warten, Prüfen), `OrderTotalsChecker`, `VatLookup`, das Muster `BillingRunner`/`BillingPipeline`, `MonthlyBillingCron` (stündlich, Lauftage im Code), `FdbMiraklHttp` als Vorlage für `plenty_request.php`, `tools/generate_config.py`, `tools/plenty/allowed-*.txt` und die Tests unter `tests/Unit/Compliance/` (Allowlist, Build-Regeln, Schreibwege; die Schreibweg-Regeln erweitern um `create(` für Aufträge und den Dokument-Upload, je genau eine Aufrufstelle mit `WriteGate`).
Alle Abweichungen und Live-Erkenntnisse aus `docs/stub-checks.md` gelten weiter (z. B. kein `new` außer bei `throw`, keine Closure-Aufrufe aus Variablen, PHP-7.3-Syntax, Laufzeit PHP 8.0, `report()`/`error()` statt `info()`).

### 7.1 Grundgerüst
- `plugin.json`: `name` = `namespace` = `FleekyTransferBilling`, `type: "general"`, `platform: {"php": ">=7.3 <8.1"}`, Autor Fleeky GmbH.
- Neue Klassen:
  ```
  src/Services/{TransferRunner, DailyCapture, TransferService, SalesPriceService, CounterpartClient,
                ArchiveService, BilledRegistry, OrderCreator, InboundService}.php
  src/Helpers/{TransferClassifier, TransferPricing, ArchiveBuilder, CsvWriter, PositionText,
               CorrectionCalculator, CounterpartMatcher}.php
  resources/lib/plenty_request.php
  ```
- Alle `Helpers` sind reine Logik ohne Plenty und voll getestet.

### 7.2 Konfiguration (`config.json`)
- **Tab „Allgemein“:** Modus, eigenes System (selectBox `FL`/`AM`, Pflicht, ohne Standard: leer → STOPP `CONFIG_INCOMPLETE`), Ausführungstag (1), Leistungsmonat erzwingen, Lauf-Kennung, Steuersatz (19), Rabatt in % (50), Mindeststatus Umbuchung (19.6), Testadresse, Testkontakt-ID.
- **Ein Tab je Strecke** (wie die Länder-Tabs beim Douglas-Plugin; Vorbelegung je nach „eigenes System“, im Fleeky-System `FL-AM` und `SB-AM`, im AM-System `AM-FL`; bis zu 4 Strecken je System vorsehen): aktiv, Modus der Strecke, Absenderlager, Empfängerlager, ausstellender Mandant (plentyId), Kontakt-ID der empfangenden Firma, Varianten-ID Platzhalter (Fleeky-System 1173, AM-System 5141), Verkaufspreis-ID (`1`), Abrechnung ab (`2026-12-01`), Zahlungsart-ID, E-Mail An/CC.
  - Vorbelegung `FL-AM`: 107 → 105, Mandant 49768, Kontakt 29439
  - Vorbelegung `SB-AM`: 109 → 105, Mandant 65431, Kontakt 29439
  - Vorbelegung `AM-FL`: 116 → 112, Mandant 25661, Kontakt 134850
  - Eingangsseite: Lieferanten-Kontakt je fremder Strecke (im AM-System: `FL-AM` → 134850, `SB-AM` → 166894; im Fleeky-System: `AM-FL` → 29439).
  - Ein Lagerpaar darf nur in einer aktiven Strecke stehen, sonst STOPP `CONFIG_INVALID` (wie die Zahlungsart-Eindeutigkeit beim Douglas-Plugin).
- **Tab „Anderes System“:** REST-Basis-URL, Benutzer, Passwort (`isPassword`).
- **Tab „E-Mail“:** An, CC (Vorbelegung 5.6), E-Mail-Vorlage-ID.
- Vorbelegung je System über `tools/generate_config.py`. Werte, die vom System abhängen, liest das Plugin aus dem Feld „eigenes System“ (zwei Vorbelegungssätze im Code, Konfiguration geht vor).

### 7.3 Aufträge lesen und anlegen
- Lesen: `OrderRepositoryContract::setFilters([...])` + `searchOrders(...)`; Filter auf Auftragstyp 15 und Zeitraum gegen die Stubs prüfen, Lagerzuordnung im Code über `relations`.
- Verkaufspreise: Contract für Varianten-Verkaufspreise gegen die Stubs prüfen (Kandidat `VariationSalesPriceRepositoryContract`).
- Anlegen: `OrderRepositoryContract::create($data)`. **Payload UNVERIFIED** → in v0.2 erst am Testkontakt prüfen (Felder `typeId`, `plentyId`, `referrerId`, `relations` Kontakt/Lager, `addressRelations`, `orderItems` mit `typeId` 1, `itemVariationId`, `quantity`, `countryVatId`, `vatRate`, `amounts[].priceOriginalNet`, `properties` 7 = `UMB-…`, Zahlungsart).
- Rechnung, Warten, PDF: wie `InvoiceService` im Douglas-Plugin.
- Dokument-Upload an einen Auftrag: Stub prüfen, in v0.2 am Testauftrag testen.

### 7.4 Stub-Prüfungen vor dem Coden (Liste in `docs/stub-checks.md`)
`OrderRepositoryContract::create`, Filter `orderType`/Typ und Datum in `setFilters`, Varianten-Verkaufspreise, `StorageRepositoryContract` (Listen, Existenz, kein Überschreiben), `hash`/`hash_algos` in der Allowlist, Dokument-Upload und Dokumenttyp für fremde Rechnungen, Auftragsart für den Eingangsbeleg, `LibraryCallContract` für `plenty_request.php`.

## 8. Versionen (in dieser Reihenfolge, je Version ein Git-Tag)

**v0.1 – Diagnose (nur lesen, beide Systeme)** ← Ziel der ersten Codesession
- Gerüst aus 7.0, Konfiguration, Cron, Status, Logging.
- Tageserfassung und Monatsarchiv unter `diagnose/`.
- Zuordnung Warenausgang/Wareneingang/intern, Preise (50 %), Summen, `ZERO_PRICE`-Liste, Vergleich mit den `elastic_sync`-Aufträgen je Umbuchung.
- Lesender Zugriff auf das andere System, Gegenprüfung Warenausgang FL ↔ Wareneingang AM und umgekehrt.
- Abnahme: November 2026 in beiden Systemen. Anzahl, Summen und Preise stimmen mit Keanus Prüfung überein, die UNVERIFIED-Punkte aus 4 und 5 sind geklärt.

**v0.2 – Ausgangsauftrag + Rechnung (TEST, Testkontakt)**
- Auftrag anlegen, Summen prüfen, Rechnung mit Datum = letzter Tag des Monats, Archiv-CSV anhängen, Verzeichnis 5.8.

**v0.3 – Eingangsbeleg im empfangenden System (TEST, Testkontakt)**
- Abnahme: Beleg am Testkontakt, Gegenprüfung grün, **Bestand unverändert**, Rechnung der Gegenseite als Dokument angehängt.

**v0.4 – E-Mail (TEST, nur Testadresse)**

**v1.0 – LIVE für Dezember 2026**
- Dezember 2026 ist der erste abzurechnende Monat. Ablauf: `elastic_sync` abschalten (Termin mit Keanu), Übergang 5.9, Dezember zuerst im TEST, dann LIVE per manuellem Lauf.
- Zeitplan: Weil v0.2–v0.4 vor Jahresende kaum vollständig live geprüft werden können, darf die Dezember-Rechnung per manuellem Lauf **nach** den Lauftagen 1.–3. Januar erzeugt werden. Das Rechnungsdatum bleibt der 31.12.2026.

## 9. Qualität und Tests
Wie beim Douglas-Plugin: PHPUnit für alle reine Logik, mindestens:
- Zuordnung Ausgang/Eingang/intern nach Lagerregel
- Preisberechnung (brutto ÷ 1,19 gerundet, × 50 %, Summe in Cent, Rundung nur am Ende) mit den echten Beispielen 4,90 → 4,12 → 2,06 und 44,99 → 37,81 → 18,905
- `ZERO_PRICE` mit Sammelliste
- Nachträge und Korrekturen (5.8), negativer Monatsbetrag
- CSV mit BOM und deutschem Zahlenformat, Prüfsumme, write-once mit `v<n+1>`
- Positionstext, Gegenprüfung
- Idempotenz mit gemocktem `StateStore`
Fixtures aus echten, anonymisierten Umbuchungsaufträgen beider Systeme (`tests/fixtures/plenty/`), `php -l`, PHPCompatibility 7.3–8.0, Allowlist- und Schreibweg-Tests.

## 10. Dokumentation (Deutsch)
`README.md`, `meta/documents/user_guide_de.md` (Einrichtung in **beiden** Systemen, REST-Lesebenutzer im jeweils anderen System, Testkontakte anlegen, Modi, Testlauf, STOPP-Meldungen, Abschalten von `elastic_sync`), `changelog_de.md`, `docs/stub-checks.md`.
Ablage für Lesende wie beim Douglas-Plugin: Snapshots je Version unter `sys/Umbuchungsrechnung FL-AM/snapshots/<version>/` (ohne `.git`).

## 11. Arbeitsweise
Wie beim Douglas-Plugin: kurzer Plan, Stub-Prüfungen zuerst, keine geratenen Signaturen (`// UNVERIFIED:`), nach jeder Version anhalten mit Installations-/Testschritten und der Liste der Log-Einträge, kleine Commits, Push erst nach Bestätigung durch Keanu.

## 12. Noch offen (blockiert v0.1 nicht)
1. Termin zum Abschalten von `elastic_sync`.
2. Testkontakte „TEST Umbuchungsrechnung“ in beiden Systemen anlegen (vor v0.2).
3. REST-Lesebenutzer in beiden Systemen anlegen, nur Aufträge und Dokumente lesen (vor dem ersten Lauf von v0.1).
4. **Skinboom (`SB-AM`):** Entschieden ist, dass abgerechnet wird, und zwar erst ab Dezember 2026. Offen ist noch:
   - ob der Mandant 65431 wirklich Skinboom ist und eine Rechnungsvorlage mit den Firmendaten der Skinboom GmbH hat;
   - die Skinboom-Adresse für die Rechnungsmail.
5. **Wax Oil (Variante 1211, FL-46075):** Die Verkaufspreise 1, 2 und 5 sind 0,00 €. Ohne gepflegten Preis stoppt die Dezember-Rechnung mit `ZERO_PRICE` (Umbuchung 451825, 450 Stück).
6. **Dezember-Rechnung von `elastic_sync`** stornieren: FL 2020317287 (Auftrag 452052, 0,00 €) und alle weiteren bis zum Abschalten (5.9).
