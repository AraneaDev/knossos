<?php

declare(strict_types=1);

/**
 * One sweep of a Linux process tree. Sum current RSS, including shared pages
 * once per mapping. A disappearing task invalidates only this sweep.
 *
 * @return array{rss:int,workers:array<string,string>}|null
 */
function benchmarkTree(int $pid): ?array
{
    $queue = [$pid];
    $rss = 0;
    $workers = $seen = [];
    while ($queue !== []) {
        $current = array_pop($queue);
        if (isset($seen[$current])) {
            continue;
        }
        $seen[$current] = true;
        $root = '/proc/' . $current;
        $status = @file_get_contents($root . '/status');
        if (!$status || !preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $match)) {
            return null;
        }
        $rss += (int) $match[1] * 1024;
        if ($current !== $pid) {
            $cmd = @file_get_contents($root . '/cmdline');
            $stat = @file_get_contents($root . '/stat');
            if (!$cmd || !$stat) {
                return null;
            }
            if (preg_match('~/workers/(php|typescript|python|rust)/bin/(?:worker(?:\.js|\.py)?|knossos-rust-worker)\x00~', $cmd, $match)) {
                $start = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2))[19];
                $workers[$current . '/' . $start] = $match[1];
            }
        }
        $tasks = @scandir($root . '/task');
        if (!$tasks) {
            return null;
        }
        foreach ($tasks as $task) {
            if (!is_numeric($task)) {
                continue;
            }
            $children = @file_get_contents($root . '/task/' . $task . '/children');
            if ($children === false) {
                return null;
            }
            foreach (explode(' ', trim($children)) as $child) {
                if ($child !== '') {
                    $queue[] = (int) $child;
                }
            }
        }
    }

    return compact('rss', 'workers');
}

/**
 * Linux charges a waited child's entire reaped tree to its parent at wait4.
 * Bracket only that call. Discount the first proc read itself from rchar.
 *
 * @return array<string,int|null>
 */
function benchmarkIoDelta(string|false $before, string|false $after): array
{
    $result = [];
    foreach (['rchar' => 'logicalReadBytes', 'wchar' => 'logicalWriteBytes', 'read_bytes' => 'readBytes', 'write_bytes' => 'writeBytes'] as $key => $name) {
        $pattern = '/^' . $key . ': (\d+)$/m';
        $result[$name] = null;
        if ($before && $after && preg_match($pattern, $before, $a) && preg_match($pattern, $after, $b)) {
            $delta = (int) $b[1] - (int) $a[1] - ($key === 'rchar' ? strlen($before) : 0);
            $result[$name] = $delta >= 0 ? $delta : null;
        }
    }

    return $result;
}

/**
 * Run one trusted analyzer command, leaving its stdin/stdout untouched.
 * SIGUSR1 requests a fresh idle sample. SIGCHLD wakes the sampler on exit.
 *
 * @param non-empty-list<string> $command
 */
function benchmarkProfile(array $command): int
{
    $signals = [SIGCHLD, SIGUSR1];
    pcntl_sigprocmask(SIG_BLOCK, $signals, $previous);
    $start = hrtime(true);
    $pid = pcntl_fork();
    if ($pid < 0) {
        throw new RuntimeException('Cannot fork analyzer.');
    }
    if ($pid === 0) {
        pcntl_sigprocmask(SIG_SETMASK, $previous);
        pcntl_exec($command[0], array_slice($command, 1));
        exit(127);
    }
    $peakRssBytes = $peakWorkers = null;
    $samples = 0;
    $idle = $observed = $activity = [];
    while (true) {
        $signal = pcntl_sigtimedwait($signals, $info, 0, 5000000);
        if ($signal === SIGCHLD && in_array($info['code'], [CLD_EXITED, CLD_KILLED, CLD_DUMPED], true)) {
            break;
        }
        $snapshot = benchmarkTree($pid);
        if ($signal === SIGUSR1) {
            $idle[] = $snapshot['rss'] ?? null;
            fwrite(STDERR, "\nknossos-idle " . count($idle) . "\n");
        }
        if ($snapshot === null) {
            continue;
        }
        ++$samples;
        $peakRssBytes = max($peakRssBytes, $snapshot['rss']);
        $peakWorkers = max($peakWorkers ?? 0, count($snapshot['workers']));
        $observed += $snapshot['workers'];
        foreach ($snapshot['workers'] as $language) {
            $activity[$language] = ($activity[$language] ?? 0) + 1;
        }
    }
    $elapsedMs = (hrtime(true) - $start) / 1e6;
    $before = @file_get_contents('/proc/self/io');
    if (pcntl_waitpid($pid, $status, 0, $usage) !== $pid) {
        throw new RuntimeException('Cannot reap analyzer.');
    }
    $io = benchmarkIoDelta($before, @file_get_contents('/proc/self/io'));
    $cpuMs = ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;
    $workers = $samples ? array_count_values($observed) : null;
    $report = compact('elapsedMs', 'cpuMs', 'samples', 'peakRssBytes', 'peakWorkers', 'workers', 'activity', 'idle');
    fwrite(STDERR, "\n" . json_encode($report + $io, JSON_THROW_ON_ERROR) . "\n");

    return pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 128 + pcntl_wtermsig($status);
}
