<?php declare(strict_types=1);

namespace App\Service;

use App\EventListener\XmuContestEntry;
use Symfony\Bundle\FrameworkBundle\Routing\RouteLoaderInterface;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Routing\RouteCollection;

final class XmuPublicRoutes implements RouteLoaderInterface
{
    public function __invoke(LoaderInterface $loader): RouteCollection
    {
        $routes = $loader->load('kernel::loadRoutes', 'service');
        // 旧的 root 仍生成站点根地址，供登录回跳和静态榜单导出使用。
        $routes->addAlias('root', 'xmu_home');
        // 原生注册表单没有学籍字段，保留原路由名及地址，统一由本站处理注册。
        $routes->remove('register');
        $routes->addAlias('register', 'xmu_register');
        // 保留原路由名、参数限制和 HTTP 方法，Twig、登录回跳和控制器共用新地址。
        foreach ($routes->all() as $name => $route) {
            $path = $route->getPath();
            if (in_array($name, XmuContestEntry::PROBLEM_FILES, true)) {
                $route->setRequirement('probId', '[^/]+');
            }
            // 在注册路由时标记比赛数据接口，覆盖默认版和带版本号的 API。
            if (preg_match('~^/api/(?:v[0-9]+/)?(?:contests|teams|problems|submissions|judgements|status)(?:/|$)~', $path)) {
                $route->setDefault('_xmu_login_required', true);
                continue;
            }
            if ($path !== '/public' && !str_starts_with($path, '/public/')) {
                continue;
            }

            // DOMjudge 将 /public 和 /public/scoreboard 指向同一个榜单。
            if ($name === 'app_public_scoreboard') {
                $routes->addAlias($name, 'public_index');
                continue;
            }
            $route->setPath($path === '/public' ? '/scoreboard' : substr($path, strlen('/public')));
            // 赛季页仍可查看选手资料。共用布局也会加载分组颜色样式。
            if (in_array($name, ['xmu_seasons', 'public_team', 'scoreboard_category_color_css'], true)) {
                $route->setDefault('_xmu_public', true);
            } else {
                $route->setDefault('_xmu_login_required', true);
            }
        }
        return $routes;
    }
}
