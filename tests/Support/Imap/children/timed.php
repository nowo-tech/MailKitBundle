<?php

declare(strict_types=1);

// Test child: stopped by max_execution_time.
exit(4); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test child, not a request)
