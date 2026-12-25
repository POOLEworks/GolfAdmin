<?php
require_once __DIR__.'/page.php';
golf_session();
if (isset($_POST['logout'])) {
    if (!golf_check_csrf()) { http_response_code(403); exit('Invalid request.'); }
    $_SESSION=[]; session_destroy(); header('Location: admin.php'); exit;
}
$error=''; $installed=false; $db=null;
try {
    $db=golf_connect();
    $installed=(bool)$db->query('SELECT id FROM admin_users WHERE id=1')->num_rows;
    if ($installed && !golf_admin() && $_SERVER['REQUEST_METHOD']==='POST') {
        if (!golf_check_csrf()) throw new RuntimeException('Form expired. Reload and try again.');
        $username=trim((string)($_POST['username']??'')); $password=(string)($_POST['password']??'');
        $db->begin_transaction();
        try {
            $row=$db->query('SELECT *, (locked_until IS NOT NULL AND locked_until>NOW()) AS is_locked FROM admin_users WHERE id=1 FOR UPDATE')->fetch_assoc();
            if (!$row || (int)$row['is_locked']===1) {
                $db->rollback(); $error='Login unavailable temporarily. Try again in 15 minutes.';
            } elseif (strlen($password)<=72 && password_verify($password,$row['password_hash']) && hash_equals(strtolower($row['username']),strtolower($username))) {
                $db->query('UPDATE admin_users SET failed_attempts=0, locked_until=NULL WHERE id=1');
                $db->commit(); session_regenerate_id(true);
                $_SESSION['golf_admin']=true; $_SESSION['golf_last_active']=time(); $_SESSION['golf_csrf']=bin2hex(random_bytes(32));
                header('Location: admin.php'); exit;
            } else {
                $attempts = $row['locked_until']!==null ? 1 : (int)$row['failed_attempts']+1;
                $db->query('UPDATE admin_users SET failed_attempts='.$attempts.', locked_until='.($attempts>=5?'DATE_ADD(NOW(),INTERVAL 15 MINUTE)':'NULL').' WHERE id=1');
                $db->commit(); usleep(350000); $error='Invalid username or password.';
            }
        } catch(Throwable $e) { $db->rollback(); throw $e; }
    }
} catch(Throwable $e) { error_log('GolfAdmin login: '.$e->getMessage()); $error=$e instanceof mysqli_sql_exception?'The database is not ready. Check the configuration or installer.':$e->getMessage(); }
if (!$installed || !golf_admin()) {
    golf_page_header('Admin login'); ?>
    <section class="panel narrow"><h1>Administrator sign in</h1>
    <?php if ($error) golf_flash($error,'error'); ?>
    <?php if (!$installed): ?><p>First-time installation?</p><a class="button" href="setup.php">Set up GolfAdmin</a>
    <?php else: ?><form method="post"><input type="hidden" name="csrf" value="<?= golf_html(golf_csrf()) ?>">
    <label for="username">Username</label><input id="username" name="username" required autocomplete="username">
    <label for="password">Password</label><input id="password" name="password" type="password" required autocomplete="current-password">
    <div class="actions"><button>Sign in</button></div></form><?php endif; ?>
    </section><?php golf_page_footer(); exit;
}
$drafts=$db->query('SELECT e.id,e.play_date,e.course,e.game_type,COUNT(t.id) AS teams,COALESCE(SUM(t.submitted_at IS NOT NULL),0) AS submitted FROM events e LEFT JOIN event_teams t ON t.event_id=e.id WHERE e.finalized=0 GROUP BY e.id,e.play_date,e.course,e.game_type ORDER BY e.play_date,e.id')->fetch_all(MYSQLI_ASSOC);
$active=(int)$db->query('SELECT COUNT(*) AS n FROM golfers WHERE active=1')->fetch_assoc()['n'];
$rounds=(int)$db->query('SELECT COUNT(*) AS n FROM events WHERE finalized=1 AND '.golf_round_predicate($db))->fetch_assoc()['n'];
$reset=$db->query("SELECT MAX(play_date) AS d FROM events WHERE course='End of Season' AND finalized=1")->fetch_assoc()['d'];
golf_page_header('Dashboard',true); ?>
<h1>Administration</h1>
<div class="grid">
<section class="panel"><div class="muted">Active players</div><div class="stat"><?= $active ?></div><a href="admin.manage.php?tab=golfers">Add / edit players</a></section>
<section class="panel"><div class="muted">Open events</div><div class="stat"><?= count($drafts) ?></div><a href="#submissions">Review submissions</a></section>
<section class="panel"><div class="muted">Completed rounds</div><div class="stat"><?= $rounds ?></div><a href="admin.manage.php">Manage events</a></section>
</div>
<section class="panel"><h2>Score entry</h2><p>Create an event, enter scores yourself, or send individual team links to scorekeepers.</p><div class="actions"><a class="button" href="event_entry.php">New event / team links</a><a class="button secondary" href="admin.manage.php?tab=teams">Manage teams</a></div></section>
<section class="panel" id="submissions"><h2>Open scorekeeper submissions</h2>
<?php if (!$drafts): ?><p class="muted">No open events. Start a new event to issue team links.</p><?php else: ?><div class="scroll"><table><thead><tr><th>Date</th><th>Course</th><th>Submitted</th><th></th></tr></thead><tbody>
<?php foreach ($drafts as $r): ?><tr><td><?= golf_html($r['play_date']) ?></td><td><?= golf_html($r['course']) ?></td><td><?= (int)$r['submitted'] ?> of <?= (int)$r['teams'] ?></td><td><a class="button secondary nowrap" href="event_entry.php?event_id=<?= (int)$r['id'] ?>">Review / finalize</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></section>
<div class="grid">
<section class="panel"><h2>Reports</h2><p><a href="results.php">Event results</a><br><a href="treasurer.report.php">Treasurer report</a><br><a href="statistics.php">Season statistics</a><br><a href="team_predictor.php">Team predictor</a></p></section>
<section class="panel"><h2>League settings</h2><p><a href="tees_admin.php">Manage course tees</a><br><a href="admin_password.php">Change administrator password</a></p><small>Server, course, fees and privacy settings: config/settings.php</small></section>
<section class="panel"><h2>Season close</h2><p>Zero current balances while preserving scores, past winnings and closing balances.</p><p class="muted">Last reset: <?= golf_html($reset??'None') ?></p><a class="button secondary" href="season_reset.php">Review season reset</a></section>
</div>
<?php golf_page_footer(); ?>
