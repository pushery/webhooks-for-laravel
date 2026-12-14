<?php

declare(strict_types=1);

return [
    // The browser window title for every dashboard page (the shared layout).
    'title' => 'Webhooks',

    'heading' => 'Webhooks',

    // Tab labels. The stored tab token is the array key and never changes; only the
    // label is translated — and it is stored display-ready, never cased by a CSS
    // text-transform the moment a host publishes and restyles the view.
    'tabs' => [
        'overview' => 'Overzicht',
        'webhooks' => 'Webhooks',
        'queue' => 'Wachtrij',
        'documentation' => 'Documentatie',
    ],

    'kpis' => [
        'title' => 'In één oogopslag',
        'total' => 'Totaal verzonden webhooks',
        'successful' => 'Geslaagd',
        'failed' => 'Mislukt',
        'pending' => 'In afwachting',
        'retry_rate' => 'Herhaalpercentage',
    ],

    // Date patterns are translated, not just their month names: the ORDER differs by
    // locale (English leads with the month, Dutch with the day).
    'formats' => [
        'hour_bucket' => 'j M H:i',
        'absolute' => 'LLL z',

        // 'precise' is a second pattern because 'absolute' cannot separate two rows and the
        // accessible names need it to. lang/en/dashboard.php states the case in full, including
        // what it still does not cover.
        'precise' => 'LL LTS z',
    ],

    'api' => [
        'unsupported_window' => 'Het opgevraagde metrics-venster wordt niet ondersteund. Ondersteunde vensters: :windows.',
        'invalid_window' => 'Het geselecteerde venster is ongeldig. Ondersteunde vensters: :windows.',
    ],

    'activity' => [
        'title' => 'Activiteit per uur',
        'delivered' => 'Afgeleverd',
        'pending' => 'In afwachting',
        'failed' => 'Mislukt',
        'bar_title' => ':hour — :total totaal',
    ],

    'latency' => [
        'title' => 'Latentie (ms)',
        'p95_trend' => 'P95-trend',
        'trend_per_tenant' => 'De P95-trend per uur zie je voor één tenant tegelijk. Over meerdere tenants heeft een uur geen eenduidige P95.',
    ],

    'top_events' => [
        'title' => 'Belangrijkste events',
    ],

    'recent' => [
        'title' => 'Recente wachtrij',
    ],

    'setup' => [
        'title' => 'Endpoints',
        'total' => 'Totaal',
        'active' => 'Actief',
        'disabled' => 'Uitgeschakeld',
    ],

    'table' => [
        'event' => 'Event',
        'status' => 'Status',
        'attempt' => 'Poging',
        'code' => 'Code',
        'duration' => 'Duur',
        'when' => 'Wanneer',
        'actions' => 'Acties',
        'replay' => 'Opnieuw versturen',
    ],

    'filters' => [
        'status' => 'Status',
        'all_statuses' => 'Alle statussen',
        'event_type' => 'Event-type',
        'event_type_placeholder' => 'Filteren op event-type',
    ],
    // The two sort fields of a copy of the deliveries table published from 3.41.0 or earlier.
    // The shipped view sorts through the column heads above its cards.
    'sort' => [
        'field' => 'Sorteren op',
        'direction' => 'Volgorde',
        'ascending' => 'Oplopend',
        'descending' => 'Aflopend',
    ],

    // Badge labels for the stored DeliveryStatus values. The key is the persisted
    // value and is never translated; only the label a reader sees is. Lowercase, as
    // in the original design.
    // Shown when the rollup the counts come from has fallen behind the rows it summarizes --
    // twice the configured refresh cadence or more, so a run merely in progress never triggers it.
    'rollup_stale' => 'De bezorgtellingen op deze pagina lopen :minutes minuten achter. Ze komen uit een rollup die `webhooks:refresh-metrics` bijwerkt; de latencies ernaast zijn live, dus de twee spreken elkaar tegen tot dat commando weer draait.',

    'status' => [
        'pending' => 'in afwachting',
        'succeeded' => 'geslaagd',
        'failed' => 'mislukt',
        'exhausted' => 'uitgeput',
        'refused' => 'geweigerd',
    ],

    // The same statuses as filter options, where the surrounding form wants them
    // capitalized.
    'status_options' => [
        'pending' => 'In afwachting',
        'succeeded' => 'Geslaagd',
        'failed' => 'Mislukt',
        'exhausted' => 'Uitgeput',
        'refused' => 'Geweigerd',
    ],

    'drawer' => [
        'close' => 'Sluiten',
        'attempt' => 'Poging :number',
        'http' => 'HTTP :code',
        'queued' => 'In wachtrij',
        'delivered' => 'Afgeleverd',
        'payload' => 'Payload',
        'replay' => 'Levering opnieuw versturen',
        // Shown instead of the values when the payload ability denies the read. It has
        // to say why: a panel that just stops after its heading reads as a defect.
        'payload_redacted' => 'De waarden zijn verborgen. De structuur blijft zichtbaar, zodat je de vorm van de body kunt controleren zonder de gegevens erin te lezen.',
        'payload_offloaded' => 'Deze body was te groot voor het log en is verplaatst naar de schijf :disk. Wat je hier ziet is het stukje dat het log heeft bewaard, niet de bezorgde body.',
        'payload_hidden' => 'De body is verborgen. Je hebt geen rechten om bezorgpayloads te bekijken.',
    ],

    'empty' => [
        'no_activity' => [
            'title' => 'Nog geen activiteit',
            'description' => 'Leveringen in dit venster verschijnen hier als uitsplitsing per uur.',
        ],
        'no_events' => [
            'title' => 'Nog geen events',
            'description' => 'Hier zie je jouw meest voorkomende event-types, gerangschikt op aantal.',
        ],
        'no_deliveries' => [
            'title' => 'Nog geen leveringen',
            'description' => 'Zodra jouw events worden verzonden, verschijnen de leveringen hier.',
        ],
        'no_deliveries_found' => [
            'title' => 'Geen leveringen gevonden',
            'description' => 'Geen enkele levering komt overeen met de huidige filters. Verwijder een filter om meer te zien.',
        ],
        'no_endpoints' => [
            'title' => 'Geen endpoints geregistreerd',
            'description' => 'Registreer een webhook-endpoint om leveringen te ontvangen.',
        ],
    ],

    'docs' => [
        'title' => 'Documentatie',
        'body' => 'Registreer endpoints, onderteken elke levering volgens het Standard Webhooks-schema en verstuur elke levering opnieuw vanuit dit dashboard. De volledige configuratiereferentie en de event-catalogus vind je in de README van het pakket.',
    ],

    'toast' => [
        'redelivery_queued' => 'Herlevering in de wachtrij geplaatst.',
        'endpoint_disabled' => 'Dit endpoint is uitgeschakeld. Schakel het weer in voordat je een levering opnieuw verstuurt.',
        'replay_throttled' => 'Je hebt zojuist veel opnieuw verstuurd. Wacht een minuut en probeer het nog eens.',
    ],

    // Strings a reader never sees but a screen reader always announces. An
    // untranslated accessible name is an untranslated interface, so they live here
    // with the visible copy rather than inline in the views.
    'a11y' => [
        'skip_to_content' => 'Direct naar de dashboardinhoud',
        'time_window' => 'Tijdvenster',
        'sections' => 'Dashboardsecties',
        'retry_rate' => 'Herhaalpercentage',
        'deliveries_per_hour' => 'Leveringen per uur',
        'hour_summary' => [
            // Four choice fragments rather than one sentence with four numbers in it: agreement is
            // decided by the number, `trans_choice` takes one count per string, and there are four.
            // lang/en/dashboard.php states the case in full, including why English, German and
            // Dutch carry identical forms on both sides.
            'total' => '{0} :count totaal|{1} :count totaal|[2,*] :count totaal',
            'delivered' => '{0} :count afgeleverd|{1} :count afgeleverd|[2,*] :count afgeleverd',
            'pending' => '{0} :count in afwachting|{1} :count in afwachting|[2,*] :count in afwachting',
            'failed' => '{0} :count mislukt|{1} :count mislukt|[2,*] :count mislukt',
        ],
        'latency_trend' => 'P95-latentietrend per uur',
        'latency_bar' => ':hour: :value ms',
        'recent_deliveries_table' => 'Recente webhook-leveringen',
        'deliveries_table' => 'Webhook-leveringen',
        'replay_delivery' => ':label — :event · :endpoint · :at',
        'view_delivery' => 'Details van levering :event naar :endpoint van :at bekijken',
        'delivery_details' => 'Leveringsdetails',
        'close_details' => 'Details sluiten',
        'loading_kpis' => 'Kerncijfers worden geladen',
        'loading_chart' => 'Activiteitsdiagram wordt geladen',
        'loading_panel' => 'Paneel wordt geladen',
        'loading_deliveries' => 'Leveringen worden geladen',
    ],
];
