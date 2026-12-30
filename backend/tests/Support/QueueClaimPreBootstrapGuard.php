<?php

declare(strict_types=1);

$database = getenv('DB_DATABASE');

if (
    $database === false
    || preg_match('/\Amcs_queue_test_[a-z0-9_]{3,47}\z/', $database) !== 1
) {
    throw new RuntimeException(
        'Queue claim integration tests require an explicit DB_DATABASE matching mcs_queue_test_*.'
    );
}

if (defined('QUEUE_CLAIM_APPROVED_DATABASE')) {
    throw new RuntimeException('Queue claim database guard was loaded more than once.');
}

define('QUEUE_CLAIM_APPROVED_DATABASE', $database);

require dirname(__DIR__, 2) . '/config/bootstrap.php';