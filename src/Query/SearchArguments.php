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
     * The query's words, once the offset and the filters are known to be in range.
     *
     * @param list<list<mixed>> $filters the kind, role, boundary and confidence filters
     * @param list<string> $confidences the confidence filter, which only names known levels
     * @return list<string>
     */
    public static function terms(string $query, int $offset, array $filters, array $confidences): array
    {
        if ($offset < 0 || $offset > 100_000) {
            throw new InvalidArgumentException('offset must be between 0 and 100000.');
        }
        foreach ($filters as $filter) {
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
