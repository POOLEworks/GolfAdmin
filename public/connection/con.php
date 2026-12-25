<?php
require_once __DIR__.'/../../config/bootstrap.php';
try {
    $con=golf_connect();
} catch (Throwable $e) {
    error_log('GolfAdmin database connection: '.$e->getMessage());
    http_response_code(503);
    if (basename($_SERVER['SCRIPT_NAME']??'')==='save_event.php' || isset($_REQUEST['action'])) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok'=>false,'error'=>'Database unavailable. Contact the administrator.']);
    } else {
        echo 'Database unavailable. For a new installation, configure settings.php and open <a href="setup.php">setup.php</a>.';
    }
    exit;
}
