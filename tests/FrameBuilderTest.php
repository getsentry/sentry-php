<?php

declare(strict_types=1);

namespace Sentry\Tests;

use PHPUnit\Framework\TestCase;
use Sentry\Frame;
use Sentry\FrameBuilder;
use Sentry\Options;
use Sentry\Serializer\RepresentationSerializer;

final class FrameBuilderTest extends TestCase
{
    /**
     * @dataProvider buildFromBacktraceFrameDataProvider
     */
    public function testBuildFromBacktraceFrame(Options $options, array $backtraceFrame, Frame $expectedFrame): void
    {
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));
        $frame = $frameBuilder->buildFromBacktraceFrame($backtraceFrame['file'], $backtraceFrame['line'], $backtraceFrame);

        $this->assertSame($expectedFrame->getFunctionName(), $frame->getFunctionName());
        $this->assertSame($expectedFrame->getRawFunctionName(), $frame->getRawFunctionName());
        $this->assertSame($expectedFrame->getFile(), $frame->getFile());
        $this->assertSame($expectedFrame->getLine(), $frame->getLine());
        $this->assertSame($expectedFrame->getAbsoluteFilePath(), $frame->getAbsoluteFilePath());
    }

    public static function buildFromBacktraceFrameDataProvider(): \Generator
    {
        yield [
            new Options([]),
            [
                'file' => '/path/to/file(10) : eval()\'d code',
                'line' => 20,
                'function' => 'test_function',
            ],
            new Frame('test_function', '/path/to/file', 10, null, '/path/to/file'),
        ];

        yield [
            new Options([]),
            [
                'file' => '/path/to/file(10) : runtime-created function',
                'line' => 20,
                'function' => 'test_function',
            ],
            new Frame('test_function', '/path/to/file', 10, null, '/path/to/file'),
        ];

        yield [
            new Options([]),
            [
                'file' => '/path/to/file',
                'line' => 10,
                'function' => 'test_function',
                'class' => 'TestClass',
            ],
            new Frame('TestClass::test_function', '/path/to/file', 10, 'TestClass::test_function', '/path/to/file'),
        ];

        yield [
            new Options([]),
            [
                'file' => '/path/to/file',
                'line' => 10,
                'function' => 'test_function',
            ],
            new Frame('test_function', '/path/to/file', 10, null, '/path/to/file'),
        ];

        yield [
            new Options([]),
            [
                'file' => '/path/to/file',
                'line' => 10,
                'function' => 'test_function',
                'class' => "class@anonymous\0/path/to/file",
            ],
            new Frame("class@anonymous\0/path/to/file::test_function", '/path/to/file', 10, "class@anonymous\0/path/to/file::test_function", '/path/to/file'),
        ];

        yield [
            new Options([
                'prefixes' => ['/path/to'],
            ]),
            [
                'file' => '/path/to/file',
                'line' => 10,
                'function' => 'test_function',
                'class' => "class@anonymous\0/path/to/file",
            ],
            new Frame("class@anonymous\0/file::test_function", '/file', 10, "class@anonymous\0/path/to/file::test_function", '/path/to/file'),
        ];

        yield [
            new Options([
                'prefixes' => [
                    '/path/to',
                    '/path/to/app',
                ],
            ]),
            [
                'file' => '/path/to/app/file',
                'line' => 10,
            ],
            new Frame(null, '/app/file', 10, null, '/path/to/app/file'),
        ];

        yield [
            new Options([
                'prefixes' => [
                    '/path/to',
                    '/path/to/app',
                ],
            ]),
            [
                'file' => '/path/to/file',
                'line' => 10,
            ],
            new Frame(null, '/file', 10, null, '/path/to/file'),
        ];

        yield [
            new Options([
                'prefixes' => [
                    '/path/to',
                    '/path/to/app',
                ],
            ]),
            [
                'file' => 'path/not/of/app/path/to/file',
                'line' => 10,
            ],
            new Frame(null, 'path/not/of/app/path/to/file', 10, null, 'path/not/of/app/path/to/file'),
        ];

        yield [
            new Options([
                'prefixes' => [
                    '/path/to',
                    '/path/to/app',
                ],
            ]),
            [
                'file' => 'path/not/of/app/to/file',
                'line' => 10,
            ],
            new Frame(null, 'path/not/of/app/to/file', 10, null, 'path/not/of/app/to/file'),
        ];

        yield [
            new Options([
                'prefixes' => ['/path/to'],
            ]),
            [
                'file' => '/path/to/file',
                'line' => 10,
                'function' => 'test_function',
                'class' => "App\\ClassName@anonymous\0/path/to/file:85$29e",
            ],
            new Frame("App\\ClassName@anonymous\0/file::test_function", '/file', 10, "App\\ClassName@anonymous\0/path/to/file:85$29e::test_function", '/path/to/file'),
        ];

        if (\PHP_VERSION_ID >= 80400) {
            yield [
                new Options([
                    'prefixes' => ['/path/to'],
                ]),
                [
                    'file' => '/path/to/file',
                    'line' => 18,
                    'function' => '{closure:/path/to/file:18}',
                ],
                new Frame('{closure:/file:18}', '/file', 18, null, '/path/to/file'),
            ];
        }
    }

    /**
     * @dataProvider addFrameSetsInAppFlagCorrectlyDataProvider
     */
    public function testAddFrameSetsInAppFlagCorrectly(Options $options, string $file, bool $expectedResult): void
    {
        $stacktraceBuilder = new FrameBuilder($options, new RepresentationSerializer($options));
        $frame = $stacktraceBuilder->buildFromBacktraceFrame($file, __LINE__, []);

        $this->assertSame($expectedResult, $frame->isInApp());
    }

    public static function addFrameSetsInAppFlagCorrectlyDataProvider(): \Generator
    {
        yield 'No config specified' => [
            new Options([
                'in_app_exclude' => [],
                'in_app_include' => [],
            ]),
            '[internal]',
            false,
        ];

        yield 'in_app_include specified && file path not matching' => [
            new Options([
                'in_app_exclude' => [],
                'in_app_include' => [
                    'path/to/nested/file',
                ],
            ]),
            'path/to/file',
            true,
        ];

        yield 'in_app_include not specified && file path not matching' => [
            new Options([
                'in_app_exclude' => [],
                'in_app_include' => [],
            ]),
            'path/to/file',
            true,
        ];

        yield 'in_app_include specified && file path matching' => [
            new Options([
                'in_app_exclude' => [],
                'in_app_include' => [
                    'path/to/nested/file',
                    'path/to/file',
                ],
            ]),
            'path/to/file',
            true,
        ];

        yield 'in_app_include specified && in_app_exclude specified && file path matching in_app_include' => [
            new Options([
                'in_app_exclude' => [
                    'path/to/nested/file',
                ],
                'in_app_include' => [
                    'path/to/file',
                ],
            ]),
            'path/to/file',
            true,
        ];

        yield 'in_app_include specified && in_app_exclude specified && file path matching in_app_exclude' => [
            new Options([
                'in_app_exclude' => [
                    'path/to/nested/file',
                ],
                'in_app_include' => [
                    'path/to/file',
                ],
            ]),
            'path/to/nested/file',
            false,
        ];

        yield 'in_app_include specified && in_app_exclude specified && file path matching in_app_include && in_app_include prioritized over in_app_exclude' => [
            new Options([
                'in_app_exclude' => [
                    'path/to/file',
                ],
                'in_app_include' => [
                    'path/to/file/nested',
                ],
            ]),
            'path/to/file/nested',
            true,
        ];

        yield 'in_app_include specified && in_app_exclude specified && file path matching in_app_exclude && in_app_exclude prioritized over in_app_include' => [
            new Options([
                'in_app_exclude' => [
                    'path/to/file',
                ],
                'in_app_include' => [
                    'path/to/file/nested',
                ],
            ]),
            'path/to/file',
            false,
        ];
    }

    /**
     * @dataProvider serializedFunctionArgumentsDataProvider
     *
     * @param mixed $argument
     * @param mixed $expectedArgument
     */
    public function testFunctionArgumentsAreSerializedBeforeFiltering($argument, $expectedArgument): void
    {
        $options = new Options();
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));
        $frame = $frameBuilder->buildFromBacktraceFrame(__FILE__, __LINE__, [
            'function' => '{closure}',
            'args' => [$argument],
        ]);

        $this->assertSame(['param0' => $expectedArgument], $frame->getVars());
    }

    public static function serializedFunctionArgumentsDataProvider(): \Generator
    {
        $recursiveArray = ['name' => 'alice', 'password' => 'secret'];
        $recursiveArray['self'] = &$recursiveArray;

        yield 'recursive array' => [
            $recursiveArray,
            [
                'name' => 'alice',
                'password' => '[Filtered]',
                'self' => [
                    'name' => 'alice',
                    'password' => '[Filtered]',
                    'self' => [
                        'name' => 'alice',
                        'password' => '[Filtered]',
                        'self' => 'Array of length 3',
                    ],
                ],
            ],
        ];

        $recursiveObject = (object) ['name' => 'alice', 'password' => 'secret'];
        $recursiveObject->self = $recursiveObject;

        yield 'recursive object' => [
            $recursiveObject,
            [
                'name' => 'alice',
                'password' => '[Filtered]',
                'self' => 'Object stdClass',
            ],
        ];

        yield 'date object' => [
            new \DateTimeImmutable('2026-01-02 03:04:05', new \DateTimeZone('UTC')),
            'DateTimeImmutable(2026-01-02 03:04:05)',
        ];
    }

    public function testFunctionArgumentsFilterCustomSerializerOutput(): void
    {
        $options = new Options([
            'class_serializers' => [
                \ArrayObject::class => static function (\ArrayObject $value): array {
                    return ['name' => 'alice', 'password' => 'basad'];
                },
            ],
        ]);
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));
        $frame = $frameBuilder->buildFromBacktraceFrame(__FILE__, __LINE__, [
            'function' => '{closure}',
            'args' => [new \ArrayObject()],
        ]);

        $this->assertSame([
            'param0' => [
                'class' => \ArrayObject::class,
                'data' => ['name' => 'alice', 'password' => '[Filtered]'],
            ],
        ], $frame->getVars());
    }

    public function testSensitiveFunctionArgumentsAreNotSerialized(): void
    {
        $options = new Options();
        $serializer = $this->createMock(RepresentationSerializer::class);
        $serializer->expects($this->once())
            ->method('representationSerialize')
            ->with('alice')
            ->willReturn('alice');
        $frameBuilder = new FrameBuilder($options, $serializer);
        $frame = $frameBuilder->buildFromBacktraceFrame(__FILE__, __LINE__, [
            'class' => self::class,
            'type' => '::',
            'function' => 'functionWithSensitiveArgument',
            'args' => ['alice', 'secret'],
        ]);

        $this->assertSame(['name' => 'alice', 'password' => '[Filtered]'], $frame->getVars());
    }

    public static function functionWithSensitiveArgument(string $name, string $password): void
    {
    }

    public function testDisabledFunctionArgumentsSkipSerialization(): void
    {
        $options = new Options(['data_collection' => ['stack_frame_variables' => false]]);
        $serializer = $this->createMock(RepresentationSerializer::class);
        $serializer->expects($this->never())->method('representationSerialize');
        $frameBuilder = new FrameBuilder($options, $serializer);
        $frame = $frameBuilder->buildFromBacktraceFrame(__FILE__, __LINE__, [
            'function' => '{closure}',
            'args' => [new \stdClass()],
        ]);

        $this->assertSame([], $frame->getVars());
    }

    public function testGetFunctionArgumentsWithVariadicParameters(): void
    {
        $options = new Options([]);
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));

        $testFunction = static function (string $first, int $second, ...$rest): void {
        };

        $backtraceFrame = [
            'function' => 'testVariadicFunction',
            'args' => ['hello', 42, 'extra1', 'extra2', 'extra3'],
        ];

        $reflectionClass = new \ReflectionClass($frameBuilder);
        $getFunctionArgumentsMethod = $reflectionClass->getMethod('getFunctionArguments');
        if (\PHP_VERSION_ID < 80100) {
            $getFunctionArgumentsMethod->setAccessible(true);
        }

        $reflectionFunction = new \ReflectionFunction($testFunction);

        $getFunctionArgumentValuesMethod = $reflectionClass->getMethod('getFunctionArgumentValues');
        if (\PHP_VERSION_ID < 80100) {
            $getFunctionArgumentValuesMethod->setAccessible(true);
        }

        $result = $getFunctionArgumentValuesMethod->invoke($frameBuilder, $reflectionFunction, $backtraceFrame['args']);

        $this->assertSame('hello', $result['first']);
        $this->assertSame(42, $result['second']);

        $this->assertArrayHasKey('rest', $result);
        $this->assertSame(['extra1', 'extra2', 'extra3'], $result['rest']);
    }

    public function testGetFunctionArgumentsWithOnlyVariadicParameters(): void
    {
        $options = new Options([]);
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));

        $testFunction = static function (...$args): void {
        };

        $backtraceFrame = [
            'function' => 'testOnlyVariadicFunction',
            'args' => ['arg1', 'arg2', 'arg3'],
        ];

        $reflectionClass = new \ReflectionClass($frameBuilder);
        $getFunctionArgumentValuesMethod = $reflectionClass->getMethod('getFunctionArgumentValues');
        if (\PHP_VERSION_ID < 80100) {
            $getFunctionArgumentValuesMethod->setAccessible(true);
        }

        $reflectionFunction = new \ReflectionFunction($testFunction);

        $result = $getFunctionArgumentValuesMethod->invoke($frameBuilder, $reflectionFunction, $backtraceFrame['args']);

        $this->assertArrayHasKey('args', $result);
        $this->assertSame(['arg1', 'arg2', 'arg3'], $result['args']);
    }

    public function testGetFunctionArgumentsWithEmptyVariadicParameters(): void
    {
        $options = new Options([]);
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));

        $testFunction = static function (string $first, ...$rest): void {
        };

        $backtraceFrame = [
            'function' => 'testEmptyVariadicFunction',
            'args' => ['hello'],
        ];

        $reflectionClass = new \ReflectionClass($frameBuilder);
        $getFunctionArgumentValuesMethod = $reflectionClass->getMethod('getFunctionArgumentValues');
        if (\PHP_VERSION_ID < 80100) {
            $getFunctionArgumentValuesMethod->setAccessible(true);
        }

        $reflectionFunction = new \ReflectionFunction($testFunction);

        $result = $getFunctionArgumentValuesMethod->invoke($frameBuilder, $reflectionFunction, $backtraceFrame['args']);

        $this->assertSame('hello', $result['first']);

        $this->assertArrayHasKey('rest', $result);
        $this->assertSame([], $result['rest']);
    }

    public function testGetFunctionArgumentsWithNullValues(): void
    {
        $options = new Options([]);
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));

        $testFunction = static function (string $first, $second, ...$rest): void {
        };

        $backtraceFrame = [
            'function' => 'testNullFunction',
            'args' => ['hello', null, 'extra1', null, 'extra3'],
        ];

        $reflectionClass = new \ReflectionClass($frameBuilder);
        $getFunctionArgumentValuesMethod = $reflectionClass->getMethod('getFunctionArgumentValues');
        if (\PHP_VERSION_ID < 80100) {
            $getFunctionArgumentValuesMethod->setAccessible(true);
        }

        $reflectionFunction = new \ReflectionFunction($testFunction);

        $result = $getFunctionArgumentValuesMethod->invoke($frameBuilder, $reflectionFunction, $backtraceFrame['args']);

        $this->assertSame('hello', $result['first']);
        $this->assertNull($result['second']);

        $this->assertArrayHasKey('rest', $result);
        $this->assertSame(['extra1', null, 'extra3'], $result['rest']);
    }

    public function testGetFunctionArgumentsWithGapsInBacktraceArrayIndices(): void
    {
        $options = new Options([]);
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));

        $testFunction = static function (string $first, int $second, ...$rest): void {
        };

        $backtraceFrameArgs = [];
        $backtraceFrameArgs[0] = 'hello';      // first parameter
        $backtraceFrameArgs[1] = 42;           // second parameter
        $backtraceFrameArgs[3] = 'extra1';     // gap at index 2, starts variadic args
        $backtraceFrameArgs[5] = 'extra2';     // gap at index 4
        $backtraceFrameArgs[7] = 'extra3';     // gap at index 6

        $backtraceFrame = [
            'function' => 'testGapsFunction',
            'args' => $backtraceFrameArgs,
        ];

        $reflectionClass = new \ReflectionClass($frameBuilder);
        $getFunctionArgumentValuesMethod = $reflectionClass->getMethod('getFunctionArgumentValues');
        if (\PHP_VERSION_ID < 80100) {
            $getFunctionArgumentValuesMethod->setAccessible(true);
        }

        $reflectionFunction = new \ReflectionFunction($testFunction);

        $result = $getFunctionArgumentValuesMethod->invoke($frameBuilder, $reflectionFunction, $backtraceFrame['args']);

        $this->assertSame('hello', $result['first']);
        $this->assertSame(42, $result['second']);

        $this->assertArrayHasKey('rest', $result);
        $this->assertSame(['extra1', 'extra2', 'extra3'], $result['rest']);
    }

    public function testGetFunctionArgumentsWithNonFiniteFloatValues(): void
    {
        $options = new Options([]);
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));

        $backtraceFrame = [
            'function' => 'testNonFiniteFloatFunction',
            'args' => [\INF, -\INF, \NAN, 1e20, 1.0],
        ];

        $reflectionClass = new \ReflectionClass($frameBuilder);
        $getFunctionArgumentsMethod = $reflectionClass->getMethod('getFunctionArguments');
        if (\PHP_VERSION_ID < 80100) {
            $getFunctionArgumentsMethod->setAccessible(true);
        }

        $result = $getFunctionArgumentsMethod->invoke($frameBuilder, $backtraceFrame);

        $this->assertSame('INF', $result['param0']);
        $this->assertSame('-INF', $result['param1']);
        $this->assertSame('NAN', $result['param2']);
        $this->assertSame('1.0E+20', $result['param3']);
        $this->assertSame('1.0', $result['param4']);
    }

    /**
     * The arguments of a closure created in a class must not get the parameter names of that class's
     * `__call` or `__callStatic`.
     */
    public function testClosureArgumentsAreNotNamedAfterTheMagicCallMethodsOfItsClass(): void
    {
        $options = new Options();
        $frameBuilder = new FrameBuilder($options, new RepresentationSerializer($options));

        $object = new class {
            /**
             * @var bool
             */
            public $called = false;

            /**
             * @param mixed[] $parameters
             */
            public function __call(string $method, array $parameters): void
            {
            }

            /**
             * @param mixed[] $parameters
             */
            public static function __callStatic(string $method, array $parameters): void
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function getClosureFrame(): array
            {
                // The closure uses `$this`, so that it is bound to the object
                $closure = function (string $request, string $requestOptions): array {
                    $this->called = true;

                    return debug_backtrace()[0];
                };

                return $closure('foo', 'bar');
            }

            /**
             * @return array<string, mixed>
             */
            public static function getStaticClosureFrame(): array
            {
                $closure = static function (string $request, string $requestOptions): array {
                    return debug_backtrace()[0];
                };

                return $closure('foo', 'bar');
            }
        };

        foreach (['->' => $object->getClosureFrame(), '::' => $object::getStaticClosureFrame()] as $type => $backtraceFrame) {
            $this->assertArrayHasKey('class', $backtraceFrame);
            $this->assertSame($type, $backtraceFrame['type']);
            $this->assertStringContainsString('{closure', $backtraceFrame['function']);

            $frame = $frameBuilder->buildFromBacktraceFrame(__FILE__, __LINE__, $backtraceFrame);

            $this->assertSame(['param0' => 'foo', 'param1' => 'bar'], $frame->getVars());
        }
    }
}
