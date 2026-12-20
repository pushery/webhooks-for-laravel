<?php

declare(strict_types=1);

return [
    // The browser window title for every self-service page (the shared layout).
    'title' => 'Endpoint webhook',

    'page' => [
        'heading' => 'Endpoint webhook',
        'intro' => 'Registra gli endpoint su cui la tua applicazione deve ricevere i webhook, scegli gli eventi su cui ciascuno è in ascolto e gestisci la relativa chiave di firma.',
        'health_link' => 'Salute degli endpoint',
    ],

    'list' => [
        'heading' => 'I tuoi endpoint',
        'description' => 'Ogni indirizzo a cui vengono consegnati i tuoi eventi.',
        'new_endpoint' => 'Nuovo endpoint',
        'cap_reached' => 'Limite di endpoint raggiunto.',
        'ping' => 'Prova',
        'secret' => 'Chiave',
        'edit' => 'Modifica',
        'transform' => 'Trasforma',
        'delete' => 'Elimina',
        'active' => 'Attivo',
        'disabled' => 'Disattivato',
        'enable' => 'Attiva',
        'disable' => 'Disattiva',
    ],

    'table' => [
        'endpoint' => 'Endpoint',
        'health' => 'Salute',
        'events' => 'Eventi',
        'status' => 'Stato',
        'score' => 'Punteggio',
        'success_rate' => 'Tasso di successo',
        'p95' => 'p95',
        'sample' => 'Campione',
        'as_of' => 'Aggiornato al',
        'actions' => 'Azioni',
    ],
    // The two sort fields of a copy of the endpoint health board published from 3.41.0 or earlier.
    // The shipped view sorts through the column heads above its cards.
    'sort' => [
        'field' => 'Ordina per',
        'direction' => 'Ordine',
        'ascending' => 'Crescente',
        'descending' => 'Decrescente',
    ],

    // Badge labels for the stored health band. The key is the persisted health_status
    // value and is never translated; only the label a reader sees is.
    'health' => [
        'healthy' => 'Sano',
        'degraded' => 'Degradato',
        'failing' => 'In errore',
        'unknown' => 'Sconosciuto',
    ],

    'form' => [
        'description' => 'L\'indirizzo a cui vanno i tuoi eventi e gli eventi che riceve.',
        'new_heading' => 'Nuovo endpoint',
        'edit_heading' => 'Modifica endpoint',
        'name_label' => 'Nome',
        'name_hint' => 'Un\'etichetta facoltativa per riconoscere questo endpoint.',
        'url_label' => 'URL dell\'endpoint',
        'url_placeholder' => 'https://example.com/webhooks',
        'event_types_label' => 'Tipi di evento',
        'no_event_types' => 'Per questa applicazione non è ancora configurato alcun tipo di evento.',
        'active_label' => 'Attivo',
        'active_hint' => 'Le consegne vengono inviate solo mentre un endpoint è attivo.',
        'register' => 'Registra endpoint',
        'save' => 'Salva modifiche',
    ],

    'delete_dialog' => [
        'title' => 'Eliminare questo endpoint?',
        'description' => 'Questa azione rimuove definitivamente l\'endpoint e interrompe ogni consegna verso di esso. Non può essere annullata.',
        'confirm' => 'Elimina endpoint',
    ],

    'secret' => [
        'region_label' => 'Chiave di firma',
        'shown_announcement' => 'Chiave di firma mostrata. Si nasconde automaticamente.',
        'heading' => 'Chiave di firma',
        'hide' => 'Nascondi',
        'hidden_announcement' => 'Chiave di firma nascosta.',
        'notice' => 'Salva subito questa chiave — viene mostrata solo per poco tempo e non potrà essere recuperata in seguito. Usala per verificare la firma di ogni consegna.',
        // The whole sentence is one translatable unit so a locale can put the number
        // where its grammar wants it; the countdown re-renders it from this same string
        // on every tick.
        'countdown' => 'Questa chiave verrà nascosta automaticamente tra :seconds s.',
        'countdown_until' => 'Questa chiave verrà nascosta automaticamente alle :time.',
        'countdown_warning' => 'La chiave di firma verrà nascosta tra 10 secondi.',
        'copy' => 'Copia',
        'copied' => 'Copiato!',
        'previous' => 'Chiave precedente (ancora valida durante la rotazione)',
        'rotate' => 'Ruota chiave',
    ],

    'health_page' => [
        'heading' => 'Salute degli endpoint',
        'intro' => 'Come stanno i tuoi endpoint, valutati in base alla loro cronologia di consegne recente. Ricalcola per aggiornare un punteggio e vedere l\'ultimo tasso di successo, la latenza e la dimensione del campione.',
        'recompute' => 'Ricalcola',
        'recompute_all' => 'Ricalcola tutto',
        'never' => 'Mai',
        'recompute_throttled' => 'Hai ricalcolato molto poco fa. Aspetta un minuto — nel frattempo l\'aggiornamento pianificato tiene aggiornati i punteggi.',
        'endpoints_truncated' => 'Qui vengono mostrati solo i primi endpoint. Il ricalcolo copre esattamente le righe di questa tabella.',
    ],

    'transform' => [
        'heading' => 'Trasformazione del payload',
        'versioning_disabled' => 'Il versionamento del payload è attualmente disattivato. Puoi comunque modificare e salvare questa trasformazione; non modificherà le consegne finché il versionamento non viene attivato.',
        'rules' => 'Regole',
        'version_label' => 'Versione del payload',
        'version_hint' => 'Aggiunta al corpo come payload_version, così un destinatario può riconoscere la forma con cui è stato inviato.',
        'version_none' => 'Nessuna',
        'field_name_placeholder' => 'nome del campo',
        'include_label' => 'Includi campi',
        'include_hint' => 'Solo questi campi sopravvivono. Lascia vuoto per tenerli tutti. Solo nomi di primo livello: un percorso puntato qui non è un campo annidato.',
        'add_include' => 'Aggiungi campo da includere',
        'exclude_label' => 'Escludi campi',
        'exclude_hint' => 'Questi campi vengono rimossi dal corpo. Solo nomi di primo livello: un percorso puntato qui non è un campo annidato.',
        'add_exclude' => 'Aggiungi campo da escludere',
        'rename_label' => 'Rinomina campi',
        'rename_hint' => 'Sposta un campo su un nuovo nome.',
        'rename_from_placeholder' => 'da',
        'rename_to_placeholder' => 'a',
        'add_rename' => 'Aggiungi rinomina',
        'rewrap_label' => 'Chiave di incapsulamento',
        'rewrap_hint' => 'Annida l\'intero corpo sotto un\'unica chiave. Lascia vuoto per inviarlo senza incapsulamento.',
        'rewrap_placeholder' => 'data',
        'save' => 'Salva trasformazione',
        'preview_heading' => 'Anteprima in tempo reale',
        'sample_label' => 'Payload di esempio',
        'sample_hint' => 'Modifica questo per vedere l\'anteprima con i tuoi dati.',
        'invalid_json' => 'Questo non è un oggetto JSON leggibile, quindi non c\'è nulla da mostrare in anteprima. Controlla se c\'è una virgola di troppo o mancano delle virgolette.',
        'input' => 'Ingresso',
        'output' => 'Uscita',
        'remove_dialog' => [
            'title' => 'Rimuovere questa regola?',
            'description' => 'La regola viene rimossa dal modulo. La trasformazione salvata cambia solo al prossimo salvataggio.',
            'confirm' => 'Rimuovi',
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
        'heading' => 'Consegne recenti',
        'filter_label' => 'Filtra per endpoint',
        'all_endpoints' => 'Tutti gli endpoint',
        'endpoints_truncated' => 'Questo filtro offre solo i primi endpoint. Se manca quello che cerchi, aprilo dal tuo elenco di endpoint.',
        'event' => 'Evento',
        'outcome' => 'Esito',
        'response_code' => 'Risposta',
        'attempts' => 'Tentativi',
        // The unit sits in the translation because the ORDER can differ, not because 'ms'
        // does: a locale that writes the unit first has somewhere to say so.
        'duration' => ':ms ms',
        'when' => 'Quando',
        // The paginator's own landmark. Distinct from the table's region name and from
        // the heading above it, or a screen-reader user is offered three landmarks with
        // one name and has to guess which is the pager.
        'pagination_label' => 'Consegne recenti, pagine',
        'window_label' => 'Periodo',
        'window_days' => 'Ultimi :days giorni',
        'status_label' => 'Filtra per esito',
        'all_statuses' => 'Tutti gli esiti',
        'from' => 'Dal',
        'until' => 'Al',
        'error' => 'Errore',
        'replay' => 'Invia di nuovo',
        'replay_sr' => ':label — :event · :at',
        'replay_dialog' => [
            'title' => 'Inviare di nuovo questa consegna?',
            'description' => 'L\'evento viene inviato di nuovo al tuo endpoint con il suo identificatore originale. Un destinatario che effettua la deduplica lo tratterà come uno già visto.',
            'confirm' => 'Invia di nuovo',
        ],
        'endpoint_disabled' => 'Questo endpoint è disattivato, quindi non gli si può inviare nulla.',
        'replay_throttled' => 'Hai reinviato molto poco fa. Aspetta un minuto e riprova.',
        'status' => [
            'pending' => 'In coda',
            'succeeded' => 'Consegnata',
            'failed' => 'Fallita, nuovo tentativo',
            'exhausted' => 'Abbandonata',
            'refused' => 'Non inviata',
        ],
    ],

    'empty' => [
        'no_endpoints' => [
            'title' => 'Ancora nessun endpoint',
            'description' => 'Registra il tuo primo endpoint webhook per iniziare a ricevere eventi.',
        ],
        'no_endpoints_health' => [
            'title' => 'Ancora nessun endpoint',
            'description' => 'Registra un endpoint webhook per iniziare a monitorarne qui la salute.',
        ],
        'no_deliveries' => [
            'title' => 'Ancora nessuna consegna',
            // Names the retention window, because after it there provably are no
            // rows by design and "nothing yet" would mislead about exactly the
            // question this panel exists to answer.
            'description' => 'Ai tuoi endpoint non è ancora stato inviato nulla. Le consegne più vecchie del periodo di conservazione vengono rimosse, quindi una precedente può essere passata di qui ed essere già sparita.',
            // The same state with a filter on: the unfiltered sentence is a claim
            // about every endpoint the reader owns, and it is false while one is
            // selected — the others may be busy.
            'filtered' => 'A questo endpoint non è ancora stato inviato nulla. Le consegne più vecchie del periodo di conservazione vengono rimosse, quindi una precedente può essere passata di qui ed essere già sparita.',
            // A third state, and each of the three has to be TRUE. The two above are
            // claims about what was sent; this one is a claim about the filters, which is
            // the only honest thing to say when a reader narrowed by outcome or by date.
            'no_match' => 'Nessuna consegna corrisponde ai filtri impostati. Rimuovine uno per vederne altre.',
        ],
    ],

    'actions' => [
        'cancel' => 'Annulla',
        'remove' => 'Rimuovi',
        'back_to_endpoints' => 'Torna agli endpoint',
    ],

    // The cap is announced both as a warning toast and as an error on the URL field, so
    // the tenant reads the same sentence wherever it is refused.
    'limit_reached' => 'Hai raggiunto il limite di endpoint.',

    // Contesa, non il limite: una registrazione simultanea dello stesso tenant ha tenuto il lock.
    'limit_busy' => 'Un\'altra tua registrazione è ancora in corso. Riprova.',

    // La cadenza, non il tetto: qui conta la velocità, e si sblocca da sola.
    'registration_throttled' => 'Stai registrando endpoint troppo in fretta. Aspetta un momento e riprova.',

    'toast' => [
        'endpoint_registered' => 'Endpoint registrato.',
        'endpoint_updated' => 'Endpoint aggiornato.',
        'endpoint_deleted' => 'Endpoint eliminato.',
        'secret_rotated' => 'Chiave di firma ruotata.',
        'health_recomputed' => 'Salute dell\'endpoint ricalcolata.',
        'health_recomputed_all' => 'Salute ricalcolata per tutti gli endpoint.',
        'transform_saved' => 'Trasformazione del payload salvata.',
        'ping_sent' => 'Evento di prova inviato.',
        'ping_disabled' => 'Questo endpoint è disattivato, quindi un evento di prova non arriverebbe.',
        'ping_throttled' => 'Questo endpoint ha esaurito i suoi eventi di prova per ora. Riprova tra :seconds secondo/i.',
    ],

    'conflict' => [
        'endpoint' => 'Qualcun altro ha modificato questo endpoint mentre lo avevi aperto: :fields. Non è stato salvato nulla. Chiudi il modulo e riapri l\'endpoint per vedere i valori attuali.',
        'transform' => 'Qualcun altro ha modificato le impostazioni del payload di questo endpoint dopo che hai aperto questa pagina: :fields. Non è stato salvato nulla. Ricarica la pagina per vedere le impostazioni attuali.',
        'fields' => [
            'name' => 'nome',
            'url' => 'URL',
            'event_types' => 'tipi di evento',
            'active' => 'attivo o disattivato',
            'version' => 'versione del payload',
            'transform' => 'regole di trasformazione',
        ],
    ],

    // The form's own validation copy, passed to the validator as custom messages and
    // attribute names, so a refused save speaks the reader's language rather than the
    // framework's default English lines.
    'validation' => [
        'nested_field' => 'Solo nomi di campo di primo livello: ":field" sembra un percorso annidato e non corrisponderebbe a nulla.',
        'name' => [
            'max' => 'Il nome non può superare i :max caratteri.',
        ],
        'url' => [
            'required' => 'È richiesto un URL dell\'endpoint.',
            'url' => 'Inserisci un URL dell\'endpoint valido.',
            'max' => 'L\'URL dell\'endpoint non può superare i :max caratteri.',
            // The SSRF guard's own message names the resolved host and address, which is
            // a probe oracle in a tenant-facing form. The reason the URL was refused is
            // always the same one a tenant can act on: it must be public and https.
            'blocked' => 'Questo URL non può essere usato come endpoint. Usa un URL https raggiungibile pubblicamente.',
        ],
        'event_types' => [
            'string' => 'Un tipo di evento deve essere un nome, non un numero né un elenco.',
            'required' => 'Seleziona almeno un tipo di evento.',
            'min' => 'Seleziona almeno un tipo di evento.',
            // A registration for a type the catalog does not declare. Only reachable
            // while the catalog is populated: an empty one places no constraint at all.
            'in' => 'Questo tipo di evento non è pubblicato da questa applicazione.',
            // Only reachable for a type whose catalog entry names an ability.
            'ability' => 'Non hai il permesso di iscrivere un endpoint a :types.',
            // More types than one save may carry: the catalog's size, or without a catalog a
            // fixed count. An endpoint that already holds more keeps them through an edit.
            'max' => 'Un endpoint può essere iscritto al massimo a :max tipi di evento.',
            // Only reachable without a catalog. The bound is the width of the MySQL index over
            // the column, which refuses a longer value.
            'length' => 'Un tipo di evento può avere al massimo :max caratteri.',
            'bytes' => 'Nel complesso, i tipi di evento selezionati possono avere al massimo :max byte.',
        ],
        // The options a host declares on an endpoint under webhooks.platform.endpoint_options. :option is the
        // label the form shows for the option, :options the names a request gave that no declaration carries.
        'options' => [
            'unknown' => 'Non esiste alcuna opzione dell\'endpoint chiamata :options.',
            'boolean' => ':option può essere solo attivata o disattivata.',
            'ability' => 'Non hai il permesso di modificare :option.',
        ],
    ],

    // Strings a reader never sees but a screen reader always announces. An untranslated
    // accessible name is an untranslated interface, so they live here with the visible
    // copy rather than inline in the views.
    'a11y' => [
        'skip_to_content' => 'Vai al contenuto della pagina',
        'loading_endpoints' => 'Caricamento degli endpoint',
        'endpoints_table' => 'I tuoi endpoint webhook',
        'health_table' => 'Salute degli endpoint',
        'toggle_active' => ':state — attiva o disattiva lo stato attivo di :url',
        'reveal_secret' => 'Mostra la chiave di firma per :url',
        'ping_endpoint' => ':label — invia un evento di prova a :url',
        'edit_endpoint' => 'Modifica endpoint :url',
        'edit_transform' => ':label — modifica la trasformazione del payload per :url',
        'delete_endpoint' => 'Elimina endpoint :url',
        'recompute_health' => 'Ricalcola la salute per :url',
        'include_field' => 'Campo da includere :number',
        'remove_include_field' => 'Rimuovi il campo da includere :number',
        'exclude_field' => 'Campo da escludere :number',
        'remove_exclude_field' => 'Rimuovi il campo da escludere :number',
        'rename_source_field' => 'Campo di origine :number della rinomina',
        'rename_target_field' => 'Campo di destinazione :number della rinomina',
        'remove_rename_pair' => 'Rimuovi la coppia di rinomina :number',
        'output_preview' => 'Anteprima dell\'output trasformato',
        // A short, stable announcement beside the output pane. The pane itself is not a
        // live region: it is recomputed on every debounced keystroke, and announcing the
        // whole JSON body every 400 ms would make the editor unusable with a screen reader.
        'output_updated' => 'Anteprima aggiornata.',
        'deliveries_table' => 'Consegne recenti',
    ],
];
