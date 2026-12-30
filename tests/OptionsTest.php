<?php

declare(strict_types=1);

namespace Sentry\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sentry\ClientBuilder;
use Sentry\DataCollection\DataCollectionOptions;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\Dsn;
use Sentry\Event;
use Sentry\HttpClient\HttpClient;
use Sentry\Options;
use Sentry\OptionsResolver;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Transport\HttpTransport;

final class OptionsTest extends TestCase
{
    /**
     * @var int
     */
    private $errorReportingOnSetUp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->errorReportingOnSetUp = error_reporting();
        StubLogger::$logs = [];
    }

    protected function tearDown(): void
    {
        error_reporting($this->errorReportingOnSetUp);

        parent::tearDown();
    }

    /**
     * @group legacy
     *
     * @dataProvider optionsDataProvider
     */
    public function testConstructor(
        string $option,
        $value,
        string $getterMethod,
        ?string $setterMethod
    ): void {
        $options = new Options([$option => $value]);

        $this->assertEquals($value, $options->$getterMethod());
    }

    /**
     * @group legacy
     *
     * @dataProvider optionsWithSettersDataProvider
     */
    public function testGettersAndSetters(
        string $option,
        $value,
        string $getterMethod,
        ?string $setterMethod
    ): void {
        $options = new Options();

        if ($setterMethod !== null) {
            $options->$setterMethod($value);
        }

        $this->assertEquals($value, $options->$getterMethod());
    }

    public static function optionsDataProvider(): \Generator
    {
        yield [
            'org_id',
            1,
            'getOrgId',
            'setOrgId',
        ];

        yield [
            'prefixes',
            ['foo', 'bar'],
            'getPrefixes',
            'setPrefixes',
        ];

        yield [
            'sample_rate',
            0.5,
            'getSampleRate',
            'setSampleRate',
        ];

        yield [
            'log_flush_threshold',
            10,
            'getLogFlushThreshold',
            'setLogFlushThreshold',
        ];

        yield [
            'log_flush_threshold',
            null,
            'getLogFlushThreshold',
            'setLogFlushThreshold',
        ];

        yield [
            'metric_flush_threshold',
            10,
            'getMetricFlushThreshold',
            'setMetricFlushThreshold',
        ];

        yield [
            'metric_flush_threshold',
            null,
            'getMetricFlushThreshold',
            'setMetricFlushThreshold',
        ];

        yield [
            'span_flush_threshold',
            10,
            'getSpanFlushThreshold',
            'setSpanFlushThreshold',
        ];

        yield [
            'traces_sample_rate',
            0.5,
            'getTracesSampleRate',
            'setTracesSampleRate',
        ];

        yield [
            'traces_sample_rate',
            null,
            'getTracesSampleRate',
            'setTracesSampleRate',
        ];

        yield [
            'traces_sampler',
            static function (): void {},
            'getTracesSampler',
            'setTracesSampler',
        ];

        yield [
            'trace_lifecycle',
            'stream',
            'getTraceLifecycle',
            'setTraceLifecycle',
        ];

        yield [
            'profiles_sample_rate',
            0.5,
            'getProfilesSampleRate',
            'setProfilesSampleRate',
        ];

        yield [
            'profiles_sampler',
            static function (): void {},
            'getProfilesSampler',
            'setProfilesSampler',
        ];

        yield [
            'profile_session_sample_rate',
            0.5,
            'getProfileSessionSampleRate',
            'setProfileSessionSampleRate',
        ];

        yield [
            'profile_lifecycle',
            'trace',
            'getProfileLifecycle',
            'setProfileLifecycle',
        ];

        yield [
            'profiler_factory',
            static function (): void {},
            'getProfilerFactory',
            'setProfilerFactory',
        ];

        yield [
            'attach_stacktrace',
            false,
            'shouldAttachStacktrace',
            'setAttachStacktrace',
        ];

        yield [
            'environment',
            'foo',
            'getEnvironment',
            'setEnvironment',
        ];

        yield [
            'in_app_exclude',
            ['foo', 'bar'],
            'getInAppExcludedPaths',
            'setInAppExcludedPaths',
        ];

        yield [
            'in_app_include',
            ['foo', 'bar'],
            'getInAppIncludedPaths',
            'setInAppIncludedPaths',
        ];

        yield [
            'logger',
            new NullLogger(),
            'getLogger',
            'setLogger',
        ];

        yield [
            'spotlight',
            true,
            'isSpotlightEnabled',
            'enableSpotlight',
        ];

        yield [
            'release',
            'dev',
            'getRelease',
            'setRelease',
        ];

        yield [
            'dsn',
            Dsn::createFromString('http://public:secret@example.com/sentry/1'),
            'getDsn',
            null,
        ];

        yield [
            'server_name',
            'foo',
            'getServerName',
            'setServerName',
        ];

        yield [
            'tags',
            ['foo', 'bar'],
            'getTags',
            'setTags',
        ];

        yield [
            'error_types',
            0,
            'getErrorTypes',
            'setErrorTypes',
        ];

        yield [
            'max_breadcrumbs',
            50,
            'getMaxBreadcrumbs',
            'setMaxBreadcrumbs',
        ];

        yield [
            'ignore_exceptions',
            ['foo', 'bar'],
            'getIgnoreExceptions',
            'setIgnoreExceptions',
        ];

        yield [
            'ignore_spans',
            ['GET /health', ['name' => '/^SELECT /', 'attributes' => ['db.system' => 'mysql']]],
            'getIgnoreSpans',
            'setIgnoreSpans',
        ];

        yield [
            'ignore_transactions',
            ['foo', 'bar'],
            'getIgnoreTransactions',
            'setIgnoreTransactions',
        ];

        yield [
            'trace_ignore_status_codes',
            [404, [500, 599]],
            'getTraceIgnoreStatusCodes',
            'setTraceIgnoreStatusCodes',
        ];

        yield [
            'before_send',
            static function (): void {},
            'getBeforeSendCallback',
            'setBeforeSendCallback',
        ];

        yield [
            'before_send_transaction',
            static function (): void {},
            'getBeforeSendTransactionCallback',
            'setBeforeSendTransactionCallback',
        ];

        yield [
            'before_send_check_in',
            static function (): void {},
            'getBeforeSendCheckInCallback',
            'setBeforeSendCheckInCallback',
        ];

        yield [
            'before_send_log',
            static function (): void {},
            'getBeforeSendLogCallback',
            'setBeforeSendLogCallback',
        ];

        yield [
            'before_send_metric',
            static function (): void {},
            'getBeforeSendMetricCallback',
            'setBeforeSendMetricCallback',
        ];

        yield [
            'before_send_span',
            static function (): void {},
            'getBeforeSendSpanCallback',
            'setBeforeSendSpanCallback',
        ];

        yield [
            'trace_propagation_targets',
            ['www.example.com'],
            'getTracePropagationTargets',
            'setTracePropagationTargets',
        ];

        yield [
            'strict_trace_continuation',
            true,
            'isStrictTraceContinuationEnabled',
            'enableStrictTraceContinuation',
        ];

        yield [
            'before_breadcrumb',
            static function (): void {},
            'getBeforeBreadcrumbCallback',
            'setBeforeBreadcrumbCallback',
        ];

        yield [
            'send_client_reports',
            true,
            'shouldSendClientReports',
            'setSendClientReports',
        ];

        yield [
            'data_collection',
            (new DataCollectionOptions())->setUserInfo(false),
            'getDataCollection',
            'setDataCollection',
        ];

        yield [
            'default_integrations',
            false,
            'hasDefaultIntegrations',
            'setDefaultIntegrations',
        ];

        yield [
            'integrations',
            static function (array $integrations): array {
                return $integrations;
            },
            'getIntegrations',
            'setIntegrations',
        ];

        yield [
            'max_value_length',
            50,
            'getMaxValueLength',
            'setMaxValueLength',
        ];

        yield [
            'max_value_length',
            null,
            'getMaxValueLength',
            'setMaxValueLength',
        ];

        yield [
            'max_breadth',
            10,
            'getMaxBreadth',
            'setMaxBreadth',
        ];

        yield [
            'transport',
            new HttpTransport(new Options(), new HttpClient('foo', 'bar'), new PayloadSerializer(new Options())),
            'getTransport',
            'setTransport',
        ];

        yield [
            'http_client',
            new HttpClient('foo', 'bar'),
            'getHttpClient',
            'setHttpClient',
        ];

        yield [
            'http_proxy',
            '127.0.0.1',
            'getHttpProxy',
            'setHttpProxy',
        ];

        yield [
            'http_proxy_authentication',
            'username:password',
            'getHttpProxyAuthentication',
            'setHttpProxyAuthentication',
        ];

        yield [
            'http_timeout',
            1,
            'getHttpTimeout',
            'setHttpTimeout',
        ];

        yield [
            'http_timeout',
            1.2,
            'getHttpTimeout',
            'setHttpTimeout',
        ];

        yield [
            'http_timeout',
            0.2,
            'getHttpTimeout',
            'setHttpTimeout',
        ];

        yield [
            'http_connect_timeout',
            1,
            'getHttpConnectTimeout',
            'setHttpConnectTimeout',
        ];

        yield [
            'http_connect_timeout',
            1.2,
            'getHttpConnectTimeout',
            'setHttpConnectTimeout',
        ];

        yield [
            'http_connect_timeout',
            0.2,
            'getHttpConnectTimeout',
            'setHttpConnectTimeout',
        ];

        yield [
            'http_ssl_verify_peer',
            false,
            'getHttpSslVerifyPeer',
            'setHttpSslVerifyPeer',
        ];

        yield [
            'http_ssl_native_ca',
            true,
            'getHttpSslNativeCa',
            'setHttpSslNativeCa',
        ];

        yield [
            'http_compression',
            false,
            'isHttpCompressionEnabled',
            'setEnableHttpCompression',
        ];

        yield [
            'http_enable_curl_share_handle',
            false,
            'isShareHandleEnabled',
            'setEnableShareHandle',
        ];

        yield [
            'capture_silenced_errors',
            true,
            'shouldCaptureSilencedErrors',
            'setCaptureSilencedErrors',
        ];

        yield [
            'max_request_body_size',
            'small',
            'getMaxRequestBodySize',
            'setMaxRequestBodySize',
        ];

        yield [
            'class_serializers',
            [\stdClass::class => static function (\stdClass $value): array {
                return ['value' => $value];
            }],
            'getClassSerializers',
            'setClassSerializers',
        ];
    }

    public static function optionsWithSettersDataProvider(): \Generator
    {
        foreach (self::optionsDataProvider() as $testCase) {
            if ($testCase[3] !== null) {
                yield $testCase;
            }
        }
    }

    public function testAllOptionsAreCoveredByOptionsDataProvider(): void
    {
        $configuredOptions = array_keys(self::getResolvedOptions(new Options()));
        $testedOptions = [];

        foreach (self::optionsDataProvider() as $testCase) {
            $testedOptions[] = $testCase[0];
        }

        $testedOptions = array_values(array_unique($testedOptions));

        sort($configuredOptions);
        sort($testedOptions);

        $this->assertSame($configuredOptions, $testedOptions);
    }

    /**
     * @backupGlobals enabled
     */
    public function testDefaultOptionValues(): void
    {
        unset(
            $_SERVER['SENTRY_DSN'],
            $_SERVER['SENTRY_ENVIRONMENT'],
            $_SERVER['SENTRY_RELEASE'],
            $_SERVER['SENTRY_SPOTLIGHT'],
            $_SERVER['AWS_LAMBDA_FUNCTION_VERSION']
        );

        $prefixes = array_map(static function (string $prefix): string {
            $absolutePath = @realpath($prefix);

            return $absolutePath === false ? $prefix : $absolutePath;
        }, array_filter(explode(\PATH_SEPARATOR, get_include_path() ?: '')));

        $actual = self::getResolvedOptions(new Options());
        $callbackOptions = [
            'before_send',
            'before_send_transaction',
            'before_send_check_in',
            'before_send_log',
            'before_send_metric',
            'before_breadcrumb',
        ];

        foreach ($callbackOptions as $callbackOption) {
            $this->assertInstanceOf(\Closure::class, $actual[$callbackOption]);
            $actual[$callbackOption] = \Closure::class;
        }

        $this->assertInstanceOf(DataCollectionOptions::class, $actual['data_collection']);
        $actual['data_collection'] = DataCollectionOptions::class;

        $expected = [
            'integrations' => [],
            'default_integrations' => true,
            'prefixes' => $prefixes,
            'sample_rate' => 1,
            'log_flush_threshold' => null,
            'metric_flush_threshold' => null,
            'span_flush_threshold' => 1000,
            'traces_sample_rate' => null,
            'traces_sampler' => null,
            'trace_lifecycle' => 'static',
            'profiles_sample_rate' => null,
            'profiles_sampler' => null,
            'profile_session_sample_rate' => null,
            'profile_lifecycle' => 'manual',
            'profiler_factory' => null,
            'attach_stacktrace' => false,
            'environment' => null,
            'logger' => null,
            'spotlight' => false,
            'release' => null,
            'dsn' => null,
            'org_id' => null,
            'server_name' => gethostname(),
            'ignore_exceptions' => [],
            'ignore_spans' => [],
            'ignore_transactions' => [],
            'trace_ignore_status_codes' => [301, [305, 399], [401, 404]],
            'before_send' => \Closure::class,
            'before_send_transaction' => \Closure::class,
            'before_send_check_in' => \Closure::class,
            'before_send_log' => \Closure::class,
            'before_send_metric' => \Closure::class,
            'before_send_span' => null,
            'trace_propagation_targets' => null,
            'strict_trace_continuation' => false,
            'tags' => [],
            'error_types' => null,
            'max_breadcrumbs' => Options::DEFAULT_MAX_BREADCRUMBS,
            'before_breadcrumb' => \Closure::class,
            'in_app_exclude' => [],
            'in_app_include' => [],
            'send_client_reports' => false,
            'data_collection' => DataCollectionOptions::class,
            'max_value_length' => null,
            'max_breadth' => null,
            'transport' => null,
            'http_client' => null,
            'http_proxy' => null,
            'http_proxy_authentication' => null,
            'http_connect_timeout' => Options::DEFAULT_HTTP_CONNECT_TIMEOUT,
            'http_timeout' => Options::DEFAULT_HTTP_TIMEOUT,
            'http_ssl_verify_peer' => true,
            'http_ssl_native_ca' => false,
            'http_compression' => true,
            'http_enable_curl_share_handle' => true,
            'capture_silenced_errors' => false,
            'max_request_body_size' => 'medium',
            'class_serializers' => [],
        ];

        ksort($actual);
        ksort($expected);

        $this->assertSame($expected, $actual);
    }

    /**
     * @backupGlobals enabled
     */
    public function testAllDefaultValuesPassValidation(): void
    {
        unset(
            $_SERVER['SENTRY_DSN'],
            $_SERVER['SENTRY_ENVIRONMENT'],
            $_SERVER['SENTRY_RELEASE'],
            $_SERVER['SENTRY_SPOTLIGHT'],
            $_SERVER['AWS_LAMBDA_FUNCTION_VERSION']
        );

        $resolver = new RecordingOptionsResolver();
        self::configureOptions(new Options(), $resolver);
        $logger = StubLogger::getInstance();

        $resolver->resolve($resolver->getConfiguredDefaults(), $logger);

        $this->assertSame([], StubLogger::$logs);
    }

    public function testInitDocblockDocumentsAllConfiguredOptions(): void
    {
        $resolver = new RecordingOptionsResolver();
        self::configureOptions(new Options(), $resolver);

        $expectedOptions = array_keys($resolver->getConfiguredDefaults());
        sort($expectedOptions);

        $dataCollectionResolver = new RecordingOptionsResolver();
        self::configureDataCollectionOptions(new DataCollectionOptions(), $dataCollectionResolver);

        $expectedDataCollectionOptions = array_keys($dataCollectionResolver->getConfiguredDefaults());
        sort($expectedDataCollectionOptions);

        $docComment = (new \ReflectionFunction('Sentry\\init'))->getDocComment();
        $this->assertIsString($docComment);

        $documentedOptions = [];
        $documentedDataCollectionOptions = [];
        $inOptionsShape = false;
        $inDataCollectionShape = false;
        $depth = 0;

        foreach (preg_split('/\R/', $docComment) ?: [] as $line) {
            if (!$inOptionsShape) {
                if (preg_match('/@param\s+array\{/', $line) === 1) {
                    $inOptionsShape = true;
                    $depth = substr_count($line, '{') - substr_count($line, '}');
                }

                continue;
            }

            if ($depth === 1 && preg_match('/^\s*\*\s+([a-z0-9_]+)\?:/', $line, $matches) === 1) {
                $documentedOptions[] = $matches[1];
                $inDataCollectionShape = $matches[1] === 'data_collection';
            } elseif ($inDataCollectionShape && $depth === 2 && preg_match('/^\s*\*\s+([a-z0-9_]+)\?:/', $line, $matches) === 1) {
                $documentedDataCollectionOptions[] = $matches[1];
            }

            $depth += substr_count($line, '{') - substr_count($line, '}');

            if ($depth < 2) {
                $inDataCollectionShape = false;
            }

            if ($depth <= 0) {
                break;
            }
        }

        $this->assertTrue($inOptionsShape);
        $this->assertSame(0, $depth);
        $this->assertSame(array_values(array_unique($documentedOptions)), $documentedOptions);
        $this->assertSame(array_values(array_unique($documentedDataCollectionOptions)), $documentedDataCollectionOptions);

        sort($documentedOptions);
        sort($documentedDataCollectionOptions);

        $this->assertSame($expectedOptions, $documentedOptions);
        $this->assertSame($expectedDataCollectionOptions, $documentedDataCollectionOptions);
    }

    public function testDataCollectionOptionNormalizesNestedArray(): void
    {
        $dataCollection = (new Options([
            'data_collection' => [
                'user_info' => false,
                'http_headers' => [
                    'request' => ['mode' => 'off'],
                ],
                'http_bodies' => ['incomingRequest', 'outgoingResponse'],
                'url_query_params' => ['terms' => ['private']],
                'gen_ai' => ['outputs' => false],
                'database_query_data' => false,
                'queues' => false,
                'stack_frame_variables' => ['mode' => 'allowList', 'terms' => ['request_id']],
            ],
        ]))->getDataCollection();

        $this->assertInstanceOf(DataCollectionOptions::class, $dataCollection);
        $this->assertFalse($dataCollection->shouldCollectUserInfo());
        $this->assertEquals(KeyValueCollectionBehavior::off(), $dataCollection->getHttpHeaders()['request']);
        $this->assertEquals(KeyValueCollectionBehavior::denyList(), $dataCollection->getHttpHeaders()['response']);
        $this->assertSame([HttpMessageType::incomingRequest(), HttpMessageType::outgoingResponse()], $dataCollection->getHttpBodies());
        $this->assertEquals(KeyValueCollectionBehavior::denyList(['private']), $dataCollection->getUrlQueryParams());
        $this->assertSame(['inputs' => true, 'outputs' => false], $dataCollection->getGenAi());
        $this->assertFalse($dataCollection->shouldCollectDatabaseQueryData());
        $this->assertFalse($dataCollection->shouldCollectQueues());
        $this->assertEquals(KeyValueCollectionBehavior::allowList(['request_id']), $dataCollection->getStackFrameVariables());
    }

    public function testDataCollectionOptionPreservesObjectIdentityAndCanBeUpdatedThroughGetter(): void
    {
        $dataCollection = (new DataCollectionOptions())->setUserInfo(false);
        $options = new Options(['data_collection' => $dataCollection]);

        $this->assertSame($dataCollection, $options->getDataCollection());
        $resolvedDataCollection = $options->getDataCollection();
        $resolvedDataCollection->setFrameContextLines(0);
        $this->assertSame(0, $dataCollection->getFrameContextLines());
    }

    /**
     * @dataProvider dsnOptionDataProvider
     */
    public function testDsnOption($value, ?Dsn $expectedDsnAsObject): void
    {
        $options = new Options(['dsn' => $value]);

        $this->assertEquals($expectedDsnAsObject, $options->getDsn());
    }

    public static function dsnOptionDataProvider(): \Generator
    {
        yield [
            'http://public:secret@example.com/sentry/1',
            Dsn::createFromString('http://public:secret@example.com/sentry/1'),
        ];

        yield [
            Dsn::createFromString('http://public:secret@example.com/sentry/1'),
            Dsn::createFromString('http://public:secret@example.com/sentry/1'),
        ];

        yield [
            null,
            null,
        ];

        yield [
            'null',
            null,
        ];

        yield [
            '(null)',
            null,
        ];

        yield [
            false,
            null,
        ];

        yield [
            'false',
            null,
        ];

        yield [
            '(false)',
            null,
        ];

        yield [
            '',
            null,
        ];

        yield [
            'empty',
            null,
        ];

        yield [
            '(empty)',
            null,
        ];
    }

    /**
     * @dataProvider dsnOptionInvalidValueDataProvider
     */
    public function testDsnOptionInvalidValueFallsBackToDefault($value): void
    {
        $options = new Options(['dsn' => $value]);

        $this->assertNull($options->getDsn());
    }

    public static function dsnOptionInvalidValueDataProvider(): \Generator
    {
        yield '"true" is not a valid DSN' => [
            true,
        ];

        yield '"foo" is not a valid DSN' => [
            'foo',
        ];
    }

    /**
     * @dataProvider excludedPathProviders
     */
    public function testExcludedAppPathsPathRegressionWithFileName(string $value, string $expected): void
    {
        $configuration = new Options(['in_app_exclude' => [$value]]);

        $this->assertSame([$expected], $configuration->getInAppExcludedPaths());
    }

    public function excludedPathProviders(): array
    {
        return [
            ['some/path', 'some/path'],
            ['some/specific/file.php', 'some/specific/file.php'],
            [__DIR__, __DIR__],
            [__FILE__, __FILE__],
        ];
    }

    /**
     * @dataProvider includedPathProviders
     */
    public function testIncludedAppPathsOverrideExcludedAppPaths(string $value, string $expected): void
    {
        $configuration = new Options(['in_app_include' => [$value]]);

        $this->assertSame([$expected], $configuration->getInAppIncludedPaths());
    }

    public function includedPathProviders(): array
    {
        return [
            ['some/path', 'some/path'],
            ['some/specific/file.php', 'some/specific/file.php'],
            [__DIR__, __DIR__],
            [__FILE__, __FILE__],
        ];
    }

    /**
     * @dataProvider maxBreadcrumbsOptionIsValidatedCorrectlyDataProvider
     */
    public function testMaxBreadcrumbsOptionIsValidatedCorrectly($value, int $expectedValue): void
    {
        $options = new Options(['max_breadcrumbs' => $value]);

        $this->assertSame($expectedValue, $options->getMaxBreadcrumbs());
    }

    public static function maxBreadcrumbsOptionIsValidatedCorrectlyDataProvider(): array
    {
        return [
            [-1, Options::DEFAULT_MAX_BREADCRUMBS],
            [0, 0],
            [1, 1],
            [Options::DEFAULT_MAX_BREADCRUMBS, Options::DEFAULT_MAX_BREADCRUMBS],
            [Options::DEFAULT_MAX_BREADCRUMBS + 1, Options::DEFAULT_MAX_BREADCRUMBS + 1],
            ['string', Options::DEFAULT_MAX_BREADCRUMBS],
            ['1', Options::DEFAULT_MAX_BREADCRUMBS],
        ];
    }

    /**
     * @dataProvider traceIgnoreStatusCodesOptionValidatesInputValueDataProvider
     */
    public function testTraceIgnoreStatusCodesOptionValidatesInputValue(array $value, array $expectedValue): void
    {
        $options = new Options(['trace_ignore_status_codes' => $value]);

        $this->assertSame($expectedValue, $options->getTraceIgnoreStatusCodes());
    }

    public static function traceIgnoreStatusCodesOptionValidatesInputValueDataProvider(): \Generator
    {
        $default = [301, [305, 399], [401, 404]];

        yield 'Status codes and ranges' => [
            [404, [500, 599]],
            [404, [500, 599]],
        ];

        yield 'Single status code range' => [
            [[404, 404]],
            [[404, 404]],
        ];

        yield 'String status code' => [
            ['404'],
            $default,
        ];

        yield 'Range with more than two elements' => [
            [[400, 450, 499]],
            $default,
        ];

        yield 'Range with a single element' => [
            [[400]],
            $default,
        ];

        yield 'Range with non-integer bounds' => [
            [['400', '499']],
            $default,
        ];

        yield 'Range with lower bound greater than upper bound' => [
            [[599, 500]],
            $default,
        ];

        yield 'Range with string keys' => [
            [['min' => 500, 'max' => 599]],
            $default,
        ];
    }

    /**
     * @dataProvider ignoreSpansOptionValidatesInputValueDataProvider
     *
     * @param mixed                                                                 $value
     * @param array<string|array{name?: string, attributes?: array<string, mixed>}> $expectedValue
     */
    public function testIgnoreSpansOptionValidatesInputValue($value, array $expectedValue): void
    {
        $options = new Options(['ignore_spans' => $value]);

        $this->assertSame($expectedValue, $options->getIgnoreSpans());
    }

    public static function ignoreSpansOptionValidatesInputValueDataProvider(): \Generator
    {
        yield 'String patterns' => [
            ['GET /health', '/^OPTIONS /i'],
            ['GET /health', '/^OPTIONS /i'],
        ];

        yield 'Name and attribute rules' => [
            [
                ['name' => 'GET /health'],
                ['attributes' => ['sentry.op' => 'db.sql.query', 'db.cached' => true]],
                ['name' => '/^SELECT /i', 'attributes' => ['db.system' => 'mysql']],
            ],
            [
                ['name' => 'GET /health'],
                ['attributes' => ['sentry.op' => 'db.sql.query', 'db.cached' => true]],
                ['name' => '/^SELECT /i', 'attributes' => ['db.system' => 'mysql']],
            ],
        ];

        yield 'Non-array value' => [
            'GET /health',
            [],
        ];

        yield 'Non-string and non-array entry' => [
            [123],
            [],
        ];

        yield 'Empty array rule' => [
            [[]],
            [],
        ];

        yield 'Unknown rule key' => [
            [['op' => 'http.client']],
            [],
        ];

        yield 'Non-string name' => [
            [['name' => 123]],
            [],
        ];

        yield 'Empty attributes array' => [
            [['attributes' => []]],
            [],
        ];

        yield 'Non-array attributes' => [
            [['attributes' => 'db.system']],
            [],
        ];

        yield 'Non-string attribute key' => [
            [['attributes' => ['mysql']]],
            [],
        ];

        yield 'Associative rule instead of list of rules' => [
            ['name' => 'GET /health'],
            [],
        ];
    }

    /**
     * @dataProvider maxValueLengthOptionValidatesInputValueDataProvider
     */
    public function testMaxValueLengthOptionValidatesInputValue($value, ?int $expectedValue): void
    {
        $options = new Options(['max_value_length' => $value]);

        $this->assertSame($expectedValue, $options->getMaxValueLength());
    }

    public static function maxValueLengthOptionValidatesInputValueDataProvider(): \Generator
    {
        yield [null, null];
        yield [1, 1];
        yield [10, 10];
        yield [1024, 1024];
        yield [0, null];
        yield [-1, null];
        yield ['string', null];
        yield ['10', null];
    }

    /**
     * @dataProvider maxBreadthOptionValidatesInputValueDataProvider
     */
    public function testMaxBreadthOptionValidatesInputValue(?int $value, ?int $expectedValue): void
    {
        $options = new Options(['max_breadth' => $value]);

        $this->assertSame($expectedValue, $options->getMaxBreadth());
    }

    public static function maxBreadthOptionValidatesInputValueDataProvider(): \Generator
    {
        yield [null, null];
        yield [1, 1];
        yield [10, 10];
        yield [0, null];
        yield [-1, null];
    }

    /**
     * @dataProvider logFlushThresholdOptionIsValidatedCorrectlyDataProvider
     */
    public function testLogFlushThresholdOptionIsValidatedCorrectly($value, ?int $expectedValue): void
    {
        $options = new Options(['log_flush_threshold' => $value]);

        $this->assertSame($expectedValue, $options->getLogFlushThreshold());
    }

    public static function logFlushThresholdOptionIsValidatedCorrectlyDataProvider(): array
    {
        return [
            [-1, null],
            [0, null],
            [1, 1],
            [10, 10],
            [null, null],
            ['string', null],
            ['1', null],
        ];
    }

    /**
     * @dataProvider metricFlushThresholdOptionIsValidatedCorrectlyDataProvider
     */
    public function testMetricFlushThresholdOptionIsValidatedCorrectly($value, ?int $expectedValue): void
    {
        $options = new Options(['metric_flush_threshold' => $value]);

        $this->assertSame($expectedValue, $options->getMetricFlushThreshold());
    }

    public static function metricFlushThresholdOptionIsValidatedCorrectlyDataProvider(): array
    {
        return [
            [-1, null],
            [0, null],
            [1, 1],
            [10, 10],
            [null, null],
            ['string', null],
            ['1', null],
        ];
    }

    /**
     * @dataProvider spanFlushThresholdOptionIsValidatedCorrectlyDataProvider
     */
    public function testSpanFlushThresholdOptionIsValidatedCorrectly($value, int $expectedValue): void
    {
        $options = new Options(['span_flush_threshold' => $value]);

        $this->assertSame($expectedValue, $options->getSpanFlushThreshold());
    }

    public static function spanFlushThresholdOptionIsValidatedCorrectlyDataProvider(): array
    {
        return [
            [-1, 1000],
            [0, 1000],
            [1, 1],
            [5000, 5000],
            [null, 1000],
            ['1', 1000],
        ];
    }

    public function testTagsAreValidatedAndReplacedAsOneAssociativeArray(): void
    {
        $options = new Options([
            'tags' => [
                'environment' => 'production',
                'release' => '1.0',
            ],
        ]);

        $this->assertSame([
            'environment' => 'production',
            'release' => '1.0',
        ], $options->getTags());

        $options->setTags(['environment' => 'staging']);

        $this->assertSame([
            'environment' => 'staging',
        ], $options->getTags());

        $options->updateOptions(['tags' => ['invalid' => 42]]);

        $this->assertSame([
            'environment' => 'staging',
        ], $options->getTags());
    }

    public function testUpdateOptionsLogsInvalidValuesAndKeepsCurrentValue(): void
    {
        $logger = StubLogger::getInstance();

        $options = new Options([
            'logger' => $logger,
            'sample_rate' => 0.5,
            'environment' => 'custom',
        ]);

        $options->updateOptions(['sample_rate' => 'invalid']);

        $this->assertSame(0.5, $options->getSampleRate());
        $this->assertSame('custom', $options->getEnvironment());
        $this->assertSame([[
            'level' => 'debug',
            'message' => 'Invalid value for option "sample_rate". The value has been ignored.',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testInvalidDataCollectionValuesAreLoggedWithTheOptionsLogger(): void
    {
        $options = new Options([
            'logger' => StubLogger::getInstance(),
            'data_collection' => ['cookies' => ['mode' => 'allowlist']],
        ]);

        $dataCollection = $options->getDataCollection();

        $this->assertNotNull($dataCollection);
        $this->assertEquals(KeyValueCollectionBehavior::denyList(), $dataCollection->getCookies());
        $this->assertSame([[
            'level' => 'debug',
            'message' => 'Invalid value for option "cookies". The value has been ignored.',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testSetDataCollectionLogsInvalidValuesWithTheCurrentLogger(): void
    {
        $options = new Options();
        $options->setLogger(StubLogger::getInstance());
        $options->setDataCollection(['cookies' => ['mode' => 'allowlist']]);

        $this->assertSame([[
            'level' => 'debug',
            'message' => 'Invalid value for option "cookies". The value has been ignored.',
            'context' => [],
        ]], StubLogger::$logs);
    }

    /**
     * @backupGlobals enabled
     */
    public function testProfileLifecycleOptionFallsBackToManualForInvalidValues(): void
    {
        $options = new Options(['profile_lifecycle' => 'invalid']);

        $this->assertSame('manual', $options->getProfileLifecycle());
    }

    public function testSetProfileLifecycleKeepsCurrentValueForInvalidValues(): void
    {
        $options = new Options(['profile_lifecycle' => 'trace']);

        $options->setProfileLifecycle('invalid');

        $this->assertSame('trace', $options->getProfileLifecycle());
    }

    public function testTraceLifecycleOptionFallsBackToStaticForInvalidValues(): void
    {
        $options = new Options(['trace_lifecycle' => 'invalid']);

        $this->assertSame('static', $options->getTraceLifecycle());
    }

    public function testStreamTraceLifecycleDoesNotEnableTracing(): void
    {
        $options = new Options(['trace_lifecycle' => 'stream']);

        $this->assertFalse($options->isTracingEnabled());
    }

    public function testGetLoggerOrNullLogger(): void
    {
        $optionsLogger = new NullLogger();
        $logger = StubLogger::getInstance();

        $this->assertInstanceOf(NullLogger::class, (new Options())->getLoggerOrNullLogger());
        $this->assertSame($optionsLogger, (new Options(['logger' => $optionsLogger]))->getLoggerOrNullLogger());
        $this->assertSame($optionsLogger, (new Options(['logger' => $optionsLogger]))->getLoggerOrNullLogger(['logger' => 'invalid']));
        $this->assertSame($logger, (new Options(['logger' => $optionsLogger]))->getLoggerOrNullLogger(['logger' => $logger]));
    }

    public function testDsnOptionDefaultValueIsGotFromEnvironmentVariable(): void
    {
        $_SERVER['SENTRY_DSN'] = 'http://public@example.com/1';

        $this->assertEquals(Dsn::createFromString($_SERVER['SENTRY_DSN']), (new Options())->getDsn());
    }

    /**
     * @backupGlobals enabled
     */
    public function testInvalidDsnOptionFromEnvironmentVariableFallsBackToNull(): void
    {
        $_SERVER['SENTRY_DSN'] = 'invalid';

        $options = new Options(['logger' => StubLogger::getInstance()]);

        $this->assertNull($options->getDsn());
        $this->assertSame([], StubLogger::$logs);
    }

    /**
     * @backupGlobals enabled
     */
    public function testEnvironmentOptionDefaultValueIsGotFromEnvironmentVariable(): void
    {
        $_SERVER['SENTRY_ENVIRONMENT'] = 'test_environment';

        $this->assertSame('test_environment', (new Options())->getEnvironment());
    }

    /**
     * @backupGlobals enabled
     */
    public function testReleaseOptionDefaultValueIsGotFromEnvironmentVariable(): void
    {
        $_SERVER['SENTRY_RELEASE'] = '0.0.1';

        $this->assertSame('0.0.1', (new Options())->getRelease());
    }

    /**
     * @backupGlobals enabled
     */
    public function testReleaseOptionDefaultValueIsGotFromLambdaEnvironmentVariable(): void
    {
        $_SERVER['AWS_LAMBDA_FUNCTION_VERSION'] = '0.0.2';

        $this->assertSame('0.0.2', (new Options())->getRelease());
    }

    /**
     * @backupGlobals enabled
     */
    public function testReleaseOptionDefaultValueIsPreferredFromSentryEnvironmentVariable(): void
    {
        $_SERVER['AWS_LAMBDA_FUNCTION_VERSION'] = '0.0.3';
        $_SERVER['SENTRY_RELEASE'] = '0.0.4';

        $this->assertSame('0.0.4', (new Options())->getRelease());
    }

    /**
     * @backupGlobals enabled
     *
     * @dataProvider spotlightEnvironmentValueDataProvider
     */
    public function testSpotlightOptionDefaultValueIsControlledFromEnvironmentVariable(string $environmentVariableValue, bool $expectedSpotlightEnabled, string $expectedSpotlightUrl): void
    {
        $_SERVER['SENTRY_SPOTLIGHT'] = $environmentVariableValue;

        $options = new Options();

        $this->assertSame($expectedSpotlightEnabled, $options->isSpotlightEnabled());
        $this->assertSame($expectedSpotlightUrl, $options->getSpotlightUrl());
    }

    public static function spotlightEnvironmentValueDataProvider(): array
    {
        $defaultSpotlightUrl = 'http://localhost:8969/stream';

        return [
            ['', false, $defaultSpotlightUrl],
            ['true', true, $defaultSpotlightUrl],
            ['1', true, $defaultSpotlightUrl],
            ['false', false, $defaultSpotlightUrl],
            ['0', false, $defaultSpotlightUrl],
            ['null', false, $defaultSpotlightUrl],
            ['http://localhost:1234', true, 'http://localhost:1234/stream'],
            ['http://localhost:1234/ingest/abc', true, 'http://localhost:1234/ingest/abc'],
            ['some invalid looking value', false, $defaultSpotlightUrl],
        ];
    }

    /**
     * @backupGlobals enabled
     *
     * @dataProvider invalidEnvironmentBackedOptionDataProvider
     *
     * @param mixed $expected
     */
    public function testInvalidEnvironmentBackedOptionFallsBackToSafeDefault(
        string $serverVariable,
        string $getter,
        $expected
    ): void {
        $_SERVER[$serverVariable] = [];

        $options = new Options(['logger' => StubLogger::getInstance()]);

        $this->assertSame($expected, $options->$getter());
        $this->assertSame([], StubLogger::$logs);
    }

    public static function invalidEnvironmentBackedOptionDataProvider(): \Generator
    {
        yield 'environment' => ['SENTRY_ENVIRONMENT', 'getEnvironment', null];
        yield 'Sentry release' => ['SENTRY_RELEASE', 'getRelease', null];
        yield 'Lambda release' => ['AWS_LAMBDA_FUNCTION_VERSION', 'getRelease', null];
        yield 'Spotlight' => ['SENTRY_SPOTLIGHT', 'isSpotlightEnabled', false];
        yield 'DSN' => ['SENTRY_DSN', 'getDsn', null];
    }

    /**
     * @backupGlobals enabled
     */
    public function testInvalidEnvironmentBackedOptionsAreSafeDuringClientConstruction(): void
    {
        $_SERVER['SENTRY_DSN'] = [];
        $_SERVER['SENTRY_ENVIRONMENT'] = [];
        $_SERVER['SENTRY_RELEASE'] = [];
        $_SERVER['SENTRY_SPOTLIGHT'] = [];

        $client = ClientBuilder::create(['logger' => StubLogger::getInstance()])->getClient();
        $options = $client->getOptions();

        $this->assertNull($options->getDsn());
        $this->assertNull($options->getEnvironment());
        $this->assertNull($options->getRelease());
        $this->assertFalse($options->isSpotlightEnabled());

        $this->assertNotNull($client->captureMessage('Invalid environment-backed options'));

        $lastLog = StubLogger::$logs[
            \count(StubLogger::$logs) - 1
        ];

        $this->assertSame('info', $lastLog['level']);
        $this->assertStringContainsString('because no DSN is set.', $lastLog['message']);
        $this->assertArrayHasKey('event', $lastLog['context']);
        $this->assertInstanceOf(Event::class, $lastLog['context']['event']);
        $this->assertSame(Event::DEFAULT_ENVIRONMENT, $lastLog['context']['event']->getEnvironment());
        $this->assertNull($lastLog['context']['event']->getRelease());
    }

    /**
     * @backupGlobals enabled
     */
    public function testExplicitOptionsTakePrecedenceOverEnvironmentBackedOptions(): void
    {
        $_SERVER['SENTRY_DSN'] = [];
        $_SERVER['SENTRY_ENVIRONMENT'] = [];
        $_SERVER['SENTRY_RELEASE'] = [];
        $_SERVER['SENTRY_SPOTLIGHT'] = [];

        $dsn = Dsn::createFromString('http://public@example.com/1');
        $options = new Options([
            'dsn' => $dsn,
            'environment' => 'production',
            'release' => '1.0.0',
            'spotlight' => true,
            'logger' => StubLogger::getInstance(),
        ]);

        $this->assertSame($dsn, $options->getDsn());
        $this->assertSame('production', $options->getEnvironment());
        $this->assertSame('1.0.0', $options->getRelease());
        $this->assertTrue($options->isSpotlightEnabled());
        $this->assertSame([], StubLogger::$logs);
    }

    public function testErrorTypesOptionIsNotDynamiclyReadFromErrorReportingLevelWhenSet(): void
    {
        $errorReportingBeforeTest = error_reporting(\E_ERROR);
        $errorTypesOptionValue = \E_NOTICE;

        $options = new Options(['error_types' => $errorTypesOptionValue]);

        $this->assertSame($errorTypesOptionValue, $options->getErrorTypes());

        error_reporting($errorReportingBeforeTest);

        $this->assertSame($errorTypesOptionValue, $options->getErrorTypes());
    }

    /**
     * @dataProvider spotlightUrlNormalizationDataProvider
     */
    public function testSpotlightUrlNormalization(array $data, string $expected): void
    {
        $options = new Options($data);
        $this->assertSame($expected, $options->getSpotlightUrl());
    }

    public static function spotlightUrlNormalizationDataProvider(): \Generator
    {
        yield [['spotlight' => 'http://localhost:8969'], 'http://localhost:8969/stream'];
        yield [['spotlight' => 'http://localhost:8969/'], 'http://localhost:8969/stream'];
        yield [['spotlight' => 'http://localhost:8969/stream'], 'http://localhost:8969/stream'];
        yield [['spotlight' => 'http://localhost:8969/foo'], 'http://localhost:8969/foo'];
        yield [['spotlight' => 'http://localhost:8969/foo/stream'], 'http://localhost:8969/foo/stream'];
        yield [['spotlight' => 'http://localhost:8969/stream/foo'], 'http://localhost:8969/stream/foo'];
        yield [['spotlight' => 'http://localhost:8969/ingest/abc?key=value'], 'http://localhost:8969/ingest/abc?key=value'];
        yield [['spotlight' => 'http://localhost:8969?key=value'], 'http://localhost:8969?key=value'];
        yield [['spotlight' => 'http://user:secret@localhost'], 'http://user:secret@localhost/stream'];
    }

    /**
     * @dataProvider setSpotlightUrlNormalizationDataProvider
     */
    public function testEnableSpotlightNormalization(string $url, string $expected): void
    {
        $options = new Options();
        $options->enableSpotlight($url);
        $this->assertSame($expected, $options->getSpotlightUrl());
    }

    public static function setSpotlightUrlNormalizationDataProvider(): \Generator
    {
        yield ['http://localhost:8969', 'http://localhost:8969/stream'];
        yield ['http://localhost:8969/', 'http://localhost:8969/stream'];
        yield ['http://localhost:8969/stream', 'http://localhost:8969/stream'];
        yield ['http://localhost:8969/foo', 'http://localhost:8969/foo'];
        yield ['http://localhost:8969/foo/stream', 'http://localhost:8969/foo/stream'];
        yield ['http://localhost:8969/stream/foo', 'http://localhost:8969/stream/foo'];
    }

    /**
     * @dataProvider incompatibleOptionsDataProvider
     *
     * @param array<string, mixed> $options
     * @param string[]             $expectedMessages
     */
    public function testWarnsAboutOptionsWithoutEffectInTraceLifecycle(array $options, array $expectedMessages): void
    {
        ClientBuilder::create($options + [
            'default_integrations' => false,
            'logger' => StubLogger::getInstance(),
        ])->getClient();

        $this->assertSame($expectedMessages, array_column(StubLogger::$logs, 'message'));
    }

    public static function incompatibleOptionsDataProvider(): \Generator
    {
        $callback = static function () {
            return null;
        };
        $transactionOptions = [
            'ignore_transactions' => ['GET /health'],
            'before_send_transaction' => $callback,
            'trace_ignore_status_codes' => [404],
            'profiles_sample_rate' => 0.0,
            'profiles_sampler' => $callback,
            'profiler_factory' => $callback,
        ];
        $streamOptions = [
            'ignore_spans' => ['GET /health'],
            'before_send_span' => $callback,
            'span_flush_threshold' => 500,
        ];

        yield 'transaction options in stream mode' => [
            ['trace_lifecycle' => 'stream'] + $transactionOptions,
            [
                'The "ignore_transactions" option has no effect when "trace_lifecycle" is set to "stream". Use "ignore_spans" instead.',
                'The "before_send_transaction" option has no effect when "trace_lifecycle" is set to "stream". Use "before_send_span" instead.',
                'The "trace_ignore_status_codes" option has no effect when "trace_lifecycle" is set to "stream". There is no replacement.',
                'The "profiles_sample_rate" option has no effect when "trace_lifecycle" is set to "stream". Use continuous profiling with "profile_session_sample_rate" instead.',
                'The "profiles_sampler" option has no effect when "trace_lifecycle" is set to "stream". Use continuous profiling with "profile_session_sample_rate" instead.',
                'The "profiler_factory" option has no effect when "trace_lifecycle" is set to "stream". Use continuous profiling with "profile_session_sample_rate" instead.',
            ],
        ];

        yield 'stream options in static mode' => [
            ['trace_lifecycle' => 'static'] + $streamOptions,
            [
                'The "ignore_spans" option has no effect when "trace_lifecycle" is set to "static". Set "trace_lifecycle" to "stream" or use "ignore_transactions" instead.',
                'The "before_send_span" option has no effect when "trace_lifecycle" is set to "static". Set "trace_lifecycle" to "stream" or use "before_send_transaction" instead.',
                'The "span_flush_threshold" option has no effect when "trace_lifecycle" is set to "static". Set "trace_lifecycle" to "stream" to use it.',
            ],
        ];

        yield 'transaction options in static mode' => [['trace_lifecycle' => 'static'] + $transactionOptions, []];
        yield 'stream options in stream mode' => [['trace_lifecycle' => 'stream'] + $streamOptions, []];
        yield 'defaults in static mode' => [['trace_lifecycle' => 'static'], []];
        yield 'empty lists in stream mode' => [
            ['trace_lifecycle' => 'stream', 'ignore_transactions' => [], 'trace_ignore_status_codes' => []],
            [],
        ];
    }

    public function testWarnsAboutOptionsWithoutEffectAfterSettersWereCalled(): void
    {
        $options = new Options(['default_integrations' => false]);
        $options->setIgnoreSpans(['GET /health']);
        $options->setIgnoreTransactions(['GET /health']);
        $options->setTraceLifecycle('stream');
        $options->setLogger(StubLogger::getInstance());

        (new ClientBuilder($options))->getClient();

        $this->assertSame([
            'The "ignore_transactions" option has no effect when "trace_lifecycle" is set to "stream". Use "ignore_spans" instead.',
        ], array_column(StubLogger::$logs, 'message'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function getResolvedOptions(Options $options): array
    {
        /** @var \Closure(Options): array<string, mixed> $getOptions */
        $getOptions = \Closure::bind(static function (Options $options): array {
            return $options->options;
        }, null, Options::class);

        return $getOptions($options);
    }

    private static function configureOptions(Options $options, OptionsResolver $resolver): void
    {
        /** @var \Closure(Options, OptionsResolver): void $configureOptions */
        $configureOptions = \Closure::bind(static function (Options $options, OptionsResolver $resolver): void {
            $options->configureOptions($resolver);
        }, null, Options::class);

        $configureOptions($options, $resolver);
    }

    private static function configureDataCollectionOptions(DataCollectionOptions $options, OptionsResolver $resolver): void
    {
        /** @var \Closure(DataCollectionOptions, OptionsResolver): void $configureOptions */
        $configureOptions = \Closure::bind(static function (DataCollectionOptions $options, OptionsResolver $resolver): void {
            $options->configureOptions($resolver);
        }, null, DataCollectionOptions::class);

        $configureOptions($options, $resolver);
    }
}

final class RecordingOptionsResolver extends OptionsResolver
{
    /**
     * @var array<string, mixed>
     */
    private $configuredDefaults = [];

    public function setDefaults(array $defaults): void
    {
        $this->configuredDefaults = $defaults;

        parent::setDefaults($defaults);
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfiguredDefaults(): array
    {
        return $this->configuredDefaults;
    }
}
