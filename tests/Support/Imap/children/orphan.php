<?php

declare(strict_types=1);

// Test child: starts a grandchild in its process group, reports both and its environment, then never answers.
$grandchild = proc_open(['sleep', '60'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes); // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (a CLI test child, not a request)
$report     = ['pids' => [getmypid(), $grandchild === false ? 0 : proc_get_status($grandchild)['pid']], 'env' => array_keys(getenv())];
file_put_contents(dirname((string) getenv('TMPDIR')) . '/report.json', json_encode($report));
sleep(60); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI test child, not a request)
