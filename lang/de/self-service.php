<?php

declare(strict_types=1);

return [
    // The browser window title for every self-service page (the shared layout).
    'title' => 'Webhook-Endpunkte',

    'page' => [
        'heading' => 'Webhook-Endpunkte',
        'intro' => 'Registriere die Endpunkte, an denen deine Anwendung Webhooks empfangen soll, wähle die Events aus, auf die jeder Endpunkt hört, und verwalte seinen Signaturschlüssel.',
        'health_link' => 'Endpunkt-Zustand',
    ],

    'list' => [
        'heading' => 'Deine Endpunkte',
        'description' => 'Jede Adresse, an die deine Events zugestellt werden.',
        'new_endpoint' => 'Neuer Endpunkt',
        'cap_reached' => 'Endpunkt-Limit erreicht.',
        'ping' => 'Test senden',
        'secret' => 'Schlüssel',
        'edit' => 'Bearbeiten',
        'transform' => 'Transformation',
        'delete' => 'Löschen',
        'active' => 'Aktiv',
        'disabled' => 'Deaktiviert',
        'enable' => 'Aktivieren',
        'disable' => 'Deaktivieren',
    ],

    'table' => [
        'endpoint' => 'Endpunkt',
        'health' => 'Zustand',
        'events' => 'Events',
        'status' => 'Status',
        'score' => 'Punktzahl',
        'success_rate' => 'Erfolgsquote',
        'p95' => 'p95',
        'sample' => 'Stichprobe',
        'as_of' => 'Stand',
        'actions' => 'Aktionen',
    ],
    // The two sort fields of a copy of the endpoint health board published from 3.41.0 or earlier.
    // The shipped view sorts through the column heads above its cards.
    'sort' => [
        'field' => 'Sortieren nach',
        'direction' => 'Reihenfolge',
        'ascending' => 'Aufsteigend',
        'descending' => 'Absteigend',
    ],

    // Badge labels for the stored health band. The key is the persisted health_status
    // value and is never translated; only the label a reader sees is.
    'health' => [
        'healthy' => 'Gesund',
        'degraded' => 'Beeinträchtigt',
        'failing' => 'Fehlerhaft',
        'unknown' => 'Unbekannt',
    ],

    'form' => [
        'description' => 'Die Adresse, an die deine Events gehen, und welche Events sie empfängt.',
        'new_heading' => 'Neuer Endpunkt',
        'edit_heading' => 'Endpunkt bearbeiten',
        'name_label' => 'Name',
        'name_hint' => 'Ein optionaler Name, an dem du diesen Endpunkt wiedererkennst.',
        'url_label' => 'Endpunkt-URL',
        'url_placeholder' => 'https://example.com/webhooks',
        'event_types_label' => 'Event-Typen',
        'no_event_types' => 'Für diese Anwendung sind noch keine Event-Typen konfiguriert.',
        'active_label' => 'Aktiv',
        'active_hint' => 'Zustellungen werden nur gesendet, solange ein Endpunkt aktiv ist.',
        'register' => 'Endpunkt registrieren',
        'save' => 'Änderungen speichern',
    ],

    'delete_dialog' => [
        'title' => 'Diesen Endpunkt löschen?',
        'description' => 'Der Endpunkt wird dauerhaft entfernt und es gehen keine Zustellungen mehr an ihn. Das lässt sich nicht rückgängig machen.',
        'confirm' => 'Endpunkt löschen',
    ],

    'secret' => [
        'region_label' => 'Signaturschlüssel',
        'shown_announcement' => 'Signaturschlüssel wird angezeigt. Er verbirgt sich automatisch.',
        'heading' => 'Signaturschlüssel',
        'hide' => 'Ausblenden',
        'hidden_announcement' => 'Signaturschlüssel ausgeblendet.',
        'notice' => 'Speichere diesen Schlüssel jetzt — er wird nur kurz angezeigt und lässt sich später nicht erneut abrufen. Prüfe damit die Signatur jeder Zustellung.',
        // The whole sentence is one translatable unit so a locale can put the number
        // where its grammar wants it; the countdown re-renders it from this same string
        // on every tick.
        'countdown' => 'Dieser Schlüssel wird in :seconds s automatisch ausgeblendet.',
        'countdown_until' => 'Dieser Schlüssel wird um :time automatisch ausgeblendet.',
        'countdown_warning' => 'Der Signaturschlüssel wird in 10 Sekunden ausgeblendet.',
        'copy' => 'Kopieren',
        'copied' => 'Kopiert!',
        'previous' => 'Vorheriger Schlüssel (während der Rotation weiterhin gültig)',
        'rotate' => 'Schlüssel rotieren',
    ],

    'health_page' => [
        'heading' => 'Endpunkt-Zustand',
        'intro' => 'Wie es um deine Endpunkte steht, bewertet anhand ihrer jüngsten Zustellungen. Berechne neu, um eine Punktzahl zu aktualisieren und die aktuelle Erfolgsquote, Latenz und Stichprobengröße zu sehen.',
        'recompute' => 'Neu berechnen',
        'recompute_all' => 'Alle neu berechnen',
        'never' => 'Nie',
        'recompute_throttled' => 'Du hast gerade viel neu berechnet. Warte eine Minute — bis dahin hält die geplante Aktualisierung die Werte aktuell.',
        'endpoints_truncated' => 'Es werden nur die ersten Endpunkte angezeigt. Die Neuberechnung umfasst genau die Zeilen auf dieser Tafel.',
    ],

    'transform' => [
        'heading' => 'Payload-Transformation',
        'versioning_disabled' => 'Die Payload-Versionierung ist derzeit deaktiviert. Du kannst diese Transformation trotzdem bearbeiten und speichern; sie verändert Zustellungen erst, wenn die Versionierung eingeschaltet ist.',
        'rules' => 'Regeln',
        'version_label' => 'Payload-Version',
        'version_hint' => 'Wird als payload_version in den Body geschrieben, damit ein Empfänger die Form der gesendeten Daten erkennt.',
        'version_none' => 'Keine',
        'field_name_placeholder' => 'Feldname',
        'include_label' => 'Felder einschließen',
        'include_hint' => 'Nur diese Felder bleiben erhalten. Leer lassen, um alle zu behalten. Nur Namen der obersten Ebene — ein Punktpfad ist hier kein verschachteltes Feld.',
        'add_include' => 'Feld zum Einschließen hinzufügen',
        'exclude_label' => 'Felder ausschließen',
        'exclude_hint' => 'Diese Felder werden aus dem Body entfernt. Nur Namen der obersten Ebene — ein Punktpfad ist hier kein verschachteltes Feld.',
        'add_exclude' => 'Feld zum Ausschließen hinzufügen',
        'rename_label' => 'Felder umbenennen',
        'rename_hint' => 'Ein Feld auf einen neuen Namen verschieben.',
        'rename_from_placeholder' => 'von',
        'rename_to_placeholder' => 'nach',
        'add_rename' => 'Umbenennung hinzufügen',
        'rewrap_label' => 'Umschließender Schlüssel',
        'rewrap_hint' => 'Den gesamten Body unter einem einzigen Schlüssel verschachteln. Leer lassen, um ihn unverpackt zu senden.',
        'rewrap_placeholder' => 'data',
        'save' => 'Transformation speichern',
        'preview_heading' => 'Live-Vorschau',
        'sample_label' => 'Beispiel-Payload',
        'sample_hint' => 'Bearbeite dies, um die Vorschau mit deinen eigenen Daten zu sehen.',
        'invalid_json' => 'Das ist kein lesbares JSON-Objekt, deshalb gibt es nichts zur Vorschau. Prüfe auf ein überzähliges Komma oder ein fehlendes Anführungszeichen.',
        'input' => 'Eingabe',
        'output' => 'Ausgabe',
        'remove_dialog' => [
            'title' => 'Diese Regel entfernen?',
            'description' => 'Die Regel wird aus dem Formular entfernt. Die gespeicherte Transformation ändert sich erst beim nächsten Speichern.',
            'confirm' => 'Entfernen',
        ],
    ],

    // The tenant's own delivery log. The status labels are keyed by the stored
    // DeliveryStatus value, which never changes, and read as outcomes rather than
    // states: a customer asking "did my order go out?" is not asking for an enum.
    // The one date pattern this namespace needs, and it exists for the accessible names rather
    // than for the screen. A replay writes a new delivery row — same event type, same endpoint —
    // and `platform.self_service.replays_per_minute` allows ten a minute by default, so two rows
    // that differ only in their second are the ordinary outcome of a tenant pressing Send again.
    // `LLL` carries no seconds in any of the seven shipped locales, so two such rows would get
    // names that agree in every part.
    //
    // Translated rather than a literal for the reason the dashboard's own patterns are: the
    // ORDER differs by locale, and `z` names the clock the reader is being shown.
    'formats' => [
        'precise' => 'LL LTS [Uhr] z',
        // The moment on hover beside the relative time, without a zone like the rest of the list.
        'moment' => 'LLL [Uhr]',
    ],

    'deliveries' => [
        'heading' => 'Letzte Zustellungen',
        'filter_label' => 'Nach Endpunkt filtern',
        'all_endpoints' => 'Alle Endpunkte',
        'endpoints_truncated' => 'In diesem Filter stehen nur die ersten Endpunkte. Fehlt der gesuchte, öffne ihn über deine Endpunktliste.',
        'event' => 'Event',
        'outcome' => 'Ergebnis',
        'response_code' => 'Antwort',
        'attempts' => 'Versuche',
        // The unit sits in the translation because the ORDER can differ, not because 'ms'
        // does: a locale that writes the unit first has somewhere to say so.
        'duration' => ':ms ms',
        'when' => 'Wann',
        // The paginator's own landmark. Distinct from the table's region name and from
        // the heading above it, or a screen-reader user is offered three landmarks with
        // one name and has to guess which is the pager.
        'pagination_label' => 'Letzte Zustellungen, Seiten',
        'window_label' => 'Zeitraum',
        'window_days' => 'Letzte :days Tage',
        'status_label' => 'Nach Ergebnis filtern',
        'all_statuses' => 'Alle Ergebnisse',
        'from' => 'Von',
        'until' => 'Bis',
        'error' => 'Fehler',
        'replay' => 'Erneut senden',
        'replay_sr' => ':label — :event · :at',
        'replay_dialog' => [
            'title' => 'Diese Zustellung erneut senden?',
            'description' => 'Das Ereignis wird unter seiner ursprünglichen Id erneut an deinen Endpunkt gesendet. Ein Empfänger, der dedupliziert, behandelt es als eines, das er bereits kennt.',
            'confirm' => 'Erneut senden',
        ],
        'endpoint_disabled' => 'Dieser Endpunkt ist abgeschaltet, es kann nichts an ihn gesendet werden.',
        'replay_throttled' => 'Du hast gerade viel erneut gesendet. Warte eine Minute und versuch es noch einmal.',
        'status' => [
            'pending' => 'In der Warteschlange',
            'succeeded' => 'Zugestellt',
            'failed' => 'Fehlgeschlagen, wird wiederholt',
            'exhausted' => 'Aufgegeben',
            'refused' => 'Nicht gesendet',
        ],
    ],

    'empty' => [
        'no_endpoints' => [
            'title' => 'Noch keine Endpunkte',
            'description' => 'Registriere deinen ersten Webhook-Endpunkt, um Events zu empfangen.',
        ],
        'no_endpoints_health' => [
            'title' => 'Noch keine Endpunkte',
            'description' => 'Registriere einen Webhook-Endpunkt, um seinen Zustand hier zu verfolgen.',
        ],
        'no_deliveries' => [
            'title' => 'Noch keine Zustellungen',
            // Names the retention window, because after it there provably are no
            // rows by design and "nothing yet" would mislead about exactly the
            // question this panel exists to answer.
            'description' => 'An deine Endpunkte wurde noch nichts gesendet. Zustellungen älter als der Aufbewahrungszeitraum werden entfernt — eine ältere kann also hier gewesen und inzwischen weg sein.',
            // The same state with a filter on: the unfiltered sentence is a claim
            // about every endpoint the reader owns, and it is false while one is
            // selected — the others may be busy.
            'filtered' => 'An diesen Endpunkt wurde noch nichts gesendet. Zustellungen älter als der Aufbewahrungszeitraum werden entfernt — eine ältere kann also hier gewesen und inzwischen weg sein.',
            // A third state, and each of the three has to be TRUE. The two above are
            // claims about what was sent; this one is a claim about the filters, which is
            // the only honest thing to say when a reader narrowed by outcome or by date.
            'no_match' => 'Keine Zustellung passt zu den gesetzten Filtern. Nimm einen davon weg, um mehr zu sehen.',
        ],
    ],

    'actions' => [
        'cancel' => 'Abbrechen',
        'remove' => 'Entfernen',
        'back_to_endpoints' => 'Zurück zu den Endpunkten',
    ],

    // The cap is announced both as a warning toast and as an error on the URL field, so
    // the tenant reads the same sentence wherever it is refused.
    'limit_reached' => 'Du hast dein Endpunkt-Limit erreicht.',

    // Nebenläufigkeit, nicht das Limit: eine gleichzeitige Registrierung desselben Tenants
    // hielt die Sperre zu lange. Das Limit zu nennen wäre eine Aussage, mit der der Leser
    // nichts anfangen kann.
    'limit_busy' => 'Eine andere Registrierung von dir läuft noch. Bitte versuche es erneut.',

    // Die Frequenz-Bremse, nicht das Limit: hier geht es ums Tempo, und sie löst sich von selbst.
    'registration_throttled' => 'Du registrierst zu schnell hintereinander Endpunkte. Warte einen Moment und versuche es erneut.',

    'toast' => [
        'endpoint_registered' => 'Endpunkt registriert.',
        'endpoint_updated' => 'Endpunkt aktualisiert.',
        'endpoint_deleted' => 'Endpunkt gelöscht.',
        'secret_rotated' => 'Signaturschlüssel rotiert.',
        'health_recomputed' => 'Endpunkt-Zustand neu berechnet.',
        'health_recomputed_all' => 'Endpunkt-Zustand für alle Endpunkte neu berechnet.',
        'transform_saved' => 'Payload-Transformation gespeichert.',
        'ping_sent' => 'Test-Event gesendet.',
        'ping_disabled' => 'Dieser Endpunkt ist ausgeschaltet — ein Test-Event käme nicht an.',
        'ping_throttled' => 'Dieser Endpunkt hat seine Test-Events vorerst aufgebraucht. Versuch es in :seconds Sekunde(n) erneut.',
    ],

    'conflict' => [
        'endpoint' => 'Jemand anderes hat diesen Endpunkt geändert, während du ihn offen hattest: :fields. Nichts wurde gespeichert. Schließe das Formular und öffne den Endpunkt erneut, um die aktuellen Werte zu sehen.',
        'transform' => 'Jemand anderes hat die Payload-Einstellungen dieses Endpunkts geändert, nachdem du diese Seite geöffnet hast: :fields. Nichts wurde gespeichert. Lade die Seite neu, um die aktuellen Einstellungen zu sehen.',
        'fields' => [
            'name' => 'Name',
            'url' => 'URL',
            'event_types' => 'Event-Typen',
            'active' => 'an oder aus',
            'version' => 'Payload-Version',
            'transform' => 'Transformationsregeln',
        ],
    ],

    // The form's own validation copy, passed to the validator as custom messages and
    // attribute names, so a refused save speaks the reader's language rather than the
    // framework's default English lines.
    'validation' => [
        'nested_field' => 'Nur Feldnamen der obersten Ebene — „:field“ sieht wie ein verschachtelter Pfad aus und würde nichts treffen.',
        'name' => [
            'max' => 'Der Name darf höchstens :max Zeichen lang sein.',
        ],
        'url' => [
            'required' => 'Eine Endpunkt-URL ist erforderlich.',
            'url' => 'Gib eine gültige Endpunkt-URL ein.',
            'max' => 'Die Endpunkt-URL darf nicht länger als :max Zeichen sein.',
            // The SSRF guard's own message names the resolved host and address, which is
            // a probe oracle in a tenant-facing form. The reason the URL was refused is
            // always the same one a tenant can act on: it must be public and https.
            'blocked' => 'Diese URL kann nicht als Endpunkt verwendet werden. Verwende eine öffentlich erreichbare https-URL.',
        ],
        'event_types' => [
            'string' => 'Ein Event-Typ muss ein Name sein, keine Zahl und keine Liste.',
            'required' => 'Wähle mindestens einen Event-Typ aus.',
            'min' => 'Wähle mindestens einen Event-Typ aus.',
            // A registration for a type the catalog does not declare. Only reachable
            // while the catalog is populated: an empty one places no constraint at all.
            'in' => 'Diesen Event-Typ veröffentlicht diese Anwendung nicht.',
            // Only reachable for a type whose catalog entry names an ability.
            'ability' => 'Dir fehlt die Berechtigung, einen Endpunkt für :types zu abonnieren.',
            // More types than one save may carry: the catalog's size, or without a catalog a
            // fixed count. An endpoint that already holds more keeps them through an edit.
            'max' => 'Ein Endpunkt kann höchstens :max Event-Typen abonnieren.',
            // Only reachable without a catalog. The bound is the width of the MySQL index over
            // the column, which refuses a longer value.
            'length' => 'Ein Event-Typ darf höchstens :max Zeichen lang sein.',
            'bytes' => 'Zusammen dürfen die gewählten Event-Typen höchstens :max Bytes lang sein.',
        ],
        // The options a host declares on an endpoint under webhooks.platform.endpoint_options. :option is the
        // label the form shows for the option, :options the names a request gave that no declaration carries.
        'options' => [
            'unknown' => 'Eine Option :options gibt es für Endpunkte nicht.',
            'boolean' => ':option kann nur an oder aus sein.',
            'ability' => 'Dir fehlt die Berechtigung, :option zu ändern.',
        ],
    ],

    // Strings a reader never sees but a screen reader always announces. An untranslated
    // accessible name is an untranslated interface, so they live here with the visible
    // copy rather than inline in the views.
    'a11y' => [
        'skip_to_content' => 'Direkt zum Seiteninhalt',
        'loading_endpoints' => 'Endpunkte werden geladen',
        'endpoints_table' => 'Deine Webhook-Endpunkte',
        'health_table' => 'Endpunkt-Zustand',
        'toggle_active' => ':state — Aktiv-Status für :url umschalten',
        'reveal_secret' => 'Signaturschlüssel für :url anzeigen',
        'ping_endpoint' => ':label — Test-Event an :url senden',
        'edit_endpoint' => 'Endpunkt :url bearbeiten',
        'edit_transform' => ':label — Payload-Transformation für :url bearbeiten',
        'delete_endpoint' => 'Endpunkt :url löschen',
        'recompute_health' => 'Zustand für :url neu berechnen',
        'include_field' => 'Einzuschließendes Feld :number',
        'remove_include_field' => 'Einzuschließendes Feld :number entfernen',
        'exclude_field' => 'Auszuschließendes Feld :number',
        'remove_exclude_field' => 'Auszuschließendes Feld :number entfernen',
        'rename_source_field' => 'Quellfeld :number der Umbenennung',
        'rename_target_field' => 'Zielfeld :number der Umbenennung',
        'remove_rename_pair' => 'Umbenennung :number entfernen',
        'output_preview' => 'Vorschau der transformierten Ausgabe',
        // Eine kurze, gleichbleibende Ansage neben der Ausgabe. Die Ausgabe selbst ist
        // kein Live-Bereich: sie wird bei jedem entprellten Tastendruck neu berechnet, und
        // das vollständige JSON alle 400 ms vorzulesen macht den Editor unbenutzbar.
        'output_updated' => 'Vorschau aktualisiert.',
        'deliveries_table' => 'Letzte Zustellungen',
    ],
];
