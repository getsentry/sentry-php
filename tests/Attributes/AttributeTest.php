<?php

declare(strict_types=1);

namespace Sentry\Tests\Attributes;

use PHPUnit\Framework\TestCase;
use Sentry\Attributes\Attribute;
use Sentry\SentrySdk;
use Sentry\Serializer\SerializableInterface;

/**
 * @phpstan-import-type AttributeType from Attribute
 * @phpstan-import-type AttributeValue from Attribute
 */
final class AttributeTest extends TestCase
{
    /**
     * @param mixed                                                  $value
     * @param array{type: AttributeType, value: AttributeValue}|null $expected
     *
     * @dataProvider fromValueDataProvider
     */
    public function testFromValue($value, ?array $expected): void
    {
        $attribute = Attribute::tryFromValue($value);

        if ($attribute === null || $expected === null) {
            $this->assertNull($attribute);
            $this->assertNull($expected);

            return;
        }

        $this->assertSame($expected['type'], $attribute->getType());
        $this->assertSame($expected['value'], $attribute->getValue());
    }

    public static function fromValueDataProvider(): \Generator
    {
        yield 'string' => [
            'foo',
            [
                'type' => 'string',
                'value' => 'foo',
            ],
        ];

        yield 'empty string' => [
            '',
            [
                'type' => 'string',
                'value' => '',
            ],
        ];

        yield 'integer' => [
            123,
            [
                'type' => 'integer',
                'value' => 123,
            ],
        ];

        yield 'double' => [
            123.33,
            [
                'type' => 'double',
                'value' => 123.33,
            ],
        ];

        yield 'NAN' => [
            \NAN,
            null,
        ];

        yield 'INF' => [
            \INF,
            null,
        ];

        yield '-INF' => [
            -\INF,
            null,
        ];

        yield 'boolean' => [
            true,
            [
                'type' => 'boolean',
                'value' => true,
            ],
        ];

        yield 'null' => [
            null,
            [
                'type' => 'string',
                'value' => 'null',
            ],
        ];

        yield 'stringable object' => [
            new class {
                public function __toString(): string
                {
                    return 'foo';
                }
            },
            [
                'type' => 'string',
                'value' => 'foo',
            ],
        ];

        yield 'SerializableInterface object' => [
            new class implements SerializableInterface {
                public function toSentry(): ?array
                {
                    return ['foo' => 'bar'];
                }
            },
            [
                'type' => 'string',
                'value' => '{"foo":"bar"}',
            ],
        ];

        yield 'anonymous object' => [
            new class {},
            [
                'type' => 'string',
                'value' => '{}',
            ],
        ];

        yield 'stdClass' => [
            new \stdClass(),
            [
                'type' => 'string',
                'value' => '{}',
            ],
        ];

        yield 'empty array' => [
            [],
            [
                'type' => 'array',
                'value' => [],
            ],
        ];

        yield 'string list' => [
            ['a', 'b', ''],
            [
                'type' => 'array',
                'value' => ['a', 'b', ''],
            ],
        ];

        yield 'boolean list' => [
            [true, false],
            [
                'type' => 'array',
                'value' => [true, false],
            ],
        ];

        yield 'integer list' => [
            [1, 2, 3],
            [
                'type' => 'array',
                'value' => [1, 2, 3],
            ],
        ];

        yield 'float list' => [
            [1.5, 2.5],
            [
                'type' => 'array',
                'value' => [1.5, 2.5],
            ],
        ];

        yield 'mixed int and float list (int first)' => [
            [1, 2.5, 3],
            [
                'type' => 'array',
                'value' => [1, 2.5, 3],
            ],
        ];

        yield 'mixed int and float list (float first)' => [
            [2.5, 1, 3],
            [
                'type' => 'array',
                'value' => [2.5, 1, 3],
            ],
        ];

        yield 'float list with NAN' => [
            [1.5, \NAN],
            null,
        ];

        yield 'float list with INF' => [
            [\INF],
            null,
        ];

        yield 'float list with -INF' => [
            [-\INF, 1.0],
            null,
        ];

        yield 'mixed int and NAN list' => [
            [1, \NAN],
            null,
        ];

        yield 'mixed INF and int list' => [
            [\INF, 1],
            null,
        ];

        yield 'associative array' => [
            ['foo' => 'bar'],
            [
                'type' => 'string',
                'value' => '{"foo":"bar"}',
            ],
        ];

        yield 'sparse integer keys' => [
            [1 => 'a', 2 => 'b'],
            [
                'type' => 'string',
                'value' => '{"1":"a","2":"b"}',
            ],
        ];

        yield 'mixed string and int list' => [
            ['a', 1],
            [
                'type' => 'string',
                'value' => '["a",1]',
            ],
        ];

        yield 'mixed bool and int list' => [
            [true, 1],
            [
                'type' => 'string',
                'value' => '[true,1]',
            ],
        ];

        yield 'mixed string and null list' => [
            ['a', null],
            [
                'type' => 'string',
                'value' => '["a",null]',
            ],
        ];

        yield 'null list' => [
            [null],
            [
                'type' => 'string',
                'value' => '[null]',
            ],
        ];

        yield 'nested lists' => [
            [['a'], ['b']],
            [
                'type' => 'string',
                'value' => '[["a"],["b"]]',
            ],
        ];

        yield 'structured AI messages list' => [
            [['role' => 'user', 'content' => 'hi']],
            [
                'type' => 'string',
                'value' => '[{"role":"user","content":"hi"}]',
            ],
        ];

        yield 'object list' => [
            [new \stdClass()],
            [
                'type' => 'string',
                'value' => '[{}]',
            ],
        ];
    }

    public function testCancellationWhileConvertingAnAttributePropagates(): void
    {
        $cancellation = new \RuntimeException('Conversion canceled');
        SentrySdk::setCancellationDetector(static function (\Throwable $exception) use ($cancellation): bool {
            return $exception === $cancellation;
        });
        $value = $this->createMock(SerializableInterface::class);
        $value->method('toSentry')->willThrowException($cancellation);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Conversion canceled');

        Attribute::tryFromValue($value);
    }

    public function testSerializeAsString(): void
    {
        $stringAttribute = Attribute::tryFromValue('foo');
        $this->assertInstanceOf(Attribute::class, $stringAttribute);
        $this->assertSame('foo (string)', (string) $stringAttribute);

        $arrayAttribute = Attribute::tryFromValue(['a', 'b']);
        $this->assertInstanceOf(Attribute::class, $arrayAttribute);
        $this->assertSame('["a","b"] (array)', (string) $arrayAttribute);

        $emptyArrayAttribute = Attribute::tryFromValue([]);
        $this->assertInstanceOf(Attribute::class, $emptyArrayAttribute);
        $this->assertSame('[] (array)', (string) $emptyArrayAttribute);
    }

    public function testFromValueFactoryMethod(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        // Since we support almost any type, we use a resource to trigger the exception
        Attribute::fromValue(fopen(__FILE__, 'r'));
    }
}
