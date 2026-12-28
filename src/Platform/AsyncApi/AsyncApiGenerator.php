<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Platform\AsyncApi;

use Illuminate\Support\Facades\Config;
use Pushery\Webhooks\Core\Payload\EnvelopeFields;
use Pushery\Webhooks\Support\CatalogSchema;
use Pushery\Webhooks\Support\Settings;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Builds an AsyncAPI 3.0 document from the event catalog, so the events your
 * application emits can be published as a machine-readable contract. Each catalog
 * entry becomes one channel, one send operation and one message. The message
 * describes a delivery as it arrives: its payload is the envelope of `id`, `type`,
 * `created_at` and `data`, with the entry's JSON Schema under `data`, and its
 * example is the entry's example in the same envelope. The description is the
 * entry's too, so the same catalog that validates and documents an event also
 * describes it here.
 *
 * @internal
 */
final readonly class AsyncApiGenerator
{
    private const string ASYNCAPI_VERSION = '3.0.0';

    /**
     * The id and the time every example carries, fixed so the document is the same from one run to
     * the next. Both are those of the UUIDv7 example in RFC 9562.
     */
    private const string EXAMPLE_ID = '017f22e2-79b0-7cc3-98c4-dc0c0c07398f';

    private const string EXAMPLE_CREATED_AT = '2022-02-22T19:22:22.000000Z';

    public function __construct(private Settings $config) {}

    /**
     * The AsyncAPI document as a nested array. A map that PHP would encode as a list is an object
     * in it, so the output stays a valid AsyncAPI document with no event types declared and with
     * events named `0`, `1`, … as well. The same holds inside a catalog schema, where an empty
     * `properties`, say, is a stdClass in the array.
     *
     * A null title stands for the application's name, which is what the command has always
     * used, so the console and the public method describe one catalog under one name.
     *
     * @return array<string, mixed>
     */
    public function generate(?string $title, string $version): array
    {
        $title ??= Config::string('app.name', 'Webhooks').' Webhooks';

        $channels = [];
        $operations = [];
        $messages = [];

        $catalog = $this->config->catalog();

        // The names come from eventTypes(), as text: PHP keys an event named by digits by an integer.
        foreach ($this->config->eventTypes() as $type) {
            $meta = is_array($catalog[$type]) ? $catalog[$type] : [];

            $description = isset($meta['description']) && is_string($meta['description']) ? $meta['description'] : null;
            // An empty schema would be written as `[]`, which is no schema, so it counts as none. Without
            // one, `data` is what was dispatched: an object, or an array where the payload is a list.
            $schema = isset($meta['schema']) && is_array($meta['schema']) && $meta['schema'] !== [] ? CatalogSchema::withObjects($meta['schema']) : ['type' => ['object', 'array']];
            $example = $meta['example'] ?? null;

            $channels[$type] = array_filter([
                'address' => $type,
                'description' => $description,
                'messages' => $this->mapOrObject([$type => ['$ref' => '#/components/messages/'.$type]]),
            ], static fn (string|array|stdClass|null $value): bool => $value !== null);

            $operations[$type] = [
                'action' => 'send',
                'channel' => ['$ref' => '#/channels/'.$type],
                'messages' => [['$ref' => '#/channels/'.$type.'/messages/'.$type]],
            ];

            $messages[$type] = array_filter([
                'name' => $type,
                'title' => $type,
                'summary' => $description,
                'contentType' => 'application/json',
                'payload' => $this->envelopeSchema($type, $schema),
                'examples' => $example !== null ? [['name' => 'example', 'payload' => $this->exampleEnvelope($type, $example)]] : null,
            ], static fn (string|array|null $value): bool => $value !== null);
        }

        return [
            'asyncapi' => self::ASYNCAPI_VERSION,
            'info' => ['title' => $title, 'version' => $version],
            'defaultContentType' => 'application/json',
            'channels' => $this->mapOrObject($channels),
            'operations' => $this->mapOrObject($operations),
            'components' => ['messages' => $this->mapOrObject($messages)],
        ];
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public function toJson(array $document): string
    {
        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public function toYaml(array $document): string
    {
        // Round-trip through JSON to objects, not arrays, so an empty JSON object and an empty
        // JSON list stay apart: the dumper writes the first as a map and the second as a list.
        // Decoded to arrays, both arrive as [] and both leave as `{}`, and an empty `required` in
        // a catalog schema, or an empty list in an example, turns into a map in the YAML while
        // the JSON document keeps the list.
        $encoded = json_encode($document) ?: '{}';
        $normalized = json_decode($encoded, false);

        // No inline level is deep enough to be safe as a number: a catalog schema sits six levels
        // down and every nested object adds two, so two nested objects already reach the tenth
        // level, where an inline level of 10 switches to inline flow style. The document is meant
        // to be read and diffed by a person, so it never switches, and its indent stays at two
        // spaces from one release to the next.
        return Yaml::dump(
            $normalized instanceof stdClass ? $normalized : new stdClass,
            PHP_INT_MAX,
            2,
            Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE,
        );
    }

    /**
     * The schema of a delivery as it arrives. The envelope stays open to further members, which a
     * dispatch may add beside the four.
     *
     * @param  array<array-key, mixed>  $data  the schema the catalog declares for `data`
     * @return array<string, mixed>
     */
    private function envelopeSchema(string $type, array $data): array
    {
        return [
            'type' => 'object',
            'required' => EnvelopeFields::RESERVED,
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'type' => ['type' => 'string', 'const' => $type],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
                'data' => $data,
            ],
        ];
    }

    /**
     * The catalog's example of `data` in the envelope a delivery carries it in. An empty example
     * is the empty object, as the `data` of a delivery without any is.
     *
     * @param  mixed  $data  the example the host writes into its catalog, which may be any JSON value
     * @return array<string, mixed>
     */
    private function exampleEnvelope(string $type, mixed $data): array
    {
        return [
            'id' => self::EXAMPLE_ID,
            'type' => $type,
            'created_at' => self::EXAMPLE_CREATED_AT,
            'data' => $data === [] ? new stdClass : $data,
        ];
    }

    /**
     * A JSON map that always renders as an object. PHP encodes an array as a list when it is empty
     * or its keys run `0`, `1`, … in that order, which events of those names produce, but an
     * AsyncAPI channels/operations/messages node must be an object.
     *
     * @param  array<array-key, mixed>  $map
     * @return array<array-key, mixed>|stdClass
     */
    private function mapOrObject(array $map): array|stdClass
    {
        return array_is_list($map) ? (object) $map : $map;
    }
}
