<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Services\SyncService;

$days = 2;
foreach ($argv as $arg) {
    if (preg_match('/^--days=(\d+)$/', $arg, $m)) {
        $days = max(1, min(365, (int)$m[1]));
    }
}

$results = SyncService::syncAll($days);
$exitCode = 0;
foreach ($results as $res) {
    $status = !empty($res['ok']) ? 'OK' : 'ERROR';
    echo sprintf("[%s] [%s] server_id=%d: %s\n", date('Y-m-d H:i:s'), $status, (int)($res['server_id'] ?? 0), (string)($res['message'] ?? ''));
    if (empty($res['ok'])) {
        $exitCode = 1;
    }
}
exit($exitCode);
