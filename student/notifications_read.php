<?php
require_once __DIR__ . '/../config/config.php';
$me = require_student();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE student_id = ? AND is_read = 0')
        ->execute([(int)$me['id']]);
}
http_response_code(204);