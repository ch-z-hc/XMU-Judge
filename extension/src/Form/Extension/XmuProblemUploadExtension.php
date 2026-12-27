<?php declare(strict_types=1);

namespace App\Form\Extension;

use App\Entity\{Contest, SubmissionSource};
use App\Form\Type\ProblemUploadType;
use App\Service\{XmuContestCheck, XmuContestDraft, XmuImportProblemService, XmuProblemAccess};
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Form\{AbstractTypeExtension, FormBuilderInterface, FormError, FormEvent, FormEvents, FormInterface, FormView};
use Symfony\Component\HttpFoundation\{RedirectResponse, RequestStack};
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** 原生题包表单。由草稿进入时只允许更新该场已经关联的题目。 */
final class XmuProblemUploadExtension extends AbstractTypeExtension
{
    public const TARGET = '_xmu_problem_upload_contest';
    public const RETURN_TO_DRAFT = '_xmu_problem_return';

    public function __construct(
        private readonly RequestStack $requests,
        private readonly Connection $db,
        private readonly XmuContestDraft $drafts,
        private readonly XmuContestCheck $check,
        private readonly XmuProblemAccess $access,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    public static function getExtendedTypes(): iterable
    {
        return [ProblemUploadType::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $request = $this->requests->getCurrentRequest();
        if (!$request || !in_array($request->attributes->get('_route'), ['jury_problem_edit', 'jury_import_export'], true)) {
            return;
        }
        $pid = $request->attributes->getInt('probId');
        $cid = $pid ? $request->query->getInt('contest') : 0;
        if ($cid) {
            $draft = $this->drafts->requireEditable($cid);
            if (!$this->drafts->includes($cid, $pid)) {
                throw new ConflictHttpException('本场题单已更改，请返回比赛设置重新选择。');
            }
            $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($draft): void {
                $event->setData(['contest' => $draft]);
            });
        } elseif (!$pid) {
            $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event): void {
                $contest = $event->getData()['contest'] ?? null;
                if ($contest && ($contest->isLocked() || $contest->getFinalizetime() !== null)) {
                    $event->setData(['contest' => null]);
                }
            });
        }

        // 原生控制器会以后台当前比赛覆盖选中的场次，保存通过 Symfony 校验的实际选择供导入服务使用。
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($request, $cid): void {
            $form = $event->getForm();
            if (!$form->isValid()) {
                return;
            }
            $contest = $form->get('contest')->getData();
            if ($contest && ($contest->isLocked() || $contest->getFinalizetime() !== null)) {
                $form->addError(new FormError('比赛已锁定或成绩已确认，请选择其他场次。'));
                return;
            }
            if ($cid && $contest?->getCid() !== $cid) {
                $form->addError(new FormError('验题场次已变化，请返回比赛设置核对。'));
                return;
            }
            $request->attributes->set(self::TARGET, $contest);
        }, -100);
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $request = $this->requests->getCurrentRequest();
        $view->vars['verification'] = null;
        // 题库与比赛的简化导入也复用此表单，但移除了原生的关联比赛字段。
        if (!$form->has('contest') || !$request
            || !in_array($request->attributes->get('_route'), ['jury_problem_edit', 'jury_import_export'], true)) {
            return;
        }
        $editing = $request->attributes->get('_route') === 'jury_problem_edit';
        if ($editing && $request->query->getInt('contest')) {
            $cid = $request->query->getInt('contest');
            $pid = $request->attributes->getInt('probId');
            $draft = $this->drafts->requireEditable($cid);
            $rows = array_column($this->check->inspect($draft)['rows'], null, 'pid');
            $submissions = $this->db->fetchAllAssociative(
                'SELECT s.submitid, j.judgingid, j.result, s.rejudgingid, j.errorid FROM submission s
                   LEFT JOIN judging j ON j.submitid = s.submitid AND j.cid = s.cid AND j.valid = 1
                  WHERE s.cid = ? AND s.probid = ? AND s.source = ? AND s.expected_results IS NOT NULL AND s.valid = 1
                  ORDER BY s.submitid', [$cid, $pid, SubmissionSource::PROBLEM_IMPORT->value]
            );
            $view->vars['verification'] = ['cid' => $cid, 'name' => $draft->getName(),
                'impact' => $this->access->impact($pid, true),
                'mayUpdate' => XmuImportProblemService::allowsDraftUpdate($this->db, $cid, $pid),
                'row' => $rows[$pid] ?? throw new ConflictHttpException('本场题单已更改，请重新选择。'),
                'submissions' => $submissions];
            return;
        }

        // 只在导入新题时预览空缺题号的默认值。提交时在场次锁内重新计算。
        $labels = $editing ? [] : $this->db->fetchAllKeyValue(
            'SELECT cid, shortname FROM contestproblem ORDER BY cid, LENGTH(shortname), shortname'
        );
        foreach ($view['contest']->vars['choices'] as $choice) {
            if ($choice->data instanceof Contest) {
                $id = $choice->data->getCid();
                $choice->label = XmuContestChoiceExtension::label($choice->data->getName()) . "（#{$id}）";
                if ($choice->data->isLocked() || $choice->data->getFinalizetime() !== null) {
                    $choice->attr['disabled'] = true;
                    $choice->label .= $choice->data->isLocked() ? ' 已锁定' : ' 成绩已确认';
                    continue;
                }
                if ($editing) {
                    continue;
                }
                try {
                    [$label] = XmuContestDraft::defaults(0, $labels[$id] ?? '');
                    $choice->attr['data-next-label'] = preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $label) ? $label : '';
                } catch (DomainException) {
                    $choice->attr['data-next-label'] = '';
                }
            }
        }
    }

    #[AsEventListener]
    public function returnToDraft(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if (!$response instanceof RedirectResponse || $request->attributes->get('_route') !== 'jury_problem_edit'
            || !$request->attributes->has(self::TARGET) || !$request->query->getInt('contest')) {
            return;
        }
        // 原生控制器无论成功还是失败都跳转到题目页。出错时留在本场验题以便重试。
        $target = $request->attributes->get(self::RETURN_TO_DRAFT);
        $response->setTargetUrl($target ? $this->urls->generate('xmu_manage_edit', $target)
            : $this->urls->generate('jury_problem_edit', ['probId' => $request->attributes->getInt('probId'),
                'contest' => $request->query->getInt('contest'), '_fragment' => 'xmu-verify']));
    }
}
