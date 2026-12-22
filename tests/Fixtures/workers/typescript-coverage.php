<?php

declare(strict_types=1);

// The worker replies before the scan thread and main thread flush their V8
// profiles. Hold just that reply until Node exits, so the normal shutdown
// request timeout bounds the flush instead of the supervisor's 100 ms grace.
$worker = proc_open(['node', __DIR__ . '/../../../workers/typescript/bin/worker.js'], [
    STDIN, ['pipe', 'w'], STDERR,
], $pipes);
if (!is_resource($worker)) {
    exit(1);
}

$bye = '';
while (($line = fgets($pipes[1])) !== false) {
    if (str_ends_with($line, '"result":{"status":"bye"}}' . "\n")) {
        $bye = $line;
    } else {
        echo $line;
    }
}
fclose($pipes[1]);
$status = proc_close($worker);
echo $bye;
exit($status);
