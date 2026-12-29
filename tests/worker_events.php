<?php declare(strict_types=1);

// 使用真实的 Symfony 延迟监听器，模拟连续发布后旧容器的服务文件已被清理。
use App\EventListener\XmuWorkerEvents;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once ($argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。')) . '/vendor/autoload.php';
require_once __DIR__ . '/../extension/src/EventListener/XmuWorkerEvents.php';

foreach (['cache:clear', 'xmu:build:work', 'xmu:assist:work', 'xmu:qoj:work'] as $command) {
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(ConsoleEvents::COMMAND, new XmuWorkerEvents());
    $cacheAvailable = true;
    $loads = 0;
    $listener = new class {
        public int $calls = 0;
        public function handle(): void { ++$this->calls; }
    };
    $events = [ConsoleEvents::SIGNAL, ConsoleEvents::ERROR, ConsoleEvents::TERMINATE];
    foreach ($events as $name) {
        $dispatcher->addListener($name, [function () use (&$cacheAvailable, &$loads, $listener) {
            if (!$cacheAvailable) {
                throw new RuntimeException('进程退出时仍需读取已清理的容器文件。');
            }
            ++$loads;
            return $listener;
        }, 'handle']);
    }
    $event = new ConsoleCommandEvent(new Command($command), new ArrayInput([]), new NullOutput());
    $dispatcher->dispatch($event, ConsoleEvents::COMMAND);
    if ($listener->calls || ($command === 'cache:clear' && $loads)) {
        throw new RuntimeException('不能提前执行监听器或影响普通命令。');
    }
    if ($command !== 'cache:clear') {
        $cacheAvailable = false;
        foreach ($events as $name) {
            $dispatcher->dispatch(new stdClass(), $name);
        }
        if ($listener->calls !== count($events)) {
            throw new RuntimeException('信号、错误和退出事件须保持原有的调用次数。');
        }
    }
}
echo "常驻进程跨版本退出和错误处理检查通过。\n";
