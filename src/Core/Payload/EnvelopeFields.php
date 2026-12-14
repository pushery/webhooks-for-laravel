<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Core\Payload;

use InvalidArgumentException;

/**
 * The fields a host adds to the envelope of an event beside `id`, `type`, `created_at` and `data`,
 * such as `origin`.
 *
 * They follow the four in the order they were given, are signed with the rest of the body and are
 * kept in the delivery log, so a redelivery and the event feed carry them as the first delivery did.
 * A field is named in lowercase letters and underscores and holds a string, a number or a boolean.
 * A field cannot take the place of one of the four.
 *
 * @internal
 */
final class EnvelopeFields
{
    /** The members every envelope carries, in their order, which a field cannot replace. */
    public const array RESERVED = ['id', 'type', 'created_at', 'data'];

    /**
     * The fields as the envelope carries them: each checked, a NUL byte removed from a string, as
     * the payload's strings lose theirs, so the logged copy and the signed bytes stay the same.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array<string, bool|float|int|string>
     *
     * @throws InvalidArgumentException when a field takes the name of one of the four, its name is
     *                                  not lowercase letters and underscores, or its value is not a
     *                                  string, a number or a boolean JSON can write
     */
    public static function checked(array $fields): array
    {
        $checked = [];

        foreach ($fields as $name => $value) {
            if (! is_string($name) || preg_match('/^[a-z][a-z_]*\z/', $name) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'An envelope field is named in lowercase letters and underscores, starting with a letter, and "%s" is not.',
                    $name,
                ));
            }

            if (in_array($name, self::RESERVED, true)) {
                throw new InvalidArgumentException(sprintf(
                    'The envelope field "%s" would replace a member every envelope carries (%s).',
                    $name,
                    implode(', ', self::RESERVED),
                ));
            }

            $checked[$name] = self::valueOf($name, $value);
        }

        return $checked;
    }

    /**
     * @param  mixed  $value  what the host handed in for the field, which can be any type until this checks it
     *
     * @throws InvalidArgumentException when the value is not a string, a number or a boolean JSON can write
     */
    private static function valueOf(string $name, mixed $value): bool|float|int|string
    {
        if (is_string($value)) {
            if (! mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException(sprintf('The envelope field "%s" is not valid UTF-8, which JSON cannot carry.', $name));
            }

            return str_replace("\0", '', $value);
        }

        if (is_float($value) && ! is_finite($value)) {
            throw new InvalidArgumentException(sprintf('The envelope field "%s" holds a number JSON cannot write.', $name));
        }

        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        throw new InvalidArgumentException(sprintf(
            'The envelope field "%s" holds %s, and a field holds a string, a number or a boolean.',
            $name,
            get_debug_type($value),
        ));
    }
}
