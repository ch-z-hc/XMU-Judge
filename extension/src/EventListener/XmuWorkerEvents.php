<?php declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[AsEventListener(event: ConsoleEvents::COMMAND)]
final class XmuWorkerEvents
{
    public function __invoke(ConsoleCommandEvent $event, string $name, EventDispatcherInterface $dispatcher): void
    {
        if (!in_array($event->getCommand()?->getName(), ['xmu:build:work', 'xmu:assist:work', 'xmu:qoj:work'], true)) {
            return;
        }
        // 连续发布后，旧容器目录可能已被清理。启动时解析延迟加载的监听器，保留正常的退出和报错流程。
        foreach ([ConsoleEvents::SIGNAL, ConsoleEvents::ERROR, ConsoleEvents::TERMINATE] as $eventName) {
            $dispatcher->getListeners($eventName);
        }
    }
}
