<?php
require_once __DIR__.'/page.php';
golf_require_admin();
require __DIR__.'/connection/con.php';
function reset_preview(mysqli $con): array {
    return $con->query('SELECT golfer_id,golfer_name,total_winnings FROM golfer_current_totals ORDER BY golfer_id')->fetch_all(MYSQLI_ASSOC);
}
function reset_signature(array $rows): string { return hash('sha256',json_encode($rows)); }
$error=''; $success=false;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!golf_check_csrf() || ($_POST['confirm']??'')!=='RESET') throw new RuntimeException('Type RESET to confirm and use the current form.');
        $date=(string)($_POST['date']??''); $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if (!$d||$d->format('Y-m-d')!==$date||$date>date('Y-m-d')) throw new RuntimeException('Choose a valid reset date no later than today.');
        golf_lock($con);
        try {
            $con->begin_transaction();
            $latest=$con->query('SELECT id,play_date,course FROM events WHERE finalized=1 ORDER BY play_date DESC,id DESC LIMIT 1 FOR UPDATE')->fetch_assoc();
            if ($latest && $date<$latest['play_date']) throw new RuntimeException('The reset cannot precede the latest completed event.');
            $reset=$con->query("SELECT MAX(play_date) AS d FROM events WHERE course='End of Season' AND finalized=1")->fetch_assoc()['d'];
            if ($reset!==null && $date<=$reset) throw new RuntimeException('Select a date after the previous season reset.');
            $open=golf_query($con,'SELECT COUNT(*) AS n FROM events WHERE finalized=0 AND play_date<=?','s',[$date])->fetch_assoc();
            if ((int)$open['n']>0) throw new RuntimeException('Finalize or delete open drafts dated on or before the reset date first.');
            $con->query('SELECT id FROM golfers ORDER BY id FOR UPDATE');
            $rows=reset_preview($con);
            if (!$rows) throw new RuntimeException('There are no players to reset.');
            if (!is_string($_POST['preview']??null) || !hash_equals(reset_signature($rows),$_POST['preview'])) throw new RuntimeException('Balances or players changed since preview. Review again before confirming.');
            $s=$con->prepare("INSERT INTO events (play_date,course,game_type,ctp_played,notes,scoring_version,finalized) VALUES (?,'End of Season','stableford',0,'End of season reset',1,1)");
            $s->bind_param('s',$date); $s->execute(); $eid=(int)$s->insert_id; $s->close();
            $s=$con->prepare('INSERT INTO season_reset_balances (event_id,golfer_id,closing_balance) VALUES (?,?,?)');
            $z=$con->prepare("INSERT INTO golfer_event_totals (event_id,golfer_id,total_winnings,notes) VALUES (?,?,0.00,'End of season reset')");
            foreach ($rows as $row) { $gid=(int)$row['golfer_id']; $balance=$row['total_winnings']; $s->bind_param('iis',$eid,$gid,$balance); $s->execute(); $z->bind_param('ii',$eid,$gid); $z->execute(); }
            $s->close(); $z->close(); $con->commit();
            header('Location: season_reset.php?completed='.$eid); exit;
        } catch(Throwable $e) { $con->rollback(); throw $e; }
        finally { golf_unlock($con); }
    } catch(Throwable $e) { error_log('GolfAdmin reset: '.$e->getMessage()); $error=$e instanceof mysqli_sql_exception?'Database error. Reset was not completed.':$e->getMessage(); }
}
$rows=reset_preview($con);
$history=$con->query("SELECT e.id,e.play_date,COUNT(sb.golfer_id) AS players FROM events e JOIN season_reset_balances sb ON sb.event_id=e.id WHERE e.course='End of Season' GROUP BY e.id,e.play_date ORDER BY e.play_date DESC,e.id DESC")->fetch_all(MYSQLI_ASSOC);
$view=(int)($_GET['reset_id']??$_GET['completed']??0); $closing=[]; if ($view>0) $closing=golf_query($con,'SELECT CONCAT(g.first_name," ",g.last_name) AS golfer_name,s.closing_balance FROM season_reset_balances s JOIN golfers g ON g.id=s.golfer_id WHERE s.event_id=? ORDER BY g.last_name,g.first_name','i',[$view])->fetch_all(MYSQLI_ASSOC);
golf_page_header('Season reset',true); ?>
<h1>End-of-season reset</h1>
<?php if ($error) golf_flash($error,'error'); if (isset($_GET['completed']) && $closing) golf_flash('Reset completed. Closing balances saved; current balances start at zero.'); ?>
<section class="panel">
<h2>Current balances before reset</h2><p class="notice warn">All players, active and inactive, will start at $0.00. Previous scorecards, winnings transactions and closing balances are retained. Closed-season events cannot be deleted or backdated through score entry. Export a database backup and settle balances before proceeding.</p>
<div class="scroll"><table><thead><tr><th>Player</th><th class="num">Current</th><th class="num">After reset</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?= golf_html($r['golfer_name']) ?></td><td class="num">$<?= number_format((float)$r['total_winnings'],2) ?></td><td class="num">$0.00</td></tr><?php endforeach; ?></tbody></table></div>
<form method="post"><input type="hidden" name="csrf" value="<?= golf_html(golf_csrf()) ?>"><input type="hidden" name="preview" value="<?= reset_signature($rows) ?>">
<label for="date">Season closing date</label><input type="date" id="date" name="date" required value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>">
<label for="confirm">Type RESET to confirm</label><input id="confirm" name="confirm" required pattern="RESET" autocomplete="off"><div class="actions"><button class="danger" <?= !$rows?'disabled':'' ?>>Reset all current balances to zero</button><a href="admin.php">Cancel</a></div></form></section>
<section class="panel"><h2>Previous season resets</h2><?php if (!$history): ?><p class="muted">No recorded resets yet.</p><?php endif; ?>
<?php foreach ($history as $r): ?><p><a href="?reset_id=<?= (int)$r['id'] ?>"><?= golf_html($r['play_date']) ?> — <?= (int)$r['players'] ?> closing balances</a></p><?php endforeach; ?>
<?php if ($closing): ?><h2>Closing statement #<?= $view ?></h2><table><thead><tr><th>Player</th><th class="num">Closing balance</th></tr></thead><tbody><?php foreach ($closing as $r): ?><tr><td><?= golf_html($r['golfer_name']) ?></td><td class="num">$<?= number_format((float)$r['closing_balance'],2) ?></td></tr><?php endforeach; ?></tbody></table><div class="actions"><button type="button" onclick="window.print()">Print / save PDF</button></div><?php endif; ?></section>
<?php golf_page_footer(); ?>
