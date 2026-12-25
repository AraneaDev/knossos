<?php

declare(strict_types=1);

/**
 * Say which architecture budget the gate lane failed on.
 *
 *   php tools/gate-report.php GATE_JSON
 *
 * Reads what `knossos quality-gate --json` wrote and prints every check's
 * value against its limit, so a failing run names the budget it broke rather
 * than the gate's one line, "Architecture quality budgets failed.". Exit 0 when
 * the gate passed, every check passed and at least one ran; 1 when any check
 * failed or none ran, since a gate that checked nothing proves nothing; 2 when
 * the file is not a gate result. A failed `new_cycles` check also names each
 * new cycle's members, from the result's `new_cycle_members`.
 */
require_once __DIR__ . '/lib/cli-arguments.php';
// $argv is only a global where register_argc_argv is on (see tools/lib/cli-arguments.php).
$argv = cliArguments();
$argc = count($argv);
if ($argc !== 2) {
    fwrite(STDERR, "usage: php tools/gate-report.php GATE_JSON\n");
    exit(2);
}
try {
    $result = json_decode((string) @file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fwrite(STDERR, sprintf("gate: %s is not a gate result: %s.\n", $argv[1], $exception->getMessage()));
    exit(2);
}
$checks = is_array($result) ? ($result['data']['checks'] ?? null) : null;
if (!is_array($checks) || !is_bool($result['data']['passed'] ?? null)) {
    fwrite(STDERR, sprintf("gate: %s is not a gate result: it holds no data.passed and data.checks.\n", $argv[1]));
    exit(2);
}

$failed = [];
foreach ($checks as $check) {
    $metric = (string) ($check['metric'] ?? '?');
    $passed = ($check['passed'] ?? false) === true;
    $reasons = $check['answer']['reasons'] ?? [];
    $reason = $reasons !== [] ? sprintf(' (indeterminate: %s)', implode(', ', $reasons)) : '';
    printf(
        "gate: %s %s, limit %s: %s%s\n",
        $metric,
        json_encode($check['actual'] ?? null),
        json_encode($check['limit'] ?? null),
        $passed ? 'pass' : 'FAIL',
        $reason,
    );
    if (!$passed) {
        $failed[] = $metric;
    }
    // A failed cycle budget names each new cycle, so the log says which one to break.
    if (!$passed && $metric === 'new_cycles') {
        foreach (is_array($result['data']['new_cycle_members'] ?? null) ? $result['data']['new_cycle_members'] : [] as $cycle) {
            $members = array_map(
                static fn(array $member): string => (string) ($member['canonical_name'] ?? '?') . (isset($member['path']) ? sprintf(' (%s:%s)', (string) $member['path'], (string) ($member['line'] ?? '?')) : ''),
                (array) ($cycle['members'] ?? []),
            );
            $more = (int) ($cycle['size'] ?? 0) - count($members);
            printf("gate: new cycle of %d: %s%s\n", (int) ($cycle['size'] ?? 0), implode(', ', $members), $more > 0 ? sprintf(', and %d more', $more) : '');
        }
    }
    // A failed god class budget names the classes, so the log says which one to split or accept.
    if (!$passed && $metric === 'new_god_classes') {
        foreach (is_array($result['data']['new_god_class_members'] ?? null) ? $result['data']['new_god_class_members'] : [] as $class) {
            printf(
                "gate: new god class %s (%s:%d): %d lines, %d methods, uses %d classes\n",
                (string) ($class['component'] ?? '?'),
                (string) ($class['path'] ?? '?'),
                (int) ($class['line'] ?? 0),
                (int) ($class['lines'] ?? 0),
                (int) ($class['methods'] ?? 0),
                (int) ($class['fan_out'] ?? 0),
            );
        }
    }
}
if ($checks === []) {
    fwrite(STDERR, "gate: no budget was checked, so the gate measured nothing.\n");
    exit(1);
}
if ($failed !== []) {
    fwrite(STDERR, sprintf("gate: %d of %d budgets failed: %s.\n", count($failed), count($checks), implode(', ', $failed)));
    exit(1);
}
if ($result['data']['passed'] !== true) {
    fwrite(STDERR, "gate: the gate reported a failure that no check accounts for.\n");
    exit(1);
}
printf("gate: all %d budgets passed.\n", count($checks));
