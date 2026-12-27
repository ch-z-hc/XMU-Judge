<?php declare(strict_types=1);

namespace App\EventListener;

use App\Service\XmuStatementHtml;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** DOMjudge 的单题和整套题面共用流式响应，直接打开文件也要隔离 HTML。 */
final class XmuStatementResponse
{
    private const ROUTES = [
        'xmu_problemset_show', 'xmu_manage_preview', 'xmu_virtual_problem', 'xmu_after_statement',
        'public_problem_statement', 'team_problem_statement', 'jury_problem_statement',
        'xmu_after_problemset', 'public_contest_problemset', 'team_contest_problemset', 'jury_contest_problemset',
        'current_contest_problemset', 'v4_contest_problemset',
    ];

    // DOMjudge 在优先级 0 写入全站策略，之后再为题面追加独立的沙箱限制。
    #[AsEventListener(priority: -16)]
    public function __invoke(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if (!$response instanceof StreamedResponse || !in_array($event->getRequest()->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }
        $headers = $response->headers;
        $type = strtolower(trim(explode(';', (string)$headers->get('Content-Type'), 2)[0]));
        if ($type === 'text/html') {
            $headers->set('Content-Security-Policy', 'sandbox; ' . XmuStatementHtml::POLICY, false);
            $headers->set('Referrer-Policy', 'no-referrer');
        }
        if ($type === 'text/html' || $type === 'text/plain') {
            $headers->set('X-Content-Type-Options', 'nosniff');
        }
    }
}
