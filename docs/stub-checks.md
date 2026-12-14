# Liste der Stub-Prüfungen – FleekyTransferBilling

Alle PlentyONE-Schnittstellen, die das Plugin in v0.1 nutzt, und die für v0.2/v0.3 vorgeprüften. Für jeden Eintrag: Signatur, Beleg, Status. Abweichungen von der Vorgabe (`docs/masterprompt.md`) stehen in Abschnitt 5, die Live-Tests in Abschnitt 6, Befunde aus den echten Daten in Abschnitt 7.

Stand: 14.12.2026, v0.1.1 (echte AM-Daten statt synthetischer, Artikelname aus der Umbuchungsposition).

## 0. Quellen

- **Stubs:** `plentymarkets/plugin-interface`, Branch `beta7`, Commit `3893fe67` (Dev-Abhängigkeit in `composer.json`, wie im Douglas-Plugin). Zitierweise `Pfad:Zeile` relativ zu `vendor/plentymarkets/plugin-interface/`.
- **Douglas-Plugin** `FleekyDouglasBilling` v0.2.0, `docs/stub-checks.md` (live geprüft 13.–15.10.2026). Was dort live geprüft ist, gilt hier weiter und wird mit „Douglas T1-nn“ zitiert.
- **Live-Daten** vom 11.12.2026, nur lesend über die REST-API des Fleeky-Systems 49768 (Werkzeug `plenty-abfrage`, nur GET): Umbuchungsaufträge ab 01.09.2026, Aufträge von Kontakt 29439, Varianten mit Verkaufspreisen. AM-System 25661 seit 14.12.2026 ebenfalls lesbar: Umbuchungsaufträge ab 01.09.2026, Aufträge von Kontakt 134850, Varianten.

## 1. Kurzfassung

- **Nichts schreibt in Plenty.** v0.1 liest Aufträge, Varianten, Preise, Lager, Mandanten und Warenbewegungen und schreibt nur in den eigenen Plugin-Speicher (`diagnose/…`, `state/…`). `tests/Unit/Compliance/WritePathsTest.php` prüft das am Code.
- **Datum Typ 11 ist laut Stub kein Buchungsdatum.** `OrderDateType::ORDER_POSSIBLE_DELIVERY = 11` (`Modules/Order/Date/Models/OrderDateType.php:31`). Live liegt es wenige Minuten vor `createdAt`. v0.1 rechnet wie vorgegeben mit Typ 11 (sonst `createdAt`), loggt beide und meldet Umbuchungen, bei denen die zwei Daten in verschiedene Monate fallen (`bookingDateConflicts`). → (b)
- **Status 19.9 heißt „Lieferung storniert“** (live 436879). Mit der Regel „≥ 19.6“ würde eine stornierte Umbuchung abgerechnet. Das Plugin behandelt 19.9 (einstellbar) und 8.x als storniert. → (a)
- **Preise stimmen mit elastic_sync überein.** Für FL-AM 10/2026 (4.143,03 €) und 11/2026 (972,63 €) ergibt die Berechnung aus Verkaufspreis-ID 1 brutto ÷ 1,19 × 50 % je Umbuchung und je Position auf den Cent die Beträge der elastic_sync-Aufträge (Test `ElasticSyncCheckTest::testOurPricesEqualElasticSyncInOctoberAndNovember`, unabhängiges Rechenwerk `tests/fixtures/plenty/build_expected.py`). Die Preise sind die vom 11.12.2026, nicht die vom Buchungstag.
- **`priceNet` im Umbuchungsauftrag ist der Einkaufspreis**, nicht der Verkaufspreis (Wax Kit Heater: 6,65 € = `purchasePrice` der Variante). Er wird nur zum Vergleich geloggt.
- **Fehlerhafte Stub-Datei:** `Modules/StockManagement/Warehouse/Contracts/WarehouseRepositoryContract.php:10` enthält `use\Contracts;` und lässt sich unter PHP 8 nicht laden. Live stellt Plenty den echten Vertrag bereit; die Tests nutzen einen Ersatz mit wörtlich gleicher Signatur (`tests/Shims/`). Weil der Vertrag nie live genutzt wurde, löst das Plugin ihn erst bei Bedarf auf (`pluginApp` in `try/catch`): Fehlt er, fehlen nur Lagernamen und Mandantenprüfung, nicht die Diagnose. → (k)
- **`hash()` ist erlaubt, `hash_algos()` nicht** (`tools/plenty/allowed-functions.txt`). Das Plugin prüft SHA-256 bei jedem Lauf mit dem bekannten Wert von „abc“ (`runStarted.sha256SelfTest`).
- **REST:** `orderType=15` und `createdAtFrom` wirken live (16 statt 384 Umbuchungen), `contactId` wirkt für Verkaufsaufträge, `with[]=orderItems.variation` liefert keine Variantendaten. Die Artikelnummer der anderen Seite ist über `/rest/orders` also nicht lesbar; die Gegenprüfung ordnet über den Artikelnamen zu. → (h)

## 2. Status-Legende

| Status | Bedeutung |
|---|---|
| geprüft (Stub) | Signatur, Konstante oder Feld wörtlich gegen die Stubs geprüft (Datei:Zeile) |
| geprüft (Douglas live) | im Douglas-Plugin live bestätigt, Test-ID aus dessen `stub-checks.md` |
| geprüft (REST live 11.12.2026) | mit dem Lesewerkzeug am Fleeky-System beobachtet |
| UNVERIFIED – Live-Test T1-nn | nur im Livesystem prüfbar; Test in Abschnitt 6 |
| Abweichung (x) | weicht von der Vorgabe ab; Buchstabe verweist auf Abschnitt 5 |

## 3. Plenty-Schnittstellen

### 3.1 v0.1 – genutzt (nur lesen)

| Klasse::Methode | Signatur (verbatim) | Quelle | Status | Hinweis |
|---|---|---|---|---|
| `ServiceProvider::register/boot`, `CronContainer::add(int $schedule, string $handlerClass, int $position = 0)`, `CronContainer::HOURLY = 60` | wie Douglas | `Modules/Cron/Services/CronContainer.php:13-41` | geprüft (Douglas live T1-02, T1-04) | Stündlich, das Plugin entscheidet selbst (Lauftage, Tageserfassung). Crons laufen nur im Plugin-Set des Standard-Mandanten. |
| `AuthHelper::processUnguarded` | `abstract public function processUnguarded(callable $callable);` | `Modules/Authorization/Services/AuthHelper.php:11-13` | geprüft (Douglas live T1-08) | Jede Closure fängt ihre Ausnahmen selbst und reicht das Ergebnis per Referenz heraus (`Unguarded`). |
| `ConfigRepository::get` | `abstract public function get(string $key, $default = null):mixed;` | `Plugin/ConfigRepository.php:21-24` | geprüft (Douglas live T1-05) | Schlüssel `FleekyTransferBilling.<Feld>`. Ob eine leere selectBox-Option `""` gespeichert wird: UNVERIFIED T1-03. |
| `Loggable`, `LoggerContract::report/error/debug` | wie Douglas | `Plugin/Log/Loggable.php`, `Log/Contracts/LoggerContract.php:14-58` | geprüft (Douglas live T1-07) | Alles Wichtige per `report`/`error` (ohne Aktivierung sichtbar). Einträge bis ≈ 38 KB kommen an; der Test-Notifier bricht ab, wenn ein Eintrag größer wird. |
| `StorageRepositoryContract::uploadObject/getObject/doesObjectExist/deleteObject` | `uploadObject(string $pluginName, string $key, string $body, bool $publicVisible = false, array $metaData = []):StorageObject` u. a. | `Modules/Plugin/Storage/Contracts/StorageRepositoryContract.php:17-69` | geprüft (Stub) · geprüft (Douglas live T1-09) | `StateStore` wie Douglas (fail closed). Write-once der Archivdateien: vor jedem Schreiben `doesObjectExist`, eine bestehende Datei wird nie überschrieben (`ArchiveService::writeOnce`). `deleteObject` nur für die Laufsperre. `listObjects` (`:74-82`) wird nicht genutzt. |
| `OrderRepositoryContract::setFilters/getFilters/clearFilters` | `public function setFilters(array $filters = []);` | `Modules/Order/Contracts/OrderRepositoryContract.php:268-288` | geprüft (Stub) · wirksame Schlüssel UNVERIFIED T1-10 | Gesetzt: `orderType` = 15, `createdAtFrom`, `createdAtTo` (REST-Namen). Wird ein Schlüssel abgelehnt, dann nur `orderType`, dann ohne Filter. Alles wird in PHP nachgefiltert; mehr als 30 Seiten à 100 → STOPP `ORDER_SEARCH_LIMIT`. |
| `OrderRepositoryContract::searchOrders` | `public function searchOrders(int $page = 1, int $itemsPerPage = 50, array $with = [], bool $lazyLoaded = false):PaginatedResult;` | `:182-187` | geprüft (Stub) · `with` = `['dates']` UNVERIFIED T1-10 | Ob `relations` und `orderItems` ohne `with` geladen werden, ist offen; v0.1 zählt Umbuchungen ohne Lagerbezug (`missingWarehouseRelations`) und nutzt ersatzweise `warehouseSenderId`/`warehouseReceiverId` (`Modules/Order/Models/Order.php:121, :125`). |
| `OrderRepositoryContract::allOrdersByContact` | `public function allOrdersByContact(int $contactId, int $page = 1, int $itemsPerPage = 50, array $with = []):PaginatedResult;` | `:143-148` | geprüft (Stub) · geprüft (Douglas live T1-20: IDs absteigend) | Für elastic_sync- und UMB-Aufträge des empfangenden Kontakts (29439 bzw. 134850), `with` = `['documents', 'dates']`. Stopp nach der ersten Seite, die ganz vor dem Suchfenster liegt. |
| `OrderType::TYPE_REDISTRIBUTION` | `const TYPE_REDISTRIBUTION = 15;` | `Modules/Order/Models/OrderType.php:39` | geprüft (Stub) · geprüft (REST live) | Umbuchungsauftrag. |
| `OrderPropertyType` | `EXTERNAL_ORDER_ID = 7`, `MAIN_DOCUMENT_NUMBER = 33`, `ORDER_ORIGIN = 66` | `Modules/Order/Property/Models/OrderPropertyType.php:23, :75, :139` | geprüft (Stub) · geprüft (REST live 452052) | elastic_sync: 66 = `elastic_sync`, 7 = Umbuchungs-ID, 33 = aktuelle Rechnungsnummer. |
| `OrderDateType` | `ORDER_ENTRY_AT = 2`, `ORDER_LAST_UPDATE = 4`, `ORDER_POSSIBLE_DELIVERY = 11` | `Modules/Order/Date/Models/OrderDateType.php:13, :17, :31` | geprüft (Stub) · Abweichung (b) | Typ 11 ist laut Stub „mögliches Lieferdatum“. Live: alle 16 FL-Umbuchungen haben Typ 2, 4, 11; Typ 11 liegt 0–27 Minuten vor `createdAt`. |
| `OrderRelationReference` | `REFERENCE_TYPE_WAREHOUSE = 'warehouse'`, `RELATION_TYPE_SENDER = 'sender'`, `RELATION_TYPE_RECEIVER = 'receiver'`; Felder `referenceType`, `referenceId`, `relation` | `Modules/Order/RelationReference/Models/OrderRelationReference.php:15-33` | geprüft (Stub) · geprüft (REST live) | Lagerzuordnung im Code über `relations`. |
| `VariationSalesPriceRepositoryContract::show` | `public function show(int $salesPriceId, int $variationId):VariationSalesPrice;` | `Modules/Item/VariationSalesPrice/Contracts/VariationSalesPriceRepositoryContract.php:22-25`; Feld `price` `Models/VariationSalesPrice.php` | geprüft (Stub) · Verhalten bei nicht verknüpftem Preis UNVERIFIED T1-12 | Je Variante ID 1 (Abrechnung) und 2, 5 (Vergleich). Eine Ausnahme oder kein Preis gilt als „fehlt“ → `ZERO_PRICE`. `findByVariationId` (`:61-63`) ist laut Stub `:VariationSalesPrice` (ein Objekt, nicht eine Liste) und wird deshalb nicht genutzt. |
| `VariationRepositoryContract::findById` | `public function findById(int $variationId):Variation;` | `Modules/Item/Variation/Contracts/VariationRepositoryContract.php:52-54`; Felder `number` (:31), `name` (:85), `storageCosts` (:113), `purchasePrice` (:41) | geprüft (Stub) · UNVERIFIED T1-12 | Artikelnummer und Name für Archiv und ZERO_PRICE-Liste. Ist `name` leer, gilt der Positionsname des Auftrags. |
| `WarehouseRepositoryContract::findById` (StockManagement) | `public function findById(int $warehouseId, array $with = []):Warehouse;` | `Modules/StockManagement/Warehouse/Contracts/WarehouseRepositoryContract.php:21-24`; `Models/Warehouse.php:15-17` (`id`, `name`) | geprüft (Stub) · Stub-Datei defekt (`:10`) · UNVERIFIED T1-11 | Lagernamen im Log `systemInfo` (Vorgabe 4). Erst bei Bedarf aufgelöst. Es gibt einen zweiten, gleich defekten Vertrag `Modules/Warehouse/Contracts/WarehouseRepositoryContract.php`; genutzt wird der unter StockManagement. |
| `WebstoreRepositoryContract::findByPlentyId` | `public function findByPlentyId(int $plentyId):Webstore;` | `Modules/System/Contracts/WebstoreRepositoryContract.php:29-31`; `Models/Webstore.php:17-23` | geprüft (Stub) · UNVERIFIED T1-11 | Mandantenname je Strecke (Vorgabe 5.5). Nicht lesbar → STOPP `CLIENT_NOT_READY`. Ob 65431 die Skinboom GmbH ist und eine eigene Rechnungsvorlage hat, zeigt erst v0.2. |
| `StockRepositoryContract::listStockMovements` | `public function listStockMovements(int $warehouseId, array $columns = [], int $page = 1, int $itemsPerPage = 50):PaginatedResult;` | `Modules/StockManagement/Stock/Contracts/StockRepositoryContract.php:100-105` | geprüft (Stub) · Filter und Felder UNVERIFIED T1-13 | Probe im Markenlager (107 bzw. 116), Filter `createdAtFrom/To` (REST-Namen), höchstens 3 Seiten. Geloggt: Anzahl, Felder, Gruppen nach `reason`, 3 Beispiele. Erst bei Bedarf aufgelöst. |
| `LibraryCallContract::call` | `public function call(string $libCall, array $params = []):array;` | `Modules/Plugin/Libs/Contracts/LibraryCallContract.php:11-14` | geprüft (Douglas live T1-10) | Aufruf `FleekyTransferBilling::plenty_request`. |
| `SdkRestApi::getParam` (nur Lib-Skript) | nicht in den Stubs | Douglas `resources/lib/mirakl_request.php` | geprüft (Douglas live T1-10) | |
| `pluginApp`, `pluginSetId` | `functions_stub.php:3-16` | | geprüft (Douglas live) | |
| `hash` | in `tools/plenty/allowed-functions.txt` | docs-raw NativePHPFunctionsAndClasses | geprüft (Allowlist) · Laufzeit UNVERIFIED T1-02 | `hash_algos` steht nicht auf der Liste; Selbsttest mit SHA-256("abc"). |

### 3.2 Für v0.2/v0.3 vorgeprüft (in v0.1 nicht im Code)

| Klasse::Methode | Signatur (verbatim) | Quelle | Status | Hinweis |
|---|---|---|---|---|
| `OrderRepositoryContract::create` | `public function create(array $data, array $coupons = [], array $with = [], bool $lazyLoaded = false):Order;` | `Modules/Order/Contracts/OrderRepositoryContract.php:77-82` | geprüft (Stub) · Payload UNVERIFIED (v0.2 am Testkontakt) | `createOrder` (`:67-72`) nicht nutzen. Payload laut Vorgabe 7.3; `WritePathsTest` verbietet `create(` in v0.1 ganz. |
| `DocumentRepositoryContract::uploadOrderDocuments` | `public function uploadOrderDocuments(int $orderId, string $type, array $data):array;` | `Modules/Document/Contracts/DocumentRepositoryContract.php:55-59` | geprüft (Stub) · Format von `$data` UNVERIFIED (v0.2) | Archiv-CSV an den Rechnungsauftrag. |
| `Document::INVOICE_EXTERNAL` | `const INVOICE_EXTERNAL = 'invoice_external';` | `Modules/Document/Models/Document.php:29` | geprüft (Stub) · Eignung UNVERIFIED (v0.3) | Kandidat für die Rechnung der Gegenseite am Eingangsbeleg (Vorgabe 5.5). |
| `OrderType::TYPE_REORDER` | `const TYPE_REORDER = 12;` | `Modules/Order/Models/OrderType.php:33` | geprüft (Stub) · UNVERIFIED (v0.3) | Erster Kandidat für den Eingangsbeleg ohne Bestandsveränderung. |
| `generateOrderDocument`, `InvoiceService`, `OrderTotalsChecker`, `VatLookup` | wie Douglas | Douglas `stub-checks.md` 3.3 | geprüft (Douglas live T2) | Kommen mit v0.2 (Abweichung (f)). |

## 4. REST-Zugriff auf das andere System (External SDK)

| Aufruf | Status | Hinweis |
|---|---|---|
| `POST /rest/login` mit `username`, `password` (JSON) → `access_token` | UNVERIFIED T1-14 | Das Lib-Skript gibt nur `access_token` und `expires_in` zurück, nie das Refresh-Token oder das Passwort. |
| `GET /rest/orders?orderType=15&createdAtFrom=…&createdAtTo=…&with[]=dates&page=…&itemsPerPage=100` | `orderType` geprüft (REST live, Vorgabe 4) · `createdAtFrom` geprüft (REST live 11.12.2026) · `createdAtTo` UNVERIFIED | Antwort `entries`, `totalsCount`, `isLastPage`, `lastPageNumber` (live). |
| `GET /rest/orders?externalOrderId=UMB-…&with[]=documents` | Filter geprüft (Vorgabe 6) | In v0.1 nur Diagnose: Gibt es bei der Gegenseite schon einen UMB-Auftrag? |
| `with[]=orderItems.variation` | geprüft (REST live 11.12.2026): liefert keine Variantendaten | Folge: Abweichung (h). |
| Erlaubt im Skript | – | Nur HTTPS, Host `*.plentysystems.com`, kein Port, keine Weiterleitung; POST nur `/rest/login`; GET nur `/rest/orders`, `/rest/orders/<id>`, `/rest/orders/<id>/documents`; Query nur `orderType`, `createdAtFrom`, `createdAtTo`, `externalOrderId`, `page`, `itemsPerPage`, `with`. Getestet in `tests/Unit/Lib/FtbPlentyHttpTest.php`. |

## 5. Abweichungen von der Vorgabe

- **(a) Status 19.9 „Lieferung storniert“ wird nie abgerechnet.** Vorgabe 5.2: „Status ≥ 19.6“. Live (Fleeky) gibt es 19.5 „Abgeschlossen“, 19.6 „Ware umgebucht“, 19.7 „Umbuchung fakturiert/Vorgang abgeschlossen“, 19.9 „Lieferung storniert“. Neues Feld „Status storniert (nie abrechnen)“, Standard `19.9`; 8.x gilt immer als storniert. **Entschieden (Keanu, 14.12.2026):** 19.9 wird nie abgerechnet (Standard der Liste bleibt `19.9`), 19.5 „Abgeschlossen“ zählt nicht mit (liegt unter dem Mindeststatus 19.6 und erscheint nur als Warnung `statusPending`).
- **(b) Buchungsdatum.** Wie vorgegeben Typ 11, sonst `createdAt`; der Stub nennt Typ 11 aber „possible delivery“. v0.1 loggt je Umbuchung beide Daten (`diagnoseTransfers.bookingDates`) und listet Abweichungen über die Monatsgrenze (`bookingDateConflicts`). Klärung mit den Logs der Abnahme.
- **(c) Rabatt.** Konfiguration „Rabatt in %“ (Vorgabe 7.2): Verrechnungspreis = Netto × (100 − Rabatt) %. Beim Standard 50 identisch mit „× 50 %“ aus 5.3. Nur ganze Prozent (dann ist der Preis in Zehntausendstel Euro exakt; Vorgabe sagt „Zehntel-Cent“, 1/100 Cent ist feiner und ebenfalls ganzzahlig).
- **(d) Ablage je Modus.** Auch die Statusdateien der Strecken liegen unter dem Modus-Ordner (`diagnose/state/<Strecke>/<JJJJ-MM>.json`), damit ein DIAGNOSE-Lauf nie den Status eines späteren TEST- oder LIVE-Monats berührt. Lauf-weite Dateien (`state/_global.json`, `_lock.json`, `_heartbeat.json`) liegen oben. Offen für v0.2: Sollen TEST/LIVE die Tageserfassungen aus `diagnose/` übernehmen? Sonst hat der erste LIVE-Monat nur Lauftag-Preise.
- **(e) Archiv je Strecke**: `archive/<Strecke>/<JJJJ-MM>/Umbuchungen_<Strecke>_<JJJJ-MM>_v<n>.csv` (Vorgabe 5.5) statt `…/<FL|AM>/…` (5.4), weil das Fleeky-System zwei Strecken hat.
- **(f) Klassen.** `OrderCreator`, `InboundService`, `InvoiceService`, `OrderTotalsChecker`, `VatLookup` fehlen in v0.1 bewusst (kein Schreibweg). `WriteGate` ist da (Entscheidungstabelle getestet), `Mode::MAX_SUPPORTED = DIAGNOSE`. Neu: `PluginConfig`, `SystemDefaults`, `SystemLookup`, `StockProbe`, `TransferNormalizer`, `ElasticSyncCheck`, `Checksum`.
- **(g) Login und GET sind zwei Lib-Aufrufe** (je ein HTTP-Aufruf, Vorgabe 6). Das Zugriffstoken liegt nur im Arbeitsspeicher des Laufs (`CounterpartClient`), nie im Log oder Speicher.
- **(h) Gegenprüfung über den Artikelnamen.** Vorgabe 5.5: „Variante über Artikelnummer“. Die Nummer der anderen Seite ist über `/rest/orders` nicht lesbar (4). `CounterpartMatcher` nutzt die Nummer, wenn beide Seiten eine haben, sonst den Namen; geloggt als `match.key`. Erweiterung der Allowlist um `/rest/items/variations` nur nach Entscheidung (Leserechte des REST-Benutzers).
- **(i) Wareneingang.** v0.1 vergleicht die Warenausgänge der Gegenseite mit den eigenen Umbuchungen in Gegenrichtung (FL 105 → 107/109, AM 112 → 116) und loggt eine Probe der Warenbewegungen im Markenlager. Ein Abgleich der Warenbewegungen folgt, wenn klar ist, wie gebucht wird.
- **(j) Neue STOPP-Codes:** `INVALID_QUANTITY` (Menge keine ganze Zahl), `WRITE_GATE` (Schreibversuch ohne Freigabe, in v0.1 unerreichbar), `CHECKSUM_UNAVAILABLE`, `ARCHIVE_UNWRITABLE`, `TRANSFER_DATA_MISSING`.
- **(k) Bedarfs-Auflösung.** `SystemLookup` (Lager, Mandant) und `StockProbe` (Warenbewegungen) werden per `pluginApp` erst bei Bedarf gebaut. Scheitert das, steht `unexpectedError` mit Stufe `lookup`/`stock` im Log, der Lauf geht weiter (Mandant dann `CLIENT_NOT_READY`).
- **(l) Tageserfassung.** Fenster: Umbuchungen, die im laufenden und den zwei Vormonaten angelegt wurden. Eine Umbuchung mit Preis 0 wird täglich erneut erfasst, bis ein Preis da ist (`priceMissing`). Gibt es nichts Neues, wird keine Datei geschrieben (nur Log).
- **(m) Doppelabrechnung.** Gesucht wird unter den Aufträgen des empfangenden Kontakts (29439 bzw. 134850) nach Eigenschaft 7 = Umbuchungs-ID. Ein Auftrag auf einem anderen Kontakt würde nicht gefunden. Ab v0.2 zusätzlich Suche über den Filter `externalOrderId` (live bestätigt per REST, im Plugin UNVERIFIED).
- **(n) Vorbelegung im Code.** `config.json` kann keine Werte abhängig von „eigenes System“ vorbelegen. Die Felder bleiben leer, das Plugin setzt die Werte aus `SystemDefaults` ein (Vorgabe 7.2 erlaubt das). „Strecke“ und „Strecke aktiv“ haben die Option „Automatisch“.
- **(o) Mandantenprüfung** in v0.1 nur: Name lesbar. Ob eine Rechnungsvorlage mit den Daten der Skinboom GmbH existiert, zeigt v0.2 (Testrechnung).
- **(q) Korrekturen (aus dem ersten Review, 11.12.2026).** Ein abgerechneter Transfer, der in der vollständigen Suche fehlt, gilt als gelöscht und wird voll gutgeschrieben; das Suchfenster reicht dafür bis zum ältesten abgerechneten Monat der Strecke zurück. Wechselt ein abgerechneter Transfer die Lager, wird er ebenfalls voll gutgeschrieben (Vorgabe schweigt dazu; Entscheidung Keanu). Neue Positionen werden als „Korrektur“ zum Preis von Erfassung/Lauftag abgerechnet, ungültige Mengen stoppen (`INVALID_QUANTITY`), statt eine Gutschrift auszulösen. Ein Monat korrigiert nur Rechnungen früherer Monate. Ein Preis, der netto auf 0,00 € rundet, ist `ZERO_PRICE`. Ohne Dokumente in der Antwort gilt Eigenschaft 33 als aktive Rechnung (`DOUBLE_BILLING`, fail closed). „Anzahl Umbuchungen“ zählt keine reinen Korrekturen.
- **(r) Robustheit (aus dem zweiten Review, 11.12.2026).** Eine Strecke mit Konfigurationsfehler oder nicht speicherbarem Status wird an Lauftagen einmal je Tag gemeldet. Ungültiges JSON in `state/_global.json` oder `…/captured.json` wird als `…_unreadable_<Zeit>.json` aufbewahrt und die Datei neu begonnen (sie enthalten nur Markierungen bzw. die Arbeitskopie der Erfassung); ein Speicherfehler setzt nie zurück. Die Tageserfassung gilt vor der Arbeit als erledigt. Die Laufsperre wird vor Erfassung, jeder Strecke und Gegenprüfung erneuert; der globale Status wird unter der Sperre neu gelesen. Jeder Log-Eintrag bleibt unter 30 KB (`Notifier::fit`, `elasticSync` in Teilen). Passwort und Token werden auch in Fehlertexten des SDK-Aufrufs maskiert.
- **(s) Nachprüfung der Korrekturen (11.12.2026).** Als „bereits abgerechnet“ gilt jede Umbuchung im Verzeichnis, egal welcher Monat sie abgerechnet hat (Korrekturen nur für frühere Monate). Ist der Erfassungs-Arbeitsstand bei der Monatsdiagnose nicht lesbar, STOPP `STATE_UNREADABLE` statt stiller Lauftag-Preise. Nach einem Neubeginn wird der Arbeitsstand aus den unveränderlichen Tagesdateien wieder aufgebaut (erste Preise bleiben). Ein Lauf, der seine Sperre verloren hat, speichert nichts Globales mehr. Fehlende Lagerangabe einer abgerechneten Umbuchung: STOPP `TRANSFER_DATA_MISSING`, nie Gutschrift. Beim Neubeginn von `_global.json` gilt die eingetragene Lauf-Kennung als verbraucht. Fehlertexte werden erst maskiert, dann gekürzt.
- **(p) Tageserfassung auch an Nicht-Lauftagen**, deshalb täglich bis zu fünf Log-Einträge (`heartbeat`, `runStarted`, `systemInfo`, `dailyCapture`, `runFinished`).

## 5a. Pflichtpunkte für v0.2 (aus den Reviews vom 11.12.2026)

1. Vor einer Gutschrift für einen gelöschten Transfer (Korrektur) mit `findById` bestätigen, dass er wirklich fehlt.
2. Doppelabrechnung zusätzlich über den Filter `externalOrderId` = Umbuchungs-ID ohne Kontakt-Einschränkung suchen (Vorgabe 5.9), bisher nur Kontakt 29439/134850 (m).
3. Vor dem Abrechnen von Monat M prüfen, dass jeder frühere Monat mit `order_created`/`invoice_created` auch `invoice_verified` und den Eintrag im Verzeichnis hat; sonst STOPP (sonst kämen seine Umbuchungen als Nachtrag noch einmal).
4. Entscheiden, aus welchem Ordner TEST/LIVE die Tageserfassung lesen (d): Heute schreibt die Erfassung unter den Ordner des globalen Modus, die Diagnose liest den Ordner des Strecken-Modus. Ab v0.2 eine gemeinsame Erfassung oder ein STOPP, wenn für einen abzurechnenden Monat keine Erfassung vorliegt.
5. Nach einer Rechnung mit Korrekturen das Verzeichnis fortschreiben (abgerechnete Mengen nach der Korrektur, gelöschte Umbuchungen als erledigt), sonst würde eine Gutschrift jeden Monat wiederholt (Nachprüfung 11.12.2026).
6. `CounterpartMatcher::checkArchive` (v0.3) muss den Stichtag und wegen Preis 0 fehlende Positionen der Gegenseite berücksichtigen, sonst meldet es fälschlich `COUNTERPART_MISMATCH`.

## 6. Live-Tests v0.1 (Abnahme: Leistungsmonat 11/2026 in beiden Systemen)

| Test | Was | Wo im Log | Erwartung |
|---|---|---|---|
| T1-01 | Plugin baut und Cron läuft | `heartbeat`, `runStarted` | Version 0.1.0, `pluginSetId` |
| T1-02 | Speicher und SHA-256 | `runStarted.storage`, `runStarted.sha256SelfTest` | `readBackMatches: true`, `missingKeyExists: false`, `sha256SelfTest: true` |
| T1-03 | Konfiguration | `runStarted.config`, `runStarted.routes`, `configRaw` | eigenes System gesetzt, Strecken mit Vorbelegung, keine `problems` |
| T1-10 | Auftragssuche | `diagnoseTransfers.search` | `filtersApplied`, `totalCount` klein (nicht alle Aufträge), `otherOrderTypes: 0`, `missingWarehouseRelations: 0` |
| T1-11 | Lager- und Mandantennamen | `systemInfo` | Namen für 105/107/109 bzw. 112/116; Mandant 49768/65431 bzw. 25661 |
| T1-12 | Preise und Varianten | `diagnoseLines` | `salesPrice`, `number`, `name` gefüllt; Vergleichspreise nur, wo abweichend |
| T1-13 | Warenbewegungen | `diagnoseStock` | Felder, Gründe, Filter wirksam (`rowsInWindow` = `rowsRead`) |
| T1-14 | REST anderes System | `diagnoseCounterpart` | `login.ok: true`, `counterpartOutbound` mit den Umbuchungen der Gegenseite |
| T1-15 | Abnahme November FL | `diagnoseSummary` FL-AM/SB-AM 2026-11 | FL-AM: 2 Umbuchungen, 972,63 € netto; Preise = elastic_sync (`elasticSync.priceComparison`, Differenz 0) |
| T1-16 | Abnahme November AM | `diagnoseSummary` AM-FL 2026-11 | keine Umbuchung im November → `NOTHING_TO_BILL`; zusätzlich manuell 2026-10: 1 Umbuchung, 550,00 € netto |
| T1-17 | Buchungsdatum | `diagnoseTransfers.bookingDates`, `bookingDateConflicts` | Klärung Typ 11 vs. `createdAt` |
| T1-18 | Tageserfassung | `dailyCapture` | erste Erfassung mit allen Umbuchungen der letzten Monate, danach nur neue/geänderte |
| T1-19 | Dezember-Probe | manueller Lauf ab 01.01.2027 | FL-AM: STOPP `ZERO_PRICE` (Wax Oil) und `DOUBLE_BILLING` (Rechnung 2020317287), solange nicht storniert/gepflegt |

## 7. Befunde aus den Live-Daten (Fleeky, 11.12.2026)

- 16 Umbuchungen seit 01.09.2026: 8 × 107 → 105 (FL-AM), 8 × 109 → 105 (SB-AM). Keine Rückrichtung, keine andere Kombination.
- elastic_sync-Aufträge an Kontakt 29439 seit 09/2026: 8, alle Status 7.99, Positionen Typ 9 mit `priceOriginalNet` = Netto-Verkaufspreis und Rabatt 50 %. Bei 452052, 446401 und 445020 wurde die erste Rechnung storniert und neu erzeugt (Rechnung, Storno, Rechnung).
- 436879 (FL-AM, 10/2026, 8 Positionen) hat Status 19.9 „Lieferung storniert“ und keinen elastic_sync-Auftrag.
- 430393 (SB-AM, 09/2026) hat Status 19.7 „Umbuchung fakturiert/Vorgang abgeschlossen“, obwohl Skinboom nie abgerechnet wurde.
- 444501 (SB-AM, 11/2026) steht auf 19.5 „Abgeschlossen“, 444231 (SB-AM, 11/2026) auf 5 „Freigabe Versand“; beide werden als `statusPending` gewarnt.
- Verkaufspreis ID 1 = 0 bei Wax Oil 1211 und den Skinboom Cartridges 2732, 2733, 2734 (in 444231).
- `storageCosts` ist meist der Nettopreis, aber nicht immer (C Drip 2188: 0 bei Preis 59,00 €; Hydrating 2090: 8,32 = 9,90 ÷ 1,19).
- Monatssummen nach der neuen Regel (Preise vom 11.12.2026): FL-AM 10/2026 4.143,03 €, 11/2026 972,63 €; SB-AM 09/2026 136,56 €, 10/2026 2.521,20 €, 11/2026 12.867,10 € (nur Diagnose, Skinboom erst ab 12/2026).

## 8. Befunde aus den Live-Daten (AM, 14.12.2026)

- Nur 2 Umbuchungen seit 01.09.2026, beide 116 → 112 (AM-FL), Status 19.6: 406482 (29.09., 270 × Lift Tool, Variante 4969) und 412224 (22.10., 20 × Lash & Brow Elixir, Variante 7921). Im November keine.
- Nach der neuen Regel: September 540,00 € (4,7599 ÷ 1,19 = 4,00 × 50 % × 270), Oktober 550,00 € (65,45 → 55,00 × 50 % × 20) netto.
- Die zugehörigen elastic_sync-Aufträge 406721 (Rechnung AM-RE359580) und 412357 (AM-RE361577) haben **keine Artikelzeilen**, nur Versandkosten 0,00 € – die AM-Umbuchungen wurden also mit 0,00 € abgerechnet (Vorgabe 5.9).
- Zusätzlich gibt es am Kontakt 134850 den Handauftrag 411893 (21.10.2026, Herkunft `ManualEntry`, Position „Weiterberechnung der…“, 965,88 € netto, Rechnung AM-RE361526 nach Storno von AM-RE361520). Er hat keine Umbuchungs-ID in Eigenschaft 7 und wird deshalb nicht als Doppelabrechnung erkannt. **Keanu, 14.12.2026:** Inhalt unbekannt, keine Änderung nötig – das Plugin behandelt den Auftrag nicht als Umbuchungsrechnung.
- Die Verkaufspreis-IDs 2 und 5 gibt es im AM-System nicht (dort 31, 33, 35, 36). Die Vergleichspreise sind im AM-System also leer; ggf. „Vergleichspreise“ im AM-System auf `35` stellen (35 = Nettopreis, z. B. 55,00 bzw. 3,9999).
- Der Variantenname ist im AM-System nur ein Merkmal („Single“, „Y-Tool“). Seit v0.1.1 steht im Archiv der Positionsname der Umbuchung, der Variantenname nur als Ersatz.
