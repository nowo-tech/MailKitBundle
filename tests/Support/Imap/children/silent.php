<?php

declare(strict_types=1);

// Test child: ends well without writing a result.
exit(0); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test child, not a request)
