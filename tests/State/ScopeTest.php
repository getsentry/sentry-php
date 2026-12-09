<?php

declare(strict_types=1);

namespace Sentry\Tests\State;

use PHPUnit\Framework\TestCase;
use Sentry\Attachment\Attachment;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Options;
use Sentry\Severity;
use Sentry\State\Scope;
use Sentry\Tests\StubLogger;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\UserDataBag;

final class ScopeTest extends TestCase
{
    public function testSetTag(): void
    {
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getTags());

        $scope->setTag('foo', 'bar');
        $scope->setTag('bar', 'baz');

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', 'bar' => 'baz'], $event->getTags());
    }

    public function testSetTags(): void
    {
        $scope = new Scope();
        $scope->setTags(['foo' => 'bar', '404' => 'initial']);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', '404' => 'initial'], $event->getTags());

        $scope->setTags(['bar' => 'baz', '404' => 'missing']);

        $event = $scope->applyToEvent(Event::createEvent()->setTag('foo', 'event'));

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'event', '404' => 'missing', 'bar' => 'baz'], $event->getTags());
    }

    public function testRemoveTag(): void
    {
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

        $scope->setTag('foo', 'bar');
        $scope->setTag('bar', 'baz');

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', 'bar' => 'baz'], $event->getTags());

        $scope->removeTag('foo');

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['bar' => 'baz'], $event->getTags());
    }

    public function testSetFlag(): void
    {
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayNotHasKey('flags', $event->getContexts());

        $scope->addFeatureFlag('foo', true);
        $scope->addFeatureFlag('bar', false);

        $event = $scope->applyToEvent(Event::createEvent());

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
        $scope = new Scope();

        $scope->addFeatureFlag('feature-flag-1', true);
        $scope->addFeatureFlag('feature-flag-2', false);
        $scope->addFeatureFlag('feature-flag-1', false);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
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
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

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

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayHasKey('flags', $event->getContexts());
        $this->assertEquals(['values' => $expectedFlags], $event->getContexts()['flags']);

        array_shift($expectedFlags);

        $scope->addFeatureFlag('should-not-be-discarded', true);

        $expectedFlags[] = [
            'flag' => 'should-not-be-discarded',
            'result' => true,
        ];

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertArrayHasKey('flags', $event->getContexts());
        $this->assertEquals(['values' => $expectedFlags], $event->getContexts()['flags']);
    }

    public function testSetFlagPropagatesToSpan(): void
    {
        $span = new Span();

        $scope = new Scope();
        $scope->setSpan($span);

        $scope->addFeatureFlag('feature', true);

        $this->assertSame(['flag.evaluation.feature' => true], $span->getData());
    }

    public function testApplyToEventKeepsNumericContextNames(): void
    {
        $scope = new Scope();
        $scope->setContext('404', ['foo' => 'scope']);
        $scope->setContext('500', ['foo' => 'scope']);

        $event = Event::createEvent();
        $event->setContext('500', ['foo' => 'event']);

        $event = $scope->applyToEvent($event);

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

        $scope = new Scope($propgationContext);
        $scope->setContext('foo', ['foo' => 'bar']);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([
            'trace' => [
                'trace_id' => (string) $propgationContext->getTraceId(),
                'span_id' => (string) $propgationContext->getSpanId(),
            ],
            'foo' => ['foo' => 'bar'],
        ], $event->getContexts());

        $scope->removeContext('foo');

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([
            'trace' => [
                'trace_id' => (string) $propgationContext->getTraceId(),
                'span_id' => (string) $propgationContext->getSpanId(),
            ],
        ], $event->getContexts());

        $scope->setContext('foo', []);

        $event = $scope->applyToEvent(Event::createEvent());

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
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getExtra());

        $scope->setExtra('foo', 'bar');
        $scope->setExtra('bar', 'baz');

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', 'bar' => 'baz'], $event->getExtra());
    }

    public function testSetExtras(): void
    {
        $scope = new Scope();
        $scope->setExtras(['foo' => 'bar', '503' => 'initial']);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'bar', '503' => 'initial'], $event->getExtra());

        $scope->setExtras(['bar' => 'baz', '503' => 'unavailable']);

        $event = $scope->applyToEvent(Event::createEvent()->setExtra(['foo' => 'event']));

        $this->assertNotNull($event);
        $this->assertSame(['foo' => 'event', '503' => 'unavailable', 'bar' => 'baz'], $event->getExtra());
    }

    public function testSetUser(): void
    {
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNull($event->getUser());

        $user = UserDataBag::createFromUserIdentifier('unique_id');
        $user->setMetadata('subscription', 'basic');

        $scope->setUser($user);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame($user, $event->getUser());

        $user = UserDataBag::createFromUserIpAddress('127.0.0.1');
        $user->setMetadata('subscription', 'basic');
        $user->setMetadata('subscription_expires_at', '2020-08-26');

        $scope->setUser(['ip_address' => '127.0.0.1', 'subscription_expires_at' => '2020-08-26']);

        $event = $scope->applyToEvent($event);

        $this->assertNotNull($event);
        $this->assertEquals($user, $event->getUser());
    }

    public function testSetUserThrowsOnInvalidArgument(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The $user argument must be either an array or an instance of the "Sentry\UserDataBag" class. Got: "string".');

        $scope = new Scope();
        $scope->setUser('foo');
    }

    public function testSetUserResolver(): void
    {
        $scope = new Scope();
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

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEquals(UserDataBag::createFromArray(['id' => 'unique_id', 'ip_address' => '127.0.0.1']), $event->getUser());
        $this->assertSame(2, $calls);

        $resolvable = false;

        $this->assertEquals(UserDataBag::createFromUserIpAddress('127.0.0.1'), $scope->getUser());
    }

    public function testSetUserResolverDoesNotOverrideTheUser(): void
    {
        $scope = new Scope();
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

        $scope = new Scope();
        $scope->setUserResolver(static function () use ($resolvedUser): UserDataBag {
            return $resolvedUser;
        });

        $event = Event::createEvent();
        $event->setUser(UserDataBag::createFromUserIpAddress('127.0.0.1'));

        $scope->applyToEvent($event);

        $this->assertEquals(UserDataBag::createFromUserIdentifier('unique_id'), $resolvedUser);
    }

    public function testSetUserResolverKeepsTheUserIfTheResolverThrows(): void
    {
        $scope = new Scope();
        $scope->setUser(UserDataBag::createFromUserIpAddress('127.0.0.1'));

        $scope->setUserResolver(static function (): UserDataBag {
            throw new \RuntimeException('foo');
        });

        $this->assertEquals(UserDataBag::createFromUserIpAddress('127.0.0.1'), $scope->getUser());
    }

    public function testSetUserResolverIsNotCalledAgainWhileItRuns(): void
    {
        $scope = new Scope();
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
        $scope = new Scope();
        $scope->setUserResolver(static function (): UserDataBag {
            return UserDataBag::createFromUserIdentifier('unique_id');
        });

        $this->assertEquals(UserDataBag::createFromUserIdentifier('unique_id'), $scope->getUser());

        $scope->removeUser();

        $this->assertNull($scope->getUser());
    }

    public function testRemoveUser(): void
    {
        $scope = new Scope();
        $scope->setUser(UserDataBag::createFromUserIdentifier('unique_id'));

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNotNull($event->getUser());

        $scope->removeUser();

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNull($event->getUser());
    }

    public function testSetFingerprint(): void
    {
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getFingerprint());

        $scope->setFingerprint(['foo', 'bar']);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['foo', 'bar'], $event->getFingerprint());
    }

    public function testSetLevel(): void
    {
        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNull($event->getLevel());

        $scope->setLevel(Severity::debug());

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEquals(Severity::debug(), $event->getLevel());
    }

    public function testAddBreadcrumb(): void
    {
        $scope = new Scope();
        $breadcrumb1 = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $breadcrumb2 = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');
        $breadcrumb3 = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getBreadcrumbs());

        $scope->addBreadcrumb($breadcrumb1);
        $scope->addBreadcrumb($breadcrumb2);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([$breadcrumb1, $breadcrumb2], $event->getBreadcrumbs());

        $scope->addBreadcrumb($breadcrumb3, 2);

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame([$breadcrumb2, $breadcrumb3], $event->getBreadcrumbs());
    }

    public function testAddBreadcrumbKeepsTheMostRecentBreadcrumbsInOrder(): void
    {
        $scope = new Scope();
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

    public function testAddBreadcrumbWithALimitOfZeroKeepsNoBreadcrumbs(): void
    {
        $scope = new Scope();
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'test');

        $scope->addBreadcrumb($breadcrumb, 0);
        $scope->addBreadcrumb($breadcrumb, 0);

        $this->assertSame([], $scope->getBreadcrumbs());

        // Lowering the limit to zero drops the existing breadcrumbs as well
        $scope->addBreadcrumb($breadcrumb, 2);
        $scope->addBreadcrumb($breadcrumb, 2);
        $scope->addBreadcrumb($breadcrumb, 0);

        $this->assertSame([], $scope->getBreadcrumbs());
    }

    public function testClearBreadcrumbs(): void
    {
        $scope = new Scope();

        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting'));
        $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting'));

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNotEmpty($event->getBreadcrumbs());

        $scope->clearBreadcrumbs();

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertEmpty($event->getBreadcrumbs());
    }

    public function testAddEventProcessor(): void
    {
        $callback1Called = false;
        $callback2Called = false;
        $callback3Called = false;

        $event = Event::createEvent();
        $scope = new Scope();

        $scope->addEventProcessor(function (Event $eventArg) use (&$callback1Called, $callback2Called, $callback3Called): ?Event {
            $this->assertFalse($callback2Called);
            $this->assertFalse($callback3Called);

            $callback1Called = true;

            return $eventArg;
        });

        $this->assertSame($event, $scope->applyToEvent($event));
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

        $this->assertNull($scope->applyToEvent($event));
        $this->assertTrue($callback2Called);
        $this->assertFalse($callback3Called);
    }

    public function testEventProcessorExceptionDropsEventAndIsLogged(): void
    {
        StubLogger::$logs = [];
        $scope = new Scope();
        $scope->addEventProcessor(static function (): void {
            throw new \RuntimeException('test');
        });

        $this->assertNull($scope->applyToEvent(Event::createEvent(), null, new Options([
            'logger' => StubLogger::getInstance(),
        ])));
        $this->assertSame([[
            'level' => 'error',
            'message' => 'The event processor failed with exception: "test".',
            'context' => [],
        ]], StubLogger::$logs);
    }

    public function testEventProcessorReceivesTheEventAndEventHint(): void
    {
        $event = Event::createEvent();
        $scope = new Scope();
        $hint = new EventHint();

        $processorCalled = false;
        $processorReceivedHint = null;

        $scope->addEventProcessor(static function (Event $eventArg, EventHint $hint) use (&$processorCalled, &$processorReceivedHint): ?Event {
            $processorCalled = true;
            $processorReceivedHint = $hint;

            return $eventArg;
        });

        $this->assertSame($event, $scope->applyToEvent($event, $hint));
        $this->assertSame($hint, $processorReceivedHint);
        $this->assertTrue($processorCalled);
    }

    public function testClear(): void
    {
        $scope = new Scope();
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_ERROR, 'error_reporting');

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
        $scope->clear();

        $event = $scope->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertNull($event->getLevel());
        $this->assertEmpty($event->getBreadcrumbs());
        $this->assertEmpty($event->getFingerprint());
        $this->assertEmpty($event->getExtra());
        $this->assertEmpty($event->getTags());
        $this->assertEmpty($event->getUser());
        $this->assertArrayNotHasKey('flags', $event->getContexts());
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

        $scope = new Scope();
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

        $this->assertSame($event, $scope->applyToEvent($event));
        $this->assertTrue($event->getLevel()->isEqualTo(Severity::warning()));
        $this->assertSame(['foo'], $event->getFingerprint());
        $this->assertSame([$breadcrumb], $event->getBreadcrumbs());
        $this->assertSame(['foo' => 'bar'], $event->getTags());
        $this->assertSame(['bar' => 'foo'], $event->getExtra());
        $this->assertSame($user, $event->getUser());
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

        $scope = new Scope($propagationContext);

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

        $scope = new Scope();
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

        $scope = new Scope();
        $event = $scope->applyToEvent(Event::createEvent(), null, new Options([
            'dsn' => 'http://public@example.com/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'traces_sample_rate' => 1.0,
        ]));

        $this->assertNotNull($event);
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

        $scope = new Scope();
        $event = $scope->applyToEvent($event, null, new Options([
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

        $scope = new Scope();
        $scope->setSpan(new Transaction(new TransactionContext('bar')));

        $event = $scope->applyToEvent($event);

        $this->assertNotNull($event);
        $this->assertSame($dynamicSamplingContext, $event->getSdkMetadata('dynamic_sampling_context'));
    }

    /**
     * @dataProvider eventWithLogCountProvider
     */
    public function testAttachmentsAppliedForType(Event $event, int $attachmentCount): void
    {
        $scope = new Scope();
        $scope->addAttachment(Attachment::fromBytes('test', 'abcde'));
        $scope->applyToEvent($event);
        $this->assertCount($attachmentCount, $event->getAttachments());
    }

    public function eventWithLogCountProvider(): \Generator
    {
        yield 'event' => [Event::createEvent(), 1];
        yield 'transaction' => [Event::createTransaction(), 1];
        yield 'check-in' => [Event::createCheckIn(), 0];
        yield 'logs' => [Event::createLogs(), 0];
    }
}
