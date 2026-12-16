<?php

declare(strict_types=1);

// Test child: answers something that is not a result.
file_put_contents($argv[3], 'O:8:"stdClass":0:{}');
