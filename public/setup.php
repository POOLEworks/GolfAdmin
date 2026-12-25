<?php
require_once __DIR__.'/page.php';
golf_session();
$error=''; $done=false; $configured=false;
try {
    $config=golf_config(); $configured=true;
    if (strlen($config['setup_key'])<24 || strpos($config['setup_key'],'REPLACE-')===0) throw new RuntimeException('Set a private setup_key of at least 24 characters in config/settings.php.');
    // Detect a completed installation without exposing connection details.
    try {
        $probe=golf_connect();
        if ($probe->query("SHOW TABLES LIKE 'admin_users'")->num_rows && $probe->query('SELECT id FROM admin_users LIMIT 1')->num_rows) $done=true;
        $probe->close();
    } catch (Throwable $ignored) {}
    if (!$done && $_SERVER['REQUEST_METHOD']==='POST') {
        if (!golf_check_csrf() || !is_string($_POST['setup_key']??null) || !hash_equals($config['setup_key'],$_POST['setup_key'])) throw new RuntimeException('Invalid setup key or expired form.');
        $username=trim((string)($_POST['username']??'')); $password=(string)($_POST['password']??'');
        if (!preg_match('/^[A-Za-z0-9_.@-]{3,80}$/D',$username)) throw new RuntimeException('Use a username of 3–80 letters, digits, or . _ @ - characters.');
        if (strlen($password)<12 || strlen($password)>72 || strpos($password,"\0")!==false || $password!==($_POST['confirm_password']??null)) throw new RuntimeException('Enter a matching password of 12–72 bytes.');
        $db=golf_connect(false); golf_lock($db);
        try {
            $name=$config['db_name'];
            if (!empty($config['create_database'])) $db->query("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $db->select_db($name);
            $tables=$db->query('SHOW FULL TABLES');
            $existing=[]; while ($r=$tables->fetch_row()) $existing[]=$r[0];
            if (in_array('admin_users',$existing,true) && $db->query('SELECT id FROM admin_users LIMIT 1')->num_rows) { $done=true; }
            else {
                if ($existing && !in_array('golf_install_state',$existing,true)) throw new RuntimeException('The selected database is not empty. Use a new empty database; existing league databases are not overwritten.');
                $allowed=['golf_install_state','admin_users','golfers','tees','events','event_teams','event_team_players','event_team_scramble_scores','ctp_winners','winnings','golfer_event_totals','golfer_audited_totals','season_reset_balances','golfer_current_totals','golfer_winnings_totals','winnings_detail'];
                if (array_diff($existing,$allowed)) throw new RuntimeException('Unexpected tables in the selected database. Use a new database.');
                if (in_array('golf_install_state',$existing,true) && $db->query('SELECT id FROM golf_install_state WHERE completed=1')->num_rows) throw new RuntimeException('Installation was previously completed. Do not reinstall.');
                $db->query('CREATE TABLE IF NOT EXISTS golf_install_state (id TINYINT PRIMARY KEY, completed TINYINT(1) NOT NULL DEFAULT 0) ENGINE=InnoDB');
                $db->query('INSERT IGNORE INTO golf_install_state (id,completed) VALUES (1,0)');
                $sql=file_get_contents(__DIR__.'/../database/schema.sql');
                foreach (explode(';',$sql) as $statement) if (trim($statement)!=='') $db->query($statement);
                $db->begin_transaction();
                try {
                    $seed=$db->prepare('INSERT IGNORE INTO tees (course,tee_name) VALUES (?,?)');
                    foreach (golf_courses() as $course=>$details) foreach ($details['tees'] as $tee) { $seed->bind_param('ss',$course,$tee); $seed->execute(); }
                    $seed->close();
                    $hash=password_hash($password,PASSWORD_DEFAULT);
                    $s=$db->prepare('INSERT INTO admin_users (id,username,password_hash) VALUES (1,?,?)'); $s->bind_param('ss',$username,$hash); $s->execute(); $s->close();
                    $db->query('UPDATE golf_install_state SET completed=1 WHERE id=1');
                    $db->commit(); $done=true;
                } catch(Throwable $e) { $db->rollback(); throw $e; }
            }
        } finally { golf_unlock($db); $db->close(); }
    }
} catch(Throwable $e) {
    error_log('GolfAdmin setup: '.$e->getMessage());
    $error=$e instanceof mysqli_sql_exception?'Database setup failed. Verify database credentials, database existence and the account’s CREATE/ALTER/VIEW privileges; see the server error log.':$e->getMessage();
}
golf_page_header('Install'); ?>
<section class="panel narrow">
<h1>GolfAdmin setup</h1>
<?php if ($error) golf_flash($error,'error'); ?>
<?php if ($done): ?>
<?php golf_flash('Installation complete. Setup is locked.'); ?>
<p>Sign in to add players and enter the first event. Remove or disable setup.php for added protection.</p>
<a class="button" href="admin.php">Go to admin login</a>
<?php elseif ($configured): ?>
<p>Install the tables and views in the configured database. This requires a new, empty database; existing league records are not imported.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= golf_html(golf_csrf()) ?>">
<label for="setup_key">Private setup key</label><input id="setup_key" name="setup_key" type="password" required autocomplete="off">
<label for="username">Administrator username</label><input id="username" name="username" required minlength="3" maxlength="80" autocomplete="username">
<label for="password">Administrator password</label><input id="password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
<label for="confirm_password">Confirm password</label><input id="confirm_password" name="confirm_password" type="password" required autocomplete="new-password">
<div class="actions"><button>Create database tables &amp; administrator</button></div>
</form>
<?php else: ?><p>Edit the settings file and reload this page. See README.md.</p><?php endif; ?>
</section>
<?php golf_page_footer(); ?>
