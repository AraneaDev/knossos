<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\GroupMarks;
use Knossos\Result\ResultEnvelope;

/** Writing, confirming, moving and removing the model's own annotations, one at a time or as a group of marks. */
final class AnnotateToolDefinition
{
    /**
     * The discovery schema shared with the CLI.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'name' => 'annotate_component', 'title' => 'Annotate component',
            'description' => 'Record, extend, confirm, move or remove your own (model) annotation on a component; it survives rescans and never changes a user note. false_positive and intentional remove the component from dead-code candidates; `also` marks a group at once. Preview by default; pass execute to apply.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project_id' => ['type' => 'string', 'minLength' => 1],
                'component' => ['type' => 'string', 'minLength' => 1],
                'kind' => ['type' => 'string', 'enum' => ['intended_boundary', 'confirmed_dead', 'false_positive', 'intentional', 'intended_length', 'note']],
                'value' => ['type' => 'string', 'maxLength' => 2000, 'default' => ''],
                'evidence_paths' => ['type' => 'array', 'maxItems' => 5, 'items' => ['type' => 'string', 'minLength' => 1], 'description' => 'Files your note rests on besides the component\'s own, scanned or not (a CI script counts); it is marked stale when one changes.'],
                'also' => ['type' => 'array', 'maxItems' => GroupMarks::MOST - 1, 'items' => ['type' => 'string', 'minLength' => 1], 'description' => 'More components for the same false_positive, intentional or intended_length mark and value, all or none. Only with the person\'s agreement.'],
                'remove' => ['type' => 'boolean', 'default' => false],
                'replace' => ['type' => 'boolean', 'default' => false, 'description' => 'Replace a different model note stored here; without it such a write is refused and the stored note returned, so you can extend it instead.'],
                'confirm' => ['type' => 'boolean', 'default' => false, 'description' => 'You checked a stale note and it still holds: rest it on its files as they are now, keeping its text and cited files. Takes no value, evidence_paths, remove or replace.'],
                'move_to' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000, 'description' => 'Move your note from component, a name the graph lost (list_annotations says missing, often with a suggested_component), to this component, keeping its text and the basis it was written against, so it reads stale when its component\'s code changed; check it and confirm it. Takes no value, evidence_paths, remove, replace or confirm.'],
                'execute' => ['type' => 'boolean', 'default' => false],
            ], 'required' => ['project_id', 'component', 'kind'], 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }

    /**
     * How the arguments are read and which method answers.
     *
     * @return array<string, mixed>
     */
    public static function binding(): array
    {
        return [
            // `remove`, `confirm` or `move_to` picks the method; a note written or moved here is the model's.
            'call' => static fn(ArchitectureQueryService $q, array $v, array $a): ResultEnvelope => match (true) {
                $a['also'] !== [] => $q->services()->groupMarks->mark($a['project_id'], [$a['component'], ...$a['also']], $a['kind'], $a['value'], $a['execute']),
                $a['move_to'] !== null => $q->services()->annotationQueries->moveAnnotation($a['project_id'], $a['component'], $a['move_to'], $a['kind'], $a['execute']),
                $a['confirm'] => $q->services()->annotationQueries->confirmAnnotation($a['project_id'], $a['component'], $a['kind'], $a['execute']),
                $a['remove'] => $q->services()->annotationQueries->removeAnnotation($a['project_id'], $a['component'], $a['kind'], $a['value'], $a['execute']),
                default => $q->services()->annotationQueries->upsertAnnotation($a['project_id'], $a['component'], $a['kind'], $a['value'], $a['execute'], 'model', $a['evidence_paths'], $a['replace']),
            },
            'arguments' => [
                'project_id' => ['positional' => 'Usage: knossos annotate-component <path|project-id> <component> <kind> [value] [--evidence=path]... [--also=component]... [--remove] [--replace] [--confirm] [--move-to=NAME] [--execute] [--json]'],
                'component' => ['positional' => 'A component is required.'],
                'kind' => ['positional' => 'A kind is required.'],
                // Stored as given: a note's whitespace is content.
                'value' => ['positional' => null, 'read' => static fn(array $a): string => ToolArguments::text($a, 'value', 2000, allowEmpty: true, default: '', trim: false)],
                'remove' => [], 'replace' => [], 'execute' => [],
                'also' => ['read' => static function (array $a): array {
                    $also = ToolArguments::strings($a, 'also', GroupMarks::MOST - 1);
                    if ($also !== [] && (($a['remove'] ?? false) === true || ($a['replace'] ?? false) === true || ($a['confirm'] ?? false) === true || isset($a['move_to']) || ($a['evidence_paths'] ?? []) !== [])) {
                        throw new ToolInputException('also marks a group: pass only kind, value and execute with it.');
                    }

                    return $also;
                }],
                // Confirming keeps the note as it is, so it takes nothing a write or a removal does.
                'confirm' => ['read' => static function (array $a): bool {
                    $confirm = ToolArguments::boolean($a, 'confirm', false);
                    if ($confirm && (($a['value'] ?? '') !== '' || ($a['remove'] ?? false) === true || ($a['replace'] ?? false) === true || ($a['evidence_paths'] ?? []) !== [])) {
                        throw new ToolInputException('confirm keeps the note as it is: pass no value, evidence_paths, remove or replace with it.');
                    }

                    return $confirm;
                }],
                // Moving keeps the note as it is too, and takes nothing else that acts on it.
                'move_to' => ['read' => static function (array $a): ?string {
                    if (!array_key_exists('move_to', $a)) {
                        return null;
                    }
                    $to = ToolArguments::text($a, 'move_to', 1000);
                    if (($a['value'] ?? '') !== '' || ($a['remove'] ?? false) === true || ($a['replace'] ?? false) === true || ($a['confirm'] ?? false) === true || ($a['evidence_paths'] ?? []) !== []) {
                        throw new ToolInputException('move_to moves the note as it is: pass no value, evidence_paths, remove, replace or confirm with it.');
                    }
                    if ($to === ToolArguments::normalized($a['component'] ?? null)) {
                        throw new ToolInputException('move_to names the component the note is already on.');
                    }

                    return $to;
                }],
                'evidence_paths' => ['option' => 'evidence'],
            ],
        ];
    }
}
