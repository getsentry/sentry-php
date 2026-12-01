<?php

declare(strict_types=1);

namespace Sentry\Tests\Profiling;

use PHPUnit\Framework\TestCase;
use Sentry\Client;
use Sentry\Context\OsContext;
use Sentry\Context\RuntimeContext;
use Sentry\Event;
use Sentry\EventId;
use Sentry\Options;
use Sentry\Profiling\Profile;
use Sentry\SentrySdk;
use Sentry\Tests\ClientReport\ClientReportAssertions;
use Sentry\Tests\StubTransport;

final class ProfileTest extends TestCase
{
    use ClientReportAssertions;

    /**
     * @dataProvider discardedProfileDataProvider
     */
    public function testGetFormattedDataRecordsDiscardedProfile(Event $event, ?array $excimerLog, float $startTimeStamp, string $expectedReason): void
    {
        SentrySdk::init()->bindClient(new Client(new Options([
            'send_client_reports' => true,
        ]), StubTransport::getInstance()));

        $profile = new Profile();
        $profile->setStartTimeStamp($startTimeStamp);
        if ($excimerLog !== null) {
            $profile->setExcimerLog($excimerLog);
        }

        $this->assertNull($profile->getFormattedData($event));
        $this->assertClientReports(['profile' => [$expectedReason => 1]]);
    }

    public static function discardedProfileDataProvider(): \Generator
    {
        $excimerLog = [
            [
                'trace' => [['file' => '/var/www/html/index.php', 'line' => 42]],
                'timestamp' => 0.001,
            ],
            [
                'trace' => [['file' => '/var/www/html/index.php', 'line' => 42]],
                'timestamp' => 0.002,
            ],
        ];

        yield 'Missing Excimer log' => [self::createValidTransaction(), null, 1677573660.0, 'insufficient_data'];

        $event = self::createValidTransaction();
        $event->setOsContext(null);

        yield 'Missing OS context' => [$event, $excimerLog, 1677573660.0, 'insufficient_data'];

        $event = self::createValidTransaction();
        $event->setRuntimeContext(null);

        yield 'Missing runtime context' => [$event, $excimerLog, 1677573660.0, 'insufficient_data'];

        $event = self::createValidTransaction();
        $event->setTransaction(null);

        yield 'Missing transaction name' => [$event, $excimerLog, 1677573660.0, 'insufficient_data'];

        $event = self::createValidTransaction();
        $event->setContext('trace', ['trace_id' => '']);

        yield 'Missing trace ID' => [$event, $excimerLog, 1677573660.0, 'insufficient_data'];

        yield 'Too long duration' => [
            self::createValidTransaction(),
            [
                $excimerLog[0],
                [
                    'trace' => [['file' => '/var/www/html/index.php', 'line' => 42]],
                    'timestamp' => 30.001,
                ],
            ],
            1677573660.0,
            'invalid',
        ];

        yield 'Too long duration ending in a blocking call' => [
            self::createValidTransaction(),
            [
                $excimerLog[0],
                [
                    'trace' => [['file' => '/var/www/html/index.php', 'line' => 42]],
                    'timestamp' => 60.0,
                    'event_count' => 6000,
                ],
            ],
            1677573660.0,
            'invalid',
        ];

        yield 'Too long duration with non-sequential array keys' => [
            self::createValidTransaction(),
            [
                2 => $excimerLog[0],
                5 => [
                    'trace' => [['file' => '/var/www/html/index.php', 'line' => 42]],
                    'timestamp' => 30.001,
                ],
            ],
            1677573660.0,
            'invalid',
        ];

        yield 'Invalid start time' => [self::createValidTransaction(), $excimerLog, \INF, 'invalid'];
    }

    /**
     * @requires extension excimer
     */
    public function testGetFormattedDataWithExcimerLog(): void
    {
        $profiler = new \ExcimerProfiler();
        $profiler->setEventType(\EXCIMER_REAL);
        $profiler->setPeriod(0.001);
        $profiler->start();

        $deadline = microtime(true) + 1.0;
        while ($profiler->getLog()->count() < 2 && microtime(true) < $deadline) {
            usleep(1000);
        }

        $profiler->stop();
        $excimerLog = $profiler->flush();

        $this->assertGreaterThanOrEqual(2, $excimerLog->count());

        $profile = new Profile();
        $profile->setStartTimeStamp(1677573660.0000);
        $profile->setExcimerLog($excimerLog);

        $formattedData = $profile->getFormattedData(self::createValidTransaction());

        $this->assertIsArray($formattedData);
        $this->assertCount($excimerLog->count(), $formattedData['profile']['samples']);
    }

    /**
     * @dataProvider formattedDataDataProvider
     */
    public function testGetFormattedData(Event $event, array $excimerLog, $expectedData, ?Options $options = null): void
    {
        $profile = new Profile($options);
        // 2022-02-28T09:41:00Z
        $profile->setStartTimeStamp(1677573660.0000);

        $profile->setExcimerLog($excimerLog);
        $profile->setEventId(new EventId('815e57b4bb134056ab1840919834689d'));

        $this->assertSame($expectedData, $profile->getFormattedData($event));
    }

    public static function formattedDataDataProvider(): \Generator
    {
        $event = Event::createTransaction(new EventId('fc9442f5aef34234bb22b9a615e30ccd'));
        $event->setRelease('1.0.0');
        $event->setEnvironment('dev');
        $event->setTransaction('GET /');
        $event->setContext('trace', [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => '566e3688a61d4bc8',
        ]);
        $event->setRuntimeContext(new RuntimeContext(
            'php',
            '8.2.3',
            'cli'
        ));
        $event->setOsContext(new OsContext(
            'macOS',
            '13.2.1',
            '22D68',
            'Darwin Kernel Version 22.2.0',
            'aarch64'
        ));

        $excimerLog = [
            [
                'trace' => [
                    [
                        'file' => '/var/www/html/index.php',
                        'line' => 42,
                    ],
                ],
                'timestamp' => 0.001,
            ],
            [
                'trace' => [
                    [
                        'file' => '/var/www/html/index.php',
                        'line' => 42,
                    ],
                ],
                'timestamp' => 0.002,
            ],
            [
                'trace' => [
                    [
                        'file' => '/var/www/html/index.php',
                        'line' => 42,
                    ],
                    [
                        'class' => 'Function',
                        'function' => 'doStuff',
                        'file' => '/var/www/html/function.php',
                        'line' => 84,
                    ],
                ],
                'timestamp' => 0.003,
            ],
            [
                'trace' => [
                    [
                        'file' => '/var/www/html/index.php',
                        'line' => 42,
                    ],
                    [
                        'class' => 'Function',
                        'function' => 'doStuff',
                        'file' => '/var/www/html/function.php',
                        'line' => 84,
                    ],
                    [
                        'class' => 'Class\Something',
                        'function' => 'run',
                        'file' => '/var/www/html/class.php',
                        'line' => 42,
                    ],
                    [
                        'function' => '{closure}',
                        'file' => '/var/www/html/index.php',
                        'line' => 126,
                    ],
                ],
                'timestamp' => 0.004,
            ],
        ];

        yield [
            $event,
            $excimerLog,
            [
                'device' => [
                    'architecture' => 'aarch64',
                ],
                'event_id' => '815e57b4bb134056ab1840919834689d',
                'os' => [
                    'name' => 'macOS',
                    'version' => '13.2.1',
                    'build_number' => '22D68',
                ],
                'platform' => 'php',
                'release' => '1.0.0',
                'environment' => 'dev',
                'runtime' => [
                    'name' => 'php',
                    'sapi' => 'cli',
                    'version' => '8.2.3',
                ],
                'timestamp' => '2023-02-28T08:41:00.000+00:00',
                'transaction' => [
                    'id' => 'fc9442f5aef34234bb22b9a615e30ccd',
                    'name' => 'GET /',
                    'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                    'active_thread_id' => '0',
                ],
                'version' => '1',
                'profile' => [
                    'frames' => [
                        [
                            'filename' => '/var/www/html/index.php',
                            'abs_path' => '/var/www/html/index.php',
                            'module' => null,
                            'function' => '/var/www/html/index.php',
                            'lineno' => 42,
                        ],
                        [
                            'filename' => '/var/www/html/function.php',
                            'abs_path' => '/var/www/html/function.php',
                            'module' => 'Function',
                            'function' => 'Function::doStuff',
                            'lineno' => 84,
                        ],
                        [
                            'filename' => '/var/www/html/class.php',
                            'abs_path' => '/var/www/html/class.php',
                            'module' => 'Class\Something',
                            'function' => 'Class\Something::run',
                            'lineno' => 42,
                        ],
                        [
                            'filename' => '/var/www/html/index.php',
                            'abs_path' => '/var/www/html/index.php',
                            'module' => null,
                            'function' => '{closure}',
                            'lineno' => 126,
                        ],
                    ],
                    'samples' => [
                        [
                            'stack_id' => 0,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 1000000,
                        ],
                        [
                            'stack_id' => 0,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 2000000,
                        ],
                        [
                            'stack_id' => 1,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 3000000,
                        ],
                        [
                            'stack_id' => 2,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 4000000,
                        ],
                    ],
                    'stacks' => [
                        [
                            0,
                        ],
                        [
                            0,
                            1,
                        ],
                        [
                            0,
                            1,
                            2,
                            3,
                        ],
                    ],
                ],
            ],
        ];

        yield [
            $event,
            $excimerLog,
            [
                'device' => [
                    'architecture' => 'aarch64',
                ],
                'event_id' => '815e57b4bb134056ab1840919834689d',
                'os' => [
                    'name' => 'macOS',
                    'version' => '13.2.1',
                    'build_number' => '22D68',
                ],
                'platform' => 'php',
                'release' => '1.0.0',
                'environment' => 'dev',
                'runtime' => [
                    'name' => 'php',
                    'sapi' => 'cli',
                    'version' => '8.2.3',
                ],
                'timestamp' => '2023-02-28T08:41:00.000+00:00',
                'transaction' => [
                    'id' => 'fc9442f5aef34234bb22b9a615e30ccd',
                    'name' => 'GET /',
                    'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                    'active_thread_id' => '0',
                ],
                'version' => '1',
                'profile' => [
                    'frames' => [
                        [
                            'filename' => '/index.php',
                            'abs_path' => '/var/www/html/index.php',
                            'module' => null,
                            'function' => '/index.php',
                            'lineno' => 42,
                        ],
                        [
                            'filename' => '/function.php',
                            'abs_path' => '/var/www/html/function.php',
                            'module' => 'Function',
                            'function' => 'Function::doStuff',
                            'lineno' => 84,
                        ],
                        [
                            'filename' => '/class.php',
                            'abs_path' => '/var/www/html/class.php',
                            'module' => 'Class\Something',
                            'function' => 'Class\Something::run',
                            'lineno' => 42,
                        ],
                        [
                            'filename' => '/index.php',
                            'abs_path' => '/var/www/html/index.php',
                            'module' => null,
                            'function' => '{closure}',
                            'lineno' => 126,
                        ],
                    ],
                    'samples' => [
                        [
                            'stack_id' => 0,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 1000000,
                        ],
                        [
                            'stack_id' => 0,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 2000000,
                        ],
                        [
                            'stack_id' => 1,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 3000000,
                        ],
                        [
                            'stack_id' => 2,
                            'thread_id' => '0',
                            'elapsed_since_start_ns' => 4000000,
                        ],
                    ],
                    'stacks' => [
                        [
                            0,
                        ],
                        [
                            0,
                            1,
                        ],
                        [
                            0,
                            1,
                            2,
                            3,
                        ],
                    ],
                ],
            ],
            new Options([
                'prefixes' => ['/var/www/html'],
            ]),
        ];

        yield 'Too little samples' => [
            $event,
            [
                [
                    'trace' => [
                        [
                            'file' => 'index.php',
                            'line' => 42,
                        ],
                    ],
                    'timestamp' => 0.001,
                ],
            ],
            null,
        ];

        yield 'Too long duration' => [
            $event,
            [
                [
                    'trace' => [
                        [
                            'file' => '/var/www/html/index.php',
                            'line' => 42,
                        ],
                    ],
                    'timestamp' => 15.000,
                ],
                [
                    'trace' => [
                        [
                            'file' => '/var/www/html/index.php',
                            'line' => 42,
                        ],
                        [
                            'class' => 'Function',
                            'function' => 'doStuff',
                            'file' => '/var/www/html/function.php',
                            'line' => 84,
                        ],
                    ],
                    'timestamp' => 30.001,
                ],
            ],
            null,
        ];
    }

    private static function createValidTransaction(): Event
    {
        $event = Event::createTransaction();
        $event->setTransaction('GET /');
        $event->setContext('trace', [
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => '566e3688a61d4bc8',
        ]);
        $event->setRuntimeContext(new RuntimeContext('php', '8.2.3', 'cli'));
        $event->setOsContext(new OsContext('macOS', '13.2.1', '22D68', 'Darwin Kernel Version 22.2.0', 'aarch64'));

        return $event;
    }
}
