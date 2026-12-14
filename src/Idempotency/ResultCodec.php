<?php

namespace Groquel\Laravel\Idempotency;

use BackedEnum;
use DateTimeInterface;
use JsonException;
use JsonSerializable;
use RuntimeException;
use stdClass;
use UnitEnum;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Serializes query results so that an idempotent replay returns the same
 * PHP types as the first execution.
 *
 * @INFO: The stored JSON is an envelope, `{"__groquel": 1, "value": <node>}`.
 *        Every node records its type (`t`) and, for objects, its class (`c`):
 *
 *        | t          | Rebuilt as                                            |
 *        |------------|-------------------------------------------------------|
 *        | scalar     | int / float / string / bool / null                    |
 *        | array      | array (keys and order preserved)                      |
 *        | object     | stdClass (e.g. rows from `DB::table()`)               |
 *        | model      | the Eloquent model class, `exists` + relations kept   |
 *        | collection | the Collection class (Eloquent or Support)            |
 *        | date       | the DateTimeInterface class (Carbon, DateTimeImmutable) |
 *        | enum       | the enum case                                         |
 *        | json       | array form of any other Arrayable / JsonSerializable  |
 *
 * @NOTE: Class names are read back from the database, so they are only
 *        instantiated when they extend the expected base type.
 */
final class ResultCodec
{
    private const ENVELOPE_VERSION = 1;

    /**
     * @param mixed $result
     * @throws RuntimeException  when the result cannot be serialized
     * @return string
     */
    public static function encode(mixed $result): string
    {
        try {
            return json_encode(
                ['__groquel' => self::ENVELOPE_VERSION, 'value' => self::encodeNode($result)],
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE
            );
        } catch (JsonException $error) {
            throw new RuntimeException(
                'The write result could not be serialized for idempotency storage.',
                0,
                $error
            );
        }
    }

    /**
     * @param string|null $stored
     * @throws RuntimeException  when the stored value is not valid JSON
     * @return mixed
     */
    public static function decode(?string $stored): mixed
    {
        if ($stored === null) {
            return null;
        }

        try {
            $payload = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException(
                'The stored idempotency response contains invalid JSON.',
                0,
                $error
            );
        }

        /*
         * @HINT: Rows written before this envelope existed hold plain JSON.
         *        Decode them the old way (objects become stdClass).
         */
        if (!is_array($payload) || ($payload['__groquel'] ?? null) !== self::ENVELOPE_VERSION) {
            return json_decode($stored, false, 512, JSON_THROW_ON_ERROR);
        }

        return self::decodeNode($payload['value']);
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    private static function encodeNode(mixed $value): array
    {
        if ($value === null || is_scalar($value)) {
            return ['t' => 'scalar', 'v' => $value];
        }

        if (is_array($value)) {
            return ['t' => 'array', 'v' => self::encodePairs($value)];
        }

        if ($value instanceof Model) {
            return [
                't' => 'model',
                'c' => get_class($value),
                'conn' => $value->getConnectionName(),
                'exists' => $value->exists,
                'a' => self::encodePairs($value->getAttributes()),
                'r' => self::encodePairs($value->getRelations()),
            ];
        }

        if ($value instanceof Collection) {
            return ['t' => 'collection', 'c' => get_class($value), 'v' => self::encodePairs($value->all())];
        }

        if ($value instanceof DateTimeInterface) {
            return ['t' => 'date', 'c' => get_class($value), 'v' => $value->format('Y-m-d\TH:i:s.uP')];
        }

        if ($value instanceof BackedEnum) {
            return ['t' => 'enum', 'c' => get_class($value), 'v' => $value->value];
        }

        if ($value instanceof UnitEnum) {
            return ['t' => 'enum', 'c' => get_class($value), 'n' => $value->name];
        }

        if ($value instanceof stdClass) {
            return ['t' => 'object', 'v' => self::encodePairs(get_object_vars($value))];
        }

        $arrayForm = match (true) {
            $value instanceof Arrayable => $value->toArray(),
            $value instanceof JsonSerializable => $value->jsonSerialize(),
            default => get_object_vars($value),
        };

        return ['t' => 'json', 'c' => get_class($value), 'v' => self::encodeNode($arrayForm)];
    }

    /**
     * @param array<array-key, mixed> $items
     * @return list<array{0: array-key, 1: array<string, mixed>}>
     */
    private static function encodePairs(array $items): array
    {
        $pairs = [];

        foreach ($items as $key => $item) {
            $pairs[] = [$key, self::encodeNode($item)];
        }

        return $pairs;
    }

    /**
     * @param array<string, mixed> $node
     * @return mixed
     */
    private static function decodeNode(array $node): mixed
    {
        $class = $node['c'] ?? null;

        switch ($node['t'] ?? null) {
            case 'scalar':
                return $node['v'];

            case 'array':
                return self::decodePairs($node['v']);

            case 'object':
                return (object) self::decodePairs($node['v']);

            case 'model':
                self::assertSubclass($class, Model::class);

                /** @var Model $model */
                $model = new $class();
                $model->setRawAttributes(self::decodePairs($node['a']), true);
                $model->exists = (bool) $node['exists'];

                if ($node['conn'] !== null) {
                    $model->setConnection($node['conn']);
                }

                foreach (self::decodePairs($node['r']) as $relation => $related) {
                    $model->setRelation($relation, $related);
                }

                return $model;

            case 'collection':
                self::assertSubclass($class, Collection::class);

                return new $class(self::decodePairs($node['v']));

            case 'date':
                self::assertSubclass($class, DateTimeInterface::class);

                return new $class($node['v']);

            case 'enum':
                self::assertSubclass($class, UnitEnum::class);

                return array_key_exists('v', $node)
                    ? $class::from($node['v'])
                    : constant($class . '::' . $node['n']);

            case 'json':
                return self::decodeNode($node['v']);
        }

        throw new RuntimeException('The stored idempotency response has an unknown value type.');
    }

    /**
     * @param list<array{0: array-key, 1: array<string, mixed>}> $pairs
     * @return array<array-key, mixed>
     */
    private static function decodePairs(array $pairs): array
    {
        $items = [];

        foreach ($pairs as [$key, $node]) {
            $items[$key] = self::decodeNode($node);
        }

        return $items;
    }

    /**
     * @param mixed $class
     * @param class-string $parent
     * @return void
     */
    private static function assertSubclass(mixed $class, string $parent): void
    {
        if (!is_string($class) || !class_exists($class) && !enum_exists($class) || !is_a($class, $parent, true)) {
            throw new RuntimeException(
                'The stored idempotency response references an unexpected class.'
            );
        }
    }
}
