<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, ContestProblem, Problem, User};
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException};

/** 比赛设置和题库建题共用同一套草稿权限与配题规则。 */
final class XmuContestDraft
{
    // Radix Colors。只用于自动配色，手选和题包指定的颜色沿用原值。
    public const DEFAULT_COLOR = '#0d74ce';
    public const COLORS = [
        '#ce2c31', self::DEFAULT_COLOR, '#ffc53d', '#218358', '#6550b9',
        '#ec9455', '#3db9cf', '#c2298a', '#8db654', '#3358d4',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
    ) {}

    private function manager(): ?User
    {
        $user = $this->security->getUser();
        return $user instanceof User && $user->getEnabled() && $this->security->isGranted('IS_AUTHENTICATED_FULLY')
            && ($this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted('ROLE_JURY')) ? $user : null;
    }

    public function author(): int
    {
        return $this->manager()?->getUserid()
            ?? throw new AccessDeniedHttpException('只有管理员或评委可以创建或管理比赛。');
    }

    /** @return array{Contest, bool} */
    public function find(int $cid, bool $lock = false): array
    {
        $this->author();
        $editable = $this->em->getConnection()->fetchOne(
            'SELECT (' . XmuContestCheck::EDITABLE_DRAFT . ')
               FROM contest c LEFT JOIN xmu_contest_author a ON a.cid = c.cid
              WHERE c.cid = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$cid]
        );
        if ($editable === false) {
            throw new NotFoundHttpException();
        }
        return [$this->em->find(Contest::class, $cid) ?? throw new NotFoundHttpException(), (bool)$editable];
    }

    public function requireEditable(int $cid, ?bool $lock = null): Contest
    {
        [$contest, $editable] = $this->find($cid, $lock ?? $this->em->getConnection()->isTransactionActive());
        if (!$editable) {
            throw new ConflictHttpException('仅可编辑未发布、未锁定且没有参赛记录的草稿比赛。');
        }
        return $contest;
    }

    public function includes(int $cid, int $pid): bool
    {
        return $this->manager() && $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM contest c JOIN xmu_contest_author a ON a.cid = c.cid
               JOIN contestproblem cp ON cp.cid = c.cid
              WHERE c.cid = ? AND cp.probid = ? AND ' . XmuContestCheck::EDITABLE_DRAFT,
            [$cid, $pid]
        );
    }

    /** @return array<int, string> 题目编号与比赛题号，顺序与赛前检查一致。 */
    public function labels(Contest $contest): array
    {
        return $this->em->getConnection()->fetchAllKeyValue(
            'SELECT probid, shortname FROM contestproblem WHERE cid = ? ORDER BY LENGTH(shortname), shortname',
            [$contest->getCid()]
        );
    }

    /** 在同一个草稿事务中读取。提交时先锁定比赛，避免旧页面覆盖赛程、参赛组别或后台改过的题号。 */
    public function version(int $cid): string
    {
        $db = $this->em->getConnection();
        return hash('sha256', serialize([
            $db->fetchAssociative('SELECT * FROM contest WHERE cid = ?', [$cid]),
            $db->fetchFirstColumn('SELECT categoryid FROM contestteamcategory WHERE cid = ? ORDER BY categoryid', [$cid]),
            $db->fetchFirstColumn('SELECT langid FROM contestlanguage WHERE cid = ? ORDER BY langid', [$cid]),
            $db->fetchAllAssociative('SELECT * FROM contestproblem WHERE cid = ? ORDER BY probid', [$cid]),
            $db->fetchFirstColumn('SELECT submitid FROM submission WHERE cid = ? ORDER BY submitid', [$cid]),
            (bool)$db->fetchOne('SELECT 1 FROM xmu_rated_contest WHERE cid = ?', [$cid]),
        ]));
    }

    /** 从比赛中移除题目时保留旧版导入题的题库归属。 */
    public function detach(ContestProblem $entry): void
    {
        $problem = $entry->getProblem();
        if (str_starts_with((string)$problem->getExternalid(), 'xmu-' . $entry->getCid() . '-')) {
            $this->em->getConnection()->executeStatement(
                'INSERT IGNORE INTO xmu_problem_author (probid, userid)
                    SELECT ?, userid FROM xmu_contest_author WHERE cid = ?',
                [$problem->getProbid(), $entry->getCid()]
            );
        }
        $this->em->remove($entry);
    }

    /** @return array{string, string} 追加时顺延原题号（如 Q1、Q2），换序时从 A 重新编号。 */
    public static function defaults(int $index, string $previous): array
    {
        $label = $previous === '' ? 'A' : preg_replace_callback(
            '/([0-9]+|[A-Za-z]+)$/D', static fn(array $m) => str_increment($m[1]), $previous
        );
        if ($label === $previous) {
            $label .= '1';
        }
        if (strlen($label) > 16) {
            throw new DomainException('自动分配的题号超出 16 个字符，请先调整本场题号。');
        }
        return [$label, self::COLORS[$index % count(self::COLORS)]];
    }

    /** 建题前由 requireEditable 锁定草稿。新题与配题在同一事务提交。 */
    public function attach(Contest $contest, Problem $problem, string $label = ''): void
    {
        $db = $this->em->getConnection();
        if (!$db->isTransactionActive()) {
            throw new \LogicException('需要在草稿事务内添加题目。');
        }
        $used = $this->labels($contest);
        if ($label === '') {
            [$label, $color] = self::defaults(count($used), $used ? end($used) : '');
        } elseif (!preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $label)
            || in_array(strtoupper($label), array_map('strtoupper', $used), true)) {
            throw new DomainException("题号 {$label} 无效或与本场已有题号重复。");
        } else {
            $color = self::DEFAULT_COLOR;
        }
        $entry = (new ContestProblem())->setContest($contest)->setProblem($problem)
            ->setShortname($label)->setColor($color)->setAllowSubmit(true)->setAllowJudge(true);
        $this->em->persist($entry);
        $this->em->flush();
    }
}
