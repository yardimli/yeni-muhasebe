<?php
declare(strict_types=1);

// No bootstrap, session lock or database access for this public build ID.
require __DIR__ . '/../app/version.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
echo desktop_version()['id'];
