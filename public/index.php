<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

require_once __DIR__.'/golf_workflow.php';
golf_require_reports();
include 'connection/con.php';
$rounds=golf_round_predicate($con); $joinedRounds=golf_round_predicate($con,'e');

if (!isset($con) || !($con instanceof mysqli)) {
    http_response_code(500);
    die('Database connection not available.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function esc($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/* --------------------------------------------------
   TOP WINNINGS PLAYER (exclude Adjustment)
-------------------------------------------------- */
$topWinningsPlayer = '';
$topWinningsAmount = 0.00;

$sql = "
    SELECT
        g.first_name,
        g.last_name,
        SUM(w.amount) AS winnings_total
    FROM winnings w
    INNER JOIN golfers g
        ON g.id = w.golfer_id
    INNER JOIN events e
        ON e.id = w.event_id
    WHERE e.finalized=1 AND {$joinedRounds}
    GROUP BY w.golfer_id, g.first_name, g.last_name
    ORDER BY winnings_total DESC, g.last_name ASC, g.first_name ASC
    LIMIT 1
";
$res = $con->query($sql);
if ($row = $res->fetch_assoc()) {
    $topWinningsPlayer = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
    $topWinningsAmount = (float)($row['winnings_total'] ?? 0);
}

/* --------------------------------------------------
   MOST CTP WINS (exclude Adjustment)
-------------------------------------------------- */
$topCtpPlayer = '';
$topCtpCount = 0;

$sql = "
    SELECT
        g.first_name,
        g.last_name,
        COUNT(*) AS ctp_wins
    FROM ctp_winners c
    INNER JOIN golfers g
        ON g.id = c.golfer_id
    INNER JOIN events e
        ON e.id = c.event_id
    WHERE e.finalized=1 AND {$joinedRounds}
      AND c.golfer_id IS NOT NULL
    GROUP BY c.golfer_id, g.first_name, g.last_name
    ORDER BY ctp_wins DESC, g.last_name ASC, g.first_name ASC
    LIMIT 1
";
$res = $con->query($sql);
if ($row = $res->fetch_assoc()) {
    $topCtpPlayer = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
    $topCtpCount = (int)($row['ctp_wins'] ?? 0);
}

/* --------------------------------------------------
   EVENTS LIST (hide Adjustment)
-------------------------------------------------- */
$events = [];

$sql = "
    SELECT id, play_date, course
    FROM events
    WHERE finalized=1 AND {$rounds}
    ORDER BY play_date DESC, id DESC
";
$res = $con->query($sql);
while ($row = $res->fetch_assoc()) {
    $events[] = $row;
}

$event_id = isset($_GET['event_id']) ? (int)$_GET['event_id'] : 0;

if ($event_id <= 0 && !empty($events)) {
    $event_id = (int)$events[0]['id'];
}

if ($event_id > 0) {
    $stmt = $con->prepare("
        SELECT id
        FROM events
        WHERE id = ?
          AND finalized=1 AND {$rounds}
        LIMIT 1
    ");
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $valid = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$valid) {
        $event_id = !empty($events) ? (int)$events[0]['id'] : 0;
    }
}

/* --------------------------------------------------
   EVENT HEADER
-------------------------------------------------- */
$eventHeader = null;
if ($event_id > 0) {
    $stmt = $con->prepare("
        SELECT id, play_date, course, ctp_played, notes
        FROM events
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $eventHeader = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

/* --------------------------------------------------
   EVENT RESULTS + AGGREGATED WINNINGS
-------------------------------------------------- */
$results = [];

if ($event_id > 0) {
    $sql = "
        SELECT
            et.team_number,
            g.id AS golfer_id,
            g.first_name,
            g.last_name,
            p.points,
            p.net,
            p.medal,
            COALESCE(w.total_amount, 0) AS event_winnings
        FROM event_teams et
        INNER JOIN event_team_players p
            ON p.event_team_id = et.id
        INNER JOIN golfers g
            ON g.id = p.golfer_id
        LEFT JOIN (
            SELECT
                event_id,
                golfer_id,
                SUM(amount) AS total_amount
            FROM winnings
            GROUP BY event_id, golfer_id
        ) w
            ON w.event_id = et.event_id
           AND w.golfer_id = p.golfer_id
        WHERE et.event_id = ?
        ORDER BY et.team_number ASC, g.last_name ASC, g.first_name ASC
    ";
    $stmt = $con->prepare($sql);
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $res = $stmt->get_result();

    while ($row = $res->fetch_assoc()) {
        $results[] = $row;
    }
    $stmt->close();
}

/* --------------------------------------------------
   EVENT CTP WINNERS (calculated payout)
-------------------------------------------------- */
$ctpWinners = [];

if ($event_id > 0) {

    // count golfers who paid into CTP for this event
    $stmt = $con->prepare("
        SELECT COUNT(*) AS paid_count
        FROM event_team_players p
        INNER JOIN event_teams et
            ON et.id = p.event_team_id
        WHERE et.event_id = ?
          AND p.ctp_paid = 1
    ");
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $paidRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $paidCount = (int)($paidRow['paid_count'] ?? 0);

    // count CTP holes / winning rows for this event
    $stmt = $con->prepare("
        SELECT COUNT(*) AS ctp_hole_count
        FROM ctp_winners
        WHERE event_id = ?
    ");
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $holeRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $ctpHoleCount = (int)($holeRow['ctp_hole_count'] ?? 0);

    // each golfer who paid contributes $1 total to the CTP pool
    $prizePerCtp = ($paidCount > 0 && $ctpHoleCount > 0)
        ? ($paidCount / $ctpHoleCount)
        : 0.0;

    // group winnings by golfer
    $sql = "
        SELECT
            c.golfer_id,
            g.first_name,
            g.last_name,
            COUNT(*) AS ctp_count
        FROM ctp_winners c
        LEFT JOIN golfers g
            ON g.id = c.golfer_id
        WHERE c.event_id = ?
        GROUP BY c.golfer_id, g.first_name, g.last_name
        ORDER BY ctp_count DESC, g.last_name ASC, g.first_name ASC
    ";
    $stmt = $con->prepare($sql);
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $res = $stmt->get_result();

    while ($row = $res->fetch_assoc()) {
        $count = (int)($row['ctp_count'] ?? 0);
        $row['prize_each'] = $prizePerCtp;
        $row['total_prize'] = $count * $prizePerCtp;
        $ctpWinners[] = $row;
    }
    $stmt->close();
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,shrink-to-fit=no">
    <title><?= golf_html(golf_config()["league_name"]) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/css/bootstrap.min.css">
    <style>
        body { background: #f5f7fb; }
        .leader-card {
            background: #fff;
            border-radius: 6px;
            padding: 16px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,.08);
        }
        .card-shadow { box-shadow: 0 1px 4px rgba(0,0,0,.08); }
        .plus-net {
            background-color: #fff3cd;
            font-weight: 600;
        }
        .team-divider td {
            border-top: 4px solid #6c757d !important;
        }
    </style>
</head>
<body>

<div class="container py-4">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="mb-0"><?= golf_html(golf_config()["league_name"]) ?></h2>
        <div><a class="btn btn-sm btn-outline-secondary" href="results.php">Results</a> <a class="btn btn-sm btn-success" href="admin.php">Admin</a></div>
    </div>

    <div class="leader-card">
        <div class="row">
            <div class="col-md-6 mb-3 mb-md-0">
                <h5 class="mb-2">🏆 Highest Winnings</h5>
                <?php if ($topWinningsPlayer !== ''): ?>
                    <div><strong><?= esc($topWinningsPlayer) ?></strong></div>
                    <div class="text-muted">$<?= number_format($topWinningsAmount, 2) ?></div>
                <?php else: ?>
                    <div class="text-muted">No winnings yet.</div>
                <?php endif; ?>
            </div>
            <div class="col-md-6">
                <h5 class="mb-2">🎯 Most CTP Wins</h5>
                <?php if ($topCtpPlayer !== ''): ?>
                    <div><strong><?= esc($topCtpPlayer) ?></strong></div>
                    <div class="text-muted"><?= $topCtpCount ?> win<?= $topCtpCount === 1 ? '' : 's' ?></div>
                <?php else: ?>
                    <div class="text-muted">No CTP winners yet.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row">

        <div class="col-md-4 mb-4">
            <div class="card card-shadow">
                <div class="card-header">
                    <strong>Events</strong>
                </div>
                <div class="list-group list-group-flush">
                    <?php if (empty($events)): ?>
                        <div class="list-group-item text-muted">No events found.</div>
                    <?php else: ?>
                        <?php foreach ($events as $e): ?>
                            <a class="list-group-item list-group-item-action <?= ($event_id === (int)$e['id']) ? 'active' : '' ?>"
                               href="?event_id=<?= (int)$e['id'] ?>">
                                <?= esc($e['play_date']) ?> — <?= esc($e['course']) ?>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-md-8">

            <div class="card card-shadow mb-4">
                <div class="card-header">
                    <strong>Event Results</strong>
                    <?php if ($eventHeader): ?>
                        <span class="text-muted ml-2">
                            <?= esc($eventHeader['play_date']) ?> — <?= esc($eventHeader['course']) ?>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="card-body p-0">
                    <?php if (!$event_id): ?>
                        <div class="p-3 text-muted">Select an event to view results.</div>
                    <?php elseif (empty($results)): ?>
                        <div class="p-3 text-muted">No player results found for this event.</div>
                    <?php else: ?>
                        <table class="table table-sm table-striped mb-0">
                            <thead class="thead-light">
                                <tr>
                                    <th>Team</th>
                                    <th>Golfer</th>
                                    <th>Points</th>
                                    <th>Net</th>
                                    <th>Medal</th>
                                    <th class="text-right">Event Winnings</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $lastTeam = null; ?>
                                <?php foreach ($results as $r): ?>
                                    <?php
                                    $teamNumber = (string)$r['team_number'];
                                    $netValue = (float)($r['net'] ?? 0);
                                    $rowClasses = [];

                                    if ($lastTeam !== null && $lastTeam !== $teamNumber) {
                                        $rowClasses[] = 'team-divider';
                                    }
                                    if ($netValue > 0) {
                                        $rowClasses[] = 'plus-net';
                                    }

                                    $lastTeam = $teamNumber;
                                    ?>
                                    <tr class="<?= esc(implode(' ', $rowClasses)) ?>">
                                        <td><?= esc($r['team_number']) ?></td>
                                        <td><?= esc($r['last_name']) ?>, <?= esc($r['first_name']) ?></td>
                                        <td><?= esc($r['points']) ?></td>
                                        <td><?= esc($r['net']) ?></td>
                                        <td><?= esc($r['medal']) ?></td>
                                        <td class="text-right">$<?= number_format((float)($r['event_winnings'] ?? 0), 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

<div class="card card-shadow">
    <div class="card-header">
        <strong>CTP Winners</strong>
    </div>
    <div class="card-body p-0">
        <?php if (!$event_id): ?>
            <div class="p-3 text-muted">Select an event to view CTP winners.</div>
        <?php elseif (empty($ctpWinners)): ?>
            <div class="p-3 text-muted">No CTP winners found for this event.</div>
        <?php else: ?>
            <table class="table table-sm table-striped mb-0">
                <thead class="thead-light">
                    <tr>
                        <th>Golfer</th>
                        <th class="text-center">CTP Wins</th>
                        <th class="text-right">Prize Each</th>
                        <th class="text-right">Total Prize</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ctpWinners as $c): ?>
                        <tr>
                            <td>
                                <?php if (!empty($c['last_name']) || !empty($c['first_name'])): ?>
                                    <?= esc($c['last_name']) ?>, <?= esc($c['first_name']) ?>
                                <?php else: ?>
                                    <span class="text-muted">Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center"><?= (int)($c['ctp_count'] ?? 0) ?></td>
                            <td class="text-right">$<?= number_format((float)($c['prize_each'] ?? 0), 2) ?></td>
                            <td class="text-right">$<?= number_format((float)($c['total_prize'] ?? 0), 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

        </div>

    </div>
</div>

</body>
</html>