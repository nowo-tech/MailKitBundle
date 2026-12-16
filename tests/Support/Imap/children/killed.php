<?php

declare(strict_types=1);

// Test child: killed by a signal (as by the CPU-time limit).
if (function_exists('posix_kill')) {
    posix_kill((int) getmypid(), 9); // @phpstan-ignore frankenphp.hardening.noPosixProcessControl (a CLI test child, not a request)
}
exit(137); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test child, not a request)
