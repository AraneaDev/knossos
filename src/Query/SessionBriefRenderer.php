<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Roots\RootGuard;

/**
 * Renders a session brief as terse text for injection at session start.
 *
 * Not a thin wrapper over the agent brief, deliberately. That one is read once
 * by a person and must stand alone; this one is billed to an agent on every
 * session start, resume and compact, so it is action-shaped and drops the node
 * counts and language mix the agent brief leads with. Those read impressively
 * and change no decision.
 *
 * Sections that are derived from the graph (entry points, hubs) appear only
 * when the graph is fresh. Boundary rules come from `knossos.json` and notes
 * from the annotations table, neither of which a stale scan invalidates, so
 * both survive every verdict.
 */
final readonly class SessionBriefRenderer
{
    /**
     * Bounds on the optional sections per state, not on the whole output.
     *
     * The verdict line, the identity line and the skill pointer sit below this
     * budget as an irreducible floor: the verdict and the identity embed paths,
     * which are unbounded, so "never exceed the budget" and "never drop the
     * floor" cannot both hold for every path. The floor wins, because the path
     * must be verbatim or `scan_project path=...` is not a command anyone can
     * run, the identity is what says which project the brief describes, and the
     * pointer is what arms the skill.
     */
    public const BUDGETS = [
        'fresh' => 1200,
        'stale' => 500,
        'unverified' => 500,
        'missing' => 500,
        'unscanned' => 210,
    ];

    /**
     * The line that sends a session to the graph, written as a standing
     * instruction and naming the tools, since a ToolSearch needs a name. It
     * sits straight after the verdict and identity: said last, under the hubs,
     * agents read past it and grepped.
     */
    public const POINTER = 'Ask the graph before grepping, a standing instruction: list_usages before changing a symbol, creation_brief before a new file, explain_flow to trace a request, review_diff before a push. In Claude Code, load each by name with ToolSearch. More in the `knossos:graph` skill.';

    /**
     * The note rule, said where a session takes its instructions. Said only in
     * the reminder a tool result carries, agents skipped it as something nobody
     * had asked for. Part of the floor, outside the section budget, so a stale
     * brief keeps its Rules and Notes.
     */
    private const NOTE_RULE = 'Record what a Knossos answer missed: when you find it by digging, write it with annotate_component before you answer, so a fresh session starts from your note. A standing instruction, not a side effect.';

    private const WAIT = 'Wait for the running scan to finish, then read the brief again.';

    /**
     * Compact client-neutral resource. Omit local paths, command bodies and hook instructions.
     * @param list<string> $rules
     * @param array{declared: list<array{name: string, command: string}>, found: list<string>} $gates
     */
    public function resource(string $id, string $name, string $state, bool $scanRunning, bool $allowed, array $rules, array $gates): string
    {
        $lines = [sprintf('# %s (%s)', $name, $id), strtoupper($state)];
        if ($state === 'stale' || $state === 'unverified') {
            $lines[] = 'Snapshot only. Verify against local files before relying on it.';
        }
        $lines[] = match (true) {
            $scanRunning => self::WAIT,
            !$allowed => 'Live checks unavailable. Confirm the allowed worktree with its owner or continue with local tools.',
            $state === 'fresh' => 'Use architecture_summary for structure. Static analysis cannot guarantee runtime behavior.',
            default => 'With permission, call scan_project on the confirmed absolute worktree root or continue with local tools.',
        };
        $declared = array_column($gates['declared'], 'name');
        if ($declared !== [] || $gates['found'] !== []) {
            $lines[] = $declared !== [] ? 'Gates: ' . implode(', ', $declared) : 'Available scripts: ' . implode(', ', $gates['found']);
        }
        $lines[] = 'Check project constraints in knossos.json or knossos.jsonc before edits.';
        foreach ($rules as $rule) {
            if (strlen(implode("\n", $lines)) + strlen($rule) > 1800) {
                $lines[] = 'Additional rules omitted.';
                break;
            }
            $lines[] = '- ' . $rule;
        }
        return implode("\n", $lines);
    }

    /** The brief as injected text: verdict, identity and pointer first and always present, then the optional sections kept within budget. */
    public function render(SessionBrief $brief): string
    {
        $budget = self::BUDGETS[$brief->state] ?? self::BUDGETS['unscanned'];
        $verdict = $this->verdict($brief);
        if (in_array($brief->state, ['stale', 'unverified'], true)) {
            $verdict .= ' Snapshot only.';
            if (!$brief->scanRunning && $brief->pathExists && $brief->pathAllowed) {
                $verdict .= ' Refresh only with permission.';
            }
        }
        $gates = SessionGatesRenderer::lines($brief->gates);
        if ($brief->state === 'unscanned') {
            // The gates follow the pointer here too, kept whatever the budget, as in a scanned brief.
            $block = implode("\n", $gates);

            return $gates === [] ? $this->fit([$verdict], [], $budget) : $this->fit([$verdict], [$block], $budget, null, $block);
        }

        $sections = [
            $this->section('Rules', $brief->rules),
            $this->section('Notes', $brief->notes),
            // After Notes, so a tight budget drops this line before the notes themselves.
            $this->section('Orphaned', self::missingNotes($brief->missingNotes)),
        ];
        // Read from knossos.json, not the graph, so exempt from the budget in every state.
        $gatesBlock = implode("\n", $gates);
        if ($gates !== []) {
            $sections[] = $gatesBlock;
        }
        if ($brief->state === 'fresh') {
            $sections[] = $this->section('Entry', $brief->entryPoints);
            $sections[] = $this->section('Hubs', $brief->hubs);
        }
        return $this->fit(
            [$verdict, $this->identity($brief)],
            array_filter($sections, static fn(?string $section): bool => $section !== null),
            $budget,
            implode("\n", [self::NOTE_RULE, ...self::checks($brief->checks)]),
            $gates === [] ? null : $gatesBlock,
        );
    }

    /** How many flagged components the check line names before counting the rest. */
    private const CHECKS_NAMED = 5;

    /**
     * The person's request to check flagged notes, as one line, or none.
     * Part of the floor beside the note rule: it is the person asking, so a
     * tight budget never drops it.
     *
     * @param list<string> $checks
     * @return list<string>
     */
    private static function checks(array $checks): array
    {
        if ($checks === []) {
            return [];
        }
        $named = implode(', ', array_slice($checks, 0, self::CHECKS_NAMED));
        $rest = count($checks) - self::CHECKS_NAMED;

        return [sprintf(
            'The user asked you to check %d note%s: %s%s. Read each one and rewrite it with annotate_component; your note clears the request.',
            count($checks),
            count($checks) === 1 ? '' : 's',
            $named,
            $rest > 0 ? sprintf(' and %d more', $rest) : '',
        )];
    }

    /**
     * Which project this is, and when that is not the directory that was asked about.
     *
     * A project is found by walking parents, so a session started in a
     * subdirectory reaches its repository's graph. That is the common case and
     * the one the walk exists for. It also means a repository that merely lives
     * inside a scanned one, a vendored clone or a checkout under a scanned
     * $HOME, resolves to its ancestor and receives that ancestor's rules, entry
     * points and hubs. Nothing in the graph tells those two apart, and a
     * heuristic that guessed would be confidently wrong on the cases it got
     * wrong, which is the failure this whole feature exists to avoid.
     *
     * So the ancestry is disclosed rather than guessed at, and it is disclosed
     * here rather than as a section of its own: the sections are optional and
     * this qualifies the identity, which is the thing that would otherwise be
     * read as an answer about the queried directory. The line is part of the
     * floor, never dropped for length: it names two paths, so on a deep checkout
     * it alone can outgrow the tighter budgets, and dropping it then removed the
     * project id and this disclosure while the rest of the brief still spoke
     * for the ancestor.
     */
    private function identity(SessionBrief $brief): string
    {
        $identity = sprintf('Knossos %s (%s)', (string) $brief->projectId, (string) $brief->projectName);
        if ($brief->queriedPath === null || $brief->queriedPath === $brief->path) {
            return $identity;
        }

        // A path that is not on disk gets the other half of the same honesty.
        // "Lies inside it" is a statement about a directory that is there, and
        // on a missing target it would be read as confirmation that it is. The
        // identity still stands, because the graph really does describe the
        // ancestor; only the claim about the queried path changes.
        if (!$brief->queriedPathExists) {
            return sprintf(
                '%s, rooted at %s. %s does not exist; this describes the project it would lie inside.',
                $identity,
                $brief->path,
                $brief->queriedPath,
            );
        }

        // Not "nothing here describes that directory", which would be false:
        // an ancestor's scan usually does cover the files underneath it. What
        // is true, and is the fact a reader of a nested repository needs, is
        // that the directory asked about has no project of its own in this
        // graph, so everything below is the ancestor's.
        return sprintf(
            '%s, rooted at %s. %s lies inside it and is not a scanned project of its own.',
            $identity,
            $brief->path,
            $brief->queriedPath,
        );
    }

    /**
     * One line, always. There is nothing to skim past in a single line, which is
     * the whole reason this is not a paragraph.
     *
     * Every verdict is a state clause, which says what is known about the
     * graph, plus one continuation, which says what to do next. The
     * continuations are ordered by how far they stop an agent: a path that is
     * not on disk beats a path outside the allowed roots, which beats the
     * ordinary instruction, because the earlier blocker makes the later advice
     * impossible to act on rather than merely incomplete.
     *
     * Four of the five states therefore have three forms. `fresh` is the
     * exception: it asks for nothing, so there is nothing to redirect, and a
     * root warning on a graph that is currently correct would be noise on the
     * one verdict that needs none. It cannot reach the missing-path form
     * either, since {@see StalenessProbe} cannot call a graph fresh without
     * fingerprinting files under a root that is there to be read.
     */
    private function verdict(SessionBrief $brief): string
    {
        $state = $this->stateClause($brief);
        if ($brief->scanRunning) {
            return $state . '. ' . self::WAIT;
        }
        if (!$brief->pathExists) {
            // Neither of the two commands the other forms hand out applies:
            // `scan_project` has nothing to walk, and `allow-root` refuses a
            // path that is not an existing directory. Naming both is what
            // stops the reader trying the second after the first fails.
            return sprintf(
                '%s, and %s does not exist. Neither scan_project nor allow-root will accept it. Correct input by choosing an existing directory.',
                $state,
                $brief->path,
            );
        }
        if (!$brief->pathAllowed && $brief->state !== 'fresh') {
            // The roots file is named when there was one to read. It is the
            // difference between a claim and a checkable claim: `allow-root`
            // derives its target the same way, so the two agree with each
            // other and can still both differ from the file a running server
            // reads. Naming it lets a reader compare against server_info.
            return sprintf(
                '%s, and %s is not an allowed root%s. %s',
                $state,
                $brief->path,
                $brief->rootsFile === null ? '' : ' in ' . $brief->rootsFile,
                // The person allows it by starting Knossos in the folder. A container cannot be told that:
                // the host path is not its path. Nor can a server whose roots are fixed (no roots file):
                // starting Knossos cannot widen them. The command stays the remedy in both.
                RootGuard::containerised() || $brief->rootsFile === null
                    ? sprintf('Add it: knossos allow-root %s --execute', $brief->path)
                    : 'To scan it, ask the person to run /knossos in that folder.',
            );
        }
        return $state . match ($brief->state) {
            'fresh' => '.',
            'stale' => sprintf('. Run scan_project path=%s first.', $brief->path),
            'missing' => sprintf('. With permission, run scan_project path=%s first.', $brief->path),
            // Not stale's wording: probing was skipped, so the graph may well
            // be current and the instruction is conditional rather than owed.
            'unverified' => '. Rescan if exactness matters.',
            default => sprintf('. With permission, run scan_project path=%s to map this repository.', $brief->path),
        };
    }

    /**
     * What is known about the graph, with no trailing punctuation.
     *
     * Split out so the three continuations above are written once each instead
     * of once per state: the "not an allowed root" sentence was already
     * identical across four states, and a third form would have made twelve
     * near-copies of two sentences out of what is really a two-part line.
     */
    private function stateClause(SessionBrief $brief): string
    {
        return match ($brief->state) {
            'fresh' => sprintf('FRESH (scanned %s ago)', self::age($brief->ageSeconds)),
            'stale' => sprintf(
                'STALE (%d files, %s)',
                $brief->changedFiles,
                self::age($brief->ageSeconds),
            ),
            'unverified' => sprintf(
                'UNVERIFIED (%d files, over probe limit; scanned %s ago)',
                $brief->trackedFiles,
                self::age($brief->ageSeconds),
            ),
            'missing' => 'NO GRAPH',
            default => 'NOT SCANNED',
        };
    }

    /** Coarse, single-token age. Minute precision on a seventeen-day-old graph is noise. */
    public static function age(?int $seconds): string
    {
        return match (true) {
            $seconds === null => 'unknown',
            $seconds >= 86_400 => intdiv($seconds, 86_400) . 'd',
            $seconds >= 3_600 => intdiv($seconds, 3_600) . 'h',
            default => max(1, intdiv($seconds, 60)) . 'm',
        };
    }

    /**
     * One line naming the notes a rename or a move left behind, or none.
     *
     * @return list<string>
     */
    private static function missingNotes(int $count): array
    {
        if ($count === 0) {
            return [];
        }

        return [sprintf(
            '%d note%s on a component the graph lost; list_annotations suggests a new name, move_to moves %s.',
            $count,
            $count === 1 ? ' sits' : 's sit',
            $count === 1 ? 'it' : 'them',
        )];
    }

    /**
     * One labelled block, or null when it has nothing to say.
     *
     * @param list<string> $items
     */
    private function section(string $label, array $items): ?string
    {
        if ($items === []) {
            return null;
        }
        if (count($items) === 1) {
            return $label . ': ' . $items[0];
        }
        return $label . ":\n  " . implode("\n  ", $items);
    }

    /**
     * Assemble within budget, dropping whole sections rather than truncating.
     *
     * A list cut mid-entry reads as a complete list that happens to be wrong,
     * which is worse than a shorter one. The floor lines (the verdict, and the
     * identity when there is a project) and the pointer are the floor beneath
     * the budget, not subject to it: dropping the pointer to honour the budget
     * would silence the very thing that arms the skill, truncating the verdict
     * would hand back a `scan_project path=...` that nobody can run, and
     * dropping the identity would leave a brief that no longer says which
     * project it describes. All are kept unconditionally, so an unusually long
     * path can push the final output past its nominal budget.
     *
     * A section that does not fit is skipped, not read as the end of the list:
     * the loop keeps testing the sections after it, so a long `Rules` block can
     * be dropped while a shorter `Hubs` block that follows it survives. That is
     * deliberate. The sections are independent statements about the project
     * rather than one continuing argument, so a later one is neither wrong nor
     * confusing for an earlier one being absent, and stopping at the first
     * overflow would leave the rest of the budget spent on nothing. What to
     * expect as a result: the order is stable, but what survives is not a
     * prefix of it. A brief says what fitted and never that everything above it
     * fitted too, so nothing may be inferred from a section's absence, which is
     * also why every section carries its own label rather than relying on
     * position.
     *
     * The pointer follows the floor and, like the rule, is outside the budget:
     * a longer pointer must not push sections out.
     *
     * @param list<string> $floor lines always kept, in order
     * @param array<int, string> $sections optional sections in order, kept while they fit
     * @param string|null $rule a line always kept at the end, outside the budget
     * @param string|null $always a section kept whatever the budget, in its place among the others, and not counted against it
     */
    private function fit(array $floor, array $sections, int $budget, ?string $rule = null, ?string $always = null): string
    {
        $out = implode("\n", $floor);
        // What counts against the budget: the pointer and the exempt section are added to the output but not to this.
        $counted = strlen($out);
        $out .= "\n" . self::POINTER;
        foreach ($sections as $line) {
            if ($line === $always) {
                $out .= "\n" . $line;
            } elseif ($counted + 1 + strlen($line) <= $budget) {
                $out .= "\n" . $line;
                $counted += 1 + strlen($line);
            }
        }
        return $out . ($rule === null ? '' : "\n" . $rule);
    }
}
