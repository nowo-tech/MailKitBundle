<?php

declare(strict_types=1);

// Test child: cannot read its message or write its result.
exit(1); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test child, not a request)
