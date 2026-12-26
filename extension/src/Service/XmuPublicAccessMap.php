<?php declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\AccessMapInterface;

#[AsDecorator('security.access_map')]
final class XmuPublicAccessMap implements AccessMapInterface
{
    public function __construct(private readonly AccessMapInterface $inner) {}

    public function getPatterns(Request $request): array
    {
        if ($request->attributes->get('_xmu_login_required') === true) {
            return [[AuthenticatedVoter::IS_AUTHENTICATED_FULLY], null];
        }
        // 只放行明确标记的页面，保留其他路由原有的角色要求。
        if ($request->attributes->get('_xmu_public') === true) {
            return [[AuthenticatedVoter::PUBLIC_ACCESS], null];
        }
        return $this->inner->getPatterns($request);
    }
}
