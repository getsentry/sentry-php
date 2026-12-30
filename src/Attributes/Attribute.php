<?php

declare(strict_types=1);

namespace Sentry\Attributes;

use Sentry\SentrySdk;
use Sentry\Serializer\SerializableInterface;
use Sentry\Util\Arr;
use Sentry\Util\JSON;

/**
 * @phpstan-type AttributeType 'string'|'boolean'|'integer'|'double'|'array'
 * @phpstan-type AttributeValue string|bool|int|float|list<string>|list<bool>|list<int|float>|null
 */
class Attribute
{
    /**
     * @var AttributeType
     */
    private $type;

    /**
     * @var AttributeValue
     */
    private $value;

    /**
     * @param AttributeValue $value
     * @param AttributeType  $type
     */
    public function __construct($value, string $type)
    {
        $this->value = $value;
        $this->type = $type;
    }

    /**
     * @return AttributeType
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @return AttributeValue
     */
    public function getValue()
    {
        return $this->value;
    }

    /**
     * @param mixed $value
     *
     * @throws \InvalidArgumentException thrown when the value cannot be serialized as an attribute
     */
    public static function fromValue($value): self
    {
        $attribute = self::tryFromValue($value);

        if ($attribute === null) {
            throw new \InvalidArgumentException(\sprintf('Invalid attribute value, %s cannot be serialized', \gettype($value)));
        }

        return $attribute;
    }

    /**
     * @param mixed $value
     */
    public static function tryFromValue($value): ?self
    {
        if ($value === null) {
            return new self('null', 'string');
        }

        if (\is_bool($value)) {
            return new self($value, 'boolean');
        }

        if (\is_int($value)) {
            return new self($value, 'integer');
        }

        if (\is_float($value)) {
            // NaN and infinity have no JSON representation and would be sent as 0
            return is_finite($value) ? new self($value, 'double') : null;
        }

        if (\is_string($value)) {
            return new self($value, 'string');
        }

        if (\is_array($value)) {
            return self::tryFromArray($value);
        }

        if ($value instanceof SerializableInterface) {
            try {
                return new self(JSON::encode($value->toSentry()), 'string');
            } catch (\Throwable $e) {
                if (SentrySdk::isCancellation($e)) {
                    throw $e;
                }

                // Ignore the exception and continue trying other methods
            }
        }

        if (\is_object($value) && method_exists($value, '__toString')) {
            return new self((string) $value, 'string');
        }

        return self::tryFromJson($value);
    }

    public function __toString(): string
    {
        $value = \is_array($this->value) ? JSON::encode($this->value) : (string) $this->value;

        return "{$value} ({$this->type})";
    }

    /**
     * Sentry only supports lists of a single primitive type, so all other
     * arrays are encoded as JSON.
     *
     * @param array<array-key, mixed> $value
     */
    private static function tryFromArray(array $value): ?self
    {
        if (!Arr::isList($value)) {
            return self::tryFromJson($value);
        }

        $list = [];
        $listType = null;

        // @mago-expect analysis:mixed-assignment
        foreach ($value as $item) {
            if (!\is_scalar($item)) {
                return self::tryFromJson($value);
            }

            // Lists can contain both integers and floats
            $type = \is_int($item) ? 'double' : \gettype($item);
            $listType = $listType ?? $type;

            if ($type !== $listType) {
                return self::tryFromJson($value);
            }

            // NaN and infinity have no JSON representation and would be sent as 0
            if (\is_float($item) && !is_finite($item)) {
                return null;
            }

            $list[] = $item;
        }

        return new self($list, 'array');
    }

    /**
     * @param mixed $value
     */
    private static function tryFromJson($value): ?self
    {
        try {
            return new self(JSON::encode($value), 'string');
        } catch (\Throwable $e) {
            if (SentrySdk::isCancellation($e)) {
                throw $e;
            }

            // Ignore the exception
        }

        return null;
    }
}
