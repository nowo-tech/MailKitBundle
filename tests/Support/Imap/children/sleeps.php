<?php

declare(strict_types=1);

// Test child: never answers (the runner kills it at the deadline).
sleep(30); // @phpstan-ignore frankenphp.hardening.noBlockingSleep (a CLI test child, not a request)
