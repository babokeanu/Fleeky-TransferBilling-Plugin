# FleekyTransferBilling

Privates PlentyONE-Plugin der Fleeky GmbH und der Augenmanufaktur by Adam & Eve Beautylounge GmbH. Es rechnet die Warenumbuchungen zwischen den Marken einmal im Monat je Abrechnungsstrecke als Sammelrechnung ab und ersetzt den Automatismus `elastic_sync`. Derselbe Code läuft in beiden Plenty-Systemen, je System mit eigener Konfiguration.

- Fachliche Vorgabe: [`docs/masterprompt.md`](docs/masterprompt.md) (Kopie der Vorgabe vom 11.12.2026)
- Geprüfte Schnittstellen, Abweichungen, Live-Tests, Befunde: [`docs/stub-checks.md`](docs/stub-checks.md)
- Handbuch für die Einrichtung in beiden Systemen: [`meta/documents/user_guide_de.md`](meta/documents/user_guide_de.md)
- Änderungen: [`meta/documents/changelog_de.md`](meta/documents/changelog_de.md)
- Vorbild: Douglas-Plugin `FleekyDouglasBilling` v0.2.0 (gleicher Aufbau, gleiche Modi, gleiche Sicherheitsregeln)

## Stand: v0.1.1 – Diagnose (nur lesen)

`Mode::MAX_SUPPORTED` ist `DIAGNOSE`: TEST und LIVE laufen als DIAGNOSE (`modeCapped` im Log). Das Plugin liest Plenty und schreibt nur in seinen eigenen Plugin-Speicher.

| Strecke | System | Umbuchung | Rechnung von → an | Mandant | Kontakt |
|---|---|---|---|---|---|
| `FL-AM` | Fleeky 49768 | 107 → 105 | Fleeky GmbH → Augenmanufaktur | 49768 | 29439 |
| `SB-AM` | Fleeky 49768 | 109 → 105 | Skinboom GmbH → Augenmanufaktur | 65431 (UNVERIFIED) | 29439 |
| `AM-FL` | AM 25661 | 116 → 112 | Augenmanufaktur → Fleeky GmbH | 25661 | 134850 |

Was v0.1 tut:
- **Tageserfassung** (einmal am Tag): neue und geänderte Warenausgänge der aktiven Strecken mit dem Verkaufspreis des Tages, write-once unter `diagnose/capture/…`.
- **Monatsdiagnose** (1., 2., 3. ab 06:00 Berlin für den Vormonat, oder manuell über Lauf-Kennung und „Leistungsmonat erzwingen“) je Strecke:
  - Zuordnung Warenausgang/Wareneingang/intern/unbekannt nach Lagerpaar (`TransferClassifier`);
  - Mindeststatus 19.6, Status 19.9 und 8.x storniert;
  - Buchungsdatum (Datum Typ 11, sonst `createdAt`), Stichtag „Abrechnung ab“ (2026-12-01), Nachträge;
  - Preise (`TransferPricing`, `ArchiveBuilder`) mit Preisquelle Erfassung/Lauftag;
  - `ZERO_PRICE`-Liste, Vergleich mit elastic_sync (`ElasticSyncCheck`), Doppelabrechnung, eigener `UMB-…`-Auftrag, Mandant;
  - Archiv CSV + JSON mit SHA-256 (`ArchiveService`, write-once, `v<n+1>`);
  - Schreibfreigabe (`WriteGate`, in v0.1 immer `MODE_DIAGNOSE`) und alle Werte im Log.
- **Gegenprüfung** mit dem anderen System, nur lesend über das External SDK (`resources/lib/plenty_request.php`): Warenausgänge der Gegenseite an uns gegen unsere Wareneingänge, Probe der Warenbewegungen.

Was v0.1 nicht tut: keinen Auftrag, keine Rechnung, keinen Eingangsbeleg, kein Hochladen, keine Mail, keine Bestandsbuchung (`tests/Unit/Compliance/WritePathsTest.php`).

## Ablauf

```
CronContainer::HOURLY ─► MonthlyBillingCron::handle()  (TransferRunner per pluginApp() im try)
                           └─► TransferRunner::run(now)
                                 ├─ Konfiguration (PluginConfig: Vorbelegung je eigenem System, gespeicherte Werte gehen vor)
                                 ├─ state/_global.json lesen (nicht lesbar → einmal am Tag stateError, sonst nichts)
                                 ├─ Lebenszeichen (state/_heartbeat.json; heartbeat einmal am Tag)
                                 ├─ eigenes System leer → STOPP CONFIG_INCOMPLETE (einmal am Tag)
                                 ├─ fällig? Tageserfassung (einmal je Tag), Strecken (Lauftag einmal je Tag, manuell immer)
                                 │    nichts fällig → debug "tick", Ende
                                 ├─ Laufsperre (state/_lock.json mit Besitzer), Lauf-Kennung verbrauchen
                                 ├─ runStarted, systemInfo (Lager, Mandanten; SystemLookup erst bei Bedarf)
                                 ├─ DailyCapture::run → diagnose/capture/<SYS>/<JJJJ-MM>/<TAG>.json, diagnose/state/<SYS>/captured.json
                                 ├─ je fälliger Strecke (Budget 40 min): Status laden (nicht lesbar → STOPP, nie überschreiben),
                                 │    Versuch speichern, diagnose(), Archiv, WriteGate, Log, Status speichern
                                 ├─ Gegenprüfung (CounterpartClient, StockProbe erst bei Bedarf)
                                 └─ runFinished, Laufsperre freigeben
```

## Architektur

| Ordner | Inhalt | Plenty-Abhängigkeit |
|---|---|---|
| `src/Helpers` | Reine Logik: `TransferNormalizer`, `TransferClassifier`, `TransferPricing`, `ArchiveBuilder`, `CsvWriter`, `PositionText`, `CorrectionCalculator`, `CounterpartMatcher`, `ElasticSyncCheck`, `WriteGate`, `Checksum`, `SystemDefaults`; aus dem Douglas-Plugin `Mode`, `MoneyFormatter`, `PeriodHelper` (ohne Mirakl), `ConfigValue` | keine, vollständig getestet |
| `src/Models` | `RunState` (Status je Strecke und Monat), `GlobalSettings`, `RouteSettings`, `StopException` | keine |
| `src/Services` | `TransferRunner` (Ablauf), `TransferService` (Aufträge lesen), `SalesPriceService` (Varianten, Verkaufspreise), `SystemLookup` (Lager, Mandant), `StockProbe` (Warenbewegungen), `CounterpartClient` (anderes System, LibraryCall), `DailyCapture`, `ArchiveService` (write-once), `BilledRegistry` (nur lesen), `PluginConfig`; aus dem Douglas-Plugin `StateStore`, `Unguarded`, `Notifier` | über Konstruktor-Injection bzw. `pluginApp`, in Tests gemockt |
| `src/Crons`, `src/Providers` | `MonthlyBillingCron`, ServiceProvider | Plenty |
| `resources/lib` | `plenty_request.php` + `FtbPlentyHttp.php`: External SDK, Login + ein GET je Aufruf, nur `*.plentysystems.com`, nur `/rest/orders` | keine (Plain PHP, cURL) |
| `resources/lang/{de,en}` | `Config.properties` (aus `tools/generate_config.py`), `Log.properties` | |

Regeln im Code (aus dem Douglas-Plugin übernommen):
- **Allowlist** nativer PHP-Funktionen und -Klassen in `src/` (`tools/plenty/*.txt`, `PlentyAllowlistTest`).
- **Build-Regeln:** kein `new` außer nach `throw`, keine Closure-Aufrufe aus Variablen, keine dynamischen Eigenschaftsnamen (`PlentyBuildRulesTest`).
- **PHP-7.3-Syntax** in `src/` und `resources/lib` (PHPCompatibility), Laufzeit bei Plenty PHP 8.0.
- **Geld nur in ganzen Zahlen:** Cent, Verrechnungspreis und Zeilen in Zehntausendstel Euro, Rundung einmal am Ende.
- **Schreibwege:** in v0.1 keiner; Plugin-Speicher nur über `StateStore` (Archivdateien write-once), Löschen nur der Laufsperre (`WritePathsTest`).
- **Plenty-Aufrufe** in `Unguarded::run()`, die Closure fängt alles selbst (fail closed).
- **Geheimnisse:** REST-Passwort nur in der Plugin-Konfiguration (`isPassword`), Token nur im Arbeitsspeicher des Laufs; nie in Log, Speicher oder Rückgabe (`TransferRunnerTest::testCounterpartCheck…`).
- **Log:** alles Sichtbare per `report`/`error`, E-Mail-Adressen maskiert, Positionen in Teilen zu 25, jeder Eintrag höchstens 30 KB (`Notifier::fit`).
- **Fail closed, aber nicht festgefahren:** nicht lesbarer Status einer Strecke wird nie überschrieben (STOPP); ungültiges JSON in den reinen Markierungsdateien wird als Kopie aufbewahrt und neu begonnen; Fehler werden einmal je Tag gemeldet.

## Entwicklung

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpcs --standard=phpcs.xml.dist
python3 -I tools/generate_config.py                      # nach Änderungen an der Konfiguration
python3 -I tests/fixtures/plenty/build_expected.py       # Sollwerte der Testdaten neu rechnen
```

Stand 14.12.2026: 593 Tests grün, PHPCS (PHP 7.3–8.0) grün. Die Plenty-Stubs (`plentymarkets/plugin-interface`, Branch `beta7`, Commit `3893fe67`) sind Dev-Abhängigkeit; `tests/Shims/` ersetzt eine fehlerhafte Stub-Datei (`docs/stub-checks.md`).

Testdaten (`tests/fixtures/plenty/`):
- `fl/`: echte Umbuchungsaufträge des Fleeky-Systems 09–12/2026, Aufträge des Kontakts 29439 (elastic_sync), Varianten mit Verkaufspreisen – nur lesend geholt am 11.12.2026, ohne Personen- und Adressdaten.
- `am/`: echte Umbuchungsaufträge des AM-Systems ab 09/2026, Aufträge des Kontakts 134850, Varianten mit Preisen – nur lesend geholt am 14.12.2026, ohne Personen- und Adressdaten.
- `am_synthetic/`: erfundene AM-Sonderfälle (Rückrichtung, fremdes Lager, Freitextposition), die in den echten Daten nicht vorkommen (`"_synthetic": true`).
- `*/expected.json`: Sollwerte aus dem unabhängigen Rechenwerk `build_expected.py` (Python, `Decimal`).
