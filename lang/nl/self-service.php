<?php

declare(strict_types=1);

return [
    // The browser window title for every self-service page (the shared layout).
    'title' => 'Webhook-endpoints',

    'page' => [
        'heading' => 'Webhook-endpoints',
        'intro' => 'Registreer de endpoints waarop jouw applicatie webhooks moet ontvangen, kies de events waarnaar elk endpoint luistert en beheer de bijbehorende ondertekeningssleutel.',
        'health_link' => 'Endpoint-gezondheid',
    ],

    'list' => [
        'heading' => 'Jouw endpoints',
        'description' => 'Elk adres waar je events naartoe worden geleverd.',
        'new_endpoint' => 'Nieuw endpoint',
        'cap_reached' => 'Endpoint-limiet bereikt.',
        'ping' => 'Testen',
        'secret' => 'Sleutel',
        'edit' => 'Bewerken',
        'transform' => 'Transformatie',
        'delete' => 'Verwijderen',
        'active' => 'Actief',
        'disabled' => 'Uitgeschakeld',
        'enable' => 'Inschakelen',
        'disable' => 'Uitschakelen',
    ],

    'table' => [
        'endpoint' => 'Endpoint',
        'health' => 'Gezondheid',
        'events' => 'Events',
        'status' => 'Status',
        'score' => 'Score',
        'success_rate' => 'Slagingspercentage',
        'p95' => 'p95',
        'sample' => 'Steekproef',
        'as_of' => 'Per',
        'actions' => 'Acties',
    ],
    // The two sort fields of a copy of the endpoint health board published from 3.41.0 or earlier.
    // The shipped view sorts through the column heads above its cards.
    'sort' => [
        'field' => 'Sorteren op',
        'direction' => 'Volgorde',
        'ascending' => 'Oplopend',
        'descending' => 'Aflopend',
    ],

    // Badge labels for the stored health band. The key is the persisted health_status
    // value and is never translated; only the label a reader sees is.
    'health' => [
        'healthy' => 'Gezond',
        'degraded' => 'Verminderd',
        'failing' => 'Falend',
        'unknown' => 'Onbekend',
    ],

    'form' => [
        'description' => 'Het adres waar je events naartoe gaan, en welke events het ontvangt.',
        'new_heading' => 'Nieuw endpoint',
        'edit_heading' => 'Endpoint bewerken',
        'name_label' => 'Naam',
        'name_hint' => 'Een optioneel label waaraan je dit endpoint herkent.',
        'url_label' => 'Endpoint-URL',
        'url_placeholder' => 'https://example.com/webhooks',
        'event_types_label' => 'Event-types',
        'no_event_types' => 'Voor deze applicatie zijn nog geen event-types geconfigureerd.',
        'active_label' => 'Actief',
        'active_hint' => 'Leveringen worden alleen verzonden zolang een endpoint actief is.',
        'register' => 'Endpoint registreren',
        'save' => 'Wijzigingen opslaan',
    ],

    'delete_dialog' => [
        'title' => 'Dit endpoint verwijderen?',
        'description' => 'Hiermee wordt het endpoint definitief verwijderd en stopt elke levering ernaartoe. Dit kan niet ongedaan worden gemaakt.',
        'confirm' => 'Endpoint verwijderen',
    ],

    'secret' => [
        'region_label' => 'Ondertekeningssleutel',
        'shown_announcement' => 'Ondertekeningssleutel getoond. Hij verbergt zichzelf automatisch.',
        'heading' => 'Ondertekeningssleutel',
        'hide' => 'Verbergen',
        'hidden_announcement' => 'Ondertekeningssleutel verborgen.',
        'notice' => 'Sla deze sleutel nu op — hij wordt maar kort getoond en kan later niet meer worden opgehaald. Controleer er de handtekening van elke levering mee.',
        // The whole sentence is one translatable unit so a locale can put the number
        // where its grammar wants it; the countdown re-renders it from this same string
        // on every tick.
        'countdown' => 'Deze sleutel wordt over :seconds s automatisch verborgen.',
        'countdown_until' => 'Deze sleutel wordt om :time automatisch verborgen.',
        'countdown_warning' => 'De ondertekeningssleutel wordt over 10 seconden verborgen.',
        'copy' => 'Kopiëren',
        'copied' => 'Gekopieerd!',
        'previous' => 'Vorige sleutel (tijdens de rotatie nog steeds geldig)',
        'rotate' => 'Sleutel roteren',
    ],

    'health_page' => [
        'heading' => 'Endpoint-gezondheid',
        'intro' => 'Hoe elk van jouw endpoints ervoor staat, beoordeeld op basis van de recente leveringsgeschiedenis. Bereken opnieuw om een score te verversen en het laatste slagingspercentage, de latentie en de steekproefgrootte te zien.',
        'recompute' => 'Opnieuw berekenen',
        'recompute_all' => 'Alles opnieuw berekenen',
        'never' => 'Nooit',
        'recompute_throttled' => 'Je hebt zojuist veel herberekend. Wacht een minuut — tot dan houdt de geplande verversing de scores actueel.',
        'endpoints_truncated' => 'Alleen de eerste endpoints worden hier getoond. De herberekening dekt precies de rijen op dit bord.',
    ],

    'transform' => [
        'heading' => 'Payload-transformatie',
        'versioning_disabled' => 'Payload-versionering is momenteel uitgeschakeld. Je kunt deze transformatie nog steeds bewerken en opslaan; ze past leveringen pas aan zodra versionering is ingeschakeld.',
        'rules' => 'Regels',
        'version_label' => 'Payload-versie',
        'version_hint' => 'Wordt als payload_version aan de body toegevoegd, zodat een ontvanger de vorm van de verzonden gegevens kan herkennen.',
        'version_none' => 'Geen',
        'field_name_placeholder' => 'veldnaam',
        'include_label' => 'Velden opnemen',
        'include_hint' => 'Alleen deze velden blijven over. Laat leeg om ze allemaal te behouden. Alleen namen op het hoogste niveau — een pad met punten is hier geen genest veld.',
        'add_include' => 'Op te nemen veld toevoegen',
        'exclude_label' => 'Velden uitsluiten',
        'exclude_hint' => 'Deze velden worden uit de body verwijderd. Alleen namen op het hoogste niveau — een pad met punten is hier geen genest veld.',
        'add_exclude' => 'Uit te sluiten veld toevoegen',
        'rename_label' => 'Velden hernoemen',
        'rename_hint' => 'Een veld naar een nieuwe naam verplaatsen.',
        'rename_from_placeholder' => 'van',
        'rename_to_placeholder' => 'naar',
        'add_rename' => 'Hernoeming toevoegen',
        'rewrap_label' => 'Omhullende sleutel',
        'rewrap_hint' => 'Nest de hele body onder één enkele sleutel. Laat leeg om hem onverpakt te versturen.',
        'rewrap_placeholder' => 'data',
        'save' => 'Transformatie opslaan',
        'preview_heading' => 'Live-voorbeeld',
        'sample_label' => 'Voorbeeld-payload',
        'sample_hint' => 'Bewerk dit om het voorbeeld met je eigen gegevens te bekijken.',
        'invalid_json' => 'Dit is geen leesbaar JSON-object, dus er valt niets te tonen. Controleer op een overbodige komma of een ontbrekend aanhalingsteken.',
        'input' => 'Invoer',
        'output' => 'Uitvoer',
        'remove_dialog' => [
            'title' => 'Deze regel verwijderen?',
            'description' => 'De regel wordt uit het formulier verwijderd. De opgeslagen transformatie verandert pas bij de volgende keer opslaan.',
            'confirm' => 'Verwijderen',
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
        'precise' => 'LL LTS z',
        // The moment on hover beside the relative time, without a zone like the rest of the list.
        'moment' => 'LLL',
    ],

    'deliveries' => [
        'heading' => 'Recente leveringen',
        'filter_label' => 'Filter op endpoint',
        'all_endpoints' => 'Alle endpoints',
        'endpoints_truncated' => 'Dit filter toont alleen de eerste endpoints. Ontbreekt degene die je zoekt, open die dan via je endpointlijst.',
        'event' => 'Event',
        'outcome' => 'Resultaat',
        'response_code' => 'Antwoord',
        'attempts' => 'Pogingen',
        // The unit sits in the translation because the ORDER can differ, not because 'ms'
        // does: a locale that writes the unit first has somewhere to say so.
        'duration' => ':ms ms',
        'when' => 'Wanneer',
        // The paginator's own landmark. Distinct from the table's region name and from
        // the heading above it, or a screen-reader user is offered three landmarks with
        // one name and has to guess which is the pager.
        'pagination_label' => 'Recente leveringen, pagina\'s',
        'window_label' => 'Periode',
        'window_days' => 'Laatste :days dagen',
        'status_label' => 'Filteren op resultaat',
        'all_statuses' => 'Alle resultaten',
        'from' => 'Van',
        'until' => 'Tot en met',
        'error' => 'Fout',
        'replay' => 'Opnieuw versturen',
        'replay_sr' => ':label — :event · :at',
        'replay_dialog' => [
            'title' => 'Deze levering opnieuw versturen?',
            'description' => 'De gebeurtenis wordt opnieuw naar je endpoint verstuurd onder haar oorspronkelijke id. Een ontvanger die dedupliceert, behandelt haar als een die al is gezien.',
            'confirm' => 'Opnieuw versturen',
        ],
        'endpoint_disabled' => 'Dit endpoint staat uit, er kan dus niets naartoe worden gestuurd.',
        'replay_throttled' => 'Je hebt zojuist veel opnieuw verstuurd. Wacht een minuut en probeer het nog eens.',
        'status' => [
            'pending' => 'In de wachtrij',
            'succeeded' => 'Afgeleverd',
            'failed' => 'Mislukt, wordt opnieuw geprobeerd',
            'exhausted' => 'Opgegeven',
            'refused' => 'Niet verzonden',
        ],
    ],

    'empty' => [
        'no_endpoints' => [
            'title' => 'Nog geen endpoints',
            'description' => 'Registreer je eerste webhook-endpoint om events te ontvangen.',
        ],
        'no_endpoints_health' => [
            'title' => 'Nog geen endpoints',
            'description' => 'Registreer een webhook-endpoint om de gezondheid ervan hier te volgen.',
        ],
        'no_deliveries' => [
            'title' => 'Nog geen leveringen',
            // Names the retention window, because after it there provably are no
            // rows by design and "nothing yet" would mislead about exactly the
            // question this panel exists to answer.
            'description' => 'Er is nog niets naar je endpoints gestuurd. Leveringen ouder dan de bewaartermijn worden verwijderd, dus een oudere kan hier geweest en alweer weg zijn.',
            // The same state with a filter on: the unfiltered sentence is a claim
            // about every endpoint the reader owns, and it is false while one is
            // selected — the others may be busy.
            'filtered' => 'Er is nog niets naar dit endpoint gestuurd. Leveringen ouder dan de bewaartermijn worden verwijderd, dus een oudere kan hier geweest en alweer weg zijn.',
            // A third state, and each of the three has to be TRUE. The two above are
            // claims about what was sent; this one is a claim about the filters, which is
            // the only honest thing to say when a reader narrowed by outcome or by date.
            'no_match' => 'Geen enkele bezorging voldoet aan de ingestelde filters. Verwijder er een om meer te zien.',
        ],
    ],

    'actions' => [
        'cancel' => 'Annuleren',
        'remove' => 'Verwijderen',
        'back_to_endpoints' => 'Terug naar endpoints',
    ],

    // The cap is announced both as a warning toast and as an error on the URL field, so
    // the tenant reads the same sentence wherever it is refused.
    'limit_reached' => 'Je hebt je endpoint-limiet bereikt.',

    // Contentie, niet de limiet: een gelijktijdige registratie van dezelfde tenant hield de lock.
    'limit_busy' => 'Een andere registratie van jou loopt nog. Probeer het opnieuw.',

    // De frequentierem, niet het maximum: hier gaat het om snelheid, en hij loopt vanzelf af.
    'registration_throttled' => 'Je registreert te snel achter elkaar endpoints. Wacht even en probeer het opnieuw.',

    'toast' => [
        'endpoint_registered' => 'Endpoint geregistreerd.',
        'endpoint_updated' => 'Endpoint bijgewerkt.',
        'endpoint_deleted' => 'Endpoint verwijderd.',
        'secret_rotated' => 'Ondertekeningssleutel geroteerd.',
        'health_recomputed' => 'Endpoint-gezondheid opnieuw berekend.',
        'health_recomputed_all' => 'Endpoint-gezondheid voor alle endpoints opnieuw berekend.',
        'transform_saved' => 'Payload-transformatie opgeslagen.',
        'ping_sent' => 'Testgebeurtenis verstuurd.',
        'ping_disabled' => 'Dit endpoint staat uit, dus een testgebeurtenis zou niet aankomen.',
        'ping_throttled' => 'Dit endpoint heeft zijn testgebeurtenissen voorlopig opgebruikt. Probeer het over :seconds seconde(n) opnieuw.',
    ],

    'conflict' => [
        'endpoint' => 'Iemand anders heeft dit endpoint gewijzigd terwijl je het open had: :fields. Er is niets opgeslagen. Sluit het formulier en open het endpoint opnieuw om de huidige waarden te zien.',
        'transform' => 'Iemand anders heeft de payload-instellingen van dit endpoint gewijzigd nadat je deze pagina opende: :fields. Er is niets opgeslagen. Laad de pagina opnieuw om de huidige instellingen te zien.',
        'fields' => [
            'name' => 'naam',
            'url' => 'URL',
            'event_types' => 'event-types',
            'active' => 'aan of uit',
            'version' => 'payloadversie',
            'transform' => 'transformatieregels',
        ],
    ],

    // The form's own validation copy, passed to the validator as custom messages and
    // attribute names, so a refused save speaks the reader's language rather than the
    // framework's default English lines.
    'validation' => [
        'nested_field' => 'Alleen veldnamen op het hoogste niveau — ":field" ziet eruit als een genest pad en zou niets vinden.',
        'name' => [
            'max' => 'De naam mag niet langer zijn dan :max tekens.',
        ],
        'url' => [
            'required' => 'Een endpoint-URL is verplicht.',
            'url' => 'Voer een geldige endpoint-URL in.',
            'max' => 'De endpoint-URL mag niet langer zijn dan :max tekens.',
            // The SSRF guard's own message names the resolved host and address, which is
            // a probe oracle in a tenant-facing form. The reason the URL was refused is
            // always the same one a tenant can act on: it must be public and https.
            'blocked' => 'Deze URL kan niet als endpoint worden gebruikt. Gebruik een openbaar bereikbare https-URL.',
        ],
        'event_types' => [
            'string' => 'Een event-type moet een naam zijn, geen getal en geen lijst.',
            'required' => 'Selecteer minstens één event-type.',
            'min' => 'Selecteer minstens één event-type.',
            // A registration for a type the catalog does not declare. Only reachable
            // while the catalog is populated: an empty one places no constraint at all.
            'in' => 'Dit event-type publiceert deze applicatie niet.',
            // Only reachable for a type whose catalog entry names an ability.
            'ability' => 'Je hebt geen toestemming om een endpoint te abonneren op :types.',
            // More types than one save may carry: the catalog's size, or without a catalog a
            // fixed count. An endpoint that already holds more keeps them through an edit.
            'max' => 'Een endpoint kan op hoogstens :max event-types worden geabonneerd.',
            // Only reachable without a catalog. The bound is the width of the MySQL index over
            // the column, which refuses a longer value.
            'length' => 'Een event-type mag hoogstens :max tekens lang zijn.',
            'bytes' => 'Samen mogen de gekozen event-types hoogstens :max bytes lang zijn.',
        ],
        // The options a host declares on an endpoint under webhooks.platform.endpoint_options. :option is the
        // label the form shows for the option, :options the names a request gave that no declaration carries.
        'options' => [
            'unknown' => 'Er bestaat geen endpoint-optie met de naam :options.',
            'boolean' => ':option kan alleen aan of uit staan.',
            'ability' => 'Je hebt geen toestemming om :option te wijzigen.',
        ],
    ],

    // Strings a reader never sees but a screen reader always announces. An untranslated
    // accessible name is an untranslated interface, so they live here with the visible
    // copy rather than inline in the views.
    'a11y' => [
        'skip_to_content' => 'Direct naar de pagina-inhoud',
        'loading_endpoints' => 'Endpoints worden geladen',
        'endpoints_table' => 'Jouw webhook-endpoints',
        'health_table' => 'Endpoint-gezondheid',
        'toggle_active' => ':state — actief-status voor :url omschakelen',
        'reveal_secret' => 'Ondertekeningssleutel voor :url tonen',
        'ping_endpoint' => ':label — een testgebeurtenis naar :url sturen',
        'edit_endpoint' => 'Endpoint :url bewerken',
        'edit_transform' => ':label — payload-transformatie voor :url bewerken',
        'delete_endpoint' => 'Endpoint :url verwijderen',
        'recompute_health' => 'Gezondheid voor :url opnieuw berekenen',
        'include_field' => 'Op te nemen veld :number',
        'remove_include_field' => 'Op te nemen veld :number verwijderen',
        'exclude_field' => 'Uit te sluiten veld :number',
        'remove_exclude_field' => 'Uit te sluiten veld :number verwijderen',
        'rename_source_field' => 'Bronveld :number van de hernoeming',
        'rename_target_field' => 'Doelveld :number van de hernoeming',
        'remove_rename_pair' => 'Hernoemingspaar :number verwijderen',
        'output_preview' => 'Voorbeeld van de getransformeerde uitvoer',
        // A short, stable announcement beside the output pane. The pane itself is not a
        // live region: it is recomputed on every debounced keystroke, and announcing the
        // whole JSON body every 400 ms would make the editor unusable with a screen reader.
        'output_updated' => 'Voorbeeld bijgewerkt.',
        'deliveries_table' => 'Recente leveringen',
    ],
];
