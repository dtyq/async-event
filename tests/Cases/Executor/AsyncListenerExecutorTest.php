<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace HyperfTest\Cases\Executor;

use Dtyq\AsyncEvent\AsyncListenerInterface;
use Dtyq\AsyncEvent\Kernel\Executor\AsyncListenerExecutor;
use Dtyq\AsyncEvent\Kernel\Persistence\Model\AsyncEventModel;
use Dtyq\AsyncEvent\Kernel\Service\AsyncEventService;
use Dtyq\AsyncEvent\Kernel\Utils\Locker;
use Hyperf\Context\ApplicationContext;
use Hyperf\Event\Contract\ListenerInterface;
use HyperfTest\Cases\AbstractTestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

/**
 * 测试夹具：只含标量属性的合成事件。
 */
class ExecutorFixtureEvent
{
    public string $name = 'synthetic';
}

/**
 * 测试夹具：通过接口注册的异步监听器，记录收到的事件。
 */
class ExecutorFixtureListener implements ListenerInterface, AsyncListenerInterface
{
    public static array $processed = [];

    public function listen(): array
    {
        return [
            ExecutorFixtureEvent::class,
        ];
    }

    public function process(object $event): void
    {
        self::$processed[] = $event;
    }
}

/**
 * 执行器读空兜底：消息路径有界重读并记日志，超时重试读空保持静默。
 * 存储与锁均为 Mock，只验证执行器的编排。
 * @internal
 * @coversNothing
 */
class AsyncListenerExecutorTest extends AbstractTestCase
{
    private const ID = 9007199254740993;

    private ?ContainerInterface $previousContainer;

    private AsyncEventService $service;

    private array $warnings = [];

    /**
     * 装配执行器依赖；锁直接执行回调，日志只收集 warning。
     */
    protected function setUp(): void
    {
        $this->previousContainer = ApplicationContext::hasContainer() ? ApplicationContext::getContainer() : null;
        ExecutorFixtureListener::$processed = [];
        $locker = $this->createMock(Locker::class);
        $locker->method('get')
            ->willReturnCallback(static function (callable $callable) {
                return $callable();
            });
        $this->service = $this->createMock(AsyncEventService::class);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')
            ->willReturnCallback(function ($message, array $context = []) {
                $this->warnings[] = [
                    $message,
                    $context,
                ];
            });
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')
            ->willReturnArgument(0);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')
            ->willReturnMap([
                [
                    Locker::class,
                    $locker,
                ],
                [
                    AsyncEventService::class,
                    $this->service,
                ],
                [
                    LoggerInterface::class,
                    $logger,
                ],
                [
                    EventDispatcherInterface::class,
                    $dispatcher,
                ],
            ]);
        ApplicationContext::setContainer($container);
    }

    /**
     * 恢复容器，避免本测试的 Mock 影响其他用例。
     */
    protected function tearDown(): void
    {
        $property = new ReflectionProperty(ApplicationContext::class, 'container');
        $property->setAccessible(true);
        $property->setValue(null, $this->previousContainer);
    }

    /**
     * 第一次读空、第二次读到时正常执行并删除，不记录缺失日志。
     */
    public function testRunWithIdRereadsAndExecutesRecord(): void
    {
        $this->service->expects($this->exactly(2))
            ->method('getById')
            ->with(self::ID)
            ->willReturnOnConsecutiveCalls(null, $this->record());
        $this->service->expects($this->once())
            ->method('delete')
            ->with(self::ID);
        $this->service->expects($this->never())
            ->method('markAsExecuting');
        $this->executor()
            ->runWithId(self::ID, 'queue_amqp');
        self::assertCount(1, ExecutorFixtureListener::$processed);
        self::assertSame([], $this->warnings);
    }

    /**
     * 三次都读空时只记一条缺失日志，不执行监听器也不删除。
     */
    public function testRunWithIdLogsOnceWhenRecordStaysMissing(): void
    {
        $this->service->expects($this->exactly(3))
            ->method('getById')
            ->with(self::ID)
            ->willReturn(null);
        $this->service->expects($this->never())
            ->method('delete');
        $started = microtime(true);
        $this->executor()
            ->runWithId(self::ID, 'queue_amqp');
        // 两次重读各间隔 50ms。
        self::assertGreaterThanOrEqual(0.09, microtime(true) - $started);
        self::assertSame([], ExecutorFixtureListener::$processed);
        self::assertSame([
            [
                'AsyncEventRecordNotFound',
                [
                    'id' => self::ID,
                    'driver' => 'queue_amqp',
                    'attempts' => 3,
                ],
            ],
        ], $this->warnings);
    }

    /**
     * 超时重试读空表示记录已处理，不重读也不记录日志。
     */
    public function testRetryDoesNotRereadMissingRecord(): void
    {
        $this->service->expects($this->once())
            ->method('getById')
            ->with(self::ID)
            ->willReturn(null);
        $this->service->expects($this->never())
            ->method('delete');
        $this->executor()
            ->retry(self::ID);
        self::assertSame([], ExecutorFixtureListener::$processed);
        self::assertSame([], $this->warnings);
    }

    /**
     * 从测试容器构造执行器。
     */
    private function executor(): AsyncListenerExecutor
    {
        return new AsyncListenerExecutor(ApplicationContext::getContainer());
    }

    /**
     * 合成待执行记录，ID 大于双精度精确范围。
     */
    private function record(): AsyncEventModel
    {
        $model = new AsyncEventModel();
        $model->fill([
            'id' => self::ID,
            'event' => ExecutorFixtureEvent::class,
            'listener' => ExecutorFixtureListener::class,
            'args' => serialize(new ExecutorFixtureEvent()),
            'status' => 0,
            'retry_times' => 0,
        ]);
        return $model;
    }
}
