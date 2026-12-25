<?php
require_once __DIR__.'/page.php';
golf_require_admin();
require __DIR__.'/connection/con.php';
$error=''; $success=false;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!golf_check_csrf()) throw new RuntimeException('Form expired.');
        $old=(string)($_POST['old_password']??''); $new=(string)($_POST['password']??'');
        if (strlen($new)<12||strlen($new)>72||strpos($new,"\0")!==false||$new!==($_POST['confirm']??null)) throw new RuntimeException('Enter matching passwords of 12–72 bytes.');
        $con->begin_transaction();
        $r=$con->query('SELECT password_hash FROM admin_users WHERE id=1 FOR UPDATE')->fetch_assoc();
        if (!$r || !password_verify($old,$r['password_hash'])) throw new RuntimeException('Current password is incorrect.');
        $hash=password_hash($new,PASSWORD_DEFAULT); $s=$con->prepare('UPDATE admin_users SET password_hash=?,failed_attempts=0,locked_until=NULL WHERE id=1'); $s->bind_param('s',$hash); $s->execute(); $s->close(); $con->commit(); $success=true;
    } catch(Throwable $e) { $con->rollback(); error_log('GolfAdmin password update: '.$e->getMessage()); $error=$e instanceof mysqli_sql_exception?'Password update failed.':$e->getMessage(); }
}
golf_page_header('Change password',true); ?>
<section class="panel narrow"><h1>Change admin password</h1>
<?php if ($success) golf_flash('Password changed.'); if ($error) golf_flash($error,'error'); ?>
<form method="post"><input type="hidden" name="csrf" value="<?= golf_html(golf_csrf()) ?>">
<label for="old_password">Current password</label><input type="password" id="old_password" name="old_password" required autocomplete="current-password">
<label for="password">New password</label><input type="password" id="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password">
<label for="confirm">Confirm new password</label><input type="password" id="confirm" name="confirm" required autocomplete="new-password"><div class="actions"><button>Change password</button></div></form></section>
<?php golf_page_footer(); ?>
