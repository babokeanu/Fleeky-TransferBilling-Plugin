# Handbuch FleekyTransferBilling (Umbuchungsrechnung)

Stand: v0.1.1 (14.12.2026) – **Diagnose, nur lesen.**

## 1. Was das Plugin macht

Ware, die von einer Marke an die andere geht, wird in Plenty umgebucht (Umbuchungsauftrag, Auftragstyp 15). Das Plugin soll daraus einmal im Monat je Abrechnungsstrecke eine Sammelrechnung machen:

| Strecke | System | Umbuchung (Lager) | Rechnung von → an |
|---|---|---|---|
| FL-AM | Fleeky (49768) | 107 → 105 | Fleeky GmbH → Augenmanufaktur |
| SB-AM | Fleeky (49768) | 109 → 105 | Skinboom GmbH → Augenmanufaktur |
| AM-FL | Augenmanufaktur (25661) | 116 → 112 | Augenmanufaktur → Fleeky GmbH |

Der Preis je Stück ist **50 % vom Netto-Verkaufspreis** (Verkaufspreis „Preis“ brutto ÷ 1,19, auf den Cent gerundet, dann × 50 %), wie bisher bei elastic_sync.

**v0.1 legt nichts an und versendet nichts.** Es liest die Umbuchungen, rechnet die Preise und Summen aus, vergleicht mit den alten elastic_sync-Aufträgen, liest das andere System nur lesend und schreibt alles ins Log (Daten » Log). Dazu legt es im eigenen Plugin-Speicher ein Archiv (CSV + JSON) und eine Tageserfassung der Preise ab, beides unter `diagnose/`. Für das Lager ändert sich nichts.

Die Versionen danach: v0.2 Auftrag + Rechnung am Testkontakt, v0.3 Eingangsbeleg am Testkontakt, v0.4 E-Mail an die Testadresse, v1.0 LIVE für Dezember 2026.

## 2. Vorbereitung (einmalig, in beiden Systemen)

1. **REST-Lesebenutzer im jeweils anderen System** anlegen (Einrichtung » Konto » Benutzer):
   - im AM-System einen Benutzer für die Fleeky-Installation, im Fleeky-System einen für die AM-Installation;
   - Rechte: **nur Aufträge lesen und Dokumente lesen** (REST-API-Rechte „Aufträge“ und „Dokumente“, jeweils nur Lesen);
   - Benutzername und Passwort notieren – sie kommen nur in die Plugin-Konfiguration (Reiter „Anderes System“), nirgends sonst hin.
2. **Testkontakte „TEST Umbuchungsrechnung“** (je System einer) werden erst ab v0.2 gebraucht. Wer sie schon anlegt: ID notieren.
3. Das Douglas-Plugin und alle anderen Plugins bleiben unverändert.

## 3. Installation (in beiden Systemen gleich)

Voraussetzung: Das private GitHub-Repo `babokeanu/Fleeky-TransferBilling-Plugin` ist angelegt und der Stand v0.1.0 hochgeladen (erst nach Keanus Freigabe).

1. Plugins » Plugin-Übersicht » **Git** » „Neues Plugin“.
2. Remote-URL `https://github.com/babokeanu/Fleeky-TransferBilling-Plugin.git`, Benutzername und Token wie beim Douglas-Plugin, Branch `main` (bzw. den freigegebenen Branch), Automatisch abrufen: aus.
3. Speichern, dann „Abrufen“ (Pull).
4. Plugins » **Plugin-Set des Standard-Mandanten** (dort laufen auch die Douglas-Crons) » Plugin hinzufügen » FleekyTransferBilling » **aktivieren**.
5. **Bereitstellen** (Deploy). Danach erscheint das Plugin im Plugin-Set mit dem Konfigurationsmenü.

Ein Cron läuft danach stündlich. Live kam beim Douglas-Plugin der erste Aufruf erst nach rund 4 Stunden.

## 4. Konfiguration

Alle Werte, die vom System abhängen, sind im Code vorbelegt. Leer lassen heißt „Vorbelegung“. Ein eingetragener Wert gilt immer.

### Fleeky-System (49768)

| Reiter | Feld | Wert |
|---|---|---|
| Allgemein | Modus (global) | DIAGNOSE |
| Allgemein | **Eigenes System** | **FL – Fleeky GmbH (49768)** |
| Allgemein | alles andere | leer lassen bzw. Vorbelegung (Ausführungstag 1, Steuersatz 19, Rabatt 50, Mindeststatus 19.6, Status storniert 19.9, Verkaufspreis brutto: an, Vergleichspreise 2, 5) |
| Strecke 1 | Strecke / aktiv / Modus | Automatisch / Automatisch / DIAGNOSE → wird FL-AM |
| Strecke 2 | Strecke / aktiv / Modus | Automatisch / Automatisch / DIAGNOSE → wird SB-AM |
| Strecke 3, 4 | – | nichts eintragen |
| Anderes System | REST-Basis-URL | leer (= https://p25661.my.plentysystems.com) |
| Anderes System | REST-Benutzer / Passwort | Lesebenutzer im **AM-System** |

### Augenmanufaktur-System (25661)

| Reiter | Feld | Wert |
|---|---|---|
| Allgemein | Modus (global) | DIAGNOSE |
| Allgemein | **Eigenes System** | **AM – Augenmanufaktur (25661)** |
| Strecke 1 | Strecke / aktiv / Modus | Automatisch / Automatisch / DIAGNOSE → wird AM-FL |
| Strecke 2–4 | – | nichts eintragen |
| Anderes System | REST-Benutzer / Passwort | Lesebenutzer im **Fleeky-System** (URL leer = https://p49768.my.plentysystems.com) |

Nach dem Speichern wirken die Werte ohne erneutes Bereitstellen.

**Wichtig:** Ist „Eigenes System“ leer, stoppt das Plugin einmal am Tag mit `CONFIG_INCOMPLETE` und tut sonst nichts.

## 5. Testlauf (Abnahme v0.1: November 2026)

1. Reiter Allgemein: **Leistungsmonat erzwingen** = `2026-11`, **Manueller Lauf: Kennung** = ein neuer Wert, z. B. `2026-12-11-a`. Speichern.
2. Warten, bis der nächste stündliche Aufruf kommt (bis zu einige Stunden).
3. Daten » Log, Filter Integration `FleekyTransferBilling`. Es erscheinen die Einträge aus Abschnitt 6.
4. Für einen weiteren Lauf: neue Kennung eintragen (z. B. `…-b`), speichern.
5. Danach „Leistungsmonat erzwingen“ wieder leeren.

Ohne manuellen Lauf prüft das Plugin automatisch am 1., 2. und 3. jedes Monats ab 06:00 Uhr den Vormonat, und es macht jeden Tag einmal die Tageserfassung.

**Erwartung für November 2026 (Fleeky):** FL-AM 2 Umbuchungen, 972,63 € netto, 184,80 € USt, 1.157,43 € brutto; die Preise je Umbuchung sind gleich den elastic_sync-Aufträgen 445020 und 446401. Weil „Abrechnung ab“ der 01.12.2026 ist, steht bei `bill` (was abgerechnet würde) 0,00 € und das Ergebnis `NOTHING_TO_BILL` – die Monatswerte stehen unter `month`.

**Erwartung AM-System:** Im November gibt es keine Umbuchung (`NOTHING_TO_BILL`, `month` 0,00 €). Zum Vergleich lohnt ein zweiter Lauf mit `2026-10`: 1 Umbuchung (412224, 20 × Lash & Brow Elixir), 550,00 € netto; der alte elastic_sync-Auftrag 412357 steht dort mit 0,00 €.

## 6. Die Log-Einträge

| Eintrag | Wann | Inhalt |
|---|---|---|
| `heartbeat` | erster Aufruf des Tages | Plugin läuft, Version, Lauftag ja/nein |
| `runStarted` | jeder Lauf | Version, eigenes System, Monat, Auslöser, Strecken mit allen Werten, Speicherprüfung, SHA-256-Selbsttest |
| `systemInfo` | jeder Lauf | Namen der Lager und Mandanten |
| `dailyCapture` | einmal am Tag | neue und geänderte Umbuchungen mit dem Preis des Tages, Datei im Plugin-Speicher |
| `diagnoseTransfers` | je Strecke | Suche, Zuordnung (Ausgang/Eingang/intern/unbekannt), Status-Warnungen, Stichtag, Buchungsdaten |
| `diagnoseLines` | je Strecke, ggf. mehrteilig | jede Position: Verkaufspreis, netto, Verrechnungspreis, Betrag, Preisquelle, Vergleichspreise |
| `elasticSync` | je Strecke | elastic_sync-Aufträge ab Stichtag, Doppelabrechnung, Preisvergleich je Umbuchung |
| `archiveStored` | je Strecke | Archivdatei, Version, Prüfsumme (unverändert = keine neue Version) |
| `writeGate` | je Strecke | immer `MODE_DIAGNOSE` (v0.1 schreibt nicht) |
| `diagnoseSummary` | je Strecke | Ergebnis, Summen (`bill` und `month`), geplanter Auftrag, Mail-Plan |
| `diagnoseCounterpart` | einmal je Lauf mit Monat | Warenausgänge der Gegenseite an uns gegen unsere Wareneingänge |
| `diagnoseStock` | einmal je Lauf mit Monat | Probe der Warenbewegungen im Markenlager |
| `runFinished` | jeder Lauf | Ergebnis je Strecke, Dauer |
| `stop_…` | bei Abweichungen | siehe Abschnitt 7 |

## 7. STOPP-Meldungen

In v0.1 bedeutet ein STOPP nur: So würde eine spätere Version anhalten. Es passiert nichts in Plenty.

| Code | Bedeutung | Was tun |
|---|---|---|
| `CONFIG_INCOMPLETE` | Eigenes System nicht gewählt | Reiter Allgemein ausfüllen |
| `CONFIG_INVALID` | Strecke passt nicht zum System, Lagerpaar doppelt, falscher Monat | Werte prüfen |
| `ORDER_SEARCH_LIMIT` / `ORDER_SEARCH_FAILED` | Auftragssuche zu groß oder fehlgeschlagen | Log an Claude schicken |
| `UNEXPECTED_ITEM_TYPE` | Umbuchung enthält eine Position, die kein Artikel ist | Umbuchung prüfen |
| `INVALID_QUANTITY` | Menge ist keine ganze Zahl | Umbuchung prüfen |
| `ZERO_PRICE` | Verkaufspreis fehlt oder ist 0 (Liste aller Varianten) | Preis pflegen, dann manueller Lauf |
| `DOUBLE_BILLING` | Umbuchung hat schon eine nicht stornierte Rechnung (z. B. elastic_sync) | Rechnung stornieren (Buchhaltung), dann manueller Lauf |
| `NEGATIVE_TOTAL` | nur Korrekturen, Betrag negativ | von Hand entscheiden |
| `CLIENT_NOT_READY` | Mandant der Strecke nicht lesbar | Mandant prüfen (Skinboom 65431) |
| `ORDER_EXISTS_EXTERNAL` | Auftrag `UMB-…` existiert schon | prüfen, wer ihn angelegt hat |
| `STATE_UNREADABLE` / `STATE_UNWRITABLE` / `ARCHIVE_UNWRITABLE` | Plugin-Speicher hat ein Problem | Log an Claude schicken |
| `CHECKSUM_UNAVAILABLE` | SHA-256 geht nicht | Log an Claude schicken |
| `TRANSFER_DATA_MISSING` | Einer schon abgerechneten Umbuchung fehlen Daten (z. B. Lager) | Umbuchung prüfen, Log an Claude schicken |

## 8. Modi

| Modus | v0.1 | später |
|---|---|---|
| DIAGNOSE (Standard) | lesen, Archiv unter `diagnose/` | – |
| TEST | läuft wie DIAGNOSE (`modeCapped` im Log) | Auftrag, Rechnung, Eingangsbeleg nur am Testkontakt, Mail nur an die Testadresse |
| LIVE | läuft wie DIAGNOSE | echte Rechnung und Mail (ab v1.0) |

Es gilt immer der vorsichtigere Modus aus „global“ und „Strecke“.

## 9. Übergang von elastic_sync (für Dezember 2026, ab v1.0)

1. Termin festlegen und **elastic_sync abschalten**.
2. Alle elastic_sync-Rechnungen für Umbuchungen ab dem 01.12.2026 **stornieren** (Buchhaltung, von Hand). Stand 11.12.2026: FL 2020317287 (Auftrag 452052, Wax Oil, 0,00 €) und alle weiteren bis zum Abschalten. Das Plugin listet sie in jedem Lauf unter `elasticSync.elasticSyncOverlap`.
3. Preis für Wax Oil (Variante 1211) pflegen, sonst `ZERO_PRICE`.
4. Dezember zuerst im TEST, dann LIVE per manuellem Lauf. Das Rechnungsdatum bleibt der 31.12.2026, auch wenn der Lauf nach dem 3. Januar kommt.

Umbuchungen vor dem 01.12.2026 rechnet das Plugin nie ab, auch nicht nachträglich (Feld „Abrechnung ab“). Das gilt auch für die Skinboom-Umbuchungen von September bis November.

## 10. Daten im Plugin-Speicher

| Datei | Inhalt |
|---|---|
| `diagnose/capture/<FL|AM>/<JJJJ-MM>/<JJJJ-MM-TT>.json` | Tageserfassung (nie überschrieben; zweite Erfassung am selben Tag `_v2`) |
| `diagnose/archive/<Strecke>/<JJJJ-MM>/Umbuchungen_<Strecke>_<JJJJ-MM>_v<n>.csv` und `.json` | Monatsarchiv mit Prüfsumme (nie überschrieben; neue Daten = `v<n+1>`) |
| `diagnose/state/<Strecke>/<JJJJ-MM>.json` | Status je Strecke und Monat |
| `diagnose/state/<FL|AM>/captured.json` | Arbeitsstand der Tageserfassung |
| `state/_global.json`, `_lock.json`, `_heartbeat.json` | Lauf-Kennung, Laufsperre, Lebenszeichen |

Der Plugin-Speicher ist in der Plenty-Oberfläche nicht sichtbar. Alles, was zu prüfen ist, steht deshalb auch im Log.
