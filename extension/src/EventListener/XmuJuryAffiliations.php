<?php declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/** 评委路由参数检查。校内赛沿用已有机构数据，评委端不再单独管理或筛选机构。 */
final class XmuJuryAffiliations
{
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS)]
    public function onControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string)$request->attributes->get('_route');
        // 上游的评测机详情路由未限定数字，错误地址会把字符串传给 int 参数。
        if ($route === 'jury_judgehost' && filter_var($request->attributes->get('judgehostid'), FILTER_VALIDATE_INT) === false) {
            throw new NotFoundHttpException();
        }
        if (str_starts_with($route, 'jury_team_affiliation')) {
            throw new NotFoundHttpException();
        }

        // 旧版页面记录的学校条件已没有对应控件，保留其余筛选项。
        $filter = match ($route) {
            'jury_submissions' => ['domjudge_submissionsfilter', 'affiliation_id'],
            'jury_balloons' => ['domjudge_balloonsfilter', 'affiliation-id'],
            default => null,
        };
        if ($filter === null) {
            return;
        }

        [$cookie, $field] = $filter;
        $filters = json_decode((string)$request->cookies->get($cookie), true);
        if (is_array($filters) && isset($filters[$field])) {
            unset($filters[$field]);
            if ($filters) {
                $request->cookies->set($cookie, json_encode($filters, JSON_THROW_ON_ERROR));
            } else {
                $request->cookies->remove($cookie);
            }
        }
    }
}
