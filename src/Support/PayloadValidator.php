<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Schemas\ExceptionSchema;
use Opis\JsonSchema\Validator;
use Pushery\Webhooks\Exceptions\InvalidPayloadException;
use Pushery\Webhooks\Exceptions\UnreadableEventSchema;
use stdClass;
use TypeError;

/**
 * Validates an event payload against the JSON Schema declared for its type in the
 * event catalog. Validation only runs when 'webhooks.platform.validate_payloads' is enabled
 * and the event type declares a 'schema'; otherwise the payload passes untouched,
 * so the catalog stays a pure documentation aid unless a schema is opted in.
 *
 * A schema the library cannot read fails with a SchemaException of its own, and with a TypeError where
 * a value of the wrong kind reaches one of its typed parameters, such as null as `$id`.
 *
 * @internal
 */
final readonly class PayloadValidator
{
    public function __construct(private Settings $config) {}

    /**
     * @param  array<array-key, mixed>  $payload
     *
     * @throws InvalidPayloadException when validation is enabled and the payload
     *                                 does not satisfy the event type's schema.
     * @throws UnreadableEventSchema when validation is enabled and the library cannot read
     *                               what the payload reaches of the schema.
     */
    public function validate(string $eventType, array $payload): void
    {
        if (! $this->config->validatePayloads()) {
            return;
        }

        $document = $this->document($eventType);

        if (! $document instanceof stdClass) {
            return;
        }

        // An empty payload is delivered as {}, but PHP cannot tell an empty list from an empty
        // map, so opis's Helper::toJSON renders [] as a JSON array — which then fails an object
        // schema even though {} would satisfy it. Validate it as the empty object; a non-empty
        // payload keeps opis's list/map detection, and a list is delivered as a list.
        $instance = $payload === [] ? new stdClass : Helper::toJSON($payload);

        try {
            $error = (new Validator)
                ->validate($instance, $document)
                ->error();
        } catch (SchemaException|TypeError $exception) {
            throw UnreadableEventSchema::forEvent($eventType, $exception);
        }

        if ($error instanceof ValidationError) {
            throw InvalidPayloadException::forEvent($eventType, (new ErrorFormatter)->format($error));
        }
    }

    /**
     * The first place in the schema of an event type that the library refuses, or null when it
     * loads all of it. Every subschema is loaded, where validate() reads what a payload reaches.
     * What the library resolves only against a payload is not found here, such as the target of
     * a `$ref`.
     *
     * @return array{at: string, reason: string}|null `at` is empty for the schema itself
     */
    public function unreadablePart(string $eventType): ?array
    {
        $document = $this->document($eventType);

        if (! $document instanceof stdClass) {
            return null;
        }

        // One validator for the whole document: its loader keeps the draft each subschema inherits.
        $validator = new Validator;

        foreach (CatalogSchema::schemasIn($document) as $at => $subschema) {
            try {
                $loaded = $validator->loader()->loadObjectSchema($subschema);

                // The library keeps what it refused and throws it only when a value is checked.
                if ($loaded instanceof ExceptionSchema) {
                    $validator->schemaValidation(null, $loaded);
                }
            } catch (SchemaException|TypeError $exception) {
                return ['at' => $at, 'reason' => $exception->getMessage()];
            }
        }

        return null;
    }

    /**
     * The schema of an event type as the library takes it: decoded JSON, with an object wherever JSON
     * Schema asks for one. A missing schema (null) or an empty one ([]) is no object and constrains
     * nothing.
     */
    private function document(string $eventType): ?stdClass
    {
        $document = Helper::toJSON(CatalogSchema::withObjects($this->config->schemaFor($eventType) ?? []));

        if ($document instanceof stdClass) {
            return $document;
        }

        return null;
    }
}
