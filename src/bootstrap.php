<?php

/**
 * Wires the Kernel and handles the current HTTP request.
 * Kept for backwards compatibility; the web server should point at public/index.php.
 */

require __DIR__ . '/bootstrap-low-level.php';

/** @var \Albert\App\Core\Kernel $kernel */
$kernel->run();
