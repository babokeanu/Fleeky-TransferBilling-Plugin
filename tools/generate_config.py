#!/usr/bin/env python3
"""Generates config.json and resources/lang/{de,en}/Config.properties from one definition (as in the Douglas plugin).

Run from the repository root:  python3 -I tools/generate_config.py
Keys must stay in sync with src/Services/PluginConfig.php (tests/Unit/Services/PluginConfigTest.php checks it).

Values that depend on "Eigenes System" (FL or AM) are left empty here: config.json cannot hold defaults that depend on
another field. The plugin fills an empty field with the default of the own system (src/Helpers/SystemDefaults.php),
a saved value always wins (spec 7.2).
"""
import json
import os

MODE_VALUES = [
    ('DIAGNOSE', 'modeDiagnose', 'DIAGNOSE – nur lesen und protokollieren', 'DIAGNOSE – read and log only'),
    ('TEST', 'modeTest', 'TEST – nur Testkontakt und Testadresse (ab v0.2; in v0.1 wie DIAGNOSE)',
     'TEST – test contact and test address only (from v0.2; in v0.1 like DIAGNOSE)'),
    ('LIVE', 'modeLive', 'LIVE – echte Rechnung und Mail (ab v1.0; in v0.1 wie DIAGNOSE)',
     'LIVE – real invoice and mail (from v1.0; in v0.1 like DIAGNOSE)'),
]
MODE_CAP_DE = ' In v0.1 laufen TEST und LIVE wie DIAGNOSE: Es wird nichts in Plenty angelegt und nichts versendet.'
MODE_CAP_EN = ' In v0.1 TEST and LIVE run as DIAGNOSE: nothing is created in Plenty and nothing is sent.'

ROUTE_VALUES = [
    ('auto', 'routeCodeAuto', 'Automatisch (Vorbelegung des eigenen Systems)', 'Automatic (default of the own system)'),
    ('FL-AM', 'routeCodeFlAm', 'FL-AM – Fleeky an Augenmanufaktur (Fleeky-System, 107 → 105)', 'FL-AM – Fleeky to Augenmanufaktur (Fleeky system, 107 → 105)'),
    ('SB-AM', 'routeCodeSbAm', 'SB-AM – Skinboom an Augenmanufaktur (Fleeky-System, 109 → 105)', 'SB-AM – Skinboom to Augenmanufaktur (Fleeky system, 109 → 105)'),
    ('AM-FL', 'routeCodeAmFl', 'AM-FL – Augenmanufaktur an Fleeky (AM-System, 116 → 112)', 'AM-FL – Augenmanufaktur to Fleeky (AM system, 116 → 112)'),
]
ACTIVE_VALUES = [
    ('auto', 'routeActiveAuto', 'Automatisch (aktiv, wenn die Strecke zur Vorbelegung gehört)', 'Automatic (active if the route is a default of this slot)'),
    ('yes', 'routeActiveYes', 'Ja', 'Yes'),
    ('no', 'routeActiveNo', 'Nein', 'No'),
]

# (key, type, label_key, de, en, default, tooltip_key, tooltip_de, tooltip_en, extra_options)
GENERAL = [
    ('general.mode', 'selectBox', 'generalMode', 'Modus (global)', 'Mode (global)', 'DIAGNOSE', 'generalModeTooltip',
     'Es gilt immer der vorsichtigere Modus aus global und Strecke.' + MODE_CAP_DE,
     'The more cautious of the global and the route mode applies.' + MODE_CAP_EN, {'selectBoxValues': 'MODE'}),
    ('general.ownSystem', 'selectBox', 'generalOwnSystem', 'Eigenes System (Pflicht)', 'Own system (required)', '',
     'generalOwnSystemTooltip',
     'In welchem Plenty-System läuft diese Installation? Fleeky (49768) oder Augenmanufaktur (25661). Leer: Das Plugin stoppt mit CONFIG_INCOMPLETE.',
     'Which Plenty system is this installation in? Fleeky (49768) or Augenmanufaktur (25661). Empty: the plugin stops with CONFIG_INCOMPLETE.',
     {'selectBoxValues': [('', 'ownSystemNone', '– bitte wählen –', '– please choose –'),
                          ('FL', 'ownSystemFl', 'FL – Fleeky GmbH (49768)', 'FL – Fleeky GmbH (49768)'),
                          ('AM', 'ownSystemAm', 'AM – Augenmanufaktur (25661)', 'AM – Augenmanufaktur (25661)')]}),
    ('general.executionDay', 'inputNumber', 'generalExecutionDay', 'Ausführungstag im Folgemonat', 'Execution day in the following month', 1,
     'generalExecutionDayTooltip',
     'An diesem Tag (ab 06:00 Uhr) und an den zwei Tagen danach wird der Vormonat geprüft (Standard 1., 2. und 3.). Die Tageserfassung läuft unabhängig davon jeden Tag.',
     'On this day (from 06:00) and the two days after it the previous month is checked (default 1st, 2nd and 3rd). The daily capture runs every day regardless.', {}),
    ('general.forcePeriod', 'inputText', 'generalForcePeriod', 'Leistungsmonat erzwingen (JJJJ-MM)', 'Force performance month (YYYY-MM)', '',
     'generalForcePeriodTooltip', 'Nur für manuelle Läufe (Lauf-Kennung). Leer = Vormonat. Nur abgeschlossene Monate, z. B. 2026-11.',
     'Manual runs (run token) only. Empty = previous month. Finished months only, e.g. 2026-11.', {}),
    ('general.runToken', 'inputText', 'generalRunToken', 'Manueller Lauf: Kennung', 'Manual run: token', '', 'generalRunTokenTooltip',
     'Neuen Wert eintragen (z. B. 2026-12-11-a) und speichern: Der nächste stündliche Lauf prüft sofort alle aktiven Strecken.',
     'Enter a new value (e.g. 2026-12-11-a) and save: the next hourly run checks all active routes at once.', {}),
    ('general.taxPercent', 'inputText', 'generalTaxPercent', 'Steuersatz in %', 'VAT rate in %', '19', None, None, None, {}),
    ('general.discountPercent', 'inputText', 'generalDiscountPercent', 'Rabatt auf den Netto-Verkaufspreis in %', 'Discount on the net sales price in %', '50',
     'generalDiscountPercentTooltip', 'Verrechnungspreis = Netto-Verkaufspreis × (100 − Rabatt) %. Standard 50 (wie elastic_sync). Nur ganze Zahlen.',
     'Transfer price = net sales price × (100 − discount) %. Default 50 (as elastic_sync). Whole numbers only.', {}),
    ('general.minStatus', 'inputText', 'generalMinStatus', 'Mindeststatus Umbuchung', 'Minimum status of a transfer', '19.6',
     'generalMinStatusTooltip', 'Abgerechnet werden Umbuchungen ab diesem Status (19.6 „Ware umgebucht“). Andere werden als Warnung gezählt.',
     'Transfers from this status on are billed (19.6 "Ware umgebucht"). Others are counted as a warning.', {}),
    ('general.cancelledStatuses', 'inputText', 'generalCancelledStatuses', 'Status „storniert“ (nie abrechnen)', 'Status "cancelled" (never bill)', '19.9',
     'generalCancelledStatusesTooltip', 'Kommagetrennt. Diese Status gelten als storniert, auch wenn sie über dem Mindeststatus liegen (19.9 „Lieferung storniert“). Status 8 gilt immer als storniert.',
     'Comma-separated. These statuses count as cancelled although above the minimum status (19.9 "Lieferung storniert"). Status 8 always counts as cancelled.', {}),
    ('general.salesPriceGross', 'checkBox', 'generalSalesPriceGross', 'Verkaufspreis ist brutto hinterlegt', 'Sales price is stored gross', 'true', None, None, None, {}),
    ('general.compareSalesPriceIds', 'inputText', 'generalCompareSalesPriceIds', 'Vergleichspreise (Verkaufspreis-IDs, nur Log)', 'Comparison prices (sales price IDs, log only)', '2, 5',
     None, None, None, {}),
    ('general.testAddress', 'inputText', 'generalTestAddress', 'Testadresse (E-Mail, Modus TEST, ab v0.4)', 'Test address (email, TEST mode, from v0.4)', '', None, None, None, {}),
    ('general.testContactId', 'inputText', 'generalTestContactId', 'Testkontakt-ID „TEST Umbuchungsrechnung“ (ab v0.2)', 'Test contact ID "TEST Umbuchungsrechnung" (from v0.2)', '',
     None, None, None, {}),
]

SLOT_HINT_DE = {1: 'Vorbelegung: im Fleeky-System FL-AM, im AM-System AM-FL.', 2: 'Vorbelegung: im Fleeky-System SB-AM, im AM-System keine.',
                3: 'Keine Vorbelegung (Reserve).', 4: 'Keine Vorbelegung (Reserve).'}
SLOT_HINT_EN = {1: 'Default: FL-AM in the Fleeky system, AM-FL in the AM system.', 2: 'Default: SB-AM in the Fleeky system, none in the AM system.',
                3: 'No default (spare).', 4: 'No default (spare).'}
EMPTY_DE = 'Leer = Vorbelegung der Strecke.'
EMPTY_EN = 'Empty = default of the route.'


def route_fields(slot):
    p = 'route%d.' % slot
    return [
        (p + 'code', 'selectBox', 'routeCode', 'Strecke', 'Route', 'auto', 'routeCodeTooltip%d' % slot, SLOT_HINT_DE[slot], SLOT_HINT_EN[slot], {'selectBoxValues': ROUTE_VALUES}),
        (p + 'active', 'selectBox', 'routeActive', 'Strecke aktiv', 'Route active', 'auto', None, None, None, {'selectBoxValues': ACTIVE_VALUES}),
        (p + 'mode', 'selectBox', 'routeMode', 'Modus (Strecke)', 'Mode (route)', 'DIAGNOSE', 'routeModeTooltip',
         'Es gilt der vorsichtigere Modus aus global und Strecke.' + MODE_CAP_DE, 'The more cautious of global and route mode applies.' + MODE_CAP_EN, {'selectBoxValues': 'MODE'}),
        (p + 'senderWarehouseId', 'inputText', 'routeSender', 'Absenderlager (ID)', 'Sender warehouse (ID)', '', 'routeEmptyTooltip', EMPTY_DE, EMPTY_EN, {}),
        (p + 'receiverWarehouseId', 'inputText', 'routeReceiver', 'Empfängerlager (ID)', 'Receiver warehouse (ID)', '', 'routeEmptyTooltip', EMPTY_DE, EMPTY_EN, {}),
        (p + 'plentyId', 'inputText', 'routePlentyId', 'Ausstellender Mandant (plentyId)', 'Issuing client (plentyId)', '', 'routePlentyIdTooltip',
         'Leer = Vorbelegung: FL-AM 49768, SB-AM 65431 (Skinboom, noch zu prüfen), AM-FL 25661.', 'Empty = default: FL-AM 49768, SB-AM 65431 (Skinboom, to be checked), AM-FL 25661.', {}),
        (p + 'contactId', 'inputText', 'routeContactId', 'Kontakt-ID der empfangenden Firma', 'Contact ID of the receiving company', '', 'routeContactIdTooltip',
         'Leer = Vorbelegung: FL-AM und SB-AM 29439, AM-FL 134850.', 'Empty = default: FL-AM and SB-AM 29439, AM-FL 134850.', {}),
        (p + 'placeholderVariationId', 'inputText', 'routePlaceholder', 'Varianten-ID Platzhalter 111111', 'Variation ID placeholder 111111', '', 'routePlaceholderTooltip',
         'Leer = Vorbelegung: Fleeky-System 1173, AM-System 5141.', 'Empty = default: Fleeky system 1173, AM system 5141.', {}),
        (p + 'salesPriceId', 'inputText', 'routeSalesPriceId', 'Verkaufspreis-ID', 'Sales price ID', '', 'routeSalesPriceIdTooltip',
         'Leer = 1 („Preis“, Standardpreis).', 'Empty = 1 ("Preis", standard price).', {}),
        (p + 'billFrom', 'inputText', 'routeBillFrom', 'Abrechnung ab (JJJJ-MM-TT)', 'Bill from (YYYY-MM-DD)', '', 'routeBillFromTooltip',
         'Umbuchungen mit Buchungsdatum davor werden nie abgerechnet, auch nicht als Nachtrag. Leer = 2026-12-01.',
         'Transfers booked before this date are never billed, not even as a catch-up. Empty = 2026-12-01.', {}),
        (p + 'paymentMethodId', 'inputText', 'routePaymentMethodId', 'Zahlungsart-ID (ab v0.2)', 'Payment method ID (from v0.2)', '', None, None, None, {}),
        (p + 'mailTo', 'inputText', 'routeMailTo', 'E-Mail An (kommagetrennt)', 'Email To (comma-separated)', '', 'routeMailTooltip',
         'Leer = Reiter E-Mail, sonst Vorbelegung der Strecke (Vorgabe 5.6).', 'Empty = tab Email, else the route default (spec 5.6).', {}),
        (p + 'mailCc', 'inputText', 'routeMailCc', 'E-Mail CC (kommagetrennt)', 'Email CC (comma-separated)', '', 'routeMailTooltip',
         'Leer = Reiter E-Mail, sonst Vorbelegung der Strecke (Vorgabe 5.6).', 'Empty = tab Email, else the route default (spec 5.6).', {}),
    ]


INBOUND = [
    ('inbound.flAmSupplierContactId', 'inputText', 'inboundFlAm', 'Lieferant für FL-AM (im AM-System)', 'Supplier for FL-AM (in the AM system)', '',
     'inboundTooltip', 'Kontakt der ausstellenden Firma als Lieferant für den Eingangsbeleg (ab v0.3). Leer = Vorbelegung (FL-AM 134850, SB-AM 166894, AM-FL 29439).',
     'Contact of the issuing company as supplier for the inbound document (from v0.3). Empty = default (FL-AM 134850, SB-AM 166894, AM-FL 29439).', {}),
    ('inbound.sbAmSupplierContactId', 'inputText', 'inboundSbAm', 'Lieferant für SB-AM (im AM-System)', 'Supplier for SB-AM (in the AM system)', '', 'inboundTooltip',
     'Kontakt der ausstellenden Firma als Lieferant für den Eingangsbeleg (ab v0.3). Leer = Vorbelegung (FL-AM 134850, SB-AM 166894, AM-FL 29439).',
     'Contact of the issuing company as supplier for the inbound document (from v0.3). Empty = default (FL-AM 134850, SB-AM 166894, AM-FL 29439).', {}),
    ('inbound.amFlSupplierContactId', 'inputText', 'inboundAmFl', 'Lieferant für AM-FL (im Fleeky-System)', 'Supplier for AM-FL (in the Fleeky system)', '', 'inboundTooltip',
     'Kontakt der ausstellenden Firma als Lieferant für den Eingangsbeleg (ab v0.3). Leer = Vorbelegung (FL-AM 134850, SB-AM 166894, AM-FL 29439).',
     'Contact of the issuing company as supplier for the inbound document (from v0.3). Empty = default (FL-AM 134850, SB-AM 166894, AM-FL 29439).', {}),
]

REMOTE = [
    ('remote.baseUrl', 'inputText', 'remoteBaseUrl', 'REST-Basis-URL des anderen Systems', 'REST base URL of the other system', '', 'remoteBaseUrlTooltip',
     'Leer = Vorbelegung: im Fleeky-System https://p25661.my.plentysystems.com, im AM-System https://p49768.my.plentysystems.com. Nur https://…plentysystems.com.',
     'Empty = default: in the Fleeky system https://p25661.my.plentysystems.com, in the AM system https://p49768.my.plentysystems.com. Only https://…plentysystems.com.', {}),
    ('remote.user', 'inputText', 'remoteUser', 'REST-Benutzer (nur Leserechte)', 'REST user (read only)', '', 'remoteUserTooltip',
     'Benutzer im anderen System, der nur Aufträge und Dokumente lesen darf.', 'User in the other system that may only read orders and documents.', {}),
    ('remote.password', 'inputText', 'remotePassword', 'REST-Passwort', 'REST password', '', None, None, None, {'isPassword': True}),
]

MAIL = [
    ('mail.to', 'inputText', 'mailTo', 'An (für alle Strecken, kommagetrennt)', 'To (all routes, comma-separated)', '', 'mailToTooltip',
     'Leer = Vorbelegung je Strecke (Vorgabe 5.6): buchhaltung@adameve-hamburg.de und die Sales-Adresse der empfangenden Marke.',
     'Empty = default per route (spec 5.6): buchhaltung@adameve-hamburg.de and the sales address of the receiving brand.', {}),
    ('mail.cc', 'inputText', 'mailCc', 'CC (für alle Strecken, kommagetrennt)', 'CC (all routes, comma-separated)', '', 'mailCcTooltip',
     'Leer = Vorbelegung je Strecke: Sales-Adresse der ausstellenden Marke.', 'Empty = default per route: sales address of the issuing brand.', {}),
    ('mail.templateId', 'inputText', 'mailTemplateId', 'E-Mail-Vorlage-ID (ab v0.4)', 'Email template ID (from v0.4)', '', None, None, None, {}),
]


def build():
    de, en = {}, {}

    def label(key, de_text, en_text):
        if key in de and (de[key] != de_text or en[key] != en_text):
            raise SystemExit('conflicting label for ' + key)
        de[key], en[key] = de_text, en_text
        return 'Config.' + key

    def field(defn):
        key, ftype, lkey, lde, len_, default, tkey, tde, ten, extra = defn
        out = {'type': ftype, 'required': False, 'label': label(lkey + 'Label', lde, len_), 'options': {}}
        if default is not None:
            out['options']['defaultValue'] = default
        if tkey:
            out['options']['tooltip'] = label(tkey, tde, ten)
        if extra.get('isPassword'):
            out['options']['isPassword'] = True
        sbv = extra.get('selectBoxValues')
        if sbv == 'MODE':
            sbv = MODE_VALUES
        if sbv:
            out['options']['selectBoxValues'] = [{'value': v, 'caption': label(ck, cde, cen)} for (v, ck, cde, cen) in sbv]
        return key, out

    menu = {
        'general': {'label': label('tabGeneral', 'Allgemein', 'General'), 'formFields': dict(field(f) for f in GENERAL)},
    }
    for slot in range(1, 5):
        menu['route%d' % slot] = {'label': label('tabRoute%d' % slot, 'Strecke %d' % slot, 'Route %d' % slot),
                                  'formFields': dict(field(f) for f in route_fields(slot))}
    menu['inbound'] = {'label': label('tabInbound', 'Eingangsseite', 'Inbound side'), 'formFields': dict(field(f) for f in INBOUND)}
    menu['remote'] = {'label': label('tabRemote', 'Anderes System', 'Other system'), 'formFields': dict(field(f) for f in REMOTE)}
    menu['mail'] = {'label': label('tabMail', 'E-Mail', 'Email'), 'formFields': dict(field(f) for f in MAIL)}
    return {'formatVersion': 1, 'menu': menu}, de, en


def write_properties(path, entries, comment):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, 'w', encoding='utf-8') as fh:
        fh.write('; ' + comment + '\n')
        for key in sorted(entries):
            fh.write('%s=%s\n' % (key, entries[key]))


def main():
    config, de, en = build()
    with open('config.json', 'w', encoding='utf-8') as fh:
        json.dump(config, fh, ensure_ascii=False, indent=2)
        fh.write('\n')
    note = 'Generated by tools/generate_config.py - do not edit by hand.'
    write_properties('resources/lang/de/Config.properties', de, note)
    write_properties('resources/lang/en/Config.properties', en, note)
    print('config.json: %d menu entries, %d labels' % (len(config['menu']), len(de)))


if __name__ == '__main__':
    main()
