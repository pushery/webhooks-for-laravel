<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Data;

use __PHP_Incomplete_Class;
use Illuminate\Support\Facades\Crypt;
use Pushery\Webhooks\Server\Backoff\BackoffStrategy;

/**
 * Reads back a value the package sealed with the application key, with the classes it may hold
 * named. Laravel's decrypt() unserializes every class a payload names, so a row written under an
 * empty or leaked key could bring an object of any class to life, and run what that class does when
 * it wakes or is destroyed. Here an object of another class never becomes one.
 *
 * @internal
 */
final class SealedValue
{
    /**
     * A sealed value that holds no object, such as a set of signing secrets. An object in it comes
     * back as an incomplete class, whose code never runs, and a value that cannot be read as false.
     *
     * @return mixed what was sealed, of the type its caller checks for
     */
    public static function withoutObjects(string $payload): mixed
    {
        return self::read(Crypt::decryptString($payload), false);
    }

    /**
     * A sealed delivery, or null where the value is none: it holds an object of a class no delivery
     * is made of, or it cannot be read. A delivery is made of itself, its options and its backoff
     * strategy, the package's or the application's own.
     */
    public static function delivery(string $payload): ?WebhookDeliveryData
    {
        $serialized = Crypt::decryptString($payload);

        // The first read allows no class, so none of the value's code runs, and shows which classes
        // it holds. The second allows exactly those, once each is one a delivery is made of.
        $value = self::read($serialized, false);
        $budget = strlen($serialized);
        $classes = $value === false ? null : self::classesIn($value, $budget);

        if ($classes === null) {
            return null;
        }

        foreach ($classes as $class) {
            if (! self::isPartOfADelivery($class)) {
                return null;
            }
        }

        $delivery = self::read($serialized, $classes);

        if ($delivery instanceof WebhookDeliveryData) {
            return $delivery;
        }

        return null;
    }

    private static function isPartOfADelivery(string $class): bool
    {
        return $class === WebhookDeliveryData::class
            || $class === DeliveryOptions::class
            || is_a($class, BackoffStrategy::class, true);
    }

    /**
     * The class of each object in a value read without its classes, or null where the walk would
     * visit more values than the serialized form has bytes. Only references back into the value
     * itself make it that large, and a delivery holds none.
     *
     * @param  mixed  $value  a part of the value, which can be of any type a serialized value holds
     * @param  int  $budget  the values the walk may still visit
     * @return list<string>|null
     */
    private static function classesIn(mixed $value, int &$budget): ?array
    {
        if (--$budget < 0) {
            return null;
        }

        $classes = [];

        if ($value instanceof __PHP_Incomplete_Class) {
            $properties = (array) $value;
            $class = $properties['__PHP_Incomplete_Class_Name'] ?? null;

            if (! is_string($class)) {
                return null;
            }

            unset($properties['__PHP_Incomplete_Class_Name']);
            $classes[] = $class;
            $value = $properties;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $nested = self::classesIn($item, $budget);

                if ($nested === null) {
                    return null;
                }

                $classes = [...$classes, ...$nested];
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * The value with the classes named allowed, or none for false. A read that raises a notice or a
     * warning, as a malformed value or an object it cannot restore does, gives false.
     *
     * @param  list<string>|false  $classes
     * @return mixed the value, of any type the serialized form names
     */
    private static function read(string $serialized, array|false $classes): mixed
    {
        $failed = false;

        set_error_handler(static function () use (&$failed): bool {
            $failed = true;

            return true;
        });

        try {
            $value = unserialize($serialized, ['allowed_classes' => $classes]);
        } finally {
            restore_error_handler();
        }

        return $failed ? false : $value;
    }
}
