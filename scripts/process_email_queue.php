<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mailer.php';

$totalSent = 0;
$totalFailed = 0;
for ($i = 0; $i < 10; $i++) {
    $res = process_email_queue(100);
    $totalSent += $res['sent'];
    $totalFailed += $res['failed'];
    if ($res['sent'] === 0 && $res['failed'] === 0) {
        break;
    }
}
echo sprintf("Processed email queue: %d sent, %d failed.\n", $totalSent, $totalFailed);
