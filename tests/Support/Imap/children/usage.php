<?php

declare(strict_types=1);

// Test child: started outside the CLI or without its arguments.
exit(2); // @phpstan-ignore frankenphp.classic.noExitOrDie (a CLI test child, not a request)
