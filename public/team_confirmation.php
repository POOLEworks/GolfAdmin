<?php
require_once __DIR__ . '/golf_workflow.php';
golf_session();
include 'connection/con.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$con->set_charset('utf8mb4');
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES,'UTF-8'); }
$token=(string)($_GET['token']??'');
$event=golf_token_team($con,$token);
if (!$event) { http_response_code(404); exit('Invalid team link.'); }
$team=golf_load_teams($con,(int)$event['id'],(int)$event['team_id'])[0]??null;
if (!$team || !$team['players']) { if ($event['finalized']) { http_response_code(404); exit('Team has no saved scores.'); } header('Location: event_entry.php?token='.$token); exit; }
$scramble=$event['game_type']==='scramble';
$holes=0;$quota=0;$points=0;
foreach ($team['players'] as $p) { $holes+=(int)$p['holes'];$quota+=(float)$p['quota'];$points+=(float)$p['points']; }
$blind=$scramble?null:golf_72_blind($points,$quota,$holes);
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Team Score Confirmation</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/css/bootstrap.min.css">
<style>
  .confirmation-banner{border-radius:.65rem;padding:1.15rem;}
  .confirmation-mark{font-size:2.1rem;line-height:1;font-weight:700;}
  .confirmation-review .btn{min-height:3rem;}
  @media (max-width:575.98px){
    .confirmation-banner{padding:.9rem;}
    .confirmation-review .btn{width:100%;}
  }
</style></head>
<body class="bg-light"><main class="container my-4">
<div class="card"><div class="card-body">
  <?php if ($event['finalized']): ?>
    <div class="alert alert-secondary confirmation-banner">
      <h1 class="h4 font-weight-bold mb-2">Event Finalized</h1>
      <p class="mb-0">Team <?= (int)$event['team_number'] ?> scores are now read-only.</p>
    </div>
  <?php elseif (!empty($team['submitted_at'])): ?>
    <div class="alert alert-success confirmation-banner" role="status">
      <div class="confirmation-mark mb-2" aria-hidden="true">&#10003;</div>
      <h1 class="h4 font-weight-bold mb-2">Scores Successfully Submitted</h1>
      <p class="mb-1">Team <?= (int)$event['team_number'] ?> scores have been saved.</p>
      <p class="mb-0">Review your scores below. If everything is correct, you're done! The administrator will finalize the event and calculate winnings.</p>
      <p class="small mt-2 mb-0">Submitted: <?= h($team['submitted_at']) ?></p>
    </div>
  <?php else: ?>
    <div class="alert alert-warning confirmation-banner">
      <h1 class="h4 font-weight-bold mb-2">Team Scores Not Yet Submitted</h1>
      <p class="mb-0">Team <?= (int)$event['team_number'] ?> has not submitted scores. Use the edit button below to complete and submit your entry.</p>
    </div>
  <?php endif; ?>
  <p class="text-muted">Team <?= (int)$event['team_number'] ?> · <?= h($event['play_date']) ?> · <?= h($event['course']) ?> · <?= h(ucfirst($event['game_type'])) ?></p>
  <h2 class="h5 mb-3">Review Team Scores</h2>
  <?php if ($scramble && $team['scramble']): ?>
  <p>Front: <?= h($team['scramble']['front_score']) ?> (<?= h($team['scramble']['front_to_par']) ?> to par) · Back/Middle: <?= h($team['scramble']['middle_score']) ?> (<?= h($team['scramble']['middle_to_par']) ?> to par) · Overall: <?= h($team['scramble']['overall_score']) ?> (<?= h($team['scramble']['overall_to_par']) ?> to par)</p>
  <?php endif; ?>
  <div class="table-responsive"><table class="table table-sm table-bordered">
  <thead class="thead-light"><tr><th>Golfer</th><th>Tee</th><th>Holes</th>
  <?php if (!$scramble): ?><th>18-hole quota</th><th>Effective quota</th><th>Points</th><th>Net</th><th>Medal</th><th>Birdies / Eagles</th><th>CTP</th><?php endif; ?>
  </tr></thead><tbody>
  <?php foreach ($team['players'] as $p): ?>
  <tr><td><?= h($p['last_name'].', '.$p['first_name']) ?></td><td><?= h($p['tee_used']) ?></td><td><?= h($p['holes']) ?></td>
  <?php if (!$scramble): ?>
  <td><?= number_format((float)$p['quota_18'],2) ?></td><td><?= number_format((float)$p['quota'],1) ?></td><td><?= number_format((float)$p['points'],2) ?></td><td><?= number_format((float)$p['net'],2) ?></td><td><?= h($p['medal']) ?></td><td><?= h($p['birdies']) ?></td><td><?= $p['ctp_paid']?'Yes':'No' ?></td>
  <?php endif; ?></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php if ($blind): ?>
  <h2 class="h5">72-hole team calculation</h2>
  <p><?= $holes ?> played + <?= $blind['blind_holes'] ?> blind = 72 holes</p>
  <div class="table-responsive"><table class="table table-sm">
  <thead><tr><th></th><th>Holes</th><th>Quota</th><th>Points</th><th>Net</th></tr></thead>
  <tbody><tr><th>Actual</th><td><?= $holes ?></td><td><?= number_format($quota,2) ?></td><td><?= number_format($points,2) ?></td><td><?= number_format($points-$quota,2) ?></td></tr>
  <tr><th>Blind</th><td><?= $blind['blind_holes'] ?></td><td><?= number_format($blind['blind_quota'],2) ?></td><td><?= number_format($blind['blind_points'],2) ?></td><td><?= number_format($blind['blind_net'],2) ?></td></tr>
  <tr class="font-weight-bold"><th>Total</th><td>72</td><td><?= number_format($blind['team_quota'],2) ?></td><td><?= number_format($blind['team_points'],2) ?></td><td><?= number_format($blind['team_net'],2) ?></td></tr></tbody></table></div>
  <p class="small text-muted">Blind quota = (<?= number_format($quota,2) ?> ÷ <?= $holes ?>) × <?= $blind['blind_holes'] ?>; blind points = (<?= number_format($points,2) ?> ÷ <?= $holes ?>) × <?= $blind['blind_holes'] ?>.</p>
  <?php endif; ?>
  <?php if (!$scramble && $event['ctp_played']): ?>
  <h2 class="h5">CTP nominations</h2>
  <p class="small text-muted">Reported by your team; final winners are confirmed separately.</p>
  <ul>
  <?php $names=[]; foreach ($team['players'] as $p) $names[(int)$p['golfer_id']]=$p['first_name'].' '.$p['last_name'];
  foreach ($team['ctp_nominations'] as $hole=>$gid): ?>
    <li>Hole <?= h($hole) ?>: <?= h($names[(int)$gid]??'Unknown golfer') ?></li>
  <?php endforeach; if (!$team['ctp_nominations']): ?><li>No nominations reported.</li><?php endif; ?>
  </ul>
  <?php endif; ?>
  <?php if (!$event['finalized']): ?>
    <div class="confirmation-review border-top pt-3 mt-3">
      <h2 class="h5 mb-2">Need to correct something?</h2>
      <p class="small text-muted mb-3">You can edit and resubmit your scores until the administrator finalizes the event.</p>
      <a class="btn btn-outline-primary btn-lg" href="event_entry.php?token=<?= h($token) ?>">Edit Team Scores</a>
    </div>
  <?php elseif (!empty($team['submitted_at'])): ?>
    <p class="small text-muted mt-3 mb-0">Submitted: <?= h($team['submitted_at']) ?></p>
  <?php endif; ?>
</div></div></main></body></html>
