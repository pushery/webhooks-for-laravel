<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The options a host declares on an endpoint under `webhooks.platform.endpoint_options`, and the values a save may
 * write into them.
 *
 * An endpoint stores the options a save gave it, by name, in its `options` column. An option it holds no value for
 * reads the default of its declaration, so an option declared after an endpoint was registered needs nothing written
 * to the endpoint.
 *
 * @internal
 */
final class EndpointOptions
{
    /** The keys a declaration may carry. */
    private const array KEYS = ['type', 'default', 'label', 'hint', 'ability'];

    /** The values a boolean option takes: the two booleans, and the forms a form-encoded request sends them in. */
    private const array BOOLEANS = [true, false, 0, 1, '0', '1'];

    /**
     * The declared options by name, each with its default, the label and hint a form shows, and the ability changing
     * it takes.
     *
     * @return array<string, array{default: bool, label: string, hint: string|null, ability: string|null}>
     *
     * @throws InvalidArgumentException when a declaration is malformed, naming the option
     */
    public static function declared(): array
    {
        $declared = [];

        foreach (Config::array('webhooks.platform.endpoint_options', []) as $name => $declaration) {
            $name = (string) $name;
            $declared[$name] = self::declaration($name, $declaration);
        }

        return $declared;
    }

    /**
     * The default of every declared option, by name.
     *
     * @return array<string, bool>
     */
    public static function defaults(): array
    {
        return array_map(static fn (array $option): bool => $option['default'], self::declared());
    }

    /**
     * The value of every declared option for an endpoint whose `options` column holds this: the stored value where it
     * holds true or false, the default otherwise.
     *
     * @param  mixed  $stored  the `options` column, which a row written outside the package can hold in any shape
     * @return array<string, bool>
     */
    public static function resolve(mixed $stored): array
    {
        $values = self::defaults();

        if (! is_array($stored)) {
            return $values;
        }

        foreach (array_keys($values) as $name) {
            if (isset($stored[$name]) && is_bool($stored[$name])) {
                $values[$name] = $stored[$name];
            }
        }

        return $values;
    }

    /**
     * Options as a save hands them in, checked and cast: each under its declared name, as true or false.
     *
     * @param  array<array-key, mixed>  $options
     * @return array<string, bool>
     *
     * @throws InvalidArgumentException when an option is not declared, or its value is not a boolean
     */
    public static function checked(array $options): array
    {
        $declared = self::declared();
        $checked = [];

        foreach ($options as $name => $value) {
            $name = (string) $name;

            if (! array_key_exists($name, $declared)) {
                throw new InvalidArgumentException(sprintf('No endpoint option named [%s] is declared under webhooks.platform.endpoint_options.', $name));
            }

            if (! in_array($value, self::BOOLEANS, true)) {
                throw new InvalidArgumentException(sprintf('The endpoint option [%s] takes true or false.', $name));
            }

            $checked[$name] = in_array($value, [true, 1, '1'], true);
        }

        return $checked;
    }

    /**
     * Of these options, the ones a save changes from the baseline whose declaration names an ability the user lacks,
     * in their order. Without a user every such option is refused.
     *
     * @param  array<string, bool>  $options
     * @param  array<string, bool>  $baseline  what the endpoint reads, or the defaults for a registration
     * @return list<string>
     */
    public static function refused(array $options, array $baseline, ?Authenticatable $user): array
    {
        $declared = self::declared();
        $refused = [];

        foreach ($options as $name => $value) {
            if (($baseline[$name] ?? null) === $value) {
                continue;
            }

            if (! self::mayChange($declared[$name]['ability'] ?? null, $user)) {
                $refused[] = $name;
            }
        }

        return $refused;
    }

    /**
     * Whether the user may change an option whose declaration names this ability: always where it names none, and
     * never without a user where it names one.
     */
    public static function mayChange(?string $ability, ?Authenticatable $user): bool
    {
        if ($ability === null) {
            return true;
        }

        return $user instanceof Authenticatable && Gate::forUser($user)->allows($ability);
    }

    /**
     * One declaration, checked.
     *
     * @param  mixed  $declaration  what the host wrote under the option's name, in whatever shape it wrote it
     * @return array{default: bool, label: string, hint: string|null, ability: string|null}
     *
     * @throws InvalidArgumentException when the declaration is malformed
     */
    private static function declaration(string $name, mixed $declaration): array
    {
        // The name is a key of the stored JSON, of a validation rule and of a form field, and in each of them a dot
        // would reach into a nested key.
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] needs a name of at most 64 lowercase letters, digits and underscores that starts with a letter.', $name));
        }

        if (! is_array($declaration)) {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] is declared as an array with its type, default, label, hint and ability.', $name));
        }

        $unknown = array_diff(array_map(strval(...), array_keys($declaration)), self::KEYS);

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] carries [%s], which a declaration does not read. It reads %s.', $name, implode(', ', $unknown), implode(', ', self::KEYS)));
        }

        $type = $declaration['type'] ?? 'boolean';
        $default = $declaration['default'] ?? false;
        $label = $declaration['label'] ?? null;
        $hint = $declaration['hint'] ?? null;
        $ability = $declaration['ability'] ?? null;

        if ($type !== 'boolean') {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] has the type [%s]. An option is of the type boolean.', $name, is_string($type) ? $type : get_debug_type($type)));
        }

        if (! is_bool($default)) {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] needs true or false as its default.', $name));
        }

        if (! is_string($label) || $label === '') {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] needs a label, a translation key or the text itself.', $name));
        }

        if ($hint !== null && ! is_string($hint)) {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] needs a string as its hint.', $name));
        }

        if ($ability !== null && (! is_string($ability) || $ability === '')) {
            throw new InvalidArgumentException(sprintf('The endpoint option [%s] needs the name of an ability as its ability, or none.', $name));
        }

        return ['default' => $default, 'label' => $label, 'hint' => $hint, 'ability' => $ability];
    }
}
