# Änderungen

## 0.1.1 (14.12.2026)

- Artikelname im Archiv und in der ZERO_PRICE-Liste: Positionsname der Umbuchung (z. B. „Lash & Brow Elixir“) statt Variantenname („Single“).
- Testdaten AM jetzt echt (lesend geholt am 14.12.2026): AM-FL September 540,00 €, Oktober 550,00 €, November keine Umbuchung. Erfundene Sonderfälle bleiben getrennt in `tests/fixtures/plenty/am_synthetic/`.

## 0.1.0 (11.12.2026) – Diagnose, nur lesen

- Erste Version. Läuft in beiden Plenty-Systemen (Fleeky 49768, Augenmanufaktur 25661), gleiche Software, je System eigene Konfiguration („Eigenes System“).
- Strecken FL-AM (107 → 105), SB-AM (109 → 105, Skinboom GmbH) und AM-FL (116 → 112), vorbelegt je System.
- Stündlicher Cron: Tageserfassung einmal am Tag (neue und geänderte Umbuchungen mit dem Verkaufspreis des Tages), Monatsdiagnose am 1., 2. und 3. ab 06:00 Uhr oder per Lauf-Kennung.
- Preis: Verkaufspreis-ID 1 brutto ÷ 1,19 (kaufmännisch auf den Cent) × (100 − 50) %, Monatssumme einmal am Ende gerundet. Stimmt für 10/2026 und 11/2026 auf den Cent mit elastic_sync überein.
- STOPP-Prüfungen in der Diagnose: `ZERO_PRICE` (Liste aller Varianten), `DOUBLE_BILLING` (elastic_sync-Rechnung vorhanden), `UNEXPECTED_ITEM_TYPE`, `INVALID_QUANTITY`, `NEGATIVE_TOTAL`, `CLIENT_NOT_READY`, `ORDER_EXISTS_EXTERNAL`.
- Archiv (CSV mit BOM, `;`, deutsche Zahlen + JSON, SHA-256) write-once im Plugin-Speicher unter `diagnose/`.
- Status 19.9 „Lieferung storniert“ wird nie abgerechnet (einstellbar).
- Gegenprüfung mit dem anderen System nur lesend (REST, Login + GET `/rest/orders`), Probe der Warenbewegungen.
- Nichts wird in Plenty angelegt, geändert oder versendet (`Mode::MAX_SUPPORTED = DIAGNOSE`).
- Zwei unabhängige Prüfungen (Geld-Logik, Sicherheit) mit Nachprüfung; Korrekturen und Absicherungen eingearbeitet (`docs/stub-checks.md` 5 (q), (r), 5a).
