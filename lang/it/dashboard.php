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
        'overview' => 'Panoramica',
        'webhooks' => 'Webhooks',
        'queue' => 'Coda',
        'documentation' => 'Documentazione',
    ],

    'kpis' => [
        'title' => 'In sintesi',
        'total' => 'Totale webhook inviati',
        'successful' => 'Riusciti',
        'failed' => 'Falliti',
        'pending' => 'In attesa',
        'retry_rate' => 'Tasso di nuovi tentativi',
    ],

    // Date patterns are translated, not just their month names: the ORDER differs by
    // locale (English leads with the month, Italian with the day).
    'formats' => [
        'hour_bucket' => 'j M H:i',
        'absolute' => 'LLL z',

        // 'precise' is a second pattern because 'absolute' cannot separate two rows and the
        // accessible names need it to. lang/en/dashboard.php states the case in full, including
        // what it still does not cover.
        'precise' => 'LL LTS z',
    ],

    'api' => [
        'unsupported_window' => 'L\'intervallo di metriche richiesto non è supportato. Intervalli supportati: :windows.',
        'invalid_window' => 'L\'intervallo selezionato non è valido. Intervalli supportati: :windows.',
    ],

    'activity' => [
        'title' => 'Attività oraria',
        'delivered' => 'Consegnate',
        'pending' => 'In attesa',
        'failed' => 'Fallite',
        'bar_title' => ':hour — :total in totale',
    ],

    'latency' => [
        'title' => 'Latenza (ms)',
        'p95_trend' => 'Andamento P95',
        'trend_per_tenant' => 'L\'andamento P95 orario si vede per un solo tenant alla volta. Su più tenant un\'ora non ha un unico P95.',
    ],

    'top_events' => [
        'title' => 'Eventi più frequenti',
    ],

    'recent' => [
        'title' => 'Coda recente',
    ],

    'setup' => [
        'title' => 'Endpoint',
        'total' => 'Totale',
        'active' => 'Attivi',
        'disabled' => 'Disattivati',
    ],

    'table' => [
        'event' => 'Evento',
        'status' => 'Stato',
        'attempt' => 'Tentativo',
        'code' => 'Codice',
        'duration' => 'Durata',
        'when' => 'Quando',
        'actions' => 'Azioni',
        'replay' => 'Reinvia',
    ],

    'filters' => [
        'status' => 'Stato',
        'all_statuses' => 'Tutti gli stati',
        'event_type' => 'Tipo di evento',
        'event_type_placeholder' => 'Filtra per tipo di evento',
    ],
    // The two sort fields of a copy of the deliveries table published from 3.41.0 or earlier.
    // The shipped view sorts through the column heads above its cards.
    'sort' => [
        'field' => 'Ordina per',
        'direction' => 'Ordine',
        'ascending' => 'Crescente',
        'descending' => 'Decrescente',
    ],

    // Badge labels for the stored DeliveryStatus values. The key is the persisted
    // value and is never translated; only the label a reader sees is. Lowercase, as
    // in the original design.
    // Shown when the rollup the counts come from has fallen behind the rows it summarizes --
    // twice the configured refresh cadence or more, so a run merely in progress never triggers it.
    'rollup_stale' => 'I conteggi di consegna di questa pagina sono indietro di :minutes minuti. Vengono da un rollup che `webhooks:refresh-metrics` aggiorna; le latenze accanto sono in tempo reale, quindi i due valori divergono finché quel comando non gira di nuovo.',

    // These agree with a noun that is not in the string, and four of the five used to get it wrong.
    // They label one column of one table, and the thing they label is a delivery (la consegna),
    // feminine in this language. Four were masculine and the fifth feminine, so the column read as
    // machine translation on the most-read screen in the package.
    //
    // No guard can check this: agreement is a fact about a word that never appears beside them. The
    // noun is written here so the next translator has it.
    'status' => [
        'pending' => 'in attesa',
        'succeeded' => 'riuscita',
        'failed' => 'fallita',
        'exhausted' => 'esaurita',
        'refused' => 'rifiutata',
    ],

    // The same statuses as filter options, where the surrounding form wants them
    // capitalized.
    'status_options' => [
        'pending' => 'In attesa',
        'succeeded' => 'Riuscita',
        'failed' => 'Fallita',
        'exhausted' => 'Esaurita',
        'refused' => 'Rifiutata',
    ],

    'drawer' => [
        'close' => 'Chiudi',
        'attempt' => 'Tentativo :number',
        'http' => 'HTTP :code',
        'queued' => 'In coda',
        'delivered' => 'Consegnata',
        'payload' => 'Payload',
        'replay' => 'Reinvia consegna',
        // Shown instead of the values when the payload ability denies the read. It has
        // to say why: a panel that just stops after its heading reads as a defect.
        'payload_redacted' => 'I valori sono nascosti. Viene mostrata la struttura, così puoi verificare la forma del corpo senza leggere i dati che contiene.',
        'payload_offloaded' => 'Questo corpo era troppo grande per il log ed è stato spostato sul disco :disk. Quello che vedi qui è il frammento conservato dal log, non il corpo consegnato.',
        'payload_hidden' => 'Il corpo è nascosto. Non hai il permesso di visualizzare i payload delle consegne.',
    ],

    'empty' => [
        'no_activity' => [
            'title' => 'Ancora nessuna attività',
            'description' => 'Le consegne in questo intervallo compariranno qui, suddivise per ora.',
        ],
        'no_events' => [
            'title' => 'Ancora nessun evento',
            'description' => 'Qui i tuoi tipi di evento più frequenti vengono ordinati per numero.',
        ],
        'no_deliveries' => [
            'title' => 'Ancora nessuna consegna',
            'description' => 'Le consegne compariranno qui man mano che i tuoi eventi vengono inviati.',
        ],
        'no_deliveries_found' => [
            'title' => 'Nessuna consegna trovata',
            'description' => 'Nessuna consegna corrisponde ai filtri attuali. Rimuovi un filtro per vederne altre.',
        ],
        'no_endpoints' => [
            'title' => 'Nessun endpoint registrato',
            'description' => 'Registra un endpoint webhook per iniziare a ricevere consegne.',
        ],
    ],

    'docs' => [
        'title' => 'Documentazione',
        'body' => 'Registra gli endpoint, firma ogni consegna con lo schema Standard Webhooks e reinvia qualsiasi consegna da questa dashboard. Nel README del pacchetto trovi il riferimento completo alla configurazione e il catalogo degli eventi.',
    ],

    'toast' => [
        'redelivery_queued' => 'Reinvio in coda.',
        'endpoint_disabled' => 'Questo endpoint è disattivato. Riattivalo prima di reinviargli una consegna.',
        'replay_throttled' => 'Hai reinviato molto poco fa. Aspetta un minuto e riprova.',
    ],

    // Strings a reader never sees but a screen reader always announces. An
    // untranslated accessible name is an untranslated interface, so they live here
    // with the visible copy rather than inline in the views.
    'a11y' => [
        'skip_to_content' => 'Vai al contenuto della dashboard',
        'time_window' => 'Intervallo di tempo',
        'sections' => 'Sezioni della dashboard',
        'retry_rate' => 'Tasso di nuovi tentativi',
        'deliveries_per_hour' => 'Consegne all\'ora',
        'hour_summary' => [
            // Four choice fragments rather than one sentence with four numbers in it: agreement is
            // decided by the number, `trans_choice` takes one count per string, and there are four.
            // lang/en/dashboard.php states the case in full, including why English, German and
            // Dutch carry identical forms on both sides.
            'total' => '{0} :count in totale|{1} :count in totale|[2,*] :count in totale',
            'delivered' => '{0} :count consegnate|{1} :count consegnata|[2,*] :count consegnate',
            'pending' => '{0} :count in attesa|{1} :count in attesa|[2,*] :count in attesa',
            'failed' => '{0} :count fallite|{1} :count fallita|[2,*] :count fallite',
        ],
        'latency_trend' => 'Andamento della latenza P95 per ora',
        'latency_bar' => ':hour: :value ms',
        'recent_deliveries_table' => 'Consegne webhook recenti',
        'deliveries_table' => 'Consegne webhook',
        'replay_delivery' => ':label — :event · :endpoint · :at',
        'view_delivery' => 'Visualizza i dettagli della consegna :event a :endpoint del :at',
        'delivery_details' => 'Dettagli della consegna',
        'close_details' => 'Chiudi i dettagli',
        'loading_kpis' => 'Caricamento delle metriche principali',
        'loading_chart' => 'Caricamento del grafico di attività',
        'loading_panel' => 'Caricamento del pannello',
        'loading_deliveries' => 'Caricamento delle consegne',
    ],
];
