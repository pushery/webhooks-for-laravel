<?php

declare(strict_types=1);

return [
    // The browser window title for every self-service page (the shared layout).
    'title' => 'Endpoints de webhook',

    'page' => [
        'heading' => 'Endpoints de webhook',
        'intro' => 'Registra los endpoints en los que tu aplicación debe recibir webhooks, elige los eventos que escucha cada uno y gestiona su clave de firma.',
        'health_link' => 'Salud de los endpoints',
    ],

    'list' => [
        'heading' => 'Tus endpoints',
        'description' => 'Cada dirección a la que se entregan tus eventos.',
        'new_endpoint' => 'Nuevo endpoint',
        'cap_reached' => 'Límite de endpoints alcanzado.',
        'ping' => 'Probar',
        'secret' => 'Clave',
        'edit' => 'Editar',
        'transform' => 'Transformar',
        'delete' => 'Eliminar',
        'active' => 'Activo',
        'disabled' => 'Desactivado',
        'enable' => 'Activar',
        'disable' => 'Desactivar',
    ],

    'table' => [
        'endpoint' => 'Endpoint',
        'health' => 'Salud',
        'events' => 'Eventos',
        'status' => 'Estado',
        'score' => 'Puntuación',
        'success_rate' => 'Tasa de éxito',
        'p95' => 'p95',
        'sample' => 'Muestra',
        'as_of' => 'Actualizado',
        'actions' => 'Acciones',
    ],
    // The two sort fields of a copy of the endpoint health board published from 3.41.0 or earlier.
    // The shipped view sorts through the column heads above its cards.
    'sort' => [
        'field' => 'Ordenar por',
        'direction' => 'Orden',
        'ascending' => 'Ascendente',
        'descending' => 'Descendente',
    ],

    // Badge labels for the stored health band. The key is the persisted health_status
    // value and is never translated; only the label a reader sees is.
    'health' => [
        'healthy' => 'Saludable',
        'degraded' => 'Degradado',
        'failing' => 'Con fallos',
        'unknown' => 'Desconocido',
    ],

    'form' => [
        'description' => 'La dirección a la que van tus eventos y los eventos que recibe.',
        'new_heading' => 'Nuevo endpoint',
        'edit_heading' => 'Editar endpoint',
        'name_label' => 'Nombre',
        'name_hint' => 'Una etiqueta opcional para reconocer este endpoint.',
        'url_label' => 'URL del endpoint',
        'url_placeholder' => 'https://example.com/webhooks',
        'event_types_label' => 'Tipos de evento',
        'no_event_types' => 'Aún no hay tipos de evento configurados para esta aplicación.',
        'active_label' => 'Activo',
        'active_hint' => 'Las entregas solo se envían mientras un endpoint está activo.',
        'register' => 'Registrar endpoint',
        'save' => 'Guardar cambios',
    ],

    'delete_dialog' => [
        'title' => '¿Eliminar este endpoint?',
        'description' => 'Esto elimina el endpoint de forma permanente y detiene todas las entregas hacia él. No se puede deshacer.',
        'confirm' => 'Eliminar endpoint',
    ],

    'secret' => [
        'region_label' => 'Clave de firma',
        'shown_announcement' => 'Clave de firma mostrada. Se oculta automáticamente.',
        'heading' => 'Clave de firma',
        'hide' => 'Ocultar',
        'hidden_announcement' => 'Clave de firma oculta.',
        'notice' => 'Guarda esta clave ahora — solo se muestra durante un breve momento y no se puede recuperar más tarde. Verifica con ella la firma de cada entrega.',
        // The whole sentence is one translatable unit so a locale can put the number
        // where its grammar wants it; the countdown re-renders it from this same string
        // on every tick.
        'countdown' => 'Esta clave se oculta automáticamente en :seconds s.',
        'countdown_until' => 'Esta clave se oculta automáticamente a las :time.',
        'countdown_warning' => 'La clave de firma se oculta en 10 segundos.',
        'copy' => 'Copiar',
        'copied' => '¡Copiada!',
        'previous' => 'Clave anterior (aún válida durante la rotación)',
        'rotate' => 'Rotar clave',
    ],

    'health_page' => [
        'heading' => 'Salud de los endpoints',
        'intro' => 'Cómo va cada uno de tus endpoints, evaluado a partir de su historial de entregas reciente. Vuelve a calcular para actualizar una puntuación y ver su última tasa de éxito, latencia y tamaño de muestra.',
        'recompute' => 'Recalcular',
        'recompute_all' => 'Recalcular todo',
        'never' => 'Nunca',
        'recompute_throttled' => 'Has recalculado mucho hace un momento. Espera un minuto — mientras tanto, la actualización programada mantiene las puntuaciones al día.',
        'endpoints_truncated' => 'Solo se muestran los primeros endpoints. El recálculo cubre exactamente las filas de este panel.',
    ],

    'transform' => [
        'heading' => 'Transformación de payload',
        'versioning_disabled' => 'El versionado de payload está desactivado en este momento. Aún puedes editar y guardar esta transformación; no modificará las entregas hasta que se active el versionado.',
        'rules' => 'Reglas',
        'version_label' => 'Versión de payload',
        'version_hint' => 'Se añade al cuerpo como payload_version para que un receptor reconozca la forma con la que se envió.',
        'version_none' => 'Ninguna',
        'field_name_placeholder' => 'nombre del campo',
        'include_label' => 'Incluir campos',
        'include_hint' => 'Solo estos campos sobreviven. Déjalo vacío para conservarlos todos. Solo nombres de primer nivel: una ruta con puntos no es un campo anidado aquí.',
        'add_include' => 'Añadir campo a incluir',
        'exclude_label' => 'Excluir campos',
        'exclude_hint' => 'Estos campos se eliminan del cuerpo. Solo nombres de primer nivel: una ruta con puntos no es un campo anidado aquí.',
        'add_exclude' => 'Añadir campo a excluir',
        'rename_label' => 'Renombrar campos',
        'rename_hint' => 'Mover un campo a un nombre nuevo.',
        'rename_from_placeholder' => 'de',
        'rename_to_placeholder' => 'a',
        'add_rename' => 'Añadir renombrado',
        'rewrap_label' => 'Clave envolvente',
        'rewrap_hint' => 'Anida todo el cuerpo bajo una sola clave. Déjalo vacío para enviarlo sin envolver.',
        'rewrap_placeholder' => 'data',
        'save' => 'Guardar transformación',
        'preview_heading' => 'Vista previa en vivo',
        'sample_label' => 'Payload de ejemplo',
        'sample_hint' => 'Edítalo para ver la vista previa con tus propios datos.',
        'invalid_json' => 'Esto no es un objeto JSON legible, así que no hay nada que previsualizar. Revisa si hay una coma de más o unas comillas que faltan.',
        'input' => 'Entrada',
        'output' => 'Salida',
        'remove_dialog' => [
            'title' => '¿Quitar esta regla?',
            'description' => 'La regla se quita del formulario. La transformación guardada solo cambia al volver a guardarla.',
            'confirm' => 'Quitar',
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
        'heading' => 'Entregas recientes',
        'filter_label' => 'Filtrar por endpoint',
        'all_endpoints' => 'Todos los endpoints',
        'endpoints_truncated' => 'Este filtro solo ofrece los primeros endpoints. Si falta el que buscas, ábrelo desde tu lista de endpoints.',
        'event' => 'Evento',
        'outcome' => 'Resultado',
        'response_code' => 'Respuesta',
        'attempts' => 'Intentos',
        // The unit sits in the translation because the ORDER can differ, not because 'ms'
        // does: a locale that writes the unit first has somewhere to say so.
        'duration' => ':ms ms',
        'when' => 'Cuándo',
        // The paginator's own landmark. Distinct from the table's region name and from
        // the heading above it, or a screen-reader user is offered three landmarks with
        // one name and has to guess which is the pager.
        'pagination_label' => 'Entregas recientes, páginas',
        'window_label' => 'Periodo',
        'window_days' => 'Últimos :days días',
        'status_label' => 'Filtrar por resultado',
        'all_statuses' => 'Todos los resultados',
        'from' => 'Desde',
        'until' => 'Hasta',
        'error' => 'Error',
        'replay' => 'Enviar de nuevo',
        'replay_sr' => ':label — :event · :at',
        'replay_dialog' => [
            'title' => '¿Enviar de nuevo esta entrega?',
            'description' => 'El evento se envía de nuevo a tu endpoint con su identificador original. Un receptor que deduplica lo tratará como uno que ya ha visto.',
            'confirm' => 'Enviar de nuevo',
        ],
        'endpoint_disabled' => 'Este endpoint está desactivado, así que no se le puede enviar nada.',
        'replay_throttled' => 'Has reenviado mucho en poco tiempo. Espera un minuto e inténtalo otra vez.',
        'status' => [
            'pending' => 'En cola',
            'succeeded' => 'Entregada',
            'failed' => 'Fallida, reintentando',
            'exhausted' => 'Abandonada',
            'refused' => 'No enviada',
        ],
    ],

    'empty' => [
        'no_endpoints' => [
            'title' => 'Aún no hay endpoints',
            'description' => 'Registra tu primer endpoint de webhook para empezar a recibir eventos.',
        ],
        'no_endpoints_health' => [
            'title' => 'Aún no hay endpoints',
            'description' => 'Registra un endpoint de webhook para empezar a seguir su salud aquí.',
        ],
        'no_deliveries' => [
            'title' => 'Aún no hay entregas',
            // Names the retention window, because after it there provably are no
            // rows by design and "nothing yet" would mislead about exactly the
            // question this panel exists to answer.
            'description' => 'Todavía no se ha enviado nada a tus endpoints. Las entregas más antiguas que el periodo de retención se eliminan, así que una anterior pudo estar aquí y ya no estar.',
            // The same state with a filter on: the unfiltered sentence is a claim
            // about every endpoint the reader owns, and it is false while one is
            // selected — the others may be busy.
            'filtered' => 'Todavía no se ha enviado nada a este endpoint. Las entregas más antiguas que el periodo de retención se eliminan, así que una anterior pudo estar aquí y ya no estar.',
            // A third state, and each of the three has to be TRUE. The two above are
            // claims about what was sent; this one is a claim about the filters, which is
            // the only honest thing to say when a reader narrowed by outcome or by date.
            'no_match' => 'Ninguna entrega coincide con los filtros aplicados. Quita uno para ver más.',
        ],
    ],

    'actions' => [
        'cancel' => 'Cancelar',
        'remove' => 'Quitar',
        'back_to_endpoints' => 'Volver a los endpoints',
    ],

    // The cap is announced both as a warning toast and as an error on the URL field, so
    // the tenant reads the same sentence wherever it is refused.
    'limit_reached' => 'Has alcanzado tu límite de endpoints.',

    // Contención, no el límite: otro registro simultáneo del mismo tenant retuvo el bloqueo.
    'limit_busy' => 'Otro registro tuyo sigue en curso. Vuelve a intentarlo.',

    // El límite de frecuencia, no el cupo: aquí importa la velocidad, y se libera solo.
    'registration_throttled' => 'Estás registrando endpoints demasiado rápido. Espera un momento y vuelve a intentarlo.',

    'toast' => [
        'endpoint_registered' => 'Endpoint registrado.',
        'endpoint_updated' => 'Endpoint actualizado.',
        'endpoint_deleted' => 'Endpoint eliminado.',
        'secret_rotated' => 'Clave de firma rotada.',
        'health_recomputed' => 'Salud del endpoint recalculada.',
        'health_recomputed_all' => 'Salud recalculada para todos los endpoints.',
        'transform_saved' => 'Transformación de payload guardada.',
        'ping_sent' => 'Evento de prueba enviado.',
        'ping_disabled' => 'Este endpoint está desactivado, así que un evento de prueba no llegaría.',
        'ping_throttled' => 'Este endpoint ha agotado sus eventos de prueba por ahora. Inténtalo de nuevo en :seconds segundo(s).',
    ],

    'conflict' => [
        'endpoint' => 'Otra persona cambió este endpoint mientras lo tenías abierto: :fields. No se guardó nada. Cierra el formulario y vuelve a abrir el endpoint para ver los valores actuales.',
        'transform' => 'Otra persona cambió la configuración del payload de este endpoint después de que abrieras esta página: :fields. No se guardó nada. Recarga la página para ver la configuración actual.',
        'fields' => [
            'name' => 'nombre',
            'url' => 'URL',
            'event_types' => 'tipos de evento',
            'active' => 'activado o desactivado',
            'version' => 'versión del payload',
            'transform' => 'reglas de transformación',
        ],
    ],

    // The form's own validation copy, passed to the validator as custom messages and
    // attribute names, so a refused save speaks the reader's language rather than the
    // framework's default English lines.
    'validation' => [
        'nested_field' => 'Solo nombres de campo de primer nivel: ":field" parece una ruta anidada y no coincidiría con nada.',
        'name' => [
            'max' => 'El nombre no puede tener más de :max caracteres.',
        ],
        'url' => [
            'required' => 'La URL del endpoint es obligatoria.',
            'url' => 'Introduce una URL de endpoint válida.',
            'max' => 'La URL del endpoint no puede tener más de :max caracteres.',
            // The SSRF guard's own message names the resolved host and address, which is
            // a probe oracle in a tenant-facing form. The reason the URL was refused is
            // always the same one a tenant can act on: it must be public and https.
            'blocked' => 'Esta URL no se puede usar como endpoint. Usa una URL https accesible públicamente.',
        ],
        'event_types' => [
            'string' => 'Un tipo de evento debe ser un nombre, no un número ni una lista.',
            'required' => 'Selecciona al menos un tipo de evento.',
            'min' => 'Selecciona al menos un tipo de evento.',
            // A registration for a type the catalog does not declare. Only reachable
            // while the catalog is populated: an empty one places no constraint at all.
            'in' => 'Este tipo de evento no lo publica esta aplicación.',
            // Only reachable for a type whose catalog entry names an ability.
            'ability' => 'No tienes permiso para suscribir un endpoint a :types.',
            // More types than one save may carry: the catalog's size, or without a catalog a
            // fixed count. An endpoint that already holds more keeps them through an edit.
            'max' => 'Un endpoint puede suscribirse a :max tipos de evento como máximo.',
            // Only reachable without a catalog. The bound is the width of the MySQL index over
            // the column, which refuses a longer value.
            'length' => 'Un tipo de evento puede tener :max caracteres como máximo.',
            'bytes' => 'En conjunto, los tipos de evento seleccionados pueden tener :max bytes como máximo.',
        ],
        // The options a host declares on an endpoint under webhooks.platform.endpoint_options. :option is the
        // label the form shows for the option, :options the names a request gave that no declaration carries.
        'options' => [
            'unknown' => 'No existe ninguna opción de endpoint llamada :options.',
            'boolean' => ':option solo puede estar activada o desactivada.',
            'ability' => 'No tienes permiso para cambiar :option.',
        ],
    ],

    // Strings a reader never sees but a screen reader always announces. An untranslated
    // accessible name is an untranslated interface, so they live here with the visible
    // copy rather than inline in the views.
    'a11y' => [
        'skip_to_content' => 'Saltar al contenido de la página',
        'loading_endpoints' => 'Cargando endpoints',
        'endpoints_table' => 'Tus endpoints de webhook',
        'health_table' => 'Salud de los endpoints',
        'toggle_active' => ':state — cambiar el estado activo de :url',
        'reveal_secret' => 'Mostrar la clave de firma de :url',
        'ping_endpoint' => ':label — enviar un evento de prueba a :url',
        'edit_endpoint' => 'Editar el endpoint :url',
        'edit_transform' => ':label — editar la transformación de payload de :url',
        'delete_endpoint' => 'Eliminar el endpoint :url',
        'recompute_health' => 'Recalcular la salud de :url',
        'include_field' => 'Campo a incluir :number',
        'remove_include_field' => 'Quitar el campo a incluir :number',
        'exclude_field' => 'Campo a excluir :number',
        'remove_exclude_field' => 'Quitar el campo a excluir :number',
        'rename_source_field' => 'Campo de origen del renombrado :number',
        'rename_target_field' => 'Campo de destino del renombrado :number',
        'remove_rename_pair' => 'Quitar el par de renombrado :number',
        'output_preview' => 'Vista previa de la salida transformada',
        // A short, stable announcement beside the output pane. The pane itself is not a
        // live region: it is recomputed on every debounced keystroke, and announcing the
        // whole JSON body every 400 ms would make the editor unusable with a screen reader.
        'output_updated' => 'Vista previa actualizada.',
        'deliveries_table' => 'Entregas recientes',
    ],
];
