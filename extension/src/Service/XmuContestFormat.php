<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, ContestProblem};
use App\Utils\Scoreboard\Scoreboard;
use Doctrine\DBAL\{ArrayParameterType, Connection};

final class XmuContestFormat
{
    public const ICPC = 'icpc';
    public const CCPC = 'ccpc';
    public const FORMATS = [self::ICPC, self::CCPC];

    // CCPC26 匿名题揭晓默认门槛：通过队数达到 50 队或全部可见队伍的 20%（向下取整）。
    private const REVEAL_COUNT = 50;
    private const REVEAL_RATIO = 0.2;

    public function __construct(private readonly Connection $db) {}

    public static function normalize(?string $format): string
    {
        return strtolower(trim((string)$format)) === self::CCPC ? self::CCPC : self::ICPC;
    }

    public static function label(string $format): string
    {
        return self::normalize($format) === self::CCPC ? 'CCPC' : 'ICPC';
    }

    public function get(int $cid): string
    {
        $row = $this->db->fetchOne('SELECT format FROM xmu_contest_format WHERE cid = ?', [$cid]);
        return self::normalize(is_string($row) ? $row : null);
    }

    /**
     * @param int[] $cids
     * @return array<int, string>
     */
    public function map(array $cids): array
    {
        $cids = array_values(array_unique(array_map('intval', $cids)));
        if (!$cids) {
            return [];
        }
        $rows = $this->db->fetchAllKeyValue(
            'SELECT cid, format FROM xmu_contest_format WHERE cid IN (?)',
            [$cids],
            [ArrayParameterType::INTEGER]
        );
        $out = [];
        foreach ($cids as $cid) {
            $out[$cid] = self::normalize(isset($rows[$cid]) ? (string)$rows[$cid] : null);
        }
        return $out;
    }

    public function set(int $cid, string $format): void
    {
        $normalized = self::normalize($format);
        if ($normalized === self::ICPC) {
            $this->db->executeStatement('DELETE FROM xmu_contest_format WHERE cid = ?', [$cid]);
            return;
        }
        $this->db->executeStatement(
            'INSERT INTO xmu_contest_format (cid, format) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE format = VALUES(format)',
            [$cid, $normalized]
        );
    }

    /**
     * 计算 DOMjudge 榜单的 CCPC26 匿名题揭晓布局。
     * 仅在 CCPC 赛制、非评委视角、且尚未封榜/结束时生效；全显时返回 null。
     *
     * @return array{
     *     visible: list<ContestProblem>,
     *     hidden: list<ContestProblem>,
     *     visibleCount: int,
     *     threshold: int,
     *     rowOrder: array<int, list<ContestProblem>>,
     *     hiddenIds: array<int, true>
     * }|null
     */
    public static function ccpcLayout(?Scoreboard $scoreboard, ?Contest $contest, string $format, bool $jury): ?array
    {
        if ($jury || $scoreboard === null || $contest === null || self::normalize($format) !== self::CCPC) {
            return null;
        }
        $freeze = $scoreboard->getFreezeData();
        if ($freeze->stopped() || $freeze->showFrozen()) {
            return null;
        }

        $problems = array_values($scoreboard->getProblems());
        if (!$problems) {
            return null;
        }
        $scores = $scoreboard->getScores();
        $matrix = $scoreboard->getMatrix();
        $denominator = count($scores);
        if ($denominator <= 0) {
            $threshold = self::REVEAL_COUNT;
        } else {
            $ratioCount = (int)floor($denominator * self::REVEAL_RATIO);
            if ($ratioCount < 1) {
                $ratioCount = 1;
            }
            $threshold = min(self::REVEAL_COUNT, $ratioCount);
        }

        $visible = [];
        $hidden = [];
        foreach ($problems as $cp) {
            $pid = $cp->getProbid();
            $accepted = 0;
            foreach ($scores as $tid => $_score) {
                if (!empty($matrix[$tid][$pid]) && $matrix[$tid][$pid]->isCorrect) {
                    ++$accepted;
                }
            }
            if ($accepted >= $threshold) {
                $visible[] = $cp;
            } else {
                $hidden[] = $cp;
            }
        }
        if (!$hidden) {
            return null;
        }

        $hiddenIds = [];
        foreach ($hidden as $cp) {
            $hiddenIds[$cp->getProbid()] = true;
        }
        $probIndex = [];
        foreach ($problems as $i => $cp) {
            $probIndex[$cp->getProbid()] = $i;
        }

        $rowOrder = [];
        foreach ($scores as $tid => $_score) {
            $teamHidden = $hidden;
            usort($teamHidden, static function (ContestProblem $a, ContestProblem $b) use ($matrix, $tid, $probIndex): int {
                $ia = $matrix[$tid][$a->getProbid()] ?? null;
                $ib = $matrix[$tid][$b->getProbid()] ?? null;
                $ga = $ia?->isCorrect ? 0 : (($ia && ($ia->numSubmissions > 0 || $ia->numSubmissionsPending > 0)) ? 1 : 2);
                $gb = $ib?->isCorrect ? 0 : (($ib && ($ib->numSubmissions > 0 || $ib->numSubmissionsPending > 0)) ? 1 : 2);
                if ($ga !== $gb) {
                    return $ga <=> $gb;
                }
                if ($ga === 0) {
                    $ta = (float)$ia->time;
                    $tb = (float)$ib->time;
                    if ($ta !== $tb) {
                        return $ta <=> $tb;
                    }
                }
                return ($probIndex[$a->getProbid()] ?? 0) <=> ($probIndex[$b->getProbid()] ?? 0);
            });
            $rowOrder[$tid] = array_merge($visible, $teamHidden);
        }

        return [
            'visible' => $visible,
            'hidden' => $hidden,
            'visibleCount' => count($visible),
            'threshold' => $threshold,
            'rowOrder' => $rowOrder,
            'hiddenIds' => $hiddenIds,
        ];
    }
}
