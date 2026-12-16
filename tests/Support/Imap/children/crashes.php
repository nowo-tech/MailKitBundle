<?php

declare(strict_types=1);

// Test child: ends with an error, like a fatal error or an out-of-memory end.
exit(3); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test child, not a request)
