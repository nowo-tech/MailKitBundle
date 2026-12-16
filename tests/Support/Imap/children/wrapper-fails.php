<?php

declare(strict_types=1);

// Test child: ends like `timeout` when it cannot run its command (125).
exit(125); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test child, not a request)
