<?php
require_once __DIR__.'/golf_workflow.php';
function golf_page_header(string $title,bool $adminNav=false): void {
    try { $league=golf_config()['league_name']; } catch(Throwable $e) { $league='GolfAdmin'; }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.golf_html($title).' · '.golf_html($league).'</title><link rel="stylesheet" href="app.css"></head><body><header><div class="wrap"><a href="'.($adminNav?'admin.php':'index.php').'">'.golf_html($league).'</a>';
    if ($adminNav) echo '<nav><a href="admin.php">Dashboard</a><a href="index.php">League home</a></nav><form method="post" action="admin.php"><input type="hidden" name="csrf" value="'.golf_html(golf_csrf()).'"><button name="logout" value="1">Sign out</button></form>';
    echo '</div></header><main>';
}
function golf_page_footer(): void { echo '</main></body></html>'; }
function golf_flash(string $message,string $kind=''): void { echo '<div role="status" class="notice '.golf_html($kind).'">'.golf_html($message).'</div>'; }
