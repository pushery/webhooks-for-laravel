<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Support;

use Opis\JsonSchema\Parsers\SchemaParser;
use stdClass;

/**
 * Reads a JSON Schema of the event catalog, which the application writes as a PHP array. PHP does
 * not tell an empty list from an empty object, and encodes an array whose keys run `0`, `1`, … as a
 * list. Where JSON Schema asks for an object and PHP would give a list, the result holds a stdClass.
 *
 * The keyword a value stands under decides, so a property named `default` or `required` is a schema
 * like any other. No value changes and no keyword is dropped.
 *
 * The draft decides what an empty `items` is: in a draft before 2020-12 it stays a list. A schema is
 * read by the draft its own `$schema` names, and without one by the draft of the schema around it.
 *
 * @internal
 */
final readonly class CatalogSchema
{
    /** The keywords that hold a map of schemas. A member of `dependencies` can also be a list of names. */
    private const array MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas', 'dependencies'];

    /** The keywords that hold one schema. */
    private const array ONE = [
        'additionalProperties', 'unevaluatedProperties', 'additionalItems', 'unevaluatedItems', 'propertyNames',
        'contains', 'not', 'if', 'then', 'else', 'contentSchema',
    ];

    /** The keywords that hold a list of schemas. `items` holds one schema or a list. */
    private const array LISTS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    private function __construct(private bool $draft202012) {}

    /**
     * The keywords of one schema, each with the objects below it as objects.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    public static function withObjects(array $schema): array
    {
        // 2020-12 until a `$schema` names another draft, as in the JSON Schema library.
        return new self(true)->keywords($schema);
    }

    /**
     * The schema and every schema object below it, the outer one before what it holds, each under the
     * keywords and names that lead to it, such as `properties.meta`. The schema itself stands under ''.
     *
     * @param  stdClass  $schema  decoded JSON of what withObjects() returns
     * @return iterable<string, stdClass>
     */
    public static function schemasIn(stdClass $schema, string $at = ''): iterable
    {
        yield $at => $schema;

        foreach (get_object_vars($schema) as $keyword => $value) {
            $below = [];

            if (in_array($keyword, self::MAPS, true)) {
                foreach ($value instanceof stdClass ? get_object_vars($value) : [] as $name => $member) {
                    $below["{$keyword}.{$name}"] = $member;
                }
            } elseif (in_array($keyword, [...self::ONE, ...self::LISTS, 'items'], true)) {
                if (is_array($value)) {
                    foreach ($value as $index => $member) {
                        $below["{$keyword}.{$index}"] = $member;
                    }
                } else {
                    $below[$keyword] = $value;
                }
            }

            foreach ($below as $step => $member) {
                if ($member instanceof stdClass) {
                    yield from self::schemasIn($member, $at === '' ? $step : "{$at}.{$step}");
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private function keywords(array $schema): array
    {
        // A value that names no draft leaves the inherited one, as in the library. Another draft gets
        // a reader of its own, so it holds for this schema and what is below it, not for a sibling.
        $draft = isset($schema['$schema']) && is_string($schema['$schema']) ? (new SchemaParser)->parseDraftVersion($schema['$schema']) : null;

        if ($draft !== null && ($draft === '2020-12') !== $this->draft202012) {
            return new self(! $this->draft202012)->keywords($schema);
        }

        foreach ($schema as $keyword => $value) {
            $schema[$keyword] = match (true) {
                // A dependency is a schema or a list of property names, and an empty list of names stays one.
                $keyword === 'dependencies' => $this->map($value, $this->dependency(...)),
                in_array($keyword, self::MAPS, true) => $this->map($value, $this->schema(...)),
                // Each member is a list of property names, so only the map itself can be read wrong.
                $keyword === 'dependentRequired' => is_array($value) && array_is_list($value) ? (object) $value : $value,
                in_array($keyword, self::ONE, true) => $this->schema($value),
                in_array($keyword, self::LISTS, true) => is_array($value) ? array_map($this->schema(...), $value) : $value,
                // One schema, or before draft 2020-12 also a list of them. An empty list of those is not `{}`:
                // `additionalItems` and `unevaluatedItems` speak for every item after it.
                $keyword === 'items' => is_array($value) && array_is_list($value) && ($value !== [] || ! $this->draft202012)
                    ? array_map($this->schema(...), $value)
                    : $this->schema($value),
                default => $value,
            };
        }

        return $schema;
    }

    /**
     * @param  mixed  $schema  whatever stands where JSON Schema takes a schema: an array, a stdClass the
     *                         application wrote itself, `true`, `false`, or a mistake left as it is
     * @return mixed the same value, with its objects as objects
     */
    private function schema(mixed $schema): mixed
    {
        if ($schema instanceof stdClass) {
            return (object) $this->keywords(get_object_vars($schema));
        }

        if ($schema === []) {
            return new stdClass;
        }

        return is_array($schema) ? $this->keywords($schema) : $schema;
    }

    /**
     * @param  mixed  $dependency  one member of `dependencies`: a schema, or a list of property names
     * @return mixed the same value, with its objects as objects
     */
    private function dependency(mixed $dependency): mixed
    {
        if (is_array($dependency) && array_is_list($dependency)) {
            return $dependency;
        }

        return $this->schema($dependency);
    }

    /**
     * A keyword that holds an object, whose members are read by $read.
     *
     * @param  mixed  $map  the value of the keyword, left as it is when it is neither an array nor a stdClass
     * @param  callable(mixed): mixed  $read
     * @return mixed the same value, as an object wherever PHP would encode it as a list
     */
    private function map(mixed $map, callable $read): mixed
    {
        if ($map instanceof stdClass) {
            return (object) array_map($read, get_object_vars($map));
        }

        if (! is_array($map)) {
            return $map;
        }

        $members = array_map($read, $map);

        return array_is_list($members) ? (object) $members : $members;
    }
}
