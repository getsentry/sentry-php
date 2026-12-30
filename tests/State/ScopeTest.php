<?php

declare(strict_types=1);

namespace Sentry\Tests\State;

use PHPUnit\Framework\TestCase;
use Sentry\Attachment\Attachment;
use Sentry\Breadcrumb;
use Sentry\Client;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\State\Scope;
use Sentry\Tests\StubLogger;
use Sentry\Tests\StubTransport;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\NoOpStreamedSpan;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\StreamedSpan;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\UserDataBag;

final class ScopeTest extends TestCase
{
    private function applyScope(IsolationScope $scope, Event $event, ?EventHint $hint = null, ?Options $options = null): ?Event
    {
        $globalScope = new GlobalScope();

        return $globalScope->merge($scope)->applyToEvent($event, $hint, $options);
    }

    public function testGetAndSetClient(): void
    {
        $scope = new IsolationScope();

        $this->assertInstanceOf(NoOpClient::class, $scope->getClient());

        $client = $this->createMock(ClientInterface::class);

        $this->assertSame($scope, $scope->setClient($client));
        $this->assertSame($client, $scope->getClient());

        $this->assertSame($scope, $scope->setClient(null));
        $this->assertInstanceOf(NoOpClient::class, $scope->getClient());
    }

    /**
     * @requires extension excimer
     */
    public function testSetClientStopsAProfilerStartedWithoutClientIfTheSessionIsNotSampled(): void
    {
        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        $this->assertTrue($profiler->isRunning());

        $scope = new IsolationScope();
        $scope->setClient(new Client(new Options(['profile_session_sample_rate' => 0.0]), StubTransport::getInstance()));

        $this->assertFalse($profiler->isRunning());
    }

    /**
     * @requires extension excimer
     */
    public function testSetClientKeepsAProfilerStartedWithoutClientUndecidedIfANoOpClientIsSet(): void
    {
        $profiler = Profiles::getInstance()->continuousProfiler();
        $profiler->start();

        $profilerId = $profiler->getProfilerId();

        $scope = new IsolationScope();
        $scope->setClient(new NoOpClient());
        $scope->setClient(new Client(new Options(['profile_session_sample_rate' => 1.0]), StubTransport::getInstance()));

        $this->assertTrue($profiler->isRunning());
        $this->assertSame($profilerId, $profiler->getProfilerId());
    }

    public function testClonedScopeKeepsClientShared(): void
    {
        $client = $this->createMock(ClientInterface::class);

        $scope = new IsolationScope();
        $scope->setClient($client);

        $clonedScope = clone $scope;

        $this->assertSame($client, $clonedScope->getClient());
    }

    public function testSetTag(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getTags());

        $scope->setTag('foo', 'bar');
        $scope->setTag('bar', 'baz');

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', 'bar' => 'baz'], $event->getTags());
    }

    public function testSetTags(): void
    {
        $scope = new IsolationScope();
        $scope->setTags(['foo' => 'bar', '404' => 'initial']);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', '404' => 'initial'], $event->getTags());

        $scope->setTags(['bar' => 'baz', '404' => 'missing']);

        $event = $this->applyScope($scope, Event::createEvent()->setTag('foo', 'event'));

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'event', '404' => 'missing', 'bar' => 'baz'], $event->getTags());
    }

    public function testRemoveTag(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $scope->setTag('foo', 'bar');
        $scope->setTag('bar', 'baz');

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', 'bar' => 'baz'], $event->getTags());

        $scope->removeTag('foo');

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['bar' => 'baz'], $event->getTags());
    }

    public function testSetFlag(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayNotHasKey('flags', $event->getContexts());

        $scope->addFeatureFlag('foo', true);
        $scope->addFeatureFlag('bar', false);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayHasKey('flags', $event->getContexts());
        $this->assertEquals([
            'values' => [
                [
                    'flag' => 'foo',
                    'result' => true,
                ],
                [
                    'flag' => 'bar',
                    'result' => false,
                ],
            ],
        ], $event->getContexts()['flags']);
    }

    public function testSetFlagKeepsDuplicateFlagUpdatesSerializedAsList(): void
    {
        $scope = new IsolationScope();

        $scope->addFeatureFlag('feature-flag-1', true);
        $scope->addFeatureFlag('feature-flag-2', false);
        $scope->addFeatureFlag('feature-flag-1', false);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertInstanceOf(Event::class, $event);
        $this->assertArrayHasKey('flags', $event->getContexts());
        $this->assertSame([
            [
                'flag' => 'feature-flag-2',
                'result' => false,
            ],
            [
                'flag' => 'feature-flag-1',
                'result' => false,
            ],
        ], $event->getContexts()['flags']['values']);
        $this->assertSame('[{"flag":"feature-flag-2","result":false},{"flag":"feature-flag-1","result":false}]', json_encode($event->getContexts()['flags']['values']));
    }

    public function testSetFlagLimit(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayNotHasKey('flags', $event->getContexts());

        $expectedFlags = [];

        foreach (range(1, Scope::MAX_FLAGS) as $i) {
            $scope->addFeatureFlag("feature{$i}", true);

            $expectedFlags[] = [
                'flag' => "feature{$i}",
                'result' => true,
            ];
        }

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayHasKey('flags', $event->getContexts());
        $this->assertEquals(['values' => $expectedFlags], $event->getContexts()['flags']);

        array_shift($expectedFlags);

        $scope->addFeatureFlag('should-not-be-discarded', true);

        $expectedFlags[] = [
            'flag' => 'should-not-be-discarded',
            'result' => true,
        ];

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayHasKey('flags', $event->getContexts());
        $this->assertEquals(['values' => $expectedFlags], $event->getContexts()['flags']);
    }

    public function testSetFlagPropagatesToSpan(): void
    {
        $span = new Span();

        $scope = new IsolationScope();
        $scope->setSpan($span);

        $scope->addFeatureFlag('feature', true);

        $this->assertSame(['flag.evaluation.feature' => true], $span->getData());
    }

    public function testSetFlagIgnoresNonBooleanValues(): void
    {
        $span = new Span();

        $scope = new IsolationScope();
        $scope->setSpan($span);

        $scope->addFeatureFlag('boolean-off', false);
        $scope->addFeatureFlag('boolean-on', true);
        $scope->addFeatureFlag('text-false', 'false');
        $scope->addFeatureFlag('integer-zero', 0);
        $scope->addFeatureFlag('integer-one', 1);
        $scope->addFeatureFlag('null-value', null);
        $scope->addFeatureFlag('array-value', []);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame([
            [
                'flag' => 'boolean-off',
                'result' => false,
            ],
            [
                'flag' => 'boolean-on',
                'result' => true,
            ],
        ], $event->getContexts()['flags']['values']);
        $this->assertSame([
            'flag.evaluation.boolean-off' => false,
            'flag.evaluation.boolean-on' => true,
        ], $span->getData());
    }

    public function testApplyToEventKeepsNumericContextNames(): void
    {
        $scope = new IsolationScope();
        $scope->setContext('404', ['foo' => 'scope']);
        $scope->setContext('500', ['foo' => 'scope']);

        $event = Event::createEvent();
        $event->setContext('500', ['foo' => 'event']);

        $event = $this->applyScope($scope, $event);

        $this->assertNotNull($event);

        $contexts = $event->getContexts();

        $this->assertCount(3, $contexts);
        $this->assertArrayHasKey('trace', $contexts);
        $this->assertSame(['foo' => 'scope'], $contexts['404']);
        $this->assertSame(['foo' => 'event'], $contexts['500']);
    }

    public function testSetAndRemoveContext(): void
    {
        $propgationContext = PropagationContext::fromDefaults();

        $scope = new IsolationScope($propgationContext);
        $scope->setContext('foo', ['foo' => 'bar']);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([
            'trace' => [
                'trace_id' => (string) $propgationContext->getTraceId(),
                'span_id' => (string) $propgationContext->getSpanId(),
            ],
            'foo' => ['foo' => 'bar'],
        ], $event->getContexts());

        $scope->removeContext('foo');

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([
            'trace' => [
                'trace_id' => (string) $propgationContext->getTraceId(),
                'span_id' => (string) $propgationContext->getSpanId(),
            ],
        ], $event->getContexts());

        $scope->setContext('foo', []);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([
            'trace' => [
                'trace_id' => (string) $propgationContext->getTraceId(),
                'span_id' => (string) $propgationContext->getSpanId(),
            ],
        ], $event->getContexts());
    }

    public function testSetExtra(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getExtra());

        $scope->setExtra('foo', 'bar');
        $scope->setExtra('bar', 'baz');

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', 'bar' => 'baz'], $event->getExtra());
    }

    public function testSetExtras(): void
    {
        $scope = new IsolationScope();
        $scope->setExtras(['foo' => 'bar', '503' => 'initial']);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', '503' => 'initial'], $event->getExtra());

        $scope->setExtras(['bar' => 'baz', '503' => 'unavailable']);

        $event = $this->applyScope($scope, Event::createEvent()->setExtra(['foo' => 'event']));

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'event', '503' => 'unavailable', 'bar' => 'baz'], $event->getExtra());
    }

    public function testSetUser(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNull($event->getUser());

        $user = UserDataBag::createFromUserIdentifier('unique_id');
        $user->setMetadata('subscription', 'basic');

        $scope->setUser($user);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEquals($user, $event->getUser());

        $expectedUser = UserDataBag::createFromUserIdentifier('unique_id');
        $expectedUser->setMetadata('subscription', 'basic');
        $expectedUser->setMetadata('subscription_expires_at', '2020-08-26');

        $scope->setUser(['ip_address' => '127.0.0.1', 'subscription_expires_at' => '2020-08-26']);

        $event = $this->applyScope($scope, $event);

        $this->assertNotNull($event);
        $this->assertEquals($expectedUser, $event->getUser());
    }

    public function testSetUserThrowsOnInvalidArgument(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The $user argument must be either an array or an instance of the "Sentry\UserDataBag" class. Got: "string".');

        $scope = new IsolationScope();
        $scope->setUser('foo');
    }

    public function testSetUserResolver(): void
    {
        $scope = new IsolationScope();
        $scope->setUser(UserDataBag::createFromUserIpAddress('127.0.0.1'));

        $resolvable = false;
        $calls = 0;

        $scope->setUserResolver(static function () use (&$resolvable, &$calls): ?UserDataBag {
            ++$calls;

            return $resolvable ? UserDataBag::createFromUserIdentifier('unique_id') : null;
        });

        $this->assertEquals(UserDataBag::createFromUserIpAddress('127.0.0.1'), $scope->getUser());
        $this->assertSame(1, $calls);

        $resolvable = true;

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertInstanceOf(Event::class, $event);
        $this->assertEquals(UserDataBag::createFromArray(['id' => 'unique_id', 'ip_address' => '127.0.0.1']), $event->getUser());
        $this->assertSame(2, $calls);

        $resolvable = false;

        $this->assertEquals(UserDataBag::createFromUserIpAddress('127.0.0.1'), $scope->getUser());
    }

    public function testSetUserResolverDoesNotOverrideTheUser(): void
    {
        $scope = new IsolationScope();
        $scope->setUser(['id' => 'unique_id', 'subscription' => 'basic']);

        $scope->setUserResolver(static function (): UserDataBag {
            return UserDataBag::createFromArray([
                'id' => 'resolved_id',
                'email' => 'foo@example.com',
                'segment' => 'my_segment',
                'subscription' => 'pro',
                'plan' => 'yearly',
            ]);
        });

        $this->assertEquals(
            UserDataBag::createFromArray([
                'id' => 'unique_id',
                'email' => 'foo@example.com',
                'segment' => 'my_segment',
                'subscription' => 'basic',
                'plan' => 'yearly',
            ]),
            $scope->getUser()
        );
    }

    public function testSetUserResolverDoesNotChangeTheResolvedUser(): void
    {
        $resolvedUser = UserDataBag::createFromUserIdentifier('unique_id');

        $scope = new IsolationScope();
        $scope->setUserResolver(static function () use ($resolvedUser): UserDataBag {
            return $resolvedUser;
        });

        $event = Event::createEvent();
        $event->setUser(UserDataBag::createFromUserIpAddress('127.0.0.1'));

        $this->applyScope($scope, $event);

        $this->assertEquals(UserDataBag::createFromUserIdentifier('unique_id'), $resolvedUser);
    }

    public function testSetUserResolverKeepsTheUserIfTheResolverThrows(): void
    {
        $scope = new IsolationScope();
        $scope->setUser(UserDataBag::createFromUserIpAddress('127.0.0.1'));

        $scope->setUserResolver(static function (): UserDataBag {
            throw new \RuntimeException('foo');
        });

        $this->assertEquals(UserDataBag::createFromUserIpAddress('127.0.0.1'), $scope->getUser());
    }

    public function testSetUserResolverIsNotCalledAgainWhileItRuns(): void
    {
        $scope = new IsolationScope();
        $calls = 0;

        $scope->setUserResolver(static function () use ($scope, &$calls): ?UserDataBag {
            ++$calls;

            return $scope->getUser();
        });

        $this->assertNull($scope->getUser());
        $this->assertSame(1, $calls);

        $scope->getUser();

        $this->assertSame(2, $calls);
    }

    public function testRemoveUserRemovesTheUserResolver(): void
    {
        $scope = new IsolationScope();
        $scope->setUserResolver(static function (): UserDataBag {
            return UserDataBag::createFromUserIdentifier('unique_id');
        });

        $this->assertEquals(UserDataBag::createFromUserIdentifier('unique_id'), $scope->getUser());

        $scope->removeUser();

        $this->assertNull($scope->getUser());
    }

    public function testUserResolverOfTheIsolationScopeTakesPrecedenceOverTheGlobalScope(): void
    {
        $globalScope = new GlobalScope();
        $globalScope->setUserResolver(static function (): UserDataBag {
            return UserDataBag::createFromUserIdentifier('global_id');
        });

        $isolationScope = new IsolationScope();

        $this->assertEquals(UserDataBag::createFromUserIdentifier('global_id'), $globalScope->merge($isolationScope)->getUser());

        $isolationScope->setUserResolver(static function (): UserDataBag {
            return UserDataBag::createFromUserIdentifier('isolation_id');
        });

        $this->assertEquals(UserDataBag::createFromUserIdentifier('isolation_id'), $globalScope->merge($isolationScope)->getUser());
    }

    public function testGetMergedUserMatchesTheUserOfTheMergedScopes(): void
    {
        $resolver = static function (): UserDataBag {
            return UserDataBag::createFromArray(['id' => 'resolved_id', 'ip_address' => '127.0.0.1']);
        };

        foreach ([[null, null], ['global', null], [null, 'isolation'], ['global', 'isolation']] as [$globalName, $isolationName]) {
            foreach ([[false, false], [true, false], [false, true]] as [$globalResolver, $isolationResolver]) {
                $globalScope = new GlobalScope();
                $isolationScope = new IsolationScope();

                foreach ([[$globalScope, $globalName, $globalResolver], [$isolationScope, $isolationName, $isolationResolver]] as [$scope, $name, $hasResolver]) {
                    if ($name !== null) {
                        $scope->setUser(['username' => $name]);
                    }

                    if ($hasResolver) {
                        $scope->setUserResolver($resolver);
                    }
                }

                $this->assertEquals($globalScope->merge($isolationScope)->getUser(), $globalScope->getMergedUser($isolationScope));
            }
        }
    }

    public function testRemoveUser(): void
    {
        $scope = new IsolationScope();
        $scope->setUser(UserDataBag::createFromUserIdentifier('unique_id'));

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNotNull($event->getUser());

        $scope->removeUser();

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNull($event->getUser());
    }

    public function testSetFingerprint(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getFingerprint());

        $scope->setFingerprint(['foo', 'bar']);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo', 'bar'], $event->getFingerprint());
    }

    public function testSetLevel(): void
    {
        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNull($event->getLevel());

        $scope->setLevel(Severity::debug());

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEquals(Severity::debug(), $event->getLevel());
    }

    public function testAddBreadcrumb(): void
    {
        $scope = new IsolationScope();
        $breadcrumb1 = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $breadcrumb2 = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $breadcrumb3 = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getBreadcrumbs());

        $scope->addBreadcrumb($breadcrumb1);
        $scope->addBreadcrumb($breadcrumb2);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([$breadcrumb1, $breadcrumb2], $event->getBreadcrumbs());

        $scope->addBreadcrumb($breadcrumb3, 2);

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([$breadcrumb2, $breadcrumb3], $event->getBreadcrumbs());
    }

    public function testAddBreadcrumbKeepsTheMostRecentBreadcrumbsInOrder(): void
    {
        $scope = new IsolationScope();
        $breadcrumbs = [];

        for ($i = 0; $i < 5; ++$i) {
            $breadcrumbs[] = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test', "breadcrumb {$i}");
        }

        // Below and at the limit, nothing is dropped
        $scope->addBreadcrumb($breadcrumbs[0], 3);
        $scope->addBreadcrumb($breadcrumbs[1], 3);
        $scope->addBreadcrumb($breadcrumbs[2], 3);

        $this->assertSame([$breadcrumbs[0], $breadcrumbs[1], $breadcrumbs[2]], $scope->getBreadcrumbs());

        // Above the limit, the oldest breadcrumbs are dropped
        $scope->addBreadcrumb($breadcrumbs[3], 3);
        $scope->addBreadcrumb($breadcrumbs[4], 3);

        $this->assertSame([$breadcrumbs[2], $breadcrumbs[3], $breadcrumbs[4]], $scope->getBreadcrumbs());

        // Lowering the limit trims the existing breadcrumbs as well
        $scope->addBreadcrumb($breadcrumbs[0], 1);

        $this->assertSame([$breadcrumbs[0]], $scope->getBreadcrumbs());
    }

    public function testRecordBreadcrumbWithALimitOfZeroKeepsNoBreadcrumbs(): void
    {
        $scope = new IsolationScope();
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test');

        $scope->recordBreadcrumb($breadcrumb, 0);
        $scope->recordBreadcrumb($breadcrumb, 0);

        $this->assertSame([], $scope->getBreadcrumbs());

        // Lowering the limit to zero drops the existing breadcrumbs as well
        $scope->recordBreadcrumb($breadcrumb, 2);
        $scope->recordBreadcrumb($breadcrumb, 2);
        $scope->recordBreadcrumb($breadcrumb, 0);

        $this->assertSame([], $scope->getBreadcrumbs());
    }

    public function testAddBreadcrumbUsesClientMaxBreadcrumbsOption(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['max_breadcrumbs' => 2]));

        SentrySdk::init($client);

        $scope = SentrySdk::getIsolationScope();
        $breadcrumb1 = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'one');
        $breadcrumb2 = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'two');
        $breadcrumb3 = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'three');

        $scope->addBreadcrumb($breadcrumb1);
        $scope->addBreadcrumb($breadcrumb2);
        $scope->addBreadcrumb($breadcrumb3);

        $this->assertSame([$breadcrumb2, $breadcrumb3], $scope->getBreadcrumbs());
    }

    public function testAddBreadcrumbDoesNothingWhenClientMaxBreadcrumbsIsZero(): void
    {
        $beforeBreadcrumbCalled = false;

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options([
            'max_breadcrumbs' => 0,
            'before_breadcrumb' => static function (Breadcrumb $breadcrumb) use (&$beforeBreadcrumbCalled): Breadcrumb {
                $beforeBreadcrumbCalled = true;

                return $breadcrumb;
            },
        ]));

        SentrySdk::init($client);

        $scope = SentrySdk::getIsolationScope();
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test'));

        $this->assertFalse($beforeBreadcrumbCalled);
        $this->assertSame([], $scope->getBreadcrumbs());
    }

    public function testAddBreadcrumbRunsBeforeBreadcrumbCallback(): void
    {
        $original = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'original');
        $modified = new Breadcrumb(Breadcrumb::LEVEL_WARNING, Breadcrumb::TYPE_DEFAULT, 'modified');
        $dropped = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'drop');

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options([
            'before_breadcrumb' => static function (Breadcrumb $breadcrumb) use ($modified): ?Breadcrumb {
                if ($breadcrumb->getCategory() === 'drop') {
                    return null;
                }

                return $modified;
            },
        ]));

        SentrySdk::init($client);

        $scope = SentrySdk::getIsolationScope();
        $scope->addBreadcrumb($original);
        $scope->addBreadcrumb($dropped);

        $this->assertSame([$modified], $scope->getBreadcrumbs());
    }

    public function testAddBreadcrumbCatchesBeforeBreadcrumbException(): void
    {
        StubLogger::$logs = [];

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options([
            'before_breadcrumb' => static function (): void {
                throw new \RuntimeException('boom');
            },
            'logger' => StubLogger::getInstance(),
        ]));

        SentrySdk::init($client);

        $scope = SentrySdk::getIsolationScope();
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test'));

        $this->assertSame([], $scope->getBreadcrumbs());
        $this->assertSame([[
            'level' => 'error',
            'message' => 'The "before_breadcrumb" callback failed with exception: "boom".',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testAddBreadcrumbPrefersScopeBoundClientOverGlobalClient(): void
    {
        $globalClient = $this->createMock(ClientInterface::class);
        $globalClient->method('getOptions')->willReturn(new Options(['max_breadcrumbs' => 10]));

        $scopeClient = $this->createMock(ClientInterface::class);
        $scopeClient->method('getOptions')->willReturn(new Options([
            'max_breadcrumbs' => 1,
            'before_breadcrumb' => static function (Breadcrumb $breadcrumb): Breadcrumb {
                return $breadcrumb->withCategory('scope-client');
            },
        ]));

        SentrySdk::init($globalClient);

        $scope = new IsolationScope();
        $scope->setClient($scopeClient);
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'one'));
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'two'));

        $breadcrumbs = $scope->getBreadcrumbs();

        $this->assertCount(1, $breadcrumbs);
        $this->assertSame('scope-client', $breadcrumbs[0]->getCategory());
    }

    public function testClearBreadcrumbs(): void
    {
        $scope = new IsolationScope();

        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting'));
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting'));

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNotEmpty($event->getBreadcrumbs());

        $scope->clearBreadcrumbs();

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getBreadcrumbs());
    }

    public function testAddEventProcessor(): void
    {
        $callback1Called = false;
        $callback2Called = false;
        $callback3Called = false;

        $event = Event::createEvent();
        $scope = new IsolationScope();

        $scope->addEventProcessor(function (Event $eventArg) use (&$callback1Called, $callback2Called, $callback3Called): ?Event {
            $this->assertFalse($callback2Called);
            $this->assertFalse($callback3Called);

            $callback1Called = true;

            return $eventArg;
        });

        $this->assertSame($event, $this->applyScope($scope, $event));
        $this->assertTrue($callback1Called);

        $scope->addEventProcessor(function () use ($callback1Called, &$callback2Called, $callback3Called) {
            $this->assertTrue($callback1Called);
            $this->assertFalse($callback3Called);

            $callback2Called = true;

            return null;
        });

        $scope->addEventProcessor(static function () use (&$callback3Called) {
            $callback3Called = true;

            return null;
        });

        $this->assertNull($this->applyScope($scope, $event));
        $this->assertTrue($callback2Called);
        $this->assertFalse($callback3Called);
    }

    public function testEventProcessorExceptionDropsEventAndIsLogged(): void
    {
        StubLogger::$logs = [];
        $scope = new IsolationScope();
        $scope->addEventProcessor(static function (): void {
            throw new \RuntimeException('test');
        });

        $this->assertNull($this->applyScope($scope, Event::createEvent(), null, new Options([
            'logger' => StubLogger::getInstance(),
        ])));
        $this->assertSame([[
            'level' => 'error',
            'message' => 'The event processor failed with exception: "test".',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testEventProcessorReturningInvalidValueDropsEventAndIsLogged(): void
    {
        StubLogger::$logs = [];
        $scope = new IsolationScope();
        $scope->addEventProcessor(static function (): string {
            return 'foo';
        });

        $this->assertNull($this->applyScope($scope, Event::createEvent(), null, new Options([
            'logger' => StubLogger::getInstance(),
        ])));
        $this->assertSame([[
            'level' => 'debug',
            'message' => 'The event processor must return null or an instance of the Sentry\Event class. The event will be discarded.',
            'context' => [],
        ]], StubLogger::$logs);
    }

    /**
     * @dataProvider eventProcessorsRunForEventTypeDataProvider
     */
    public function testEventProcessorsOnlyRunForErrorsAndTransactions(Event $event, bool $expectedProcessorCalled): void
    {
        $processorCalled = false;
        $scope = new IsolationScope();
        $scope->addEventProcessor(static function (Event $event) use (&$processorCalled): Event {
            $processorCalled = true;

            return $event;
        });

        $this->assertInstanceOf(Event::class, $this->applyScope($scope, $event));
        $this->assertSame($expectedProcessorCalled, $processorCalled);
    }

    public static function eventProcessorsRunForEventTypeDataProvider(): \Generator
    {
        yield 'event' => [Event::createEvent(), true];
        yield 'transaction' => [Event::createTransaction(), true];
        yield 'check-in' => [Event::createCheckIn(), false];
        yield 'logs' => [Event::createLogs(), false];
        yield 'metrics' => [Event::createMetrics(), false];
        yield 'spans' => [Event::createSpans(), false];
    }

    public function testEventProcessorReceivesTheEventAndEventHint(): void
    {
        $event = Event::createEvent();
        $scope = new IsolationScope();
        $hint = new EventHint();

        $processorCalled = false;
        $processorReceivedHint = null;

        $scope->addEventProcessor(static function (Event $eventArg, EventHint $hint) use (&$processorCalled, &$processorReceivedHint): ?Event {
            $processorCalled = true;
            $processorReceivedHint = $hint;

            return $eventArg;
        });

        $this->assertSame($event, $this->applyScope($scope, $event, $hint));
        $this->assertSame($hint, $processorReceivedHint);
        $this->assertTrue($processorCalled);
    }

    public function testClear(): void
    {
        $scope = new IsolationScope();
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options());

        $scope->setClient($client);
        $scope->setLevel(Severity::info());
        $scope->addBreadcrumb($breadcrumb);
        $scope->setFingerprint(['foo']);
        $scope->setExtras(['foo' => 'bar']);
        $scope->setTags(['bar' => 'foo']);
        $scope->addFeatureFlag('feature', true);
        $scope->setUser(UserDataBag::createFromUserIdentifier('unique_id'));
        $scope->setUserResolver(static function (): UserDataBag {
            return UserDataBag::createFromUserIdentifier('resolved_id');
        });
        $this->assertSame($scope, $scope->clear());

        $event = $this->applyScope($scope, Event::createEvent());

        $this->assertInstanceOf(Event::class, $event);
        $this->assertNull($event->getLevel());
        $this->assertEmpty($event->getBreadcrumbs());
        $this->assertEmpty($event->getFingerprint());
        $this->assertEmpty($event->getExtra());
        $this->assertEmpty($event->getTags());
        $this->assertEmpty($event->getUser());
        $this->assertArrayNotHasKey('flags', $event->getContexts());
        $this->assertSame($client, $scope->getClient());
    }

    public function testClearKeepsEventProcessors(): void
    {
        $calls = [];

        $globalScope = new GlobalScope();
        $globalScope->addEventProcessor(static function (Event $event) use (&$calls): Event {
            $calls[] = 'global';

            return $event;
        });
        $this->assertSame($globalScope, $globalScope->clear());

        $isolationScope = new IsolationScope();
        $isolationScope->addEventProcessor(static function (Event $event) use (&$calls): Event {
            $calls[] = 'isolation';

            return $event;
        });
        $this->assertSame($isolationScope, $isolationScope->clear());

        $event = $globalScope->merge($isolationScope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['global', 'isolation'], $calls);
    }

    public function testApplyToEvent(): void
    {
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $user = UserDataBag::createFromUserIdentifier('unique_id');

        $event = Event::createEvent();
        $event->setContext('foocontext', ['foo' => 'foo', 'bar' => 'bar']);

        $transactionContext = new TransactionContext('foo');
        $transaction = new Transaction($transactionContext);
        $transaction->setSpanId(new SpanId('8c2df92a922b4efe'));
        $transaction->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));

        $span = $transaction->startChild(new SpanContext());
        $span->setSpanId(new SpanId('566e3688a61d4bc8'));

        $scope = new IsolationScope();
        $scope->setLevel(Severity::warning());
        $scope->setFingerprint(['foo']);
        $scope->addBreadcrumb($breadcrumb);
        $scope->setTag('foo', 'bar');
        $scope->setExtra('bar', 'foo');
        $scope->setUser($user);
        $scope->setContext('foocontext', ['foo' => 'bar']);
        $scope->setContext('barcontext', ['bar' => 'foo']);
        $scope->addFeatureFlag('feature', true);
        $scope->setSpan($span);

        $this->assertSame($event, $this->applyScope($scope, $event));
        $this->assertTrue($event->getLevel()->isEqualTo(Severity::warning()));
        $this->assertSame(['foo'], $event->getFingerprint());
        $this->assertSame([$breadcrumb], $event->getBreadcrumbs());
        $this->assertSame(['foo' => 'bar'], $event->getTags());
        $this->assertSame(['bar' => 'foo'], $event->getExtra());
        $this->assertEquals($user, $event->getUser());
        $this->assertSame([
            'foocontext' => [
                'foo' => 'foo',
                'bar' => 'bar',
            ],
            'flags' => [
                'values' => [
                    [
                        'flag' => 'feature',
                        'result' => true,
                    ],
                ],
            ],
            'trace' => [
                'span_id' => '566e3688a61d4bc8',
                'trace_id' => '566e3688a61d4bc888951642d6f14a19',
                'origin' => 'manual',
                'parent_span_id' => '8c2df92a922b4efe',
            ],
            'barcontext' => [
                'bar' => 'foo',
            ],
        ], $event->getContexts());

        $dynamicSamplingContext = $event->getSdkMetadata('dynamic_sampling_context');

        $this->assertInstanceOf(DynamicSamplingContext::class, $dynamicSamplingContext);
        $this->assertSame('foo', $dynamicSamplingContext->get('transaction'));
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $dynamicSamplingContext->get('trace_id'));
    }

    public function testMergeScopesAppliesGlobalScopeUnderIsolationScope(): void
    {
        $isolationBreadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'isolation');
        $globalAttachment = Attachment::fromBytes('global.txt', 'global');
        $isolationAttachment = Attachment::fromBytes('isolation.txt', 'isolation');

        $globalUser = UserDataBag::createFromUserIdentifier('global-user');
        $globalUser->setMetadata('shared', 'global');
        $globalUser->setMetadata('global', true);

        $globalScope = new GlobalScope();
        $globalScope->setTag('shared', 'global');
        $globalScope->setTag('global', 'tag');
        $globalScope->setExtra('shared', 'global');
        $globalScope->setExtra('global', true);
        $globalScope->setContext('shared_context', ['value' => 'global']);
        $globalScope->setContext('global_context', ['value' => 'global']);
        $globalScope->setUser($globalUser);
        $globalScope->setLevel(Severity::error());
        $globalScope->setFingerprint(['global-fingerprint']);
        $globalScope->addAttachment($globalAttachment);

        $isolationUser = UserDataBag::createFromUserIdentifier('isolation-user');
        $isolationUser->setMetadata('shared', 'isolation');
        $isolationUser->setMetadata('isolation', true);

        $isolationScope = new IsolationScope();
        $isolationScope->setTag('shared', 'isolation');
        $isolationScope->setTag('isolation', 'tag');
        $isolationScope->setExtra('shared', 'isolation');
        $isolationScope->setExtra('isolation', true);
        $isolationScope->setContext('shared_context', ['value' => 'isolation']);
        $isolationScope->setContext('isolation_context', ['value' => 'isolation']);
        $isolationScope->setUser($isolationUser);
        $isolationScope->setLevel(Severity::warning());
        $isolationScope->setFingerprint(['isolation-fingerprint']);
        $isolationScope->addBreadcrumb($isolationBreadcrumb);
        $isolationScope->addFeatureFlag('shared-flag', true);
        $isolationScope->addFeatureFlag('isolation-flag', false);
        $isolationScope->addAttachment($isolationAttachment);

        $eventUser = UserDataBag::createFromUserIdentifier('event-user');
        $eventUser->setMetadata('shared', 'event');
        $eventUser->setMetadata('event', true);

        $event = Event::createEvent();
        $event->setTag('shared', 'event');
        $event->setTag('event', 'tag');
        $event->setExtra(['shared' => 'event', 'event' => true]);
        $event->setContext('shared_context', ['value' => 'event']);
        $event->setUser($eventUser);
        $event->setFingerprint(['event-fingerprint']);

        $event = $globalScope->merge($isolationScope)->applyToEvent($event);

        $this->assertNotNull($event);
        $this->assertTrue($event->getLevel()->isEqualTo(Severity::warning()));
        $this->assertSame(['event-fingerprint', 'global-fingerprint', 'isolation-fingerprint'], $event->getFingerprint());
        $this->assertSame([
            'shared' => 'event',
            'global' => 'tag',
            'isolation' => 'tag',
            'event' => 'tag',
        ], $event->getTags());
        $this->assertSame([
            'shared' => 'event',
            'global' => true,
            'isolation' => true,
            'event' => true,
        ], $event->getExtra());
        $this->assertSame(['value' => 'event'], $event->getContexts()['shared_context']);
        $this->assertSame(['value' => 'global'], $event->getContexts()['global_context']);
        $this->assertSame(['value' => 'isolation'], $event->getContexts()['isolation_context']);
        $this->assertSame([
            'values' => [
                [
                    'flag' => 'shared-flag',
                    'result' => true,
                ],
                [
                    'flag' => 'isolation-flag',
                    'result' => false,
                ],
            ],
        ], $event->getContexts()['flags']);
        $this->assertSame([$isolationBreadcrumb], $event->getBreadcrumbs());
        $this->assertSame([$globalAttachment, $isolationAttachment], $event->getAttachments());

        $user = $event->getUser();
        $this->assertNotNull($user);
        $this->assertSame('event-user', $user->getId());
        $this->assertSame([
            'shared' => 'event',
            'global' => true,
            'isolation' => true,
            'event' => true,
        ], $user->getMetadata());
    }

    public function testMergeScopesUsesGlobalLevelWhenIsolationLevelIsUnset(): void
    {
        $globalScope = new GlobalScope();
        $globalScope->setLevel(Severity::error());

        $event = $globalScope->merge(new IsolationScope())->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertTrue($event->getLevel()->isEqualTo(Severity::error()));
    }

    public function testMergeScopesCapsBreadcrumbsAndFlags(): void
    {
        $globalScope = new GlobalScope();
        $isolationScope = new IsolationScope();
        $breadcrumbs = [];

        foreach (range(1, 101) as $i) {
            $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, "isolation{$i}");
            $breadcrumbs[] = $breadcrumb;
            $isolationScope->addBreadcrumb($breadcrumb, 101);
        }

        foreach (range(1, Scope::MAX_FLAGS) as $i) {
            $isolationScope->addFeatureFlag("feature{$i}", true);
        }

        $isolationScope->addFeatureFlag('feature50', false);
        $isolationScope->addFeatureFlag('feature101', true);

        $event = $globalScope->merge($isolationScope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertCount(100, $event->getBreadcrumbs());
        $this->assertSame($breadcrumbs[1], $event->getBreadcrumbs()[0]);
        $this->assertSame($breadcrumbs[100], $event->getBreadcrumbs()[99]);

        $flags = $event->getContexts()['flags']['values'];
        $this->assertCount(Scope::MAX_FLAGS, $flags);
        $this->assertSame([
            'flag' => 'feature2',
            'result' => true,
        ], $flags[0]);
        $this->assertSame([
            'flag' => 'feature50',
            'result' => false,
        ], $flags[98]);
        $this->assertSame([
            'flag' => 'feature101',
            'result' => true,
        ], $flags[99]);
        $this->assertNotContains('feature1', array_column($flags, 'flag'));
    }

    public function testApplyToEventRespectsMaxBreadcrumbsLargerThanDefault(): void
    {
        $options = new Options(['max_breadcrumbs' => 150]);
        $isolationScope = new IsolationScope();
        $breadcrumbs = [];

        foreach (range(1, 200) as $i) {
            $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, "isolation{$i}");
            $breadcrumbs[] = $breadcrumb;
            $isolationScope->addBreadcrumb($breadcrumb, 200);
        }

        $event = $this->applyScope($isolationScope, Event::createEvent(), null, $options);

        $this->assertInstanceOf(Event::class, $event);
        $this->assertCount(150, $event->getBreadcrumbs());
        $this->assertSame(\array_slice($breadcrumbs, -150), $event->getBreadcrumbs());
    }

    public function testApplyToEventAppliesMaxBreadcrumbsSmallerThanRecordedCount(): void
    {
        $isolationScope = new IsolationScope();
        $breadcrumbs = [];

        foreach (range(1, 5) as $i) {
            $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, "isolation{$i}");
            $breadcrumbs[] = $breadcrumb;
            $isolationScope->addBreadcrumb($breadcrumb);
        }

        $event = $this->applyScope($isolationScope, Event::createEvent(), null, new Options(['max_breadcrumbs' => 3]));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame(\array_slice($breadcrumbs, -3), $event->getBreadcrumbs());
    }

    public function testApplyToEventDropsScopeBreadcrumbsWhenMaxBreadcrumbsIsZero(): void
    {
        $scope = new IsolationScope();
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test'));

        $event = $this->applyScope($scope, Event::createEvent(), null, new Options(['max_breadcrumbs' => 0]));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame([], $event->getBreadcrumbs());
    }

    public function testApplyToEventDoesNotOverrideEventBreadcrumbs(): void
    {
        $eventBreadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'event');

        $scope = new IsolationScope();
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'scope'));

        $event = Event::createEvent();
        $event->setBreadcrumb([$eventBreadcrumb]);

        $event = $this->applyScope($scope, $event);

        $this->assertNotNull($event);
        $this->assertSame([$eventBreadcrumb], $event->getBreadcrumbs());
    }

    public function testMergeScopesKeepsTraceStateFromIsolationScope(): void
    {
        $globalScope = new GlobalScope();

        $isolationPropagationContext = PropagationContext::fromDefaults();
        $isolationPropagationContext->setTraceId(new TraceId('33333333333333333333333333333333'));
        $isolationPropagationContext->setSpanId(new SpanId('3333333333333333'));

        $isolationScope = new IsolationScope($isolationPropagationContext);

        $this->assertNull($isolationScope->getSpan());
        $this->assertSame([
            'trace_id' => '33333333333333333333333333333333',
            'span_id' => '3333333333333333',
        ], $isolationScope->getTraceContext());

        $mergedScope = $globalScope->merge($isolationScope);
        $isolationScope->setPropagationContext(PropagationContext::fromDefaults());

        $event = $mergedScope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([
            'trace_id' => '33333333333333333333333333333333',
            'span_id' => '3333333333333333',
        ], $event->getContexts()['trace']);
    }

    public function testMergeScopesKeepsProcessorOrder(): void
    {
        $calls = [];

        $globalScope = new GlobalScope();
        $globalScope->addEventProcessor(static function (Event $event) use (&$calls): ?Event {
            $calls[] = 'global';

            return $event;
        });

        $isolationScope = new IsolationScope();
        $isolationScope->addEventProcessor(static function (Event $event) use (&$calls): ?Event {
            $calls[] = 'isolation';

            return $event;
        });

        $event = $globalScope->merge($isolationScope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['global', 'isolation'], $calls);
    }

    /**
     * @dataProvider eventWithLogCountProvider
     */
    public function testAttachmentsAppliedForType(Event $event, int $attachmentCount): void
    {
        $scope = new IsolationScope();
        $scope->addAttachment(Attachment::fromBytes('test', 'abcde'));
        $this->applyScope($scope, $event);
        $this->assertCount($attachmentCount, $event->getAttachments());
    }

    public function eventWithLogCountProvider(): \Generator
    {
        yield 'event' => [Event::createEvent(), 1];
        yield 'transaction' => [Event::createTransaction(), 1];
        yield 'check-in' => [Event::createCheckIn(), 0];
        yield 'logs' => [Event::createLogs(), 0];
    }

    public function testGetTraceContextPrefersExternalPropagationContextOverPropagationContext(): void
    {
        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('566e3688a61d4bc8'));

        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        $scope = new IsolationScope($propagationContext);

        $this->assertSame([
            'trace_id' => '771a43a4192642f0b136d5159a501700',
            'span_id' => '1234567890abcdef',
        ], $scope->getTraceContext());

        Scope::clearExternalPropagationContext();
    }

    public function testGetTraceContextPrefersLocalSpanOverExternalPropagationContext(): void
    {
        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        $transaction = new Transaction(new TransactionContext('foo'));
        $transaction->setSpanId(new SpanId('8c2df92a922b4efe'));
        $transaction->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $span = $transaction->startChild(new SpanContext());
        $span->setSpanId(new SpanId('566e3688a61d4bc8'));

        $scope = new IsolationScope();
        $scope->setSpan($span);

        $this->assertSame([
            'span_id' => '566e3688a61d4bc8',
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'origin' => 'manual',
            'parent_span_id' => '8c2df92a922b4efe',
        ], $scope->getTraceContext());

        Scope::clearExternalPropagationContext();
    }

    public function testApplyToEventSkipsDynamicSamplingContextWhenUsingExternalPropagationContext(): void
    {
        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        $scope = new IsolationScope();
        $event = $this->applyScope($scope, Event::createEvent(), null, new Options([
            'dsn' => 'http://public@example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'traces_sample_rate' => 1.0,
        ]));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame([
            'trace' => [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ],
        ], $event->getContexts());
        $this->assertNull($event->getSdkMetadata('dynamic_sampling_context'));

        Scope::clearExternalPropagationContext();
    }

    public function testApplyToEventKeepsDynamicSamplingContextOfEventWithoutSpanOnScope(): void
    {
        $dynamicSamplingContext = DynamicSamplingContext::fromHeader('sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-transaction=foo');

        $event = Event::createTransaction();
        $event->setSdkMetadata('dynamic_sampling_context', $dynamicSamplingContext);

        $scope = new IsolationScope();
        $event = $this->applyScope($scope, $event, null, new Options([
            'dsn' => 'http://public@example.com/1',
            'traces_sample_rate' => 1.0,
        ]));

        $this->assertNotNull($event);
        $this->assertSame($dynamicSamplingContext, $event->getSdkMetadata('dynamic_sampling_context'));
    }

    public function testApplyToEventKeepsDynamicSamplingContextOfEventWithOtherTransactionOnScope(): void
    {
        $dynamicSamplingContext = DynamicSamplingContext::fromHeader('sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-transaction=foo');

        $event = Event::createTransaction();
        $event->setSdkMetadata('dynamic_sampling_context', $dynamicSamplingContext);

        $scope = new IsolationScope();
        $scope->setSpan(new Transaction(new TransactionContext('bar')));

        $event = $this->applyScope($scope, $event);

        $this->assertNotNull($event);
        $this->assertSame($dynamicSamplingContext, $event->getSdkMetadata('dynamic_sampling_context'));
    }

    public function testStreamedSpanIsSeparateFromLegacySpanAndClearedByClear(): void
    {
        $scope = new IsolationScope();
        $legacySpan = new Transaction(new TransactionContext('legacy'));
        $streamedSpan = new StreamedSpan('streamed', TraceId::generate());

        $this->assertNull($scope->getStreamedSpan());

        $scope->setStreamedSpan($streamedSpan);
        $scope->setSpan($legacySpan);

        $this->assertSame($streamedSpan, $scope->getStreamedSpan());
        $this->assertSame($legacySpan, $scope->getSpan());
        $this->assertSame($legacySpan, $scope->getTransaction());

        $scope->setSpan(null);
        $this->assertSame($streamedSpan, $scope->getStreamedSpan());

        $scope->clear();
        $this->assertNull($scope->getStreamedSpan());
        $this->assertNull($scope->getSpan());
    }

    public function testApplyToEventInStreamModeLinksSampledSpanAndIgnoresLegacySpan(): void
    {
        $options = new Options([
            'dsn' => 'http://public@example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.5,
        ]);

        $traceId = new TraceId('566e3688a61d4bc888951642d6f14a19');
        $segment = (new StreamedSpan('GET /users/{id}', $traceId, [
            'sentry.op' => 'http.server',
            'sentry.segment.name.source' => 'route',
        ]))->setSamplingMetadata(0.5, 0.25);
        $child = new StreamedSpan('SELECT 1', $traceId, [
            'sentry.op' => 'db.sql.query',
            'sentry.origin' => 'auto.db',
        ], $segment->getSpanId(), $segment);

        $legacyTransaction = new Transaction(
            TransactionContext::make()
                ->setName('legacy')
                ->setTraceId(new TraceId('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'))
                ->setSampled(false)
        );

        $scope = new IsolationScope();
        $scope->setClient(new Client($options, StubTransport::getInstance()));
        $scope->setSpan($legacyTransaction);
        $scope->setStreamedSpan($child);

        $event = $this->applyScope($scope, Event::createEvent(), null, $options);

        $this->assertNotNull($event);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => (string) $child->getSpanId(),
            'parent_span_id' => (string) $segment->getSpanId(),
            'op' => 'db.sql.query',
            'origin' => 'auto.db',
        ], $event->getContexts()['trace']);

        $dsc = $event->getSdkMetadata('dynamic_sampling_context');
        $this->assertInstanceOf(DynamicSamplingContext::class, $dsc);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => '0.5',
            'transaction' => 'GET /users/{id}',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'true',
            'sample_rand' => '0.25',
        ], $dsc->getEntries());
        $this->assertSame($event->getContexts()['trace'], $scope->getTraceContext());
    }

    public function testApplyToEventInStreamModeLinksNoOpSpanWithoutPlaceholderIds(): void
    {
        $options = new Options([
            'dsn' => 'http://public@example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 0.25,
        ]);

        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('1111111111111111'));
        $propagationContext->setParentSpanId(new SpanId('2222222222222222'));
        $propagationContext->setSampleRand(0.8);

        $segment = (new NoOpStreamedSpan(null, null, $propagationContext))
            ->setSamplingMetadata(0.25, 0.8);
        $child = new NoOpStreamedSpan(null, $segment);

        $scope = new IsolationScope($propagationContext);
        $scope->setClient(new Client($options, StubTransport::getInstance()));
        $scope->setStreamedSpan($child);

        $event = $this->applyScope($scope, Event::createEvent(), null, $options);

        $this->assertNotNull($event);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'span_id' => '1111111111111111',
            'parent_span_id' => '2222222222222222',
        ], $event->getContexts()['trace']);

        $dsc = $event->getSdkMetadata('dynamic_sampling_context');
        $this->assertInstanceOf(DynamicSamplingContext::class, $dsc);
        $this->assertSame([
            'trace_id' => '566e3688a61d4bc888951642d6f14a19',
            'sample_rate' => '0.25',
            'public_key' => 'public',
            'release' => '1.0.0',
            'environment' => 'test',
            'sampled' => 'false',
            'sample_rand' => '0.8',
        ], $dsc->getEntries());
        $this->assertSame($event->getContexts()['trace'], $scope->getTraceContext());
    }

    public function testStreamModeIgnoresLegacySpanForExternalPropagationContextAndFeatureFlags(): void
    {
        $options = new Options([
            'dsn' => 'http://public@example.com/1',
            'trace_lifecycle' => 'stream',
            'traces_sample_rate' => 1.0,
        ]);

        $legacySpan = new Span();
        $scope = new IsolationScope();
        $scope->setClient(new Client($options, StubTransport::getInstance()));
        $scope->setSpan($legacySpan);

        Scope::registerExternalPropagationContext(static function (): array {
            return [
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ];
        });

        try {
            $this->assertTrue($scope->hasExternalPropagationContext());
            $this->assertSame([
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ], $scope->getTraceContext());

            $event = $this->applyScope($scope, Event::createEvent(), null, $options);
            $this->assertNotNull($event);
            $this->assertSame([
                'trace_id' => '771a43a4192642f0b136d5159a501700',
                'span_id' => '1234567890abcdef',
            ], $event->getContexts()['trace']);
            $this->assertNull($event->getSdkMetadata('dynamic_sampling_context'));

            $streamedSpan = new StreamedSpan('job', TraceId::generate());
            $scope->setStreamedSpan($streamedSpan);
            $this->assertFalse($scope->hasExternalPropagationContext());

            $scope->addFeatureFlag('feature-stream', true);

            $this->assertTrue($streamedSpan->getAttributes()->toSimpleArray()['flag.evaluation.feature-stream']);
            $this->assertSame([], $legacySpan->getData());
        } finally {
            Scope::clearExternalPropagationContext();
        }
    }
}
