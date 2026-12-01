<?php

declare(strict_types=1);

/**
 * Per-function complexity and length, the two budgets this report gates on.
 *
 * @return list<array{symbol: string, file: string, line: int, lines: int, complexity: int}>
 */
function phpFunctionMetrics(string $source, string $relative): array
{
    $tokens = token_get_all($source);
    $metrics = [];
    $stack = [];
    $pending = null;
    $braceDepth = 0;
    $line = 1;
    foreach ($tokens as $index => $token) {
        $tokenLine = is_array($token) ? $token[2] : $line;
        if (is_array($token) && $token[0] === T_FUNCTION) {
            $name = '{closure}@' . $tokenLine;
            for ($offset = $index + 1; isset($tokens[$offset]); ++$offset) {
                if (is_array($tokens[$offset]) && $tokens[$offset][0] === T_STRING) {
                    $name = $tokens[$offset][1];
                    break;
                }
                if ($tokens[$offset] === '(') {
                    break;
                }
            }
            $pending = ['symbol' => $name, 'file' => $relative, 'line' => $tokenLine, 'complexity' => 1];
        }
        if (phpIsDecision($tokens, $index) && $stack !== []) {
            ++$stack[array_key_last($stack)]['complexity'];
        }
        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            // Interpolation openers are closed by a plain '}', so they must raise the depth too.
            ++$braceDepth;
            if ($pending !== null) {
                $pending['depth'] = $braceDepth;
                $stack[] = $pending;
                $pending = null;
            }
        } elseif ($token === ';' && $pending !== null) {
            // A declaration without a body (abstract or interface method) never opens a brace.
            $pending = null;
        } elseif ($token === '}') {
            if ($stack !== [] && $stack[array_key_last($stack)]['depth'] === $braceDepth) {
                $function = array_pop($stack);
                unset($function['depth']);
                $function['lines'] = max(1, $tokenLine - $function['line'] + 1);
                $metrics[] = $function;
            }
            --$braceDepth;
        }
        $line = $tokenLine + (is_string($token) ? substr_count($token, "\n") : substr_count($token[1], "\n"));
    }
    return $metrics;
}

/**
 * The token ids that each add one decision point, for a function and for a file alike.
 *
 * @return list<int>
 */
function phpDecisionTokens(): array
{
    return [T_IF, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_CASE, T_CATCH, T_BOOLEAN_AND, T_BOOLEAN_OR, T_COALESCE, T_MATCH];
}

/**
 * Whether the token at an index is a decision point: of a counted kind, and not a name after "->",
 * "?->", "::" or "function" (a method or constant named like a keyword).
 *
 * @param list<array{int, string, int}|string> $tokens
 */
function phpIsDecision(array $tokens, int $index): bool
{
    $token = $tokens[$index];
    if (!is_array($token) || !in_array($token[0], phpDecisionTokens(), true)) {
        return false;
    }
    for ($before = $index - 1; $before >= 0; --$before) {
        $previous = $tokens[$before];
        if (is_array($previous) && in_array($previous[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        return !is_array($previous) || !in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
    }
    return true;
}

/**
 * The decision points of a PHP file: the tokens a function counts, by the same rule, so a word in a
 * comment or string, or a name that looks like a keyword, is not a branch.
 */
function phpDecisionPoints(string $source): int
{
    $tokens = token_get_all($source);
    $count = 0;
    foreach (array_keys($tokens) as $index) {
        if (phpIsDecision($tokens, $index)) {
            ++$count;
        }
    }
    return $count;
}
