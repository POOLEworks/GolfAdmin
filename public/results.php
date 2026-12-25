<?php
declare(strict_types=1);

/*
 * Prevent browsers and intermediary caches from reusing an old results page.
 * These headers must be sent before any HTML or other output.
 */
header_remove('ETag');
header_remove('Last-Modified');

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');

require_once __DIR__ . '/golf_workflow.php';
golf_require_reports();
include 'connection/con.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$con->set_charset('utf8mb4');

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function moneyFmt($n): string {
    $n = (float)$n;
    $sign = ($n < 0) ? '-' : '';
    return $sign . '$' . number_format(abs($n), 2);
}
function format_blind_count_label(float $count): string {
    $normalized = rtrim(rtrim(number_format($count, 1, '.', ''), '0'), '.');
    return str_replace('.', '_', $normalized) . '_some';
}
function player_blind_weight(string $holes): float {
    return ((string)$holes === '9') ? 0.5 : 1.0;
}
function calc_team_blind(array $teamRef): array {
    $effectiveCount = (float)($teamRef['effective_count'] ?? ($teamRef['count'] ?? 0));
    $pointsSum = round((float)($teamRef['points_sum'] ?? 0), 2);
    $quotaSum = round((float)($teamRef['quota_sum'] ?? 0), 2);

    $blindPoints = 0.0;
    $blindQuota = 0.0;
    $blindRule = 'four_some_no_blind';
    $multiplier = 1.0;

    if ($effectiveCount > 0 && $effectiveCount < 4) {
        $multiplier = 4 / $effectiveCount;

        $normalizedPoints = round($pointsSum * $multiplier, 2);
        $normalizedQuota  = round($quotaSum * $multiplier, 2);

        $blindPoints = round($normalizedPoints - $pointsSum, 2);
        $blindQuota = round($normalizedQuota - $quotaSum, 2);
        $blindRule   = format_blind_count_label($effectiveCount) . '_x4_divide_by_' .
                       str_replace('.', '_', rtrim(rtrim(number_format($effectiveCount, 1, '.', ''), '0'), '.'));
    }

    return [
        'effective_count' => round($effectiveCount, 2),
        'blind_multiplier' => round($multiplier, 6),
        'blind_points' => $blindPoints,
        'blind_quota' => $blindQuota,
        'blind_net' => round($blindPoints - $blindQuota, 2),
        'blind_rule' => $blindRule,
    ];
}
function table_cols(mysqli $con, string $table): array {
    $cols = [];
    $tableEsc = $con->real_escape_string($table);
    $res = $con->query("SHOW COLUMNS FROM `{$tableEsc}`");
    while ($row = $res->fetch_assoc()) {
        $cols[] = $row['Field'];
    }
    return $cols;
}

$etpCols = table_cols($con, 'event_team_players');
$hasHolesCol = in_array('holes', $etpCols, true);
$hasFeeCol   = in_array('fee', $etpCols, true);
$hasEventTotals = $con->query("SHOW TABLES LIKE 'golfer_event_totals'")->num_rows > 0;

$events = [];
$res = $con->query('SELECT id, play_date, course, ctp_played, notes, scoring_version, game_type FROM events WHERE finalized=1 AND '.golf_round_predicate($con).' ORDER BY play_date DESC, id DESC');
while ($row = $res->fetch_assoc()) {
    $events[] = $row;
}
$res->free();

if (!$events) {
    ?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/css/bootstrap.min.css"></head>
    <body class="bg-light"><div class="container my-5"><h1>Golf Results</h1><div class="alert alert-info">No events yet. <a href="admin.php">Admin dashboard</a></div></div></body></html><?php
    exit;
}

$event_id = isset($_GET['event_id']) ? (int)$_GET['event_id'] : (int)$events[0]['id'];
$event = $events[0];
foreach ($events as $e) {
    if ((int)$e['id'] === $event_id) {
        $event = $e;
        break;
    }
}
if ((int)$event['id'] !== $event_id) { http_response_code(404); exit('Finalized event not found.'); }
$newScoring = (int)$event['scoring_version'] === 2;
$isScramble = $newScoring && $event['game_type'] === 'scramble';
$eventTitle = date('F j, Y', strtotime($event['play_date'])) . ' — ' . $event['course'];

$selectCols = [
    'et.team_number',
    'et.id AS team_id',
    'g.id AS golfer_id',
    'g.first_name',
    'g.last_name',
    'p.tee_used',
    'p.quota',
    'p.quota_18',
    'p.points',
    'p.net',
    'p.medal',
    'p.birdies',
    'p.ctp_paid',
];
if ($hasHolesCol) $selectCols[] = 'p.holes';
if ($hasFeeCol)   $selectCols[] = 'p.fee';

$players = [];
$sqlPlayers = 'SELECT ' . implode(', ', $selectCols) . ' FROM event_teams et JOIN event_team_players p ON p.event_team_id = et.id JOIN golfers g ON g.id = p.golfer_id WHERE et.event_id = ? ORDER BY et.team_number ASC, p.id ASC';
$stmt = $con->prepare($sqlPlayers);
$stmt->bind_param('i', $event_id);
$stmt->execute();
$r = $stmt->get_result();
while ($row = $r->fetch_assoc()) {
    $players[] = $row;
}
$stmt->close();
$havePlayers = !empty($players);

$eventNet = [];
$stmt = $con->prepare('SELECT golfer_id, SUM(amount) AS amt FROM winnings WHERE event_id = ? GROUP BY golfer_id');
$stmt->bind_param('i', $event_id);
$stmt->execute();
$r = $stmt->get_result();
while ($row = $r->fetch_assoc()) {
    $eventNet[(int)$row['golfer_id']] = round((float)$row['amt'], 2);
}
$stmt->close();

$runningTotal = [];
if ($hasEventTotals) {
    $stmt = $con->prepare('SELECT golfer_id, total_winnings FROM golfer_event_totals WHERE event_id = ?');
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $r = $stmt->get_result();
    while ($row = $r->fetch_assoc()) {
        $runningTotal[(int)$row['golfer_id']] = round((float)$row['total_winnings'], 2);
    }
    $stmt->close();
}

$ctpWinners = [];
$stmt = $con->prepare('SELECT c.hole_number, c.prize, c.golfer_id, g.first_name, g.last_name FROM ctp_winners c LEFT JOIN golfers g ON g.id = c.golfer_id WHERE c.event_id = ? ORDER BY c.hole_number ASC');
$stmt->bind_param('i', $event_id);
$stmt->execute();
$r = $stmt->get_result();
while ($row = $r->fetch_assoc()) {
    $ctpWinners[] = $row;
}
$stmt->close();

$teams = [];
foreach ($players as $p) {
    $tn = (int)$p['team_number'];
    if (!isset($teams[$tn])) {
        $teams[$tn] = [
            'team_number' => $tn,
            'players' => [],
            'points_sum' => 0.0,
            'quota_sum' => 0.0,
            'count' => 0,
            'effective_count' => 0.0,
            'holes_played' => 0,
            'blind_points' => 0.0,
            'blind_quota' => 0.0,
            'blind_net' => 0.0,
            'team_points' => 0.0,
            'team_quota' => 0.0,
            'team_net' => 0.0,
        ];
    }

    $gid = (int)$p['golfer_id'];
    $quota = round((float)$p['quota'], 2);
    $points = round((float)$p['points'], 2);
    $net = ($p['net'] !== null) ? round((float)$p['net'], 2) : round($points - $quota, 2);
    $fee = $hasFeeCol ? round((float)$p['fee'], 2) : null;
    $holes = $hasHolesCol ? (string)$p['holes'] : '18';
    $today = $eventNet[$gid] ?? 0.00;
    $running = $runningTotal[$gid] ?? null;

    $p['quota'] = $quota;
    $p['points'] = $points;
    $p['net'] = $net;
    $p['fee'] = $fee;
    $p['holes'] = $holes;
    $p['today_amount'] = $today;
    $p['running_total'] = $running;

    $teams[$tn]['players'][] = $p;
    $teams[$tn]['points_sum'] += $points;
    $teams[$tn]['quota_sum'] += $quota;
    $teams[$tn]['count']++;
    $holes = isset($p['holes']) && $p['holes'] !== '' ? (string)$p['holes'] : '18';
    $teams[$tn]['effective_count'] += player_blind_weight($holes);
    $teams[$tn]['holes_played'] += (int)$holes;
}

foreach ($teams as &$t) {
    $blind = $newScoring && !$isScramble ? golf_72_blind($t['points_sum'],$t['quota_sum'],$t['holes_played']) : calc_team_blind($t);
    $t['blind_holes'] = $newScoring && !$isScramble ? $blind['blind_holes'] : 0;
    $t['blind_points'] = $blind['blind_points'];
    $t['blind_quota'] = $blind['blind_quota'];
    $t['blind_net'] = $blind['blind_net'];
    $t['team_points'] = round($t['points_sum'] + $t['blind_points'], 2);
    $t['team_quota'] = round($t['quota_sum'] + $t['blind_quota'], 2);
    $t['team_net'] = round($t['team_points'] - $t['team_quota'], 2);

    usort($t['players'], function ($a, $b) {
        if ($a['net'] == $b['net']) {
            return ($a['points'] < $b['points']) ? 1 : -1;
        }
        return ($a['net'] < $b['net']) ? 1 : -1;
    });
}
unset($t);

$teamsSorted = array_values($teams);
if ($isScramble) {
    $scores=golf_query($con,'SELECT t.team_number,s.* FROM event_team_scramble_scores s JOIN event_teams t ON t.id=s.event_team_id WHERE t.event_id=?','i',[$event_id]);
    $scoreMap=[]; while ($row=$scores->fetch_assoc()) $scoreMap[(int)$row['team_number']]=$row;
    foreach ($teamsSorted as &$t) $t['scramble']=$scoreMap[$t['team_number']]??null;
    unset($t);
}

usort($teamsSorted, function ($a, $b) use ($newScoring,$isScramble) {
    if ($isScramble) return ((float)($a['scramble']['overall_to_par']??999)) <=> ((float)($b['scramble']['overall_to_par']??999));
    if ($newScoring && $a['team_net']==$b['team_net']) return $a['team_number'] <=> $b['team_number'];
    if ($a['team_net'] == $b['team_net']) {
        return ($a['team_points'] < $b['team_points']) ? 1 : -1;
    }
    return ($a['team_net'] < $b['team_net']) ? 1 : -1;
});
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Golf Results — <?= h($eventTitle) ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/css/bootstrap.min.css">
<style>
  body{background:#f5f6f8;}
  .mono{font-variant-numeric:tabular-nums;}
  .card{border-radius:.75rem;}
  .ctp-card{border:1px dashed #c8cdd3;border-radius:.75rem;background:#fcfcfc;}
  .money-pos{color:#1f7a2e;font-weight:700;}
  .money-neg{color:#b42318;font-weight:700;}
  .birdie-cell{background:#dff4df !important;font-weight:600;}
  .net-plus-row td{background:#fff3cd;}
  /*.team-divider{border-top:4px solid #7f8ea3;}*/
  th{font-size:.78rem;}
  .small-note{font-size:.82rem;color:#6c757d;}
@media print{.no-print,form{display:none!important}body{background:white!important}.card{break-inside:avoid}}
</style>
</head>
<body>
<div class="container my-4 my-md-5">

  <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
      <h1 class="h3 mb-1">Golf Results</h1>
      <div class="text-muted">Event financials come from <span class="mono">SUM(winnings.amount)</span>. Fees are shown separately from <span class="mono">event_team_players.fee</span> when available.</div>
      <p class="mb-0 no-print"><a href="index.php">League home</a> · <a href="admin.php">Admin</a> · <a href="treasurer.report.php">Treasurer Report</a> · <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()">Print / save PDF</button></p>
    </div>
    <form method="get" class="form-inline" style="max-width:360px;">
      <select name="event_id" class="form-control form-control-sm w-100" onchange="this.form.submit()">
        <?php foreach ($events as $e):
          $label = date('M j, Y', strtotime($e['play_date'])) . ' — ' . $e['course'];
          $sel = ((int)$e['id'] === $event_id) ? 'selected' : '';
        ?>
          <option value="<?= (int)$e['id'] ?>" <?= $sel ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>

  <div class="card mb-4">
    <div class="card-body">
      <h2 class="h4 mb-1"><?= h($eventTitle) ?></h2>
      <?php if (!empty($event['notes'])): ?>
        <div class="small text-muted mb-2">Notes: <?= h($event['notes']) ?></div>
      <?php endif; ?>

      <?php if (!$havePlayers): ?>
        <div class="alert alert-info mt-3 mb-0">No scores recorded for this event.</div>
      <?php else: ?>
        <h5 class="mt-3 mb-2">Team Leaderboard</h5>
        <?php if ($isScramble): ?>
          <div class="table-responsive"><table class="table table-sm table-striped"><thead><tr><th>Team</th><th>Front (to par)</th><th>Back/Middle (to par)</th><th>Overall (to par)</th></tr></thead><tbody>
          <?php foreach ($teamsSorted as $t): ?><tr><td>Team <?= (int)$t['team_number'] ?></td><?php foreach (['front','back','overall'] as $segment): ?><td><?= h($t['scramble'][$segment.'_score']??'—') ?> (<?= h($t['scramble'][$segment.'_to_par']??'—') ?>)</td><?php endforeach; ?></tr><?php endforeach; ?>
          </tbody></table></div><p class="small-note">Each category is scored independently; lower is better.</p>
        <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm table-striped mb-0">
            <thead class="thead-light">
              <tr>
                <th>Place</th>
                <th>Team</th>
                <?php if ($newScoring): ?><th>Played / Blind</th><?php endif; ?>
                <th class="text-right">Points</th>
                <th class="text-right">Quota</th>
                <th class="text-right">Net</th>
                <th class="text-right">Blind Net</th>
              </tr>
            </thead>
            <tbody>
              <?php
              $place = 0; $prevNet = null; $prevPts = null;
              foreach ($teamsSorted as $i => $t):
                if ($i === 0) $place = 1;
                elseif ($t['team_net'] !== $prevNet || (!$newScoring && $t['team_points'] !== $prevPts)) $place = $i + 1;
                $prevNet = $t['team_net']; $prevPts = $t['team_points'];
              ?>
                <tr>
                  <td><?= $place ?></td>
                  <td><a href="#team<?= (int)$t['team_number'] ?>">Team <?= (int)$t['team_number'] ?></a></td>
                  <?php if ($newScoring): ?><td><?= $t['holes_played'] ?> / <?= $t['blind_holes'] ?></td><?php endif; ?>
                  <td class="text-right mono"><?= number_format($t['team_points'], 2) ?></td>
                  <td class="text-right mono"><?= number_format($t['team_quota'], 2) ?></td>
                  <td class="text-right mono font-weight-bold"><?= number_format($t['team_net'], 2) ?></td>
                  <td class="text-right mono"><?= ($newScoring ? $t['blind_holes']>0 : $t['blind_net']!=0) ? number_format($t['blind_net'], 2) : '' ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <?php foreach ($teamsSorted as $index => $t): ?>
    <div class="card mb-3" id="team<?= (int)$t['team_number'] ?>">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h3 class="h5 mb-0">Team <?= (int)$t['team_number'] ?></h3>
          <div class="small-note"><?= $isScramble ? "Scramble overall to par:" : "Team Net:" ?> <span class="mono font-weight-bold"><?= number_format($isScramble ? (float)($t['scramble']['overall_to_par']??0) : $t['team_net'], 2) ?></span></div>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead class="thead-light">
              <tr>
                <th>Golfer</th>
                <th>Tee</th>
                <?php if ($hasHolesCol): ?><th>Holes</th><?php endif; ?>
                <?php if ($newScoring && !$isScramble): ?><th class="text-right">18-hole quota</th><?php endif; ?>
                <th class="text-right"><?= $newScoring && !$isScramble ? 'Effective quota' : 'Quota' ?></th>
                <th class="text-right">Points</th>
                <th class="text-right">Net</th>
                <th class="text-right">Medal</th>
                <th>Birdies / Eagles</th>
                <th class="text-center">CTP</th>
                <th class="text-right">Fee</th>
                <th class="text-right">Event $</th>
                <th class="text-right">Running $</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($t['players'] as $p):
                $rowClass = ($p['net'] >= 0) ? 'net-plus-row' : '';
                $todayClass = ($p['today_amount'] < 0) ? 'money-neg' : (($p['today_amount'] > 0) ? 'money-pos' : '');
                $birdieClass = (trim((string)$p['birdies']) !== '' && trim((string)$p['birdies']) !== '0') ? 'birdie-cell' : '';
              ?>
                <tr class="<?= $rowClass ?> <?= ($index > 0 ? 'team-divider' : '') ?>">
                  <td><?= h($p['last_name'] . ', ' . $p['first_name']) ?></td>
                  <td><?= h($p['tee_used']) ?></td>
                  <?php if ($hasHolesCol): ?><td><?= h($p['holes']) ?></td><?php endif; ?>
                  <?php if ($newScoring && !$isScramble): ?><td class="text-right mono"><?= number_format((float)$p['quota_18'],2) ?></td><?php endif; ?>
                  <td class="text-right mono"><?= number_format($p['quota'], 2) ?></td>
                  <td class="text-right mono"><?= number_format($p['points'], 2) ?></td>
                  <td class="text-right mono font-weight-bold"><?= number_format($p['net'], 2) ?></td>
                  <td class="text-right mono"><?= (int)$p['medal'] ?></td>
                  <td class="<?= $birdieClass ?>"><?= h($p['birdies']) ?></td>
                  <td class="text-center"><?= ((int)$p['ctp_paid'] === 1) ? '&#10003;' : '&mdash;' ?></td>
                  <td class="text-right mono"><?= ($p['fee'] !== null) ? moneyFmt($p['fee']) : '—' ?></td>
                  <td class="text-right mono <?= $todayClass ?>"><?= moneyFmt($p['today_amount']) ?></td>
                  <td class="text-right mono <?= ($p['running_total'] !== null && $p['running_total'] < 0 ? 'money-neg' : (($p['running_total'] !== null && $p['running_total'] > 0) ? 'money-pos' : '')) ?>"><?= ($p['running_total'] !== null) ? moneyFmt($p['running_total']) : '—' ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$isScramble && ($newScoring ? $t['blind_holes']>0 : $t['blind_net'] != 0.0)): ?>
                <tr>
                  <?php if ($newScoring): ?>
                  <td><em>Blind (<?= $t['blind_holes'] ?> holes)</em></td><td></td><?php if ($hasHolesCol): ?><td><?= $t['blind_holes'] ?></td><?php endif; ?><td></td>
                  <td class="text-right mono"><?= number_format($t['blind_quota'],2) ?></td><td class="text-right mono"><?= number_format($t['blind_points'],2) ?></td>
                  <?php else: ?>
                  <td colspan="<?= $hasHolesCol ? '5' : '4' ?>" class="text-right"><em>Blind player</em></td>
                  <?php endif; ?>
                  <td class="text-right mono font-weight-bold"><?= number_format($t['blind_net'], 2) ?></td>
                  <td colspan="6"></td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php if ($newScoring && !$isScramble): ?>
        <div class="small-note mt-2"><?= $t['holes_played'] ?> played + <?= $t['blind_holes'] ?> blind = 72 holes. Blind quota: (<?= number_format($t['quota_sum'],2) ?> ÷ <?= $t['holes_played'] ?>) × <?= $t['blind_holes'] ?> = <?= number_format($t['blind_quota'],2) ?>. Blind points: (<?= number_format($t['points_sum'],2) ?> ÷ <?= $t['holes_played'] ?>) × <?= $t['blind_holes'] ?> = <?= number_format($t['blind_points'],2) ?>. Adjusted net: <?= number_format($t['team_points'],2) ?> − <?= number_format($t['team_quota'],2) ?> = <?= number_format($t['team_net'],2) ?>.</div>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>

  <div class="card ctp-card mb-4">
    <div class="card-body">
      <h4 class="h5 mb-3">CTP Winners</h4>
      <?php if (!$ctpWinners): ?>
        <div class="text-muted">No CTP records for this event.</div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead class="thead-light">
              <tr>
                <th>Hole</th>
                <th>Winner</th>
                <th class="text-right">Prize</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($ctpWinners as $c): ?>
                <tr>
                  <td>#<?= (int)$c['hole_number'] ?></td>
                  <td><?= ($c['golfer_id'] ? h($c['last_name'] . ', ' . $c['first_name']) : '<span class="text-muted">No winner</span>') ?></td>
                  <td class="text-right mono"><?= moneyFmt((float)$c['prize']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
