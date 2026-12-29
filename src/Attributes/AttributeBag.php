<?php

declare(strict_types=1);

namespace Sentry\Attributes;

/**
 * @phpstan-import-type AttributeValue from Attribute
 */
class AttributeBag
{
    /**
     * @var array<string, Attribute>
     */
    private $attributes = [];

    /**
     * Creates a bag from the given attributes, without those that are null or
     * an empty string.
     *
     * @param array<string, mixed> $attributes
     */
    public static function fromNonEmpty(array $attributes): self
    {
        $bag = new self();

        // @mago-expect analysis:mixed-assignment
        foreach ($attributes as $key => $value) {
            if ($value !== null && $value !== '') {
                $bag->set($key, $value);
            }
        }

        return $bag;
    }

    /**
     * @param mixed $value
     */
    public function set(string $key, $value): self
    {
        $attribute = $value instanceof Attribute
            ? $value
            : Attribute::tryFromValue($value);

        if ($attribute !== null) {
            $this->attributes[$key] = $attribute;
        }

        return $this;
    }

    /**
     * @param mixed $value
     */
    public function setUnlessNull(string $key, $value): void
    {
        if ($value !== null) {
            self::set($key, $value);
        }
    }

    /**
     * Sets the attribute if the bag does not contain it yet.
     *
     * @param mixed $value
     */
    public function setMissing(string $key, $value): void
    {
        if (!isset($this->attributes[$key])) {
            $this->set($key, $value);
        }
    }

    /**
     * Adds the attributes of the other bag that this bag does not contain yet.
     */
    public function addMissing(self $attributes): void
    {
        $this->attributes += $attributes->attributes;
    }

    public function get(string $key): ?Attribute
    {
        return $this->attributes[$key] ?? null;
    }

    public function forget(string $key): self
    {
        unset($this->attributes[$key]);

        return $this;
    }

    /**
     * @return array<string, Attribute>
     */
    public function all(): array
    {
        return $this->attributes;
    }

    /**
     * Get a simplified representation of the attributes as a key-value array, main purpose is for logging output.
     *
     * @return array<string, AttributeValue>
     */
    public function toSimpleArray(): array
    {
        return array_map(static function (Attribute $attribute) {
            return $attribute->getValue();
        }, $this->attributes);
    }
}
