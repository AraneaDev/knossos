<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * Which of a description's tokens name one of an identifier's words.
 *
 * A boundary's members are scored once for every boundary that holds them, and
 * most names recur (a class and its display name, a role, a test method), so
 * the identifier is split once per distinct text and the answer kept. A text
 * that is plain ASCII and does not contain a token as a substring cannot have
 * a word that starts with it, so that case skips the regex split altogether.
 */
final class LocationTokenMatcher
{
    /** @var array<string, list<string>> */
    private array $matches = [];

    /** @param list<string> $tokens the description's ranking tokens, in order */
    public function __construct(private readonly array $tokens) {}

    /**
     * The tokens that name one of the text's words, in token order.
     *
     * A token matches a whole word or the start of one, so "worker" still finds
     * `workers`: a prefix at a word boundary is a real match, unlike a
     * substring that begins mid-word.
     *
     * @return list<string>
     */
    public function matching(string $text): array
    {
        if (isset($this->matches[$text])) {
            return $this->matches[$text];
        }
        $candidates = $this->tokens;
        if (preg_match('/[^\x00-\x7F]/', $text) !== 1) {
            $lower = strtolower($text);
            $candidates = array_values(array_filter($candidates, static fn(string $token): bool => str_contains($lower, $token)));
        }
        $found = [];
        if ($candidates !== []) {
            $words = self::words($text);
            foreach ($candidates as $token) {
                foreach ($words as $word) {
                    if (str_starts_with($word, $token)) {
                        $found[] = $token;
                        break;
                    }
                }
            }
        }

        return $this->matches[$text] = $found;
    }

    /**
     * Split an identifier into its lowercase words, across case and separators.
     *
     * `NdjsonRpcChannel` yields ndjson/rpc/channel, and
     * `testRunWithVersionAndJsonFlagReturnsZero` yields .../and/json/..., which
     * is the whole point: matching tokens as bare substrings made "ndjson" match
     * the latter, because "AndJson" contains it across a word boundary.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $spaced = preg_replace(
            // camelCase, then an acronym run followed by a word (NDJSONChannel).
            ['/(\p{Ll}|\p{N})(\p{Lu})/u', '/(\p{Lu}+)(\p{Lu}\p{Ll})/u'],
            ['$1 $2', '$1 $2'],
            $text,
        ) ?? $text;
        $words = preg_split('/[^\pL\pN]+/u', mb_strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($words) ? $words : [];
    }
}
