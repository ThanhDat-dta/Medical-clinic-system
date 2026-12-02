<?php
declare(strict_types=1);

fwrite(
    STDERR,
    "B-06 PostgreSQL harness BLOCKED: trusted approval, live preflight, fixture verifier, "
    . "failure injection, concurrency and reconciliation adapters are not implemented. "
    . "No connection was attempted and no test ran.\n"
);
exit(2);
