<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;

/**
 * The checks on search_architecture's arguments past the query and the limit:
 * the offset, the filters and the number of words, kept out of
 * {@see ComponentQueryService}, which is at its length cap.
 */
final readonly class SearchArguments
{
    private function __construct() {}

    /**
     * Check the offset and the filters, then split the query into its words.
     *
     * Refuses, in this order: an offset outside 0 to 100000; a filter that is
     * not a list of at most 20 non-empty strings; a confidence that is not a
     * known level; and a query of more than 8 words.
     *
     * @param list<string> $kinds @param list<string> $roles @param list<string> $boundaryIds @param list<string> $confidences
     * @return list<string>
     */
    public static function validatedTerms(string $query, int $offset, array $kinds, array $roles, array $boundaryIds, array $confidences): array
    {
        if ($offset < 0 || $offset > 100_000) {
            throw new InvalidArgumentException('offset must be between 0 and 100000.');
        }
        foreach ([$kinds, $roles, $boundaryIds, $confidences] as $filter) {
            if (!array_is_list($filter) || count($filter) > 20) {
                throw new InvalidArgumentException('Search filters must be lists of at most 20 values.');
            }
            foreach ($filter as $value) {
                if (!is_string($value) || $value === '') {
                    throw new InvalidArgumentException('Search filters must contain non-empty strings.');
                }
            }
        }
        if (array_diff($confidences, ['certain', 'probable', 'possible']) !== []) {
            throw new InvalidArgumentException('confidence filter is invalid.');
        }
        $terms = array_values(array_filter(preg_split('/\s+/', trim($query)) ?: [], static fn(string $term): bool => $term !== ''));
        if (count($terms) > 8) {
            throw new InvalidArgumentException('query must contain at most 8 words.');
        }

        return $terms;
    }
}
