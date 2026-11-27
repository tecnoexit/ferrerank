<?php

require_once __DIR__ . '/Text.php';

final class Retriever
{
    private array $config;
    private array $docs;
    private array $df;
    private array $aliasMap;
    private array $monthLists;
    private int $docCount;
    private float $avgLength;

    public function __construct(array $config, array $index)
    {
        $this->config = $config;
        $this->docs = $index['docs'];
        $this->df = $index['df'];
        $this->aliasMap = $index['alias_map'] ?? [];
        $this->monthLists = $index['month_lists'];
        $this->docCount = max(1, count($this->docs));
        $this->avgLength = max(0.01, (float) ($index['meta']['avg_doc_len'] ?? 1.0));
    }

    public function search(string $query, int $month, array $cartItems = [], int $limit = 12, string $context = '', array $expansionTerms = []): array
    {
        $month = max(1, min(12, $month));
        $limit = max(1, min(30, $limit));
        $query = trim($query);
        $terms = $this->buildTerms($query);
        foreach ($this->buildTerms($context) as $term => $info) {
            if (!isset($terms[$term])) {
                $contextBoost = (float) ($this->config['context_term_boosts'][$term] ?? 1.0);
                $terms[$term] = [
                    'weight' => 0.35 * (float) $info['weight'] * $contextBoost,
                    'query_tf' => (int) $info['query_tf'],
                    'core' => false,
                ];
            }
        }
        $expansionWeight = (float) ($this->config['llm']['expansion']['weight'] ?? 0.55);
        foreach ($expansionTerms as $expansion) {
            foreach ($this->buildTerms((string) $expansion) as $token => $info) {
                if (!isset($terms[$token])) {
                    $terms[$token] = [
                        'weight' => $expansionWeight,
                        'query_tf' => 1,
                        'core' => true,
                    ];
                }
            }
        }
        $queryNormalized = Text::normalize($query);
        $hasQuery = !empty($terms);
        $cartItems = array_values(array_filter(array_map(static fn ($item) => trim((string) $item), $cartItems), static fn ($item) => $item !== ''));
        $cartKeys = $this->resolveCart($cartItems);
        $hasCart = !empty($cartKeys);

        $seasonMax = 0.0;
        foreach ($this->docs as $doc) {
            if (empty($doc['catalog'])) {
                continue;
            }
            $seasonMax = max($seasonMax, (float) ($doc['season'][$month]['score'] ?? 0.0));
        }

        $complement = $this->complementScores($month, $cartKeys);
        $complementMax = $complement ? max($complement) : 0.0;

        $raw = [];

        foreach ($this->docs as $key => $doc) {
            if (empty($doc['catalog']) || in_array($key, $cartKeys, true)) {
                continue;
            }

            $lexical = 0.0;
            if ($hasQuery) {
                $docTokens = $doc['tokens'];
                $dl = max(1, (int) $doc['len']);
                $allPresent = true;
                $coreMatched = false;

                foreach ($terms as $term => $termInfo) {
                    $tf = 0.0;
                    $idf = 0.0;
                    $matched = false;

                    foreach ($docTokens as $docToken => $frequency) {
                        if ($docToken === $term) {
                            $tf += $frequency;
                            $idf = max($idf, $this->idf($docToken));
                            $matched = true;
                            continue;
                        }

                        $pluralMatch = $docToken === $term . 's'
                            || $docToken === $term . 'es'
                            || $term === $docToken . 's'
                            || $term === $docToken . 'es';

                        if ($pluralMatch) {
                            $tf += $frequency;
                            $idf = max($idf, $this->idf($docToken));
                            $matched = true;
                            continue;
                        }

                        if (
                            strlen($term) >= 6
                            && strlen($docToken) >= 6
                            && substr($term, 0, 4) === substr($docToken, 0, 4)
                            && levenshtein($term, $docToken) <= 1
                        ) {
                            $tf += $frequency;
                            $idf = max($idf, $this->idf($docToken));
                            $matched = true;
                        }
                    }

                    if (!$matched) {
                        $allPresent = false;
                        continue;
                    }

                    if (!empty($termInfo['core'])) {
                        $coreMatched = true;
                    }

                    $denominator = $tf + 1.4 * (1.0 - 0.75 + 0.75 * ($dl / $this->avgLength));
                    $lexical += (float) $termInfo['weight'] * $idf * (($tf * (1.4 + 1.0)) / max(0.0001, $denominator));
                }

                if ($queryNormalized !== '') {
                    if ($key === $queryNormalized) {
                        $lexical += 3.0;
                    } elseif (str_contains(' ' . $key . ' ', ' ' . $queryNormalized . ' ')) {
                        $lexical += 1.8;
                    }
                }

                if ($allPresent && count($terms) > 1) {
                    $lexical += 0.35;
                }

                if ($lexical <= 0.0) {
                    continue;
                }
            }

            $raw[$key] = [
                'lexical' => $lexical,
                'core' => $hasQuery ? $coreMatched : true,
                'popularity' => (float) ($doc['popularity'] ?? 0.0),
                'seasonal' => $seasonMax > 0 ? ((float) ($doc['season'][$month]['score'] ?? 0.0) / $seasonMax) : 0.0,
                'complement' => $complementMax > 0 ? (($complement[$key] ?? 0.0) / $complementMax) : 0.0,
            ];
        }

        if ($hasQuery && $context === '' && !empty($raw)) {
            $anyCore = false;
            foreach ($raw as $signals) {
                if (!empty($signals['core'])) {
                    $anyCore = true;
                    break;
                }
            }
            if ($anyCore) {
                $raw = array_filter($raw, static fn (array $signals) => !empty($signals['core']));
            }
        }

        if ($hasQuery && empty($raw)) {
            $hasQuery = false;
            $terms = [];
        }

        if (!$hasQuery && !$hasCart) {
            $raw = [];
            foreach ($this->docs as $key => $doc) {
                if (empty($doc['catalog'])) {
                    continue;
                }
                $raw[$key] = [
                    'lexical' => 0.0,
                    'core' => true,
                    'popularity' => (float) ($doc['popularity'] ?? 0.0),
                    'seasonal' => $seasonMax > 0 ? ((float) ($doc['season'][$month]['score'] ?? 0.0) / $seasonMax) : 0.0,
                    'complement' => 0.0,
                ];
            }
        } elseif (!$hasQuery && $hasCart && empty($raw)) {
            foreach ($this->docs as $key => $doc) {
                if (empty($doc['catalog']) || in_array($key, $cartKeys, true)) {
                    continue;
                }
                $raw[$key] = [
                    'lexical' => 0.0,
                    'core' => true,
                    'popularity' => (float) ($doc['popularity'] ?? 0.0),
                    'seasonal' => $seasonMax > 0 ? ((float) ($doc['season'][$month]['score'] ?? 0.0) / $seasonMax) : 0.0,
                    'complement' => $complementMax > 0 ? (($complement[$key] ?? 0.0) / $complementMax) : 0.0,
                ];
            }
        }

        $maxLexical = 0.0;
        foreach ($raw as $signals) {
            $maxLexical = max($maxLexical, (float) $signals['lexical']);
        }

        $items = [];
        foreach ($raw as $key => $signals) {
            $lexicalNorm = $maxLexical > 0 ? $signals['lexical'] / $maxLexical : 0.0;

            if ($hasQuery && $hasCart) {
                $score = 0.50 * $lexicalNorm + 0.18 * $signals['popularity'] + 0.12 * $signals['seasonal'] + 0.20 * $signals['complement'];
            } elseif ($hasQuery) {
                $score = 0.68 * $lexicalNorm + 0.22 * $signals['popularity'] + 0.10 * $signals['seasonal'];
            } elseif ($hasCart) {
                $score = 0.42 * $signals['complement'] + 0.38 * $signals['popularity'] + 0.20 * $signals['seasonal'];
            } else {
                // Combinacion convexa: con peso 0,28 equivale al 0,72/0,28
                // historico; con peso 0 queda popularidad pura.
                $seasonalWeight = max(0.0, min(1.0, (float) ($this->config['recommendations']['trending_seasonal_weight'] ?? 0.28)));
                $score = (1.0 - $seasonalWeight) * $signals['popularity'] + $seasonalWeight * $signals['seasonal'];
            }

            $doc = $this->docs[$key];
            $docMonthAvg = null;
            if (isset($doc['season'][$month]) && $doc['season'][$month]['count'] > 0) {
                $docMonthAvg = $doc['season'][$month]['rank_sum'] / $doc['season'][$month]['count'];
            }

            $lastMonth = null;
            $lastRank = null;
            if (!empty($doc['month_ranks'])) {
                $dates = array_keys($doc['month_ranks']);
                sort($dates);
                $lastMonth = end($dates) ?: null;
                $lastRank = $lastMonth !== null ? $doc['month_ranks'][$lastMonth] : null;
            }

            $items[] = [
                'key' => $key,
                'name' => $doc['name'],
                'ids' => array_values($doc['ids']),
                'catalog' => (bool) $doc['catalog'],
                'score' => round($score, 4),
                'lexical' => round($lexicalNorm, 4),
                'popularity' => round($signals['popularity'], 4),
                'seasonal' => round($signals['seasonal'], 4),
                'complement' => round($signals['complement'], 4),
                'appearances' => (int) $doc['appearances'],
                'monthly_appearances' => (int) $doc['monthly_appearances'],
                'best_rank' => (int) $doc['best_rank'],
                'avg_rank' => $doc['avg_rank'] !== null ? round((float) $doc['avg_rank'], 2) : null,
                'month_avg_rank' => $docMonthAvg !== null ? round($docMonthAvg, 2) : null,
                'last_month' => $lastMonth,
                'last_rank' => $lastRank,
            ];
        }

        usort($items, static function (array $left, array $right): int {
            if ($left['score'] === $right['score']) {
                return $right['popularity'] <=> $left['popularity'];
            }

            return $right['score'] <=> $left['score'];
        });

        if ($hasQuery) {
            $items = array_values(array_filter($items, static fn (array $item) => $item['lexical'] > 0.0));
        }

        $items = array_slice($items, 0, $limit);

        return [
            'items' => $items,
            'meta' => [
                'mode' => $hasQuery && $hasCart ? 'hybrid' : ($hasQuery ? 'query' : ($hasCart ? 'cart' : 'trending')),
                'month' => $month,
                'query_terms' => array_keys($terms),
                'expansion_terms' => array_values($expansionTerms),
                'cart_keys' => $cartKeys,
            ],
        ];
    }

    public function trending(int $month, int $limit = 8): array
    {
        return $this->search('', $month, [], $limit);
    }

    public function coversVocabulary(string $term): bool
    {
        foreach (Text::tokenCounts($term) as $token => $count) {
            if (isset($this->df[$token])) {
                return true;
            }
            foreach ([$token . 's', $token . 'es'] as $variant) {
                if (isset($this->df[$variant])) {
                    return true;
                }
            }
            if (strlen($token) >= 6) {
                foreach ($this->df as $docToken => $frequency) {
                    if (
                        strlen($docToken) >= 6
                        && substr($token, 0, 4) === substr($docToken, 0, 4)
                        && levenshtein($token, $docToken) <= 1
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function buildTerms(string $query): array
    {
        $context = [];
        foreach (($this->config['context_terms'] ?? []) as $contextTerm) {
            $normalizedContext = Text::normalize((string) $contextTerm);
            if ($normalizedContext !== '') {
                $context[$normalizedContext] = true;
            }
        }

        $counts = Text::tokenCounts($query);
        $terms = [];
        foreach ($counts as $token => $count) {
            $isContext = isset($context[$token]);
            $terms[$token] = [
                'weight' => $isContext ? 0.45 : (ctype_digit($token) ? 0.65 : 1.0),
                'query_tf' => $count,
                'core' => !$isContext,
            ];
        }

        $normalized = ' ' . Text::normalize($query) . ' ';
        foreach (($this->config['synonyms'] ?? []) as $trigger => $words) {
            $triggerNorm = Text::normalize((string) $trigger);
            if ($triggerNorm === '' || !str_contains($normalized, ' ' . $triggerNorm . ' ')) {
                continue;
            }
            $triggerIsContext = isset($context[$triggerNorm]);
            foreach (Text::tokenCounts(implode(' ', $words)) as $token => $count) {
                if (!isset($terms[$token])) {
                    $terms[$token] = [
                        'weight' => $triggerIsContext ? 0.40 : 0.55,
                        'query_tf' => 1,
                        'core' => !$triggerIsContext,
                    ];
                } elseif (!$triggerIsContext) {
                    $terms[$token]['core'] = true;
                    $terms[$token]['weight'] = max($terms[$token]['weight'], 0.55);
                }
            }
        }

        return $terms;
    }

    private function idf(string $token): float
    {
        $df = (int) ($this->df[$token] ?? 0);
        if ($df <= 0) {
            return 0.0;
        }

        return log(1.0 + (($this->docCount - $df + 0.5) / ($df + 0.5)));
    }

    private function resolveCart(array $items): array
    {
        $keys = [];
        foreach ($items as $item) {
            $normalized = Text::normalize($item);
            if ($normalized === '') {
                continue;
            }
            if (isset($this->aliasMap[$normalized])) {
                $keys[] = $this->aliasMap[$normalized];
                continue;
            }
            if (isset($this->docs[$normalized])) {
                $keys[] = $normalized;
                continue;
            }

            $bestKey = null;
            $bestScore = 0.0;
            foreach ($this->docs as $key => $doc) {
                if (str_contains(' ' . $key . ' ', ' ' . $normalized . ' ')) {
                    $score = 1.0;
                } else {
                    $score = Text::similarity($normalized, $key) + (0.02 * (float) $doc['popularity']);
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestKey = $key;
                }
            }

            if ($bestKey !== null && $bestScore >= 0.75) {
                $keys[] = $bestKey;
            }
        }

        return array_values(array_unique($keys));
    }

    private function complementScores(int $month, array $cartKeys): array
    {
        if (empty($cartKeys) || empty($this->monthLists)) {
            return [];
        }

        $nowYear = (int) date('Y');
        $nowMonth = (int) date('n');
        $coCounts = [];
        $cartWeight = 0.0;
        $totalWeight = 0.0;

        foreach ($this->monthLists as $monthKey => $keys) {
            if (preg_match('/^(\d{4})-(\d{2})$/', $monthKey, $matches)) {
                $year = (int) $matches[1];
                $monthNumber = (int) $matches[2];
                $age = max(0, ($nowYear - $year) * 12 + ($nowMonth - $monthNumber));
                $recency = exp(-$age / 9.0);
            } else {
                $recency = 0.3;
            }

            $totalWeight += $recency;
            $hits = array_intersect($cartKeys, $keys);
            if (empty($hits)) {
                continue;
            }

            $cartWeight += $recency;
            foreach ($keys as $key) {
                if (in_array($key, $cartKeys, true)) {
                    continue;
                }
                if (empty($this->docs[$key]['catalog'])) {
                    continue;
                }
                $coCounts[$key] = ($coCounts[$key] ?? 0.0) + $recency;
            }
        }

        if (empty($coCounts) || $cartWeight <= 0.0 || $totalWeight <= 0.0) {
            return [];
        }

        $scores = [];
        foreach ($coCounts as $key => $weight) {
            $doc = $this->docs[$key];
            $candidateShare = ($weight + 0.5) / ($cartWeight + 1.0);
            $baseShare = (((float) ($doc['monthly_appearances'] ?? 0) * ($totalWeight / max(1, count($this->monthLists)))) + 0.5) / ($totalWeight + 1.0);
            $lift = $candidateShare / max(0.0001, $baseShare);
            $scores[$key] = log(1.0 + $lift) * (1.0 + (0.12 * (float) $doc['popularity']));
        }

        return $scores;
    }
}
