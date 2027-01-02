<?php declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpKernel\KernelInterface;

final class XmuSrkVpService
{
    private const DEFAULT_DURATION = 18000;
    private const UNITS = ['ms' => 0.001, 's' => 1, 'min' => 60, 'h' => 3600, 'd' => 86400];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $catalogCache = null;

    public function __construct(private readonly KernelInterface $kernel) {}

    private function dataDir(): string
    {
        return $this->kernel->getProjectDir() . '/public/data/vp';
    }

    /**
     * @return array<string, array{
     *     id:string, label:string, format:string, nativeFormat:string, file:string,
     *     source:string, duration:int, teamCount:int, problemCount:int, startDate:string,
     *     referenceReveal:?array<string, mixed>
     * }>
     */
    public function catalog(): array
    {
        if ($this->catalogCache !== null) {
            return $this->catalogCache;
        }
        $path = $this->dataDir() . '/catalog.json';
        if (!is_file($path)) {
            return $this->catalogCache = [];
        }
        $raw = json_decode((string)file_get_contents($path), true);
        if (!is_array($raw)) {
            return $this->catalogCache = [];
        }
        $metaMap = [];
        $metaPath = $this->dataDir() . '/meta.json';
        if (is_file($metaPath)) {
            $decoded = json_decode((string)file_get_contents($metaPath), true);
            if (is_array($decoded)) {
                $metaMap = $decoded;
            }
        }
        $out = [];
        foreach ($raw as $item) {
            $id = (string)($item['id'] ?? '');
            $file = basename((string)($item['file'] ?? ''));
            if ($id === '' || $file === '' || !preg_match('/^[a-z0-9_-]+$/i', $id)) {
                continue;
            }
            $fmtTag = strtoupper((string)($item['format'] ?? 'ICPC'));
            $nativeFormat = $fmtTag === 'CCPC26' ? XmuContestFormat::CCPC : XmuContestFormat::ICPC;
            $meta = isset($metaMap[$id]) && is_array($metaMap[$id])
                ? [
                    'duration' => max(60, (int)($metaMap[$id]['duration'] ?? self::DEFAULT_DURATION)),
                    'teamCount' => (int)($metaMap[$id]['teamCount'] ?? 0),
                    'problemCount' => (int)($metaMap[$id]['problemCount'] ?? 0),
                    'startDate' => (string)($metaMap[$id]['startDate'] ?? ''),
                ]
                : $this->readMeta($file);
            $out[$id] = [
                'id' => $id,
                'label' => (string)($item['label'] ?? $id),
                'format' => $fmtTag,
                'nativeFormat' => $nativeFormat,
                'file' => $file,
                'source' => (string)($item['source'] ?? ''),
                'duration' => $meta['duration'],
                'teamCount' => $meta['teamCount'],
                'problemCount' => $meta['problemCount'],
                'startDate' => $meta['startDate'],
                'referenceReveal' => isset($item['referenceReveal']) && is_array($item['referenceReveal'])
                    ? $item['referenceReveal'] : null,
            ];
        }
        uasort($out, static fn(array $a, array $b): int =>
            strcmp($b['startDate'], $a['startDate']) ?: strcmp($a['id'], $b['id'])
        );
        return $this->catalogCache = $out;
    }

    /** @return array<string, mixed>|null */
    public function referenceReveal(): ?array
    {
        $all = $this->catalog();
        if (isset($all['ccpc2026xiamen']['referenceReveal'])) {
            return $all['ccpc2026xiamen']['referenceReveal'];
        }
        foreach ($all as $item) {
            if ($item['referenceReveal'] !== null) {
                return $item['referenceReveal'];
            }
        }
        return [
            'count' => 50,
            'ratio' => 0.2,
            'rounding' => 'floor',
            'denominator' => 'all',
            'includeOfficialOnly' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    public function contest(string $slug): ?array
    {
        return $this->catalog()[$slug] ?? null;
    }

    /** @return array{duration:int, teamCount:int, problemCount:int, startDate:string} */
    private function readMeta(string $file): array
    {
        $path = $this->dataDir() . '/' . $file;
        $fallback = ['duration' => self::DEFAULT_DURATION, 'teamCount' => 0, 'problemCount' => 0, 'startDate' => ''];
        if (!is_file($path)) {
            return $fallback;
        }
        $raw = json_decode((string)file_get_contents($path), true);
        if (!is_array($raw)) {
            return $fallback;
        }
        $dur = $raw['contest']['duration'] ?? null;
        $duration = self::DEFAULT_DURATION;
        if (is_array($dur) && count($dur) === 2 && is_numeric($dur[0]) && isset(self::UNITS[$dur[1]])) {
            $duration = max(60, (int)round((float)$dur[0] * self::UNITS[$dur[1]]));
        }
        $startAt = (string)($raw['contest']['startAt'] ?? '');
        return [
            'duration' => $duration,
            'teamCount' => is_array($raw['rows'] ?? null) ? count($raw['rows']) : 0,
            'problemCount' => is_array($raw['problems'] ?? null) ? count($raw['problems']) : 0,
            'startDate' => substr($startAt, 0, 10),
        ];
    }
}
