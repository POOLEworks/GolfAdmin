<?php
error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__.'/golf_workflow.php';
golf_require_admin();

require_once __DIR__ . '/connection/con.php';

if (!isset($con) || !($con instanceof mysqli)) {
    die('Database connection not available.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$con->set_charset('utf8mb4');

function h($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
function get_param_bool(string $key, bool $default = false): bool {
    if (!isset($_GET[$key])) return $default;
    $v = strtolower(trim((string)$_GET[$key]));
    return in_array($v, ['1','true','yes','y','on'], true);
}
function fmt_money(?float $amount): string {
    if ($amount === null) return '-----';
    if (abs($amount) < 0.00001) return '0.00';
    return number_format($amount, 2, '.', '');
}
function money_class(?float $amount): string {
    if ($amount === null) return 'empty';
    if ($amount > 0.00001) return 'pos';
    if ($amount < -0.00001) return 'neg';
    return '';
}
function fmt_header_date(string $ymd): string {
    $ts = strtotime($ymd);
    return $ts ? date('n/j', $ts) : $ymd;
}
function fmt_day_short(string $ymd): string {
    $ts = strtotime($ymd);
    if (!$ts) return '';
    $d = date('D', $ts);
    return $d === 'Tue' ? 'Tues' : ($d === 'Fri' ? 'Fri' : $d);
}
function table_exists(mysqli $con, string $table): bool {
    $tableEsc = $con->real_escape_string($table);
    $res = $con->query("SHOW TABLES LIKE '{$tableEsc}'");
    return $res && $res->num_rows > 0;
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

if (!table_exists($con, 'events') || !table_exists($con, 'golfers') || !table_exists($con, 'winnings')) {
    die('Required tables (events, golfers, winnings) not found.');
}

$hasEventTotals = table_exists($con, 'golfer_event_totals');
$etpCols = table_cols($con, 'event_team_players');
$hasFeeCol = in_array('fee', $etpCols, true);
$hasHolesCol = in_array('holes', $etpCols, true);

$minMaxSql = "SELECT MIN(play_date) AS min_play_date, MAX(play_date) AS max_play_date FROM events WHERE finalized=1";
$minMax = $con->query($minMaxSql)->fetch_assoc();
$defaultStart = $minMax['min_play_date'] ?: date('Y-01-01');
$defaultEnd = max($minMax['max_play_date'] ?: date('Y-m-d'),date('Y-m-d'));

$startDate = trim((string)($_GET['start_date'] ?? $defaultStart));
$endDate = trim((string)($_GET['end_date'] ?? $defaultEnd));
$showInactive = get_param_bool('show_inactive', false);
$hideZero = get_param_bool('hide_zero', false);
$includeAdjustments = get_param_bool('include_adjustments', false);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) $startDate = $defaultStart;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) $endDate = $defaultEnd;
if ($startDate > $endDate) [$startDate, $endDate] = [$endDate, $startDate];

$courseWhereEvents = $includeAdjustments ? 'finalized=1' : 'finalized=1 AND '.golf_round_predicate($con);
$courseWhereJoined = $includeAdjustments ? 'e.finalized=1' : 'e.finalized=1 AND '.golf_round_predicate($con,'e');

$events = [];
$eventIds = [];
$eventSql = "SELECT id, play_date, course, ctp_played, notes FROM events WHERE {$courseWhereEvents} AND play_date BETWEEN ? AND ? ORDER BY play_date ASC, id ASC";
$stmt = $con->prepare($eventSql);
$stmt->bind_param('ss', $startDate, $endDate);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $row['id'] = (int)$row['id'];
    $row['ctp_played'] = (int)$row['ctp_played'];
    $events[] = $row;
    $eventIds[] = (int)$row['id'];
}
$stmt->close();

$golfers = [];
$golferSql = "
    SELECT g.id, g.first_name, g.last_name, g.active
    FROM golfers g
    WHERE (
        g.active = 1
        OR ? = 1
        OR EXISTS (
            SELECT 1
            FROM winnings w
            JOIN events e ON e.id = w.event_id
            WHERE w.golfer_id = g.id
              AND {$courseWhereJoined}
              AND e.play_date BETWEEN ? AND ?
        )
    )
    ORDER BY g.last_name ASC, g.first_name ASC, g.id ASC
";
$stmt = $con->prepare($golferSql);
$showInactiveInt = (int)$showInactive;
$stmt->bind_param('iss', $showInactiveInt, $startDate, $endDate);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $gid = (int)$row['id'];
    $golfers[$gid] = [
        'id' => $gid,
        'first_name' => $row['first_name'],
        'last_name' => $row['last_name'],
        'display_name' => $row['last_name'] . ', ' . $row['first_name'],
        'active' => (int)$row['active'],
        'period_total' => 0.0,
        'running_total' => null,
        'rounds' => 0,
        'event_net' => [],
        'event_fee' => [],
        'event_gross' => [],
    ];
}
$stmt->close();

$grossByEventGolfer = [];
if ($eventIds) {
    $in = implode(',', array_map('intval', $eventIds));
    $sql = "SELECT w.event_id, w.golfer_id, SUM(w.amount) AS amt FROM winnings w WHERE w.event_id IN ({$in}) GROUP BY w.event_id, w.golfer_id";
    $res = $con->query($sql);
    while ($row = $res->fetch_assoc()) {
        $eid = (int)$row['event_id'];
        $gid = (int)$row['golfer_id'];
        $grossByEventGolfer[$gid][$eid] = round((float)$row['amt'], 2);
    }
}

$feeByEventGolfer = [];
if ($eventIds && $hasFeeCol) {
    $in = implode(',', array_map('intval', $eventIds));
    $sql = "
        SELECT et.event_id, p.golfer_id, SUM(p.fee) AS fee_amt
        FROM event_teams et
        JOIN event_team_players p ON p.event_team_id = et.id
        WHERE et.event_id IN ({$in})
        GROUP BY et.event_id, p.golfer_id
    ";
    $res = $con->query($sql);
    while ($row = $res->fetch_assoc()) {
        $eid = (int)$row['event_id'];
        $gid = (int)$row['golfer_id'];
        $feeByEventGolfer[$gid][$eid] = round((float)$row['fee_amt'], 2);
    }
}

$runningTotalsByGolfer = [];
if ($hasEventTotals) {
    $sql = "
        SELECT gt.golfer_id, gt.total_winnings
        FROM golfer_event_totals gt
        JOIN events e ON e.id = gt.event_id
        JOIN (
            SELECT gt2.golfer_id, MAX(CONCAT(e2.play_date, '|', LPAD(e2.id, 10, '0'))) AS sort_key
            FROM golfer_event_totals gt2
            JOIN events e2 ON e2.id = gt2.event_id
            WHERE e2.finalized=1 AND e2.play_date <= ?
            GROUP BY gt2.golfer_id
        ) x ON x.golfer_id = gt.golfer_id AND CONCAT(e.play_date, '|', LPAD(e.id, 10, '0')) = x.sort_key
    ";
    $stmt = $con->prepare($sql);
    $stmt->bind_param('s', $endDate);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $runningTotalsByGolfer[(int)$row['golfer_id']] = round((float)$row['total_winnings'], 2);
    }
    $stmt->close();
}

$columnTotals = [
    'period_total' => 0.0,
    'rounds' => 0,
    'events' => [],
    'fees' => [],
    'gross' => [],
];
foreach ($eventIds as $eid) {
    $columnTotals['events'][$eid] = 0.0;
    $columnTotals['fees'][$eid] = 0.0;
    $columnTotals['gross'][$eid] = 0.0;
}

$filteredGolfers = [];
foreach ($golfers as $gid => $g) {
    $periodTotal = 0.0;
    $rounds = 0;
    $hasAny = false;

    foreach ($eventIds as $eid) {
        $net = $grossByEventGolfer[$gid][$eid] ?? null;
        $fee = $feeByEventGolfer[$gid][$eid] ?? null;
        $g['event_net'][$eid] = $net;
        $g['event_fee'][$eid] = $fee;
        $g['event_gross'][$eid] = $net;
        if ($net !== null) {
            $net = round((float)$net, 2);
            $periodTotal += $net;
            $rounds++;
            $columnTotals['events'][$eid] += $net;
            $columnTotals['gross'][$eid] += $net;
            if ($fee !== null) {
                $columnTotals['fees'][$eid] += (float)$fee;
            }
            if (abs($net) > 0.00001 || ($fee !== null && abs((float)$fee) > 0.00001)) {
                $hasAny = true;
            }
        }
    }

    $g['period_total'] = round($periodTotal, 2);
    $g['running_total'] = $runningTotalsByGolfer[$gid] ?? null;
    $g['rounds'] = $rounds;

    if ($hideZero && !$hasAny && abs($g['period_total']) < 0.00001 && $rounds === 0) {
        continue;
    }

    $columnTotals['period_total'] += $g['period_total'];
    $columnTotals['rounds'] += $g['rounds'];
    $filteredGolfers[$gid] = $g;
}
$golfers = $filteredGolfers;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Golf Treasurer Report</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/css/bootstrap.min.css">
<style>
    body { background:#f5f7fa; }
    .page-wrap { max-width: 94%; padding:18px; margin:auto; }
    .report-card { border:1px solid #d8dee8; border-radius:10px; background:#fff; box-shadow:0 1px 6px rgba(0,0,0,.05); }
    .report-head { padding:16px 18px 10px; border-bottom:1px solid #e7edf3; }
    .report-title { font-size:1.45rem; font-weight:700; margin:0; }
    .report-sub { color:#6c757d; margin-top:4px; }
    .controls { padding:16px 18px; border-bottom:1px solid #e7edf3; background:#fbfcfe; }
    .summary-strip { display:flex; flex-wrap:wrap; gap:12px; padding:14px 18px; border-bottom:1px solid #e7edf3; background:#fff; }
    .summary-pill { border:1px solid #d8dee8; border-radius:999px; padding:7px 12px; font-size:13px; background:#fafcff; }
    .table-wrap { overflow:auto; }
    .treasurer-table { margin:0; border-collapse:separate; border-spacing:0; min-width:1200px; }
    .treasurer-table th, .treasurer-table td {
        border-right:1px solid #d6dde7;
        border-bottom:1px solid #d6dde7;
        padding:7px 10px;
        font-size:14px;
        white-space:nowrap;
        background:#fff;
        vertical-align:top;
    }
    .treasurer-table thead th { background:#e9f0f7; text-align:center; font-weight:700; }
    .treasurer-table thead tr:first-child th:first-child,
    .treasurer-table tbody tr:first-child td:first-child { border-left:1px solid #d6dde7; }
    .treasurer-table thead tr:first-child th { border-top:1px solid #d6dde7; }
    .treasurer-table .sticky-1 { position:sticky; left:0; z-index:3; background:#fff; min-width:210px; max-width:210px; }
    .treasurer-table .sticky-2 { position:sticky; left:210px; z-index:3; background:#fff; min-width:85px; }
    .treasurer-table .sticky-3 { position:sticky; left:295px; z-index:3; background:#fff; min-width:110px; }
    .treasurer-table .sticky-4 { position:sticky; left:405px; z-index:3; background:#fff; min-width:120px; }
    .treasurer-table thead .sticky-1,
    .treasurer-table thead .sticky-2,
    .treasurer-table thead .sticky-3,
    .treasurer-table thead .sticky-4 { z-index:4; background:#edf4fb; }
    .treasurer-table .money,
    .treasurer-table .rounds,
    .treasurer-table .balance-row td { text-align:right; }
    .treasurer-table .money.empty { color:#9aa5b1; text-align:center; font-family:monospace; }
    .treasurer-table .money.pos { color:#1f7a2e; font-weight:600; }
    .treasurer-table .money.neg { color:#b42318; font-weight:600; }
    .treasurer-table tbody tr.inactive td { background:#f3f5f7; color:#7a8793; }
    .treasurer-table tbody tr:hover td { background:#fbfdff; }
    .treasurer-table .balance-row td { background:#f8fafc; font-weight:700; }
    .event-note { display:block; font-size:11px; color:#6b7280; font-weight:400; margin-top:2px; line-height:1.25; }
    .toolbar-note { font-size:13px; color:#6c757d; }
    @media print {
        body { background:#fff; }
        .controls { display:none; }
        .report-card { box-shadow:none; border:none; }
        .page-wrap { padding:0; max-width:100%; }
        .table-wrap { overflow:visible; }
    }
</style>
</head>
<body>
<div class="page-wrap">
    <div class="report-card">
        <div class="report-head">
            <h1 class="report-title">Golf Treasurer Report</h1>
            <div class="report-sub">Event cells show <span class="mono">net event amount from winnings</span>. The note under each populated cell shows the stored fee when available.</div>
        </div>

        <form class="controls" method="get">
            <div class="form-row align-items-end">
                <div class="form-group col-sm-6 col-md-2">
                    <label for="start_date"><strong>Start date</strong></label>
                    <input type="date" class="form-control" id="start_date" name="start_date" value="<?= h($startDate) ?>">
                </div>
                <div class="form-group col-sm-6 col-md-2">
                    <label for="end_date"><strong>End date</strong></label>
                    <input type="date" class="form-control" id="end_date" name="end_date" value="<?= h($endDate) ?>">
                </div>
                <div class="form-group col-sm-6 col-md-2">
                    <div class="custom-control custom-checkbox mt-4">
                        <input class="custom-control-input" type="checkbox" id="show_inactive" name="show_inactive" value="1" <?= $showInactive ? 'checked' : '' ?>>
                        <label class="custom-control-label" for="show_inactive">Show inactive golfers</label>
                    </div>
                </div>
                <div class="form-group col-sm-6 col-md-2">
                    <div class="custom-control custom-checkbox mt-4">
                        <input class="custom-control-input" type="checkbox" id="hide_zero" name="hide_zero" value="1" <?= $hideZero ? 'checked' : '' ?>>
                        <label class="custom-control-label" for="hide_zero">Hide all-zero golfers</label>
                    </div>
                </div>
                <div class="form-group col-sm-6 col-md-2">
                    <div class="custom-control custom-checkbox mt-4">
                        <input class="custom-control-input" type="checkbox" id="include_adjustments" name="include_adjustments" value="1" <?= $includeAdjustments ? 'checked' : '' ?>>
                        <label class="custom-control-label" for="include_adjustments">Include accounting events / season resets</label>
                    </div>
                </div>
                <div class="form-group col-sm-6 col-md-2">
                    <button class="btn btn-primary btn-block">Update</button>
                </div>
            </div>
            <div class="toolbar-note">Date range: <?= h($startDate) ?> through <?= h($endDate) ?><?= $hasFeeCol ? ' • fee column detected' : ' • fee column not detected' ?><?= $hasEventTotals ? ' • running totals available' : '' ?></div>
        </form>

        <div class="summary-strip">
            <div class="summary-pill">Golfers shown: <strong><?= count($golfers) ?></strong></div>
            <div class="summary-pill">Events in range: <strong><?= count($events) ?></strong></div>
            <div class="summary-pill">Rounds in range: <strong><?= (int)$columnTotals['rounds'] ?></strong></div>
            <div class="summary-pill">Period total: <strong><?= fmt_money($columnTotals['period_total']) ?></strong></div>
        </div>

        <div class="table-wrap">
            <table class="table treasurer-table">
                <thead>
                    <tr>
                        <th class="sticky-1">Golfer</th>
                        <th class="sticky-2">Rounds</th>
                        <th class="sticky-3">Period Total</th>
                        <th class="sticky-4">Running Total</th>
                        <?php foreach ($events as $event): ?>
                            <th>
                                <?= h(fmt_header_date($event['play_date'])) ?>
                                <span class="event-note"><?= h(fmt_day_short($event['play_date'])) ?> • <?= h($event['course']) ?></span>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$golfers): ?>
                        <tr>
                            <td class="sticky-1" colspan="<?= 4 + max(1, count($events)) ?>">No golfers found for this range.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($golfers as $g): ?>
                            <tr class="<?= $g['active'] ? '' : 'inactive' ?>">
                                <td class="sticky-1"><?= h($g['display_name']) ?></td>
                                <td class="sticky-2 rounds mono"><?= (int)$g['rounds'] ?></td>
                                <td class="sticky-3 money mono <?= money_class($g['period_total']) ?>"><?= fmt_money($g['period_total']) ?></td>
                                <td class="sticky-4 money mono <?= money_class($g['running_total']) ?>"><?= fmt_money($g['running_total']) ?></td>
                                <?php foreach ($events as $event):
                                    $eid = (int)$event['id'];
                                    $amt = $g['event_net'][$eid] ?? null;
                                    $fee = $g['event_fee'][$eid] ?? null;
                                ?>
                                    <td class="money mono <?= money_class($amt) ?>">
                                        <?= fmt_money($amt) ?>
                                        <?php if ($amt !== null): ?>
                                            <span class="event-note">
                                                <?php if ($fee !== null): ?>Fee <?= fmt_money($fee) ?><?php else: ?>Fee —<?php endif; ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="balance-row">
                            <td class="sticky-1">Totals</td>
                            <td class="sticky-2 rounds mono"><?= (int)$columnTotals['rounds'] ?></td>
                            <td class="sticky-3 money mono <?= money_class($columnTotals['period_total']) ?>"><?= fmt_money($columnTotals['period_total']) ?></td>
                            <td class="sticky-4 money mono">—</td>
                            <?php foreach ($events as $event):
                                $eid = (int)$event['id'];
                            ?>
                                <td class="money mono <?= money_class($columnTotals['events'][$eid]) ?>">
                                    <?= fmt_money($columnTotals['events'][$eid]) ?>
                                    <span class="event-note">
                                        <?php if ($hasFeeCol): ?>Fee <?= fmt_money($columnTotals['fees'][$eid]) ?><?php else: ?>Fee —<?php endif; ?>
                                    </span>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
