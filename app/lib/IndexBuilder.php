<?php

require_once __DIR__ . '/Text.php';

final class IndexBuilder
{
    private array $config;
    private array $report = [];
    private ?string $historyThrough;

    public function __construct(array $config, ?string $historyThrough = null)
    {
        $this->config = $config;
        $this->historyThrough = $historyThrough;
    }

    public function report(): array
    {
        return $this->report;
    }

    public function build(): array
    {
        $this->report = [
            'catalog_rows' => 0,
            'catalog_docs' => 0,
            'history_files' => 0,
            'history_entries' => 0,
            'fuzzy_matches' => [],
            'unmatched' => [],
        ];

        $catalog = $this->loadCatalog($this->config['paths']['catalog']);
        $docs = $catalog;
        $monthLists = [];
        $nowYear = (int) date('Y');
        $nowMonth = (int) date('n');

        $this->report['catalog_docs'] = count($docs);

        $files = glob($this->config['paths']['history'] . '/top_50_*.txt') ?: [];
        sort($files);
        $matchCache = [];

        foreach ($files as $file) {
            $info = $this->parseFileInfo($file);
            if ($info === null) {
                continue;
            }
            if (
                $this->historyThrough !== null
                && $info['month'] !== null
                && sprintf('%04d-%02d', $info['year'], $info['month']) > $this->historyThrough
            ) {
                continue;
            }

            $lines = file($file, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                continue;
            }
            if ($lines) {
                $lines[0] = preg_replace('/^\xEF\xBB\xBF/', '', $lines[0]) ?? $lines[0];
            }
            $lines = array_values(array_filter(array_map('trim', $lines), static fn ($line) => $line !== ''));
            $total = count($lines);
            if ($total === 0) {
                continue;
            }

            $this->report['history_files']++;

            $age = max(0, ($nowYear - $info['year']) * 12 + ($nowMonth - $info['month']));
            $weight = exp(-$age / 9.0);
            $monthKey = sprintf('%04d-%02d', $info['year'], $info['month']);

            $seenInFile = [];

            foreach ($lines as $index => $rawName) {
                $rank = $index + 1;
                $normalized = Text::normalize($rawName);
                if ($normalized === '' || $normalized === 'deuda previa') {
                    continue;
                }

                $this->report['history_entries']++;
                $key = $this->resolveHistoryKey($rawName, $normalized, $docs, $matchCache);

                if ($key === null) {
                    continue;
                }

                if (isset($seenInFile[$key])) {
                    continue;
                }
                $seenInFile[$key] = true;

                $positionScore = 1.0 - (($rank - 1) / max(1, $total));
                $contribution = $weight * $positionScore;

                $doc = &$docs[$key];
                $doc['raw_score'] += $contribution;
                $doc['appearances']++;
                $doc['best_rank'] = $doc['best_rank'] === 0 ? $rank : min($doc['best_rank'], $rank);
                $doc['rank_sum'] += $rank;
                $doc['rank_n']++;

                if ($info['month'] !== null && $monthKey !== null) {
                    $doc['monthly_appearances']++;
                    $doc['month_ranks'][$monthKey] = isset($doc['month_ranks'][$monthKey])
                        ? min($doc['month_ranks'][$monthKey], $rank)
                        : $rank;

                    $monthNumber = $info['month'];
                    if (!isset($doc['season'][$monthNumber])) {
                        $doc['season'][$monthNumber] = ['count' => 0, 'score' => 0.0, 'rank_sum' => 0];
                    }
                    $doc['season'][$monthNumber]['count']++;
                    $doc['season'][$monthNumber]['score'] += $contribution;
                    $doc['season'][$monthNumber]['rank_sum'] += $rank;

                    if (!isset($monthLists[$monthKey])) {
                        $monthLists[$monthKey] = [];
                    }
                    if (!in_array($key, $monthLists[$monthKey], true)) {
                        $monthLists[$monthKey][] = $key;
                    }
                }
                unset($doc);
            }
        }

        $maxRaw = 0.0;
        $totalLength = 0;
        $df = [];

        foreach ($docs as $doc) {
            $maxRaw = max($maxRaw, (float) $doc['raw_score']);
            $totalLength += (int) $doc['len'];
            foreach ($doc['tokens'] as $token => $count) {
                $df[$token] = ($df[$token] ?? 0) + 1;
            }
        }

        $docCount = count($docs);
        $avgLength = $docCount > 0 ? $totalLength / $docCount : 0.0;
        $aliasMap = [];

        foreach ($docs as $key => &$doc) {
            $doc['popularity'] = $maxRaw > 0 ? ((float) $doc['raw_score'] / $maxRaw) : 0.0;
            $doc['avg_rank'] = $doc['rank_n'] > 0 ? $doc['rank_sum'] / $doc['rank_n'] : null;
            $doc['aliases'] = array_values(array_unique(array_filter($doc['aliases'])));
            foreach ($doc['aliases'] as $alias) {
                if ($alias !== '') {
                    $aliasMap[$alias] = $key;
                }
            }
            $aliasMap[$key] = $key;
        }
        unset($doc);

        ksort($monthLists);

        return [
            'meta' => [
                'built_at' => time(),
                'now_year' => $nowYear,
                'now_month' => $nowMonth,
                'catalog_rows' => $this->report['catalog_rows'],
                'catalog_docs' => $this->report['catalog_docs'],
                'history_files' => $this->report['history_files'],
                'history_entries' => $this->report['history_entries'],
                'docs_count' => $docCount,
                'avg_doc_len' => round($avgLength, 4),
                'months' => array_keys($monthLists),
            ],
            'docs' => $docs,
            'df' => $df,
            'alias_map' => $aliasMap,
            'month_lists' => $monthLists,
        ];
    }

    private function loadCatalog(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('No se encontró el catálogo: ' . $path);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('No se pudo abrir el catálogo.');
        }

        $docs = [];
        $header = true;

        while (($row = fgetcsv($handle, 0, ';')) !== false) {
            if ($header) {
                $header = false;
                continue;
            }
            if (count($row) < 2) {
                continue;
            }

            $id = trim((string) $row[0]);
            $name = trim((string) $row[1]);
            $name = preg_replace('/^\xEF\xBB\xBF/', '', $name) ?? $name;
            if ($id === '' || $name === '') {
                continue;
            }

            $this->report['catalog_rows']++;
            $display = Text::cleanDisplay($name);
            $key = Text::normalize($display);
            if ($key === '') {
                continue;
            }

            if (!isset($docs[$key])) {
                $tokens = Text::tokenCounts($display);
                $docs[$key] = [
                    'key' => $key,
                    'name' => $display,
                    'ids' => [],
                    'catalog' => true,
                    'aliases' => [$key],
                    'tokens' => $tokens,
                    'len' => array_sum($tokens),
                    'raw_score' => 0.0,
                    'popularity' => 0.0,
                    'appearances' => 0,
                    'monthly_appearances' => 0,
                    'best_rank' => 0,
                    'avg_rank' => null,
                    'rank_sum' => 0,
                    'rank_n' => 0,
                    'month_ranks' => [],
                    'season' => [],
                ];
            }

            if (!in_array($id, $docs[$key]['ids'], true)) {
                $docs[$key]['ids'][] = $id;
            }

            $rawAlias = Text::normalize($name);
            if ($rawAlias !== '') {
                $docs[$key]['aliases'][] = $rawAlias;
            }
        }

        fclose($handle);

        return $docs;
    }

    private function parseFileInfo(string $file): ?array
    {
        $base = strtolower(pathinfo($file, PATHINFO_FILENAME));

        if (preg_match('/^top_50_([a-z]+)_(\d{4})$/', $base, $matches)) {
            $month = Text::monthNumber($matches[1]);
            if ($month !== null) {
                return ['year' => (int) $matches[2], 'month' => $month];
            }
        }

        return null;
    }

    private function resolveHistoryKey(string $rawName, string $normalized, array &$docs, array &$cache): ?string
    {
        if (isset($docs[$normalized])) {
            return $normalized;
        }
        if (array_key_exists($normalized, $cache)) {
            return $cache[$normalized];
        }

        $bestKey = null;
        $bestScore = 0.0;
        $bestTokenScore = 0.0;
        $queryTokens = Text::tokens($rawName);

        foreach ($docs as $key => $doc) {
            if (empty($doc['catalog'])) {
                continue;
            }
            $tokenScore = Text::jaccard($queryTokens, array_keys($doc['tokens']));
            if ($tokenScore < 0.55) {
                continue;
            }
            $score = Text::similarity($normalized, $key);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestKey = $key;
                $bestTokenScore = $tokenScore;
            }
        }

        if ($bestKey !== null && $bestScore >= 0.88 && $bestTokenScore >= 0.55) {
            $docs[$bestKey]['aliases'][] = $normalized;
            $this->report['fuzzy_matches'][] = [
                'from' => $rawName,
                'to' => $docs[$bestKey]['name'],
                'score' => round($bestScore, 3),
            ];
            $cache[$normalized] = $bestKey;

            return $bestKey;
        }

        $display = Text::cleanDisplay($rawName);
        if ($display === '') {
            $cache[$normalized] = null;

            return null;
        }

        $tokens = Text::tokenCounts($display);
        $docs[$normalized] = [
            'key' => $normalized,
            'name' => $display,
            'ids' => [],
            'catalog' => false,
            'aliases' => [$normalized],
            'tokens' => $tokens,
            'len' => array_sum($tokens),
            'raw_score' => 0.0,
            'popularity' => 0.0,
            'appearances' => 0,
            'monthly_appearances' => 0,
            'best_rank' => 0,
            'avg_rank' => null,
            'rank_sum' => 0,
            'rank_n' => 0,
            'month_ranks' => [],
            'season' => [],
        ];
        $this->report['unmatched'][] = $rawName;
        $cache[$normalized] = $normalized;

        return $normalized;
    }
}
