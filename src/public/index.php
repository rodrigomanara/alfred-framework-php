<?php


/**
 * HTTP front controller, and the ONLY file the web server may expose.
 * Everything else in src/ (.env, vendor/, logs, source) lives outside this directory.
 */

try {
    require dirname(__DIR__) . '/bootstrap.php';
} catch (\Throwable $e) {
    // Bootstrap failed before the Kernel's own error handling exists
    // (bad .env, DB driver missing, ...). Log details; never show them by default.
    error_log((string) $e);

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
    }

    echo getenv('APP_DEBUG') === 'true'
        ? $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()
        : 'Internal Server Error';
}
