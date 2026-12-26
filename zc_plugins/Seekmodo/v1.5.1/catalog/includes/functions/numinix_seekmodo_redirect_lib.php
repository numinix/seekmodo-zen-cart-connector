<?php

if (!function_exists('numinix_seekmodo_installation_cache_key')) {
    require_once __DIR__ . '/numinix_seekmodo_log_lib.php';
}
/**
 * Keyword merchandising redirect resolver for Zen Cart server 302 hooks.
 *
 * Resolution order (v1.3.9+):
 *   1. Merchant-local NUMINIX_SEEKMODO_REDIRECT_RULES_JSON, when defined
 *   2. Gateway `resolve_redirect` tool, only when Seekmodo serves results
 *      (enforce) and the caller asks for it. Other searches need no extra
 *      request: the search answer itself names the redirect.
 *
 * Remote redirect-rule pushes are intentionally disabled; service-side
 * merchandising affects gateway search results but does not rewrite local
 * storefront configuration.
 *
 * Merchandising redirect wins over auto category redirect in
 * NuminixSeekmodoObserver::onAdvancedSearchStart.
 */

if (!function_exists('numinix_seekmodo_resolve_merchandising_redirect')) {
    /**
     * @param bool $askGateway Also look for a rule kept in Seekmodo.
     * @return string|null Absolute or site-relative target URL
     */
    function numinix_seekmodo_resolve_merchandising_redirect(string $q, bool $askGateway = true): ?string
    {
        $q = trim($q);
        if ($q === '') {
            return null;
        }

        $rules = numinix_seekmodo_redirect_rules_cached();
        if ($rules !== []) {
            $match = numinix_seekmodo_match_redirect_rules($rules, $q, 'search');
            if ($match !== null) {
                return (string) ($match['target_url'] ?? '');
            }
        }

        if (!$askGateway || numinix_seekmodo_effective_mode() !== 'enforce') {
            return null;
        }
        try {
            $client = numinix_seekmodo_client();
            if ($client === null) {
                return null;
            }
            $resp = $client->callTool('resolve_redirect', ['q' => $q]);
            if (!is_array($resp)) {
                return null;
            }
            $redirect = $resp['redirect'] ?? null;
            if (!is_array($redirect)) {
                return null;
            }
            $url = trim((string) ($redirect['target_url'] ?? ''));
            return $url !== '' ? $url : null;
        } catch (\Throwable $e) {
            if (function_exists('numinix_seekmodo_log_observation')) {
                numinix_seekmodo_log_observation('redirect_resolver_fail', [
                    'msg' => $e->getMessage(),
                ]);
            }
            return null;
        }
    }
}

if (!function_exists('numinix_seekmodo_redirect_rules_cached')) {
    /**
     * @return list<array<string,mixed>>
     */
    function numinix_seekmodo_redirect_rules_cached(): array
    {
        $cacheKey = numinix_seekmodo_installation_cache_key('sm_redirect_rules_v1');
        if (function_exists('apcu_fetch') && ini_get('apc.enabled')) {
            $hit = apcu_fetch($cacheKey, $ok);
            if ($ok && is_array($hit)) {
                return $hit;
            }
        }

        $rules = [];
        // Remote redirect-rule pulls are disabled. Merchants can define
        // NUMINIX_SEEKMODO_REDIRECT_RULES_JSON locally as a JSON array when
        // they want storefront-level redirects; service-side merchandising
        // continues to affect gateway search results only.
        if (defined('NUMINIX_SEEKMODO_REDIRECT_RULES_JSON')) {
            $decoded = json_decode((string) constant('NUMINIX_SEEKMODO_REDIRECT_RULES_JSON'), true);
            if (is_array($decoded)) {
                $rules = $decoded;
            }
        }

        if (function_exists('apcu_store') && ini_get('apc.enabled')) {
            apcu_store($cacheKey, $rules, 300);
        }
        return $rules;
    }
}

if (!function_exists('numinix_seekmodo_match_redirect_rules')) {
    /**
     * @param list<array<string,mixed>> $rules
     * @return array<string,mixed>|null
     */
    function numinix_seekmodo_match_redirect_rules(array $rules, string $q, string $mode = 'search'): ?array
    {
        $qNorm = numinix_seekmodo_redirect_normalize($q);
        if ($qNorm === '') {
            return null;
        }
        $best = null;
        $bestScore = -1;
        foreach ($rules as $row) {
            if (!is_array($row)) {
                continue;
            }
            $target = trim((string) ($row['target_url'] ?? ''));
            if ($target === '') {
                continue;
            }
            $matchMode = (string) ($row['match_mode'] ?? 'exact');
            $terms = $row['terms'] ?? [];
            if (!is_array($terms)) {
                $terms = [];
            }
            $scopeValue = trim((string) ($row['scope_value'] ?? ''));
            if ($scopeValue !== '' && !in_array($scopeValue, $terms, true)) {
                $terms[] = $scopeValue;
            }
            $prio = (int) ($row['priority'] ?? 100);
            foreach ($terms as $term) {
                $term = trim((string) $term);
                if ($term === '') {
                    continue;
                }
                $score = numinix_seekmodo_redirect_match_score($qNorm, $term, $matchMode, $mode);
                if ($score < 0) {
                    continue;
                }
                if ($best === null || $score > $bestScore || ($score === $bestScore && $prio > $bestPrio)) {
                    $bestScore = $score;
                    $bestPrio = $prio;
                    $best = [
                        'rule_id' => (string) ($row['rule_id'] ?? ''),
                        'target_url' => $target,
                        'matched_term' => $term,
                        'label' => $row['label'] ?? $term,
                    ];
                }
            }
        }
        return $best;
    }
}

if (!function_exists('numinix_seekmodo_redirect_normalize')) {
    function numinix_seekmodo_redirect_normalize(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = preg_replace('/\s+/', ' ', $s);
        return trim((string) $s);
    }
}

if (!function_exists('numinix_seekmodo_redirect_normalize_exact')) {
    /**
     * Exact-match key with English plural→singular fold so
     * "personalised photo frames" equals "personalised photo frame".
     * Mirrors gateway QueryNormalizer::normalizeForExactMatch (light).
     */
    function numinix_seekmodo_redirect_normalize_exact(string $s): string
    {
        $norm = numinix_seekmodo_redirect_normalize($s);
        if ($norm === '') {
            return '';
        }
        $parts = preg_split('/\s+/u', $norm) ?: [];
        $out = [];
        foreach ($parts as $p) {
            if ($p === '') {
                continue;
            }
            $len = strlen($p);
            if ($len >= 4 && preg_match('/^[a-z]+$/', $p) === 1) {
                if ($len >= 5 && substr($p, -3) === 'ies') {
                    $p = substr($p, 0, $len - 3) . 'y';
                } elseif (
                    substr($p, -3) === 'xes' || substr($p, -3) === 'zes'
                    || substr($p, -4) === 'sses'
                    || substr($p, -4) === 'shes'
                    || substr($p, -4) === 'ches'
                ) {
                    $p = substr($p, 0, $len - 2);
                } elseif (substr($p, -1) === 's') {
                    $prev = substr($p, -2, 1);
                    if ($prev !== 's' && $prev !== 'u' && $prev !== 'i') {
                        $p = substr($p, 0, $len - 1);
                    }
                }
            }
            $out[] = $p;
        }
        return implode(' ', $out);
    }
}

if (!function_exists('numinix_seekmodo_redirect_term_matches')) {
    function numinix_seekmodo_redirect_term_matches(
        string $qNorm,
        string $term,
        string $matchMode,
        string $mode
    ): bool {
        return numinix_seekmodo_redirect_match_score($qNorm, $term, $matchMode, $mode) >= 0;
    }
}

if (!function_exists('numinix_seekmodo_redirect_match_score')) {
    function numinix_seekmodo_redirect_match_score(
        string $qNorm,
        string $term,
        string $matchMode,
        string $mode
    ): int {
        $termNorm = numinix_seekmodo_redirect_normalize($term);
        if ($termNorm === '') {
            return -1;
        }
        if ($matchMode === 'contains') {
            if ($mode === 'search') {
                if (stripos($qNorm, $termNorm) !== false
                    || stripos($termNorm, $qNorm) !== false) {
                    return 3000 + strlen($termNorm);
                }
                return -1;
            }
            if (stripos($termNorm, $qNorm) === 0
                || stripos($qNorm, $termNorm) !== false) {
                return 3000 + strlen($termNorm);
            }
            return -1;
        }
        if ($qNorm === $termNorm) {
            return 10000 + strlen($termNorm);
        }
        // Plural fold (frames ↔ frame) for exact rules.
        if (
            function_exists('numinix_seekmodo_redirect_normalize_exact')
            && numinix_seekmodo_redirect_normalize_exact($qNorm)
                === numinix_seekmodo_redirect_normalize_exact($termNorm)
        ) {
            return 9000 + strlen($termNorm);
        }
        if ($mode === 'suggest' && strncmp($termNorm, $qNorm, strlen($qNorm)) === 0) {
            return 5000 + strlen($termNorm);
        }
        return -1;
    }
}

if (!function_exists('numinix_seekmodo_issue_redirect')) {
    function numinix_seekmodo_issue_redirect(string $url): void
    {
        if ($url === '') {
            return;
        }
        if (!headers_sent()) {
            header('Location: ' . $url, true, 302);
            exit;
        }
        echo '<script>window.location.href=' . json_encode($url) . ';</script>';
        exit;
    }
}
