<?php

declare(strict_types=1);

return [
    // The browser window title for every self-service page (the shared layout).
    'title' => 'Endpoints de webhook',

    'page' => [
        'heading' => 'Endpoints de webhook',
        'intro' => 'Enregistre les endpoints sur lesquels ton application doit recevoir les webhooks, choisis les événements que chacun écoute et gère sa clé de signature.',
        'health_link' => 'État des endpoints',
    ],

    'list' => [
        'heading' => 'Tes endpoints',
        'description' => 'Chaque adresse à laquelle tes événements sont livrés.',
        'new_endpoint' => 'Nouvel endpoint',
        'cap_reached' => 'Limite d\'endpoints atteinte.',
        'ping' => 'Tester',
        'secret' => 'Clé',
        'edit' => 'Modifier',
        'transform' => 'Transformer',
        'delete' => 'Supprimer',
        'active' => 'Actif',
        'disabled' => 'Désactivé',
        'enable' => 'Activer',
        'disable' => 'Désactiver',
    ],

    'table' => [
        'endpoint' => 'Endpoint',
        'health' => 'État',
        'events' => 'Événements',
        'status' => 'Statut',
        'score' => 'Score',
        'success_rate' => 'Taux de réussite',
        'p95' => 'p95',
        'sample' => 'Échantillon',
        'as_of' => 'Au',
        'actions' => 'Actions',
    ],
    // The two sort fields of a copy of the endpoint health board published from 3.41.0 or earlier.
    // The shipped view sorts through the column heads above its cards.
    'sort' => [
        'field' => 'Trier par',
        'direction' => 'Ordre',
        'ascending' => 'Croissant',
        'descending' => 'Décroissant',
    ],

    // Badge labels for the stored health band. The key is the persisted health_status
    // value and is never translated; only the label a reader sees is.
    'health' => [
        'healthy' => 'Sain',
        'degraded' => 'Dégradé',
        'failing' => 'Défaillant',
        'unknown' => 'Inconnu',
    ],

    'form' => [
        'description' => 'L\'adresse à laquelle tes événements sont envoyés, et ceux qu\'elle reçoit.',
        'new_heading' => 'Nouvel endpoint',
        'edit_heading' => 'Modifier l\'endpoint',
        'name_label' => 'Nom',
        'name_hint' => 'Un libellé facultatif pour reconnaître cet endpoint.',
        'url_label' => 'URL de l\'endpoint',
        'url_placeholder' => 'https://example.com/webhooks',
        'event_types_label' => 'Types d\'événements',
        'no_event_types' => 'Aucun type d\'événement n\'est encore configuré pour cette application.',
        'active_label' => 'Actif',
        'active_hint' => 'Les livraisons ne sont envoyées que tant qu\'un endpoint est actif.',
        'register' => 'Enregistrer l\'endpoint',
        'save' => 'Enregistrer les modifications',
    ],

    'delete_dialog' => [
        'title' => 'Supprimer cet endpoint ?',
        'description' => 'Cela supprime définitivement l\'endpoint et arrête toutes les livraisons vers celui-ci. Cette action est irréversible.',
        'confirm' => 'Supprimer l\'endpoint',
    ],

    'secret' => [
        'region_label' => 'Clé de signature',
        'shown_announcement' => 'Clé de signature affichée. Elle se masque automatiquement.',
        'heading' => 'Clé de signature',
        'hide' => 'Masquer',
        'hidden_announcement' => 'Clé de signature masquée.',
        'notice' => 'Enregistre cette clé maintenant — elle n\'est affichée que brièvement et ne pourra pas être récupérée plus tard. Vérifie la signature de chaque livraison avec elle.',
        // The whole sentence is one translatable unit so a locale can put the number
        // where its grammar wants it; the countdown re-renders it from this same string
        // on every tick.
        'countdown' => 'Cette clé se masque automatiquement dans :seconds s.',
        'countdown_until' => 'Cette clé se masque automatiquement à :time.',
        'countdown_warning' => 'La clé de signature se masque dans 10 secondes.',
        'copy' => 'Copier',
        'copied' => 'Copié !',
        'previous' => 'Clé précédente (encore acceptée pendant le renouvellement)',
        'rotate' => 'Renouveler la clé',
    ],

    'health_page' => [
        'heading' => 'État des endpoints',
        'intro' => 'L\'état de chacun de tes endpoints, évalué à partir de son historique de livraisons récent. Recalcule pour actualiser un score et voir son dernier taux de réussite, sa latence et sa taille d\'échantillon.',
        'recompute' => 'Recalculer',
        'recompute_all' => 'Tout recalculer',
        'never' => 'Jamais',
        'recompute_throttled' => 'Vous avez beaucoup recalculé à l\'instant. Patientez une minute — d\'ici là, l\'actualisation planifiée garde les scores à jour.',
        'endpoints_truncated' => 'Seuls les premiers endpoints sont affichés ici. Le recalcul couvre exactement les lignes de ce tableau.',
    ],

    'transform' => [
        'heading' => 'Transformation du payload',
        'versioning_disabled' => 'Le versionnage du payload est actuellement désactivé. Tu peux tout de même modifier et enregistrer cette transformation ; elle ne remodèlera pas les livraisons tant que le versionnage n\'est pas activé.',
        'rules' => 'Règles',
        'version_label' => 'Version du payload',
        'version_hint' => 'Inscrite dans le corps sous payload_version pour qu\'un destinataire reconnaisse la forme des données envoyées.',
        'version_none' => 'Aucune',
        'field_name_placeholder' => 'nom du champ',
        'include_label' => 'Inclure des champs',
        'include_hint' => "Seuls ces champs subsistent. Laissez vide pour tous les conserver. Noms de premier niveau uniquement : un chemin pointé n'est pas un champ imbriqué ici.",
        'add_include' => 'Ajouter un champ à inclure',
        'exclude_label' => 'Exclure des champs',
        'exclude_hint' => "Ces champs sont retirés du corps. Noms de premier niveau uniquement : un chemin pointé n'est pas un champ imbriqué ici.",
        'add_exclude' => 'Ajouter un champ à exclure',
        'rename_label' => 'Renommer des champs',
        'rename_hint' => 'Déplacer un champ vers un nouveau nom.',
        'rename_from_placeholder' => 'de',
        'rename_to_placeholder' => 'vers',
        'add_rename' => 'Ajouter un renommage',
        'rewrap_label' => 'Clé d\'encapsulation',
        'rewrap_hint' => 'Imbriquer tout le corps sous une seule clé. Laisse vide pour l\'envoyer sans encapsulation.',
        'rewrap_placeholder' => 'data',
        'save' => 'Enregistrer la transformation',
        'preview_heading' => 'Aperçu en direct',
        'sample_label' => 'Exemple de payload',
        'sample_hint' => 'Modifie ceci pour prévisualiser avec tes propres données.',
        'invalid_json' => 'Ce n\'est pas un objet JSON lisible, il n\'y a donc rien à prévisualiser. Vérifie s\'il y a une virgule en trop ou un guillemet manquant.',
        'input' => 'Entrée',
        'output' => 'Sortie',
        'remove_dialog' => [
            'title' => 'Retirer cette règle ?',
            'description' => 'La règle est retirée du formulaire. La transformation enregistrée ne change qu\'au prochain enregistrement.',
            'confirm' => 'Retirer',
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
        'heading' => 'Livraisons récentes',
        'filter_label' => 'Filtrer par endpoint',
        'all_endpoints' => 'Tous les endpoints',
        'endpoints_truncated' => 'Ce filtre ne propose que les premiers endpoints. Si celui que vous cherchez manque, ouvrez-le depuis votre liste d\'endpoints.',
        'event' => 'Événement',
        'outcome' => 'Résultat',
        'response_code' => 'Réponse',
        'attempts' => 'Tentatives',
        // The unit sits in the translation because the ORDER can differ, not because 'ms'
        // does: a locale that writes the unit first has somewhere to say so.
        'duration' => ':ms ms',
        'when' => 'Quand',
        // The paginator's own landmark. Distinct from the table's region name and from
        // the heading above it, or a screen-reader user is offered three landmarks with
        // one name and has to guess which is the pager.
        'pagination_label' => 'Livraisons récentes, pages',
        'window_label' => 'Période',
        'window_days' => ':days derniers jours',
        'status_label' => 'Filtrer par résultat',
        'all_statuses' => 'Tous les résultats',
        'from' => 'Du',
        'until' => "Jusqu'au",
        'error' => 'Erreur',
        'replay' => 'Renvoyer',
        'replay_sr' => ':label — :event · :at',
        'replay_dialog' => [
            'title' => 'Renvoyer cette livraison ?',
            'description' => 'L\'événement est renvoyé à ton endpoint sous son identifiant d\'origine. Un destinataire qui déduplique le traitera comme un événement déjà reçu.',
            'confirm' => 'Renvoyer',
        ],
        'endpoint_disabled' => 'Cet endpoint est désactivé, rien ne peut lui être envoyé.',
        'replay_throttled' => 'Tu viens de renvoyer beaucoup d\'éléments. Attends une minute et réessaie.',
        'status' => [
            'pending' => 'En file d\'attente',
            'succeeded' => 'Livrée',
            'failed' => 'Échec, nouvelle tentative',
            'exhausted' => 'Abandonnée',
            'refused' => 'Non envoyée',
        ],
    ],

    'empty' => [
        'no_endpoints' => [
            'title' => 'Aucun endpoint pour le moment',
            'description' => 'Enregistre ton premier endpoint de webhook pour commencer à recevoir des événements.',
        ],
        'no_endpoints_health' => [
            'title' => 'Aucun endpoint pour le moment',
            'description' => 'Enregistre un endpoint de webhook pour commencer à suivre son état ici.',
        ],
        'no_deliveries' => [
            'title' => 'Aucune livraison pour l\'instant',
            // Names the retention window, because after it there provably are no
            // rows by design and "nothing yet" would mislead about exactly the
            // question this panel exists to answer.
            'description' => 'Rien n\'a encore été envoyé à tes endpoints. Les livraisons plus anciennes que la période de rétention sont supprimées : une plus ancienne a donc pu passer ici et disparaître.',
            // The same state with a filter on: the unfiltered sentence is a claim
            // about every endpoint the reader owns, and it is false while one is
            // selected — the others may be busy.
            'filtered' => 'Rien n\'a encore été envoyé à cet endpoint. Les livraisons plus anciennes que la période de rétention sont supprimées : une plus ancienne a donc pu passer ici et disparaître.',
            // A third state, and each of the three has to be TRUE. The two above are
            // claims about what was sent; this one is a claim about the filters, which is
            // the only honest thing to say when a reader narrowed by outcome or by date.
            'no_match' => 'Aucune livraison ne correspond aux filtres définis. Retirez-en un pour en voir davantage.',
        ],
    ],

    'actions' => [
        'cancel' => 'Annuler',
        'remove' => 'Retirer',
        'back_to_endpoints' => 'Retour aux endpoints',
    ],

    // The cap is announced both as a warning toast and as an error on the URL field, so
    // the tenant reads the same sentence wherever it is refused.
    'limit_reached' => 'Tu as atteint ta limite d\'endpoints.',

    // Contention, pas la limite : un enregistrement simultané du même tenant a gardé le verrou.
    'limit_busy' => 'Un autre de tes enregistrements est encore en cours. Réessaie.',

    // La cadence, pas le quota : ici c'est la vitesse qui compte, et elle se libère seule.
    'registration_throttled' => 'Tu enregistres des endpoints trop vite. Attends un instant et réessaie.',

    'toast' => [
        'endpoint_registered' => 'Endpoint enregistré.',
        'endpoint_updated' => 'Endpoint mis à jour.',
        'endpoint_deleted' => 'Endpoint supprimé.',
        'secret_rotated' => 'Clé de signature renouvelée.',
        'health_recomputed' => 'État de l\'endpoint recalculé.',
        'health_recomputed_all' => 'État recalculé pour tous les endpoints.',
        'transform_saved' => 'Transformation du payload enregistrée.',
        'ping_sent' => 'Événement de test envoyé.',
        'ping_disabled' => 'Cet endpoint est désactivé, un événement de test n\'arriverait donc pas.',
        'ping_throttled' => 'Cet endpoint a épuisé ses événements de test pour le moment. Réessaie dans :seconds seconde(s).',
    ],

    'conflict' => [
        'endpoint' => 'Quelqu\'un d\'autre a modifié cet endpoint pendant que tu l\'avais ouvert : :fields. Rien n\'a été enregistré. Ferme le formulaire et ouvre à nouveau l\'endpoint pour voir les valeurs actuelles.',
        'transform' => 'Quelqu\'un d\'autre a modifié les réglages du payload de cet endpoint après que tu as ouvert cette page : :fields. Rien n\'a été enregistré. Recharge la page pour voir les réglages actuels.',
        'fields' => [
            'name' => 'nom',
            'url' => 'URL',
            'event_types' => 'types d\'événements',
            'active' => 'activé ou désactivé',
            'version' => 'version du payload',
            'transform' => 'règles de transformation',
        ],
    ],

    // The form's own validation copy, passed to the validator as custom messages and
    // attribute names, so a refused save speaks the reader's language rather than the
    // framework's default English lines.
    'validation' => [
        'nested_field' => 'Noms de champ de premier niveau uniquement : « :field » ressemble à un chemin imbriqué et ne correspondrait à rien.',
        'name' => [
            'max' => 'Le nom ne peut pas dépasser :max caractères.',
        ],
        'url' => [
            'required' => 'Une URL d\'endpoint est requise.',
            'url' => 'Saisis une URL d\'endpoint valide.',
            'max' => 'L\'URL d\'endpoint ne peut pas dépasser :max caractères.',
            // The SSRF guard's own message names the resolved host and address, which is
            // a probe oracle in a tenant-facing form. The reason the URL was refused is
            // always the same one a tenant can act on: it must be public and https.
            'blocked' => 'Cette URL ne peut pas être utilisée comme endpoint. Utilise une URL https accessible publiquement.',
        ],
        'event_types' => [
            'string' => 'Un type d\'événement doit être un nom, pas un nombre ni une liste.',
            'required' => 'Sélectionne au moins un type d\'événement.',
            'min' => 'Sélectionne au moins un type d\'événement.',
            // A registration for a type the catalog does not declare. Only reachable
            // while the catalog is populated: an empty one places no constraint at all.
            'in' => 'Ce type d\'événement n\'est pas publié par cette application.',
            // Only reachable for a type whose catalog entry names an ability.
            'ability' => 'Tu n\'as pas l\'autorisation d\'abonner un endpoint à :types.',
            // More types than one save may carry: the catalog's size, or without a catalog a
            // fixed count. An endpoint that already holds more keeps them through an edit.
            'max' => 'Un endpoint peut être abonné à :max types d\'événement au maximum.',
            // Only reachable without a catalog. The bound is the width of the MySQL index over
            // the column, which refuses a longer value.
            'length' => 'Un type d\'événement peut compter :max caractères au maximum.',
            'bytes' => 'Ensemble, les types d\'événement sélectionnés peuvent compter :max octets au maximum.',
        ],
        // The options a host declares on an endpoint under webhooks.platform.endpoint_options. :option is the
        // label the form shows for the option, :options the names a request gave that no declaration carries.
        'options' => [
            'unknown' => 'Il n\'existe aucune option d\'endpoint nommée :options.',
            'boolean' => ':option ne peut être qu\'activée ou désactivée.',
            'ability' => 'Tu n\'as pas l\'autorisation de modifier :option.',
        ],
    ],

    // Strings a reader never sees but a screen reader always announces. An untranslated
    // accessible name is an untranslated interface, so they live here with the visible
    // copy rather than inline in the views.
    'a11y' => [
        'skip_to_content' => 'Aller directement au contenu de la page',
        'loading_endpoints' => 'Chargement des endpoints',
        'endpoints_table' => 'Tes endpoints de webhook',
        'health_table' => 'État des endpoints',
        'toggle_active' => ':state — activer ou désactiver l\'état actif pour :url',
        'reveal_secret' => 'Afficher la clé de signature pour :url',
        'ping_endpoint' => ':label — envoyer un événement de test à :url',
        'edit_endpoint' => 'Modifier l\'endpoint :url',
        'edit_transform' => ':label — modifier la transformation du payload pour :url',
        'delete_endpoint' => 'Supprimer l\'endpoint :url',
        'recompute_health' => 'Recalculer l\'état pour :url',
        'include_field' => 'Champ à inclure :number',
        'remove_include_field' => 'Retirer le champ à inclure :number',
        'exclude_field' => 'Champ à exclure :number',
        'remove_exclude_field' => 'Retirer le champ à exclure :number',
        'rename_source_field' => 'Champ source du renommage :number',
        'rename_target_field' => 'Champ cible du renommage :number',
        'remove_rename_pair' => 'Retirer la paire de renommage :number',
        'output_preview' => 'Aperçu de la sortie transformée',
        // A short, stable announcement beside the output pane. The pane itself is not a
        // live region: it is recomputed on every debounced keystroke, and announcing the
        // whole JSON body every 400 ms would make the editor unusable with a screen reader.
        'output_updated' => 'Aperçu mis à jour.',
        'deliveries_table' => 'Livraisons récentes',
    ],
];
