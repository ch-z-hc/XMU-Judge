<?php declare(strict_types=1);

namespace App\Form\Extension;

use App\Entity\Contest;
use App\Entity\ScoreboardType;
use App\Entity\Team;
use App\Entity\TeamAffiliation;
use App\Entity\TeamCategory;
use App\Entity\User;
use App\Form\Type\ContestType;
use App\Form\Type\TeamType;
use App\Form\Type\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraints\NotNull;

final class XmuParticipationExtension extends AbstractTypeExtension
{
    private const CATEGORIES = ['xmu-solo', 'xmu-team'];

    public function __construct(private readonly EntityManagerInterface $em) {}

    public static function categoryLabel(?TeamCategory $category): string
    {
        return match ($category?->getExternalid()) {
            'xmu-solo' => '个人组',
            'xmu-team' => '团队组',
            'system' => '系统',
            'self-registered' => '自行注册',
            default => $category?->getName() ?? '—',
        };
    }

    public static function getExtendedTypes(): iterable
    {
        return [ContestType::class, TeamType::class, UserType::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['data_class'] === User::class) {
            $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) {
                $user = $event->getForm()->getData();
                if (!$user || !self::isEntrant($user)) {
                    return;
                }
                $team = $user->getTeam();
                $field = $event->getForm()->get('team');
                if (!in_array($team?->getCategory()?->getExternalid(), self::CATEGORIES, true)) {
                    $field->addError(new FormError('请为此账号选择个人选手或队伍。'));
                    return;
                }
                foreach ($team->getUsers() as $other) {
                    if ($other !== $user && self::isEntrant($other)) {
                        $field->addError(new FormError('该选手或队伍已有参赛账号。如需更换，请先停用原账号。'));
                        return;
                    }
                }
            });
            return;
        }

        $category = [
            'class' => TeamCategory::class,
            'choice_label' => self::categoryLabel(...),
            'query_builder' => static fn(EntityRepository $repo) => $repo->createQueryBuilder('category')
                ->where('category.externalid IN (:types)')
                ->setParameter('types', self::CATEGORIES)
                ->orderBy('category.externalid'),
            'required' => true,
            'placeholder' => '请选择组别',
            'invalid_message' => '请选择个人组或团队组。',
            'constraints' => [new NotNull(message: '请选择参赛组别。')],
        ];

        if ($options['data_class'] === Team::class) {
            $builder->remove('affiliation');
            $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($category) {
                $team = $event->getData();
                // Keep the native jury/system team form. New teams have no category yet.
                if ($team?->getTeamid() !== null && $team->getCategory()?->getVisible() === false) {
                    return;
                }
                $locked = $team?->getTeamid() && !$team->getSubmissions()->isEmpty();
                $event->getForm()->add('category', EntityType::class, $category + [
                    'disabled' => $locked,
                    'label' => '参赛组别',
                    'help' => $locked ? '已有提交记录，不能更改参赛组别。' : null,
                ]);
            });
            $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) {
                $team = $event->getForm()->getData();
                if (!$team?->getCategory() || $team->getHidden()) {
                    return;
                }
                if ($team->getAffiliation() === null) {
                    $team->setAffiliation($this->em->getRepository(TeamAffiliation::class)->findOneBy(['externalid' => 'xmu']));
                }
                foreach ($team->getContests() as $contest) {
                    if ($contest->isOpenToAllTeams() || !self::sameCategory(self::contestCategory($contest), $team->getCategory())) {
                        $event->getForm()->get('contests')->addError(new FormError(
                            sprintf('参赛组别与「%s」不符，请在比赛列表中取消选择这场比赛。', $contest->getName())
                        ));
                    }
                }
            });
            return;
        }

        // Native contest_form.html.twig shows the category field only while
        // #contest_openToAllTeams_1 (the second radio, No) is checked.
        $no = [
            'choices' => ['Yes' => true, 'No' => false],
            'expanded' => true,
            'mapped' => false,
            'disabled' => true,
            'data' => false,
        ];
        $builder->add('openToAllTeams', ChoiceType::class, $no + ['label' => '允许所有类型的账号参赛']);
        $builder->add('runtimeAsScoreTiebreaker', ChoiceType::class, $no + ['label' => '解题数相同时按程序运行时间排名']);
        $builder->add('scoreboardType', ChoiceType::class, [
            'label' => '赛制',
            'choices' => ['ICPC' => ScoreboardType::PASS_FAIL],
            'mapped' => false,
            'disabled' => true,
            'data' => ScoreboardType::PASS_FAIL,
        ]);
        $builder->add('teamCategories', EntityType::class, $category + [
            'label' => '参赛组别',
            'getter' => self::contestCategory(...),
            'setter' => static function (Contest $contest, ?TeamCategory $selected): void {
                if (!$selected) {
                    return;
                }
                $contest->setOpenToAllTeams(false)
                    ->setScoreboardType(ScoreboardType::PASS_FAIL)
                    ->setRuntimeAsScoreTiebreaker(false);
                // 组别未变时保留原关联和 Doctrine 集合快照。
                if (self::sameCategory(self::contestCategory($contest), $selected)) {
                    return;
                }
                foreach ($contest->getTeamCategories()->toArray() as $category) {
                    if ($category !== $selected) {
                        $contest->getTeamCategories()->removeElement($category);
                    }
                }
                $contest->addTeamCategory($selected);
            },
        ]);
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) {
            $race = $event->getForm()->getData();
            $group = $race ? self::contestCategory($race) : null;
            $choice = $event->getData()['teamCategories'] ?? null;
            if ($group && $choice !== null && (string)$group->getCategoryid() !== $choice
                && !$race->getSubmissions()->isEmpty()) {
                $event->getForm()->addError(new FormError('比赛已有提交记录，不能更改参赛组别。'));
            }
        });
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) {
            $form = $event->getForm();
            $contest = $form->getData();
            $selected = $form->get('teamCategories')->getData();
            if (!$contest || !$selected) {
                return;
            }
            foreach ($contest->getTeams() as $team) {
                if ($team->getCategory()?->getVisible() !== false && !self::sameCategory($team->getCategory(), $selected)) {
                    $form->get('teams')->addError(new FormError(
                        sprintf('「%s」的组别与本场比赛不符，请在参赛名单中取消选择。', $team->getEffectiveName())
                    ));
                }
            }
        });
    }

    private static function isEntrant(User $user): bool
    {
        $roles = $user->getRoleList();
        return $user->getEnabled() && in_array('team', $roles, true)
            && !array_intersect($roles, ['admin', 'jury', 'judgehost']);
    }

    private static function sameCategory(?TeamCategory $a, ?TeamCategory $b): bool
    {
        $group = $a?->getExternalid();
        return in_array($group, self::CATEGORIES, true) && $group === $b?->getExternalid();
    }

    private static function contestCategory(Contest $contest): ?TeamCategory
    {
        $categories = $contest->getTeamCategories();
        if ($categories->count() !== 1) {
            return null;
        }
        $category = $categories->first();
        return in_array($category->getExternalid(), self::CATEGORIES, true) ? $category : null;
    }
}
