<?php
require_once __DIR__.'/golf_workflow.php';
golf_require_reports();
header('Location: results.php'.(isset($_GET['event_id'])?'?event_id='.(int)$_GET['event_id']:'')); exit;
