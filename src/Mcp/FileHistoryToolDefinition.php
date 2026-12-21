<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use InvalidArgumentException;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Result\ResultEnvelope;

/** File history takes a single path and defaults to the authorized index's window. */
final class FileHistoryToolDefinition
{
    /** The discovery schema shared with the CLI.
     * @return array<string,mixed>
     */
    public static function definition(): array
    {
        return [
            'name' => 'file_history',
            'title' => 'File history',
            'description' => 'Show indexed activity and related files with at least three eligible shared commits. Ranked by shared commits divided by commits touching either file. Historical leads alone establish no structural dependency. Check coverage and exclusions before drawing conclusions.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    ...ToolCatalog::commonReadProperties(),
                    'project_id' => ['type' => 'string', 'minLength' => 1],
                    'path' => ['type' => 'string', 'minLength' => 1, 'description' => 'Existing file relative to the project root or absolute under it. Use forward slashes and preserve filename whitespace.'],
                    'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650, 'description' => 'Defaults to the indexed history window. Longer requests report limited coverage.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20, 'description' => 'Maximum related files in the preview.'],
                ],
                'required' => ['project_id', 'path'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }

    /** Read literal Git filenames without trimming surrounding whitespace.
     * @return array<string,mixed>
     */
    public static function binding(): array
    {
        return [
            'guard' => static function (array $args): void {
                foreach (['days', 'limit'] as $key) {
                    if (array_key_exists($key, $args) && $args[$key] === null) {
                        throw new InvalidArgumentException("$key must be an integer.");
                    }
                }
            },
            'call' => static fn(ArchitectureQueryService $q, array $v): ResultEnvelope => $q->services()->fileHistoryQueries->fileHistory(...$v),
            'arguments' => [
                'project_id' => ['positional' => 'Usage: knossos file-history <path|project-id> <file> [options]'],
                'path' => [
                    'positional' => 'A file is required.',
                    'read' => static function (array $args): string {
                        $path = $args['path'] ?? null;
                        if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
                            throw new InvalidArgumentException('path must be a non-empty string without NUL bytes.');
                        }
                        return $path;
                    },
                ],
                'days' => [], 'limit' => [],
            ],
        ];
    }
}
