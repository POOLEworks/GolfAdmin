<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/golf_workflow.php';
golf_session();
golf_require_admin(isset($_GET['action']) || isset($_POST['action']));
include 'connection/con.php';

if (!isset($con) || !($con instanceof mysqli)) {
    http_response_code(500);
    echo 'DB connection not available.';
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function json_out(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit;
}

/* ------------------------------------------------------------------
   Schema helpers
------------------------------------------------------------------- */
function table_cols(mysqli $con, string $table): array
{
    static $cache = [];
    $key = strtolower($table);
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $dbRow = $con->query("SELECT DATABASE() AS db")->fetch_assoc();
    $db = (string)($dbRow['db'] ?? '');

    $stmt = $con->prepare("
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
    ");
    $stmt->bind_param('ss', $db, $table);
    $stmt->execute();
    $res = $stmt->get_result();

    $cols = [];
    while ($r = $res->fetch_assoc()) {
        $cols[] = (string)$r['COLUMN_NAME'];
    }
    $stmt->close();

    $cache[$key] = $cols;
    return $cols;
}

function table_col_info(mysqli $con, string $table): array
{
    static $cache = [];
    $key = strtolower($table);
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $dbRow = $con->query("SELECT DATABASE() AS db")->fetch_assoc();
    $db = (string)($dbRow['db'] ?? '');

    $stmt = $con->prepare("
        SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
    ");
    $stmt->bind_param('ss', $db, $table);
    $stmt->execute();
    $res = $stmt->get_result();

    $info = [];
    while ($r = $res->fetch_assoc()) {
        $name = (string)$r['COLUMN_NAME'];
        $info[$name] = [
            'data_type' => strtolower((string)($r['DATA_TYPE'] ?? '')),
            'column_type' => strtolower((string)($r['COLUMN_TYPE'] ?? '')),
        ];
    }
    $stmt->close();

    $cache[$key] = $info;
    return $info;
}

function table_exists(mysqli $con, string $table): bool
{
    $dbRow = $con->query("SELECT DATABASE() AS db")->fetch_assoc();
    $db = (string)($dbRow['db'] ?? '');

    $stmt = $con->prepare("
        SELECT COUNT(*) AS cnt
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
    ");
    $stmt->bind_param('ss', $db, $table);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return ((int)($row['cnt'] ?? 0) > 0);
}

function has_col(mysqli $con, string $table, string $col): bool
{
    return in_array($col, table_cols($con, $table), true);
}

function pick_first_col(mysqli $con, string $table, array $candidates): ?string
{
    $cols = table_cols($con, $table);
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $cols, true)) {
            return $candidate;
        }
    }
    return null;
}

function is_numericish_col(mysqli $con, string $table, string $col): bool
{
    $info = table_col_info($con, $table);
    $dt = $info[$col]['data_type'] ?? '';
    return in_array($dt, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'bit', 'decimal', 'float', 'double'], true);
}

function normalize_active_value($value): int
{
    if (is_numeric($value)) {
        return ((int)$value) ? 1 : 0;
    }

    $s = strtoupper(trim((string)$value));
    return ($s === 'ACTIVE' || $s === 'Y' || $s === 'YES' || $s === '1') ? 1 : 0;
}


function csv_int_list(array $ids): string
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $ids = array_filter($ids, static function (int $id): bool {
        return $id > 0;
    });

    return $ids ? implode(',', $ids) : '0';
}

function event_team_player_fk_col(mysqli $con): ?string
{
    if (!table_exists($con, 'event_team_players')) {
        return null;
    }

    $cols = table_cols($con, 'event_team_players');
    if (in_array('event_team_id', $cols, true)) {
        return 'event_team_id';
    }
    if (in_array('team_id', $cols, true)) {
        return 'team_id';
    }

    return null;
}

function fetch_event_ids_for_delete(mysqli $con, string $playDate, ?string $course = null): array
{
    if ($course !== null && $course !== '') {
        $stmt = $con->prepare('
            SELECT id
            FROM events
            WHERE play_date = ? AND course = ?
            ORDER BY id ASC
        ');
        $stmt->bind_param('ss', $playDate, $course);
    } else {
        $stmt = $con->prepare('
            SELECT id
            FROM events
            WHERE play_date = ?
            ORDER BY id ASC
        ');
        $stmt->bind_param('s', $playDate);
    }

    $stmt->execute();
    $res = $stmt->get_result();

    $ids = [];
    while ($row = $res->fetch_assoc()) {
        $ids[] = (int)$row['id'];
    }
    $stmt->close();

    return $ids;
}

/**
 * Convert DECIMAL(…,2) values to integer cents, without floating point math.
 */
function golf_delete_cents($value): int
{
    $s = (string)$value;
    if (!preg_match('/^-?\d+(?:\.\d{1,2})?$/D', $s)) {
        throw new RuntimeException('Invalid money amount. No event was deleted.');
    }
    $parts = explode('.', ltrim($s, '-'), 2);
    $cents = (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
    return $s[0] === '-' ? -$cents : $cents;
}

function golf_delete_decimal(int $cents): string
{
    $abs = abs($cents);
    return ($cents < 0 ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * Only ordinary rounds are eligible for deletion here. Accounting transactions
 * require a separate, reviewed correction; they are not golf rounds.
 */
function golf_delete_is_round(array $event): bool
{
    return golf_course_name((string)$event['course']) !== '';
}

/**
 * Plan changes to surviving cumulative balances without modifying history.
 * A snapshot is adjusted only if it is a verified continuation of the old
 * running total. An explicit season reset or manual total is a fixed anchor.
 * Any unexplained discontinuity or intervening reconciliation aborts deletion.
 */
function golf_delete_plan(array $events, array $selected, array $snapshots, array $ledger, int $gid): array
{
    $prior = 0;
    $offset = 0;
    $removedNet = 0;
    $updates = [];

    foreach ($events as $e) {
        $id = (int)$e['id'];
        $hasSnapshot = isset($snapshots[$id]);
        $net = $ledger[$id] ?? 0;
        $remove = isset($selected[$id]);
        $row = $hasSnapshot ? $snapshots[$id] : null;
        $notes = $hasSnapshot ? trim((string)($row['notes'] ?? '')) : '';
        $old = $hasSnapshot ? golf_delete_cents($row['total_winnings']) : null;
        $reset = strcasecmp($notes, 'End of season reset') === 0
            || strcasecmp(trim((string)$e['course']), 'End of Season') === 0;
        $manual = strcasecmp($notes, 'Manual event total entered on save') === 0;

        if ($remove) {
            // A zero-net draft with no balance is harmless. Do not silently
            // remove an accounting anchor or a snapshot that cannot be verified.
            if ($reset || $manual || ($net !== 0 && !$hasSnapshot)
                || ($hasSnapshot && $old !== $prior + $net)) {
                throw new RuntimeException("Cannot safely delete event #{$id}: golfer #{$gid} has a missing, adjusted or reset balance. No changes saved.");
            }
            $offset += $net;
            $removedNet += $net;
        } elseif ($offset !== 0 && ($hasSnapshot || $net !== 0)) {
            if ($reset && $hasSnapshot && $old === 0) {
                // Later seasons start at zero regardless of deleted earlier rounds.
                $offset = 0;
            } elseif ($manual && $hasSnapshot && golf_delete_is_round($e)) {
                // Explicitly entered total is independent of prior running totals.
                $offset = 0;
            } elseif (!golf_delete_is_round($e)) {
                throw new RuntimeException("Deletion crosses accounting event #{$id} for golfer #{$gid}. Reconcile that event separately. No changes saved.");
            } elseif (!$hasSnapshot || $old !== $prior + $net) {
                throw new RuntimeException("Cannot verify the later balance at event #{$id} for golfer #{$gid}. No changes saved.");
            } else {
                $updates[$id] = $old - $offset;
            }
        }

        // Always track the ORIGINAL sequence when verifying historical math,
        // including snapshots that will be deleted. Never rebuild it from zero.
        if ($hasSnapshot) {
            $prior = $old;
        }
    }
    return ['updates' => $updates, 'removed_net' => $removedNet];
}

function delete_events_safely(mysqli $con, array $eventIds, ?string $expectedDate = null, ?string $expectedCourse = null): array
{
    $eventIds = array_values(array_unique(array_filter(array_map('intval', $eventIds), static function (int $id): bool {
        return $id > 0;
    })));
    if (!$eventIds) {
        return ['deleted' => false, 'event_count' => 0, 'golfer_count' => 0, 'adjusted_balance_count' => 0];
    }

    // Fail closed on an old/incomplete schema, rather than deleting balances.
    foreach ([
        'events' => ['id', 'play_date', 'course'],
        'winnings' => ['id', 'event_id', 'golfer_id', 'amount'],
        'golfer_event_totals' => ['event_id', 'golfer_id', 'total_winnings', 'notes'],
        'golfer_audited_totals' => ['golfer_id', 'audited_total'],
    ] as $table => $required) {
        if (!table_exists($con, $table) || array_diff($required, table_cols($con, $table))) {
            throw new RuntimeException("Required accounting table/columns missing: {$table}. No event was deleted.");
        }
    }

    $eventIn = csv_int_list($eventIds);
    $selected = array_fill_keys($eventIds, true);
    $fkCol = event_team_player_fk_col($con);

    // Serialize against the event save workflow (which locks event rows).
    // Full primary-key range locking also prevents a new event appearing during
    // the calculation. Keep the transaction short; errors roll everything back.
    golf_lock($con);
    try {
        $con->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $con->begin_transaction();
        $events = $con->query('SELECT id, play_date, course FROM events FORCE INDEX (PRIMARY) ORDER BY id FOR UPDATE')->fetch_all(MYSQLI_ASSOC);
        $closed=null;
        foreach ($events as $reset) if ($reset['course']==='End of Season' && ($closed===null || $reset['play_date']>$closed)) $closed=$reset['play_date'];
        $found = [];
        foreach ($events as $e) {
            $id = (int)$e['id'];
            $matchesDate = $expectedDate !== null && $e['play_date'] === $expectedDate
                && ($expectedCourse === null || strcasecmp($e['course'], $expectedCourse) === 0);
            if ($matchesDate && !isset($selected[$id])) {
                throw new RuntimeException('Event list changed. Reload before deleting.');
            }
            if (!isset($selected[$id])) continue;
            if ($closed!==null && $e['play_date']<=$closed) throw new RuntimeException('This event is in a closed season and is protected from deletion.');
            if ($expectedDate !== null && !$matchesDate) {
                throw new RuntimeException('Event date/course changed. Reload before deleting.');
            }
            if (!golf_delete_is_round($e)) {
                throw new RuntimeException("Event #{$id} is an accounting or imported event ({$e['course']}). It is protected from normal deletion.");
            }
            $found[$id] = true;
        }
        if (count($found) !== count($selected)) {
            throw new RuntimeException('Event list changed. Reload before deleting.');
        }

        usort($events, static function (array $a, array $b): int {
            return strcmp($a['play_date'], $b['play_date']) ?: ((int)$a['id'] <=> (int)$b['id']);
        });

        $affected = $con->query("SELECT golfer_id FROM winnings WHERE event_id IN ({$eventIn}) UNION SELECT golfer_id FROM golfer_event_totals WHERE event_id IN ({$eventIn})")->fetch_all(MYSQLI_ASSOC);
        $golferIds = array_map(static function (array $r): int { return (int)$r['golfer_id']; }, $affected);
        sort($golferIds, SORT_NUMERIC);
        $adjusted = 0;

        if ($golferIds) {
            $golferIn = csv_int_list($golferIds);
            $snapshots = [];
            $ledger = [];
            $audits = [];
            $res = $con->query("SELECT event_id, golfer_id, total_winnings, notes FROM golfer_event_totals WHERE golfer_id IN ({$golferIn}) FOR UPDATE");
            while ($r = $res->fetch_assoc()) {
                $snapshots[(int)$r['golfer_id']][(int)$r['event_id']] = $r;
            }
            $res = $con->query("SELECT event_id, golfer_id, amount FROM winnings WHERE golfer_id IN ({$golferIn}) FOR UPDATE");
            while ($r = $res->fetch_assoc()) {
                $gid = (int)$r['golfer_id'];
                $eid = (int)$r['event_id'];
                $ledger[$gid][$eid] = ($ledger[$gid][$eid] ?? 0) + golf_delete_cents($r['amount']);
            }
            $res = $con->query("SELECT golfer_id, audited_total FROM golfer_audited_totals WHERE golfer_id IN ({$golferIn}) FOR UPDATE");
            while ($r = $res->fetch_assoc()) {
                $audits[(int)$r['golfer_id']] = golf_delete_cents($r['audited_total']);
            }

            // Validate every golfer before issuing any accounting updates.
            $plans = [];
            foreach ($golferIds as $gid) {
                $plan = golf_delete_plan($events, $selected, $snapshots[$gid] ?? [], $ledger[$gid] ?? [], $gid);
                if ($plan['removed_net'] !== 0 && !array_key_exists($gid, $audits)) {
                    throw new RuntimeException("Missing audited balance for golfer #{$gid}. No changes saved.");
                }
                $plans[$gid] = $plan;
            }

            $stmtBalance = $con->prepare('UPDATE golfer_event_totals SET total_winnings=? WHERE event_id=? AND golfer_id=?');
            $stmtAudit = $con->prepare('UPDATE golfer_audited_totals SET audited_total=? WHERE golfer_id=?');
            foreach ($plans as $gid => $plan) {
                foreach ($plan['updates'] as $eid => $cents) {
                    $amount = golf_delete_decimal($cents);
                    $stmtBalance->bind_param('sii', $amount, $eid, $gid);
                    $stmtBalance->execute();
                    $adjusted += $stmtBalance->affected_rows;
                }
                if ($plan['removed_net'] !== 0) {
                    // Reverse only this event's lifetime ledger contribution.
                    // Preserve existing audit adjustments and source notes.
                    $amount = golf_delete_decimal($audits[$gid] - $plan['removed_net']);
                    $stmtAudit->bind_param('si', $amount, $gid);
                    $stmtAudit->execute();
                }
            }
            $stmtBalance->close();
            $stmtAudit->close();
        }

        // Remove only the selected event(s) and their own child records.
        $con->query("DELETE FROM golfer_event_totals WHERE event_id IN ({$eventIn})");
        if (table_exists($con, 'ctp_winners') && has_col($con, 'ctp_winners', 'event_id')) {
            $con->query("DELETE FROM ctp_winners WHERE event_id IN ({$eventIn})");
        }
        $con->query("DELETE FROM winnings WHERE event_id IN ({$eventIn})");
        if ($fkCol !== null && table_exists($con, 'event_teams') && has_col($con, 'event_teams', 'event_id')) {
            $con->query("DELETE p FROM event_team_players p JOIN event_teams et ON et.id=p.{$fkCol} WHERE et.event_id IN ({$eventIn})");
        }
        if (table_exists($con, 'event_teams') && has_col($con, 'event_teams', 'event_id')) {
            $con->query("DELETE FROM event_teams WHERE event_id IN ({$eventIn})");
        }
        $con->query("DELETE FROM events WHERE id IN ({$eventIn})");
        if ($con->affected_rows !== count($eventIds)) {
            throw new RuntimeException('Event list changed. No changes saved.');
        }
        $con->commit();

        return [
            'deleted' => true,
            'event_count' => count($eventIds),
            'golfer_count' => count($golferIds),
            'adjusted_balance_count' => $adjusted,
        ];
    } catch (Throwable $e) {
        $con->rollback();
        throw $e;
    } finally { golf_unlock($con); }
}


/* ------------------------------------------------------------------
   API router
------------------------------------------------------------------- */
$action = $_POST['action'] ?? $_GET['action'] ?? '';
if ($action !== '') {
    if (in_array($action,['events_save','teams_create','teams_save_players','teams_delete'],true)) json_out(['ok'=>false,'error'=>'Use the current score entry workflow. Historical scores cannot be edited here.'],403);
    $writeActions=['events_save','events_delete','events_delete_by_date','golfers_save','golfers_delete','teams_create','teams_save_players','teams_delete','draft_remove_team'];
    if (in_array($action,$writeActions,true) && ($_SERVER['REQUEST_METHOD']!=='POST' || !golf_check_csrf())) json_out(['ok'=>false,'error'=>'Invalid request. Reload Admin.'],403);
    try {
        switch ($action) {
            case 'debug_db': {
                $db = $con->query("SELECT DATABASE() AS db")->fetch_assoc();
                $ev = $con->query("
                    SELECT id, play_date, course, notes
                    FROM events
                    ORDER BY play_date DESC, id DESC
                ");

                $events = [];
                while ($row = $ev->fetch_assoc()) {
                    $events[] = $row;
                }

                $auditedEnabled = table_exists($con, 'golfer_audited_totals');

                json_out([
                    'ok' => true,
                    'database' => $db['db'] ?? null,
                    'audited_totals_enabled' => $auditedEnabled,
                    'events' => $events,
                ]);
                break;
            }

            case 'events_list': {
                $cols = table_cols($con, 'events');
                $select = ['id'];
                foreach (['play_date', 'course', 'game_type', 'ctp_played', 'notes', 'created_at','scoring_version','finalized'] as $c) {
                    if (in_array($c, $cols, true)) {
                        $select[] = $c;
                    }
                }

                $order = (in_array('play_date', $select, true) ? 'play_date DESC, ' : '') . 'id DESC';
                $sql = 'SELECT ' . implode(',', $select) . ", (SELECT COUNT(*) FROM event_teams t WHERE t.event_id=events.id) AS team_count, (SELECT COUNT(*) FROM event_teams t WHERE t.event_id=events.id AND t.submitted_at IS NOT NULL) AS submitted_count FROM events ORDER BY {$order}";
                $r = $con->query($sql);

                $rows = [];
                while ($row = $r->fetch_assoc()) {
                    $rows[] = $row;
                }

                json_out(['ok' => true, 'rows' => $rows]);
                break;
            }

            case 'events_save': {
                $id = (int)($_POST['id'] ?? 0);
                if ($id>0) {
                    $r=golf_query($con,'SELECT scoring_version FROM events WHERE id=?','i',[$id])->fetch_assoc();
                    if ((int)($r['scoring_version']??1)===2) json_out(['ok'=>false,'error'=>'Use the 72-hole review form for open events. Finalized events are locked.'],400);
                }
                $play_date = trim((string)($_POST['play_date'] ?? ''));
                $course = trim((string)($_POST['course'] ?? ''));
                $ctp_played = (int)($_POST['ctp_played'] ?? 0);
                $notes = trim((string)($_POST['notes'] ?? ''));

                $cols = table_cols($con, 'events');

                if (in_array('play_date', $cols, true) && $play_date === '') {
                    json_out(['ok' => false, 'error' => 'play_date required'], 400);
                }
                if (in_array('course', $cols, true) && $course === '') {
                    json_out(['ok' => false, 'error' => 'course required'], 400);
                }

                $fields = [];
                $types = '';
                $vals = [];

                if (in_array('play_date', $cols, true)) {
                    $fields['play_date'] = $play_date;
                    $types .= 's';
                    $vals[] = $play_date;
                }
                if (in_array('course', $cols, true)) {
                    $fields['course'] = $course;
                    $types .= 's';
                    $vals[] = $course;
                }
                if (in_array('ctp_played', $cols, true)) {
                    $fields['ctp_played'] = $ctp_played;
                    $types .= 'i';
                    $vals[] = $ctp_played;
                }
                if (in_array('notes', $cols, true)) {
                    $fields['notes'] = $notes;
                    $types .= 's';
                    $vals[] = $notes;
                }

                if ($id > 0) {
                    $sets = [];
                    foreach ($fields as $k => $v) {
                        $sets[] = "{$k}=?";
                    }

                    $sql = 'UPDATE events SET ' . implode(',', $sets) . ' WHERE id=?';
                    $types2 = $types . 'i';
                    $vals2 = array_merge($vals, [$id]);

                    $stmt = $con->prepare($sql);
                    $stmt->bind_param($types2, ...$vals2);
                    $stmt->execute();
                    $stmt->close();

                    json_out(['ok' => true, 'id' => $id]);
                } else {
                    $colsIns = array_keys($fields);
                    $ph = array_fill(0, count($colsIns), '?');
                    $sql = 'INSERT INTO events (' . implode(',', $colsIns) . ') VALUES (' . implode(',', $ph) . ')';

                    $stmt = $con->prepare($sql);
                    $stmt->bind_param($types, ...$vals);
                    $stmt->execute();
                    $newId = (int)$stmt->insert_id;
                    $stmt->close();

                    json_out(['ok' => true, 'id' => $newId]);
                }
                break;
            }

            case 'events_delete': {
                $id = (int)($_POST['id'] ?? 0);
                if ($id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad id'], 400);
                }

                $confirm = (string)($_POST['confirm'] ?? '');
                if ($confirm !== 'DELETE') {
                    json_out(['ok' => false, 'error' => 'Type DELETE to confirm event deletion.'], 400);
                }

                $stmt = $con->prepare('SELECT play_date, course FROM events WHERE id = ? LIMIT 1');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $eventRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$eventRow) {
                    json_out(['ok' => false, 'error' => 'Event not found.'], 404);
                }

                $result = delete_events_safely($con, [$id]);

                json_out([
                    'ok' => true,
                    'deleted' => $result['deleted'],
                    'event_count' => $result['event_count'],
                    'golfer_count' => $result['golfer_count'],
                    'adjusted_balance_count' => $result['adjusted_balance_count'],
                    'message' => 'Deleted event ' . $id . '. Adjusted ' . $result['adjusted_balance_count'] . ' later balance record(s); all earlier balances preserved.',
                ]);
                break;
            }

            case 'events_delete_by_date': {
                $playDate = trim((string)($_POST['play_date'] ?? ''));
                $course = trim((string)($_POST['course'] ?? ''));
                $confirm = (string)($_POST['confirm'] ?? '');

                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $playDate)) {
                    json_out(['ok' => false, 'error' => 'Valid play date required.'], 400);
                }
                if ($confirm !== 'DELETE') {
                    json_out(['ok' => false, 'error' => 'Type DELETE to confirm event deletion.'], 400);
                }

                $eventIds = fetch_event_ids_for_delete($con, $playDate, ($course === '' ? null : $course));
                if (!$eventIds) {
                    json_out(['ok' => false, 'error' => 'No events found for that date/course.'], 404);
                }

                $result = delete_events_safely($con, $eventIds, $playDate, ($course === '' ? null : $course));

                json_out([
                    'ok' => true,
                    'deleted' => $result['deleted'],
                    'event_count' => $result['event_count'],
                    'golfer_count' => $result['golfer_count'],
                    'adjusted_balance_count' => $result['adjusted_balance_count'],
                    'message' => 'Deleted ' . $result['event_count'] . ' event(s). Adjusted ' . $result['adjusted_balance_count'] . ' later balance record(s); all earlier balances preserved.',
                ]);
                break;
            }

            case 'golfers_list': {
                $cols = table_cols($con, 'golfers');
                $activeCol = pick_first_col($con, 'golfers', ['active', 'is_active', 'status', 'acctStatus']);

                $select = ['g.id'];
                foreach (['first_name', 'last_name', 'email', 'phone', 'dupont_tee', 'nemours_tee'] as $c) {
                    if (in_array($c, $cols, true)) {
                        $select[] = 'g.' . $c;
                    }
                }
                if ($activeCol) {
                    $select[] = ($activeCol === 'active') ? 'g.active' : ('g.' . $activeCol . ' AS active');
                }

                $order = (in_array('last_name', $cols, true) ? 'g.last_name ASC, g.first_name ASC' : 'g.id ASC');

                if (table_exists($con, 'winnings')) {
                    $select[] = 'COALESCE(MAX(v.total_winnings),0) AS total_winnings';
                    $sql = '
                        SELECT ' . implode(',', $select) . '
                        FROM golfers g
                        LEFT JOIN golfer_current_totals v ON v.golfer_id = g.id
                        GROUP BY g.id
                        ORDER BY ' . $order;
                } else {
                    $select[] = '0.00 AS total_winnings';
                    $sql = 'SELECT ' . implode(',', $select) . ' FROM golfers g ORDER BY ' . $order;
                }

                $r = $con->query($sql);

                $rows = [];
                while ($row = $r->fetch_assoc()) {
                    if (array_key_exists('active', $row)) {
                        $row['active'] = normalize_active_value($row['active']);
                    }
                    $row['total_winnings'] = number_format((float)($row['total_winnings'] ?? 0), 2, '.', '');
                    $rows[] = $row;
                }

                json_out(['ok' => true, 'rows' => $rows]);
                break;
            }

            case 'golfer_history': {
                $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
                if ($id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad id'], 400);
                }

                if (!table_exists($con, 'winnings')) {
                    json_out(['ok' => true, 'rows' => []]);
                }

                $stmt = $con->prepare("
                    SELECT
                        w.id,
                        w.amount,
                        e.play_date,
                        e.course,
                        e.notes
                    FROM winnings w
                    LEFT JOIN events e ON e.id = w.event_id
                    WHERE w.golfer_id = ?
                    ORDER BY COALESCE(e.play_date, '1900-01-01') DESC, w.id DESC
                ");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $res = $stmt->get_result();

                $rows = [];
                while ($row = $res->fetch_assoc()) {
                    $rows[] = $row;
                }
                $stmt->close();

                json_out(['ok' => true, 'rows' => $rows]);
                break;
            }

            case 'golfers_save': {
                $id = (int)($_POST['id'] ?? 0);
                $first = trim((string)($_POST['first_name'] ?? ''));
                $last = trim((string)($_POST['last_name'] ?? ''));
                $activeIn = $_POST['active'] ?? 1;

                $cols = table_cols($con, 'golfers');

                if (in_array('first_name', $cols, true) && $first === '') {
                    json_out(['ok' => false, 'error' => 'first_name required'], 400);
                }
                if (in_array('last_name', $cols, true) && $last === '') {
                    json_out(['ok' => false, 'error' => 'last_name required'], 400);
                }

                $fields = [];
                $types = '';
                $vals = [];

                if (in_array('first_name', $cols, true)) {
                    $fields['first_name'] = $first;
                    $types .= 's';
                    $vals[] = $first;
                }
                if (in_array('last_name', $cols, true)) {
                    $fields['last_name'] = $last;
                    $types .= 's';
                    $vals[] = $last;
                }

                $activeCol = pick_first_col($con, 'golfers', ['active', 'is_active', 'status', 'acctStatus']);
                if ($activeCol && in_array($activeCol, $cols, true)) {
                    $asInt = ((string)$activeIn === '0' || (string)$activeIn === 'false') ? 0 : 1;

                    if (is_numericish_col($con, 'golfers', $activeCol)) {
                        $fields[$activeCol] = $asInt;
                        $types .= 'i';
                        $vals[] = $asInt;
                    } else {
                        $fields[$activeCol] = $asInt ? 'ACTIVE' : 'INACTIVE';
                        $types .= 's';
                        $vals[] = $fields[$activeCol];
                    }
                }

                foreach (['email' => 's', 'phone' => 's', 'dupont_tee' => 's', 'nemours_tee' => 's'] as $c => $t) {
                    if (in_array($c, $cols, true) && array_key_exists($c, $_POST)) {
                        $v = trim((string)($_POST[$c] ?? ''));
                        $fields[$c] = $v;
                        $types .= $t;
                        $vals[] = $v;
                    }
                }

                if ($id > 0) {
                    $sets = [];
                    foreach ($fields as $k => $v) {
                        $sets[] = "{$k}=?";
                    }

                    $sql = 'UPDATE golfers SET ' . implode(',', $sets) . ' WHERE id=?';
                    $types2 = $types . 'i';
                    $vals2 = array_merge($vals, [$id]);

                    $stmt = $con->prepare($sql);
                    $stmt->bind_param($types2, ...$vals2);
                    $stmt->execute();
                    $stmt->close();

                    json_out(['ok' => true, 'id' => $id]);
                } else {
                    $colsIns = array_keys($fields);
                    $ph = array_fill(0, count($colsIns), '?');
                    $sql = 'INSERT INTO golfers (' . implode(',', $colsIns) . ') VALUES (' . implode(',', $ph) . ')';

                    $stmt = $con->prepare($sql);
                    $stmt->bind_param($types, ...$vals);
                    $stmt->execute();
                    $newId = (int)$stmt->insert_id;
                    $stmt->close();

                    json_out(['ok' => true, 'id' => $newId]);
                }
                break;
            }

            case 'golfers_delete': {
                $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
                if ($id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad id'], 400);
                }

                $cols = table_cols($con, 'golfers');
                $activeCol = pick_first_col($con, 'golfers', ['active', 'is_active', 'status', 'acctStatus']);
                if (!$activeCol || !in_array($activeCol, $cols, true)) {
                    json_out(['ok' => false, 'error' => 'No active column found on golfers table'], 500);
                }

                if (is_numericish_col($con, 'golfers', $activeCol)) {
                    $stmt = $con->prepare("UPDATE golfers SET {$activeCol}=0 WHERE id=?");
                    $stmt->bind_param('i', $id);
                } else {
                    $inactive = 'INACTIVE';
                    $stmt = $con->prepare("UPDATE golfers SET {$activeCol}=? WHERE id=?");
                    $stmt->bind_param('si', $inactive, $id);
                }

                $stmt->execute();
                $stmt->close();

                json_out(['ok' => true, 'id' => $id]);
                break;
            }

            case 'golfer_get': {
                $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
                if ($id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad id'], 400);
                }

                $cols = table_cols($con, 'golfers');
                $select = ['g.id'];

                foreach (['first_name', 'last_name', 'email', 'phone', 'dupont_tee', 'nemours_tee'] as $c) {
                    if (in_array($c, $cols, true)) {
                        $select[] = 'g.' . $c;
                    }
                }

                $activeCol = pick_first_col($con, 'golfers', ['active', 'is_active', 'status', 'acctStatus']);
                if ($activeCol) {
                    $select[] = ($activeCol === 'active') ? 'g.active' : ('g.' . $activeCol . ' AS active');
                }

                if (table_exists($con, 'winnings')) {
                    $select[] = 'COALESCE(MAX(v.total_winnings),0) AS total_winnings';
                    $sql = '
                        SELECT ' . implode(',', $select) . '
                        FROM golfers g
                        LEFT JOIN golfer_current_totals v ON v.golfer_id = g.id
                        WHERE g.id = ?
                        GROUP BY g.id
                        LIMIT 1';
                } else {
                    $select[] = '0.00 AS total_winnings';
                    $sql = '
                        SELECT ' . implode(',', $select) . '
                        FROM golfers g
                        WHERE g.id = ?
                        LIMIT 1';
                }

                $stmt = $con->prepare($sql);
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$row) {
                    json_out(['ok' => false, 'error' => 'Golfer not found'], 404);
                }

                if (array_key_exists('active', $row)) {
                    $row['active'] = normalize_active_value($row['active']);
                }

                $row['total_winnings'] = number_format((float)($row['total_winnings'] ?? 0), 2, '.', '');

                json_out(['ok' => true, 'row' => $row]);
                break;
            }

            case 'teams_events_pick': {
                $cols = table_cols($con, 'events');
                $select = ['id'];
                foreach (['play_date', 'course', 'ctp_played'] as $c) {
                    if (in_array($c, $cols, true)) {
                        $select[] = $c;
                    }
                }

                $order = (in_array('play_date', $select, true) ? 'play_date DESC, ' : '') . 'id DESC';
                $sql = 'SELECT ' . implode(',', $select) . " FROM events ORDER BY {$order} LIMIT 250";
                $r = $con->query($sql);

                $rows = [];
                while ($row = $r->fetch_assoc()) {
                    $rows[] = $row;
                }

                json_out(['ok' => true, 'rows' => $rows]);
                break;
            }

            case 'teams_list_by_event': {
                $event_id = (int)($_GET['event_id'] ?? $_POST['event_id'] ?? 0);
                if ($event_id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad event_id'], 400);
                }

                $tcols = table_cols($con, 'event_teams');
                if (!in_array('event_id', $tcols, true)) {
                    json_out(['ok' => false, 'error' => 'event_teams missing event_id'], 500);
                }

                $select = ['id', 'event_id'];
                foreach (['team_number', 'emailed', 'created_at'] as $c) {
                    if (in_array($c, $tcols, true)) {
                        $select[] = $c;
                    }
                }

                $order = in_array('team_number', $select, true) ? 'team_number ASC' : 'id ASC';
                $stmt = $con->prepare('SELECT ' . implode(',', $select) . " FROM event_teams WHERE event_id=? ORDER BY {$order}");
                $stmt->bind_param('i', $event_id);
                $stmt->execute();
                $r = $stmt->get_result();

                $rows = [];
                while ($row = $r->fetch_assoc()) {
                    $rows[] = $row;
                }
                $stmt->close();

                json_out(['ok' => true, 'rows' => $rows]);
                break;
            }

            case 'draft_remove_team': {
                $team_id=(int)($_POST['team_id']??0);
                if (($_POST['confirm']??'')!=='DELETE') json_out(['ok'=>false,'error'=>'Confirmation required.'],400);
                golf_lock($con);
                try {
                    $con->begin_transaction();
                    $r=golf_query($con,'SELECT e.id,e.finalized,e.scoring_version FROM events e JOIN event_teams t ON e.id=t.event_id WHERE t.id=? FOR UPDATE','i',[$team_id])->fetch_assoc();
                    if (!$r || (int)$r['finalized']!==0 || (int)$r['scoring_version']!==2) throw new RuntimeException('Not an open draft team.');
                    $eid=(int)$r['id'];
                    $con->query("DELETE FROM event_teams WHERE id=$team_id AND event_id=$eid");
                    $con->query("UPDATE events SET score_revision=score_revision+1 WHERE id=$eid");
                    $con->commit();
                } catch (Throwable $e) { $con->rollback(); throw $e; } finally { golf_unlock($con); }
                json_out(['ok'=>true]);
                break;
            }
            case 'teams_create': {
                $event_id = (int)($_POST['event_id'] ?? 0);
                $r=golf_query($con,'SELECT scoring_version FROM events WHERE id=?','i',[$event_id])->fetch_assoc();
                if ((int)($r['scoring_version']??1)===2) json_out(['ok'=>false,'error'=>'Add teams through the event review form.'],400);
                $team_number = (int)($_POST['team_number'] ?? 0);
                if ($event_id <= 0 || $team_number <= 0) {
                    json_out(['ok' => false, 'error' => 'bad params'], 400);
                }

                $stmt = $con->prepare('SELECT id FROM event_teams WHERE event_id=? AND team_number=? LIMIT 1');
                $stmt->bind_param('ii', $event_id, $team_number);
                $stmt->execute();
                $existing = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($existing) {
                    json_out(['ok' => false, 'error' => 'That team number already exists for this event.'], 400);
                }

                $tcols = table_cols($con, 'event_teams');
                if (in_array('emailed', $tcols, true)) {
                    $stmt = $con->prepare('INSERT INTO event_teams (event_id, team_number, emailed) VALUES (?,?,0)');
                    $stmt->bind_param('ii', $event_id, $team_number);
                } else {
                    $stmt = $con->prepare('INSERT INTO event_teams (event_id, team_number) VALUES (?,?)');
                    $stmt->bind_param('ii', $event_id, $team_number);
                }

                $stmt->execute();
                $newId = (int)$stmt->insert_id;
                $stmt->close();

                json_out(['ok' => true, 'team_id' => $newId]);
                break;
            }

            case 'teams_get': {
                $team_id = (int)($_GET['team_id'] ?? $_POST['team_id'] ?? 0);
                if ($team_id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad team_id'], 400);
                }

                $stmt = $con->prepare('SELECT t.*,e.scoring_version,e.finalized FROM event_teams t JOIN events e ON e.id=t.event_id WHERE t.id=?');
                $stmt->bind_param('i', $team_id);
                $stmt->execute();
                $team = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$team) {
                    json_out(['ok' => false, 'error' => 'team not found'], 404);
                }

                unset($team['submission_token']);
                $pcols = table_cols($con, 'event_team_players');
                $fkCol = in_array('event_team_id', $pcols, true) ? 'event_team_id' : (in_array('team_id', $pcols, true) ? 'team_id' : null);
                if (!$fkCol) {
                    json_out(['ok' => false, 'error' => 'event_team_players missing event_team_id/team_id'], 500);
                }

                $select = ['id', $fkCol . ' AS team_fk', 'golfer_id'];
                foreach (['holes', 'ctp_paid', 'fee', 'tee_used','quota_18', 'quota', 'points', 'net', 'medal', 'birdies'] as $c) {
                    if (in_array($c, $pcols, true)) {
                        $select[] = $c;
                    }
                }

                $stmt = $con->prepare('SELECT ' . implode(',', $select) . " FROM event_team_players WHERE {$fkCol}=? ORDER BY id ASC");
                $stmt->bind_param('i', $team_id);
                $stmt->execute();
                $r = $stmt->get_result();

                $players = [];
                while ($row = $r->fetch_assoc()) {
                    $players[] = $row;
                }
                $stmt->close();

                json_out(['ok' => true, 'team' => $team, 'players' => $players, 'fk_col' => $fkCol]);
                break;
            }

            case 'teams_save_players': {
                $team_id = (int)($_POST['team_id'] ?? 0);
                $r=golf_query($con,'SELECT e.scoring_version FROM event_teams t JOIN events e ON e.id=t.event_id WHERE t.id=?','i',[$team_id])->fetch_assoc();
                if ((int)($r['scoring_version']??1)===2) json_out(['ok'=>false,'error'=>'Use the event review form to manage 72-hole scores.'],400);
                if ($team_id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad team_id'], 400);
                }

                $players_json = (string)($_POST['players_json'] ?? '');
                $players = json_decode($players_json, true);
                if (!is_array($players)) {
                    json_out(['ok' => false, 'error' => 'bad players_json'], 400);
                }

                $pcols = table_cols($con, 'event_team_players');
                $fkCol = in_array('event_team_id', $pcols, true) ? 'event_team_id' : (in_array('team_id', $pcols, true) ? 'team_id' : null);
                if (!$fkCol) {
                    json_out(['ok' => false, 'error' => 'event_team_players missing event_team_id/team_id'], 500);
                }

                $stmt = $con->prepare("DELETE FROM event_team_players WHERE {$fkCol}=?");
                $stmt->bind_param('i', $team_id);
                $stmt->execute();
                $stmt->close();

                $colsIns = [$fkCol, 'golfer_id'];
                $types = 'ii';
                $extras = [];

                $map = [
                    'holes' => 's',
                    'ctp_paid' => 'i',
                    'fee' => 'd',
                    'tee_used' => 's',
                    'quota' => 'd',
                    'points' => 'd',
                    'net' => 'd',
                    'medal' => 'i',
                    'birdies' => 's',
                ];

                foreach ($map as $c => $t) {
                    if (in_array($c, $pcols, true)) {
                        $colsIns[] = $c;
                        $types .= $t;
                        $extras[] = $c;
                    }
                }

                $ph = array_fill(0, count($colsIns), '?');
                $sql = 'INSERT INTO event_team_players (' . implode(',', $colsIns) . ') VALUES (' . implode(',', $ph) . ')';
                $stmt = $con->prepare($sql);

                foreach ($players as $p) {
                    $gid = (int)($p['golfer_id'] ?? 0);
                    if ($gid <= 0) {
                        continue;
                    }

                    $vals = [$team_id, $gid];

                    foreach ($extras as $c) {
                        $v = $p[$c] ?? null;

                        if (in_array($c, ['quota', 'points', 'net', 'fee'], true)) {
                            $v = ($v === '' || $v === null) ? 0.0 : (float)$v;
                        } elseif (in_array($c, ['ctp_paid', 'medal'], true)) {
                            $v = ($v === '' || $v === null) ? 0 : (int)$v;
                        } elseif (in_array($c, ['holes', 'tee_used', 'birdies'], true)) {
                            $v = trim((string)($v ?? ''));
                            if ($c === 'birdies') {
                                $v = ($v === '') ? '0' : preg_replace('/\s+/', ' ', $v);
                            }
                        }

                        $vals[] = $v;
                    }

                    $stmt->bind_param($types, ...$vals);
                    $stmt->execute();
                }

                $stmt->close();
                json_out(['ok' => true]);
                break;
            }

            case 'teams_delete': {
                $team_id = (int)($_POST['team_id'] ?? 0);
                $r=golf_query($con,'SELECT e.scoring_version FROM event_teams t JOIN events e ON e.id=t.event_id WHERE t.id=?','i',[$team_id])->fetch_assoc();
                if ((int)($r['scoring_version']??1)===2) json_out(['ok'=>false,'error'=>'Use the event review form to manage 72-hole scores.'],400);
                if ($team_id <= 0) {
                    json_out(['ok' => false, 'error' => 'bad team_id'], 400);
                }

                $confirm = (string)($_POST['confirm'] ?? '');
                if ($confirm !== 'DELETE') {
                    json_out(['ok' => false, 'error' => 'Type DELETE to confirm team deletion.'], 400);
                }

                $pcols = table_cols($con, 'event_team_players');
                $fkCol = in_array('event_team_id', $pcols, true) ? 'event_team_id' : (in_array('team_id', $pcols, true) ? 'team_id' : null);
                if ($fkCol) {
                    $stmt = $con->prepare("DELETE FROM event_team_players WHERE {$fkCol}=?");
                    $stmt->bind_param('i', $team_id);
                    $stmt->execute();
                    $stmt->close();
                }

                $stmt = $con->prepare('DELETE FROM event_teams WHERE id=?');
                $stmt->bind_param('i', $team_id);
                $stmt->execute();
                $stmt->close();

                json_out(['ok' => true]);
                break;
            }

            default:
                json_out(['ok' => false, 'error' => 'Unknown action'], 400);
        }
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,shrink-to-fit=no">
    <title>GolfAdmin — Manage</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/css/bootstrap.min.css">
    <style>
        body { background:#f5f7fb; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace; }
        .tab-pane { padding-top: 10px; }
        .history-wrap { max-height:250px; overflow-y:auto; border:1px solid #ddd; }
        .table-fixed-note { font-size:.85rem; color:#6c757d; }
    </style>
</head>
<body>
<div class="container p-1">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 m-0">GolfAdmin — Admin Manage</h1>
        <a class="btn btn-sm btn-outline-secondary" href="admin.php">Admin dashboard</a>
    </div>

    <ul class="nav nav-tabs" id="adminTabs" role="tablist">
        <li class="nav-item">
            <a class="nav-link active" id="tab-events" data-toggle="tab" href="#pane-events" role="tab" aria-controls="pane-events" aria-selected="true">Events</a>
        </li>
        <li class="nav-item">
            <a class="nav-link" id="tab-golfers" data-toggle="tab" href="#pane-golfers" role="tab" aria-controls="pane-golfers" aria-selected="false">Golfers</a>
        </li>
        <li class="nav-item">
            <a class="nav-link" id="tab-teams" data-toggle="tab" href="#pane-teams" role="tab" aria-controls="pane-teams" aria-selected="false">Teams</a>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade show active" id="pane-events" role="tabpanel" aria-labelledby="tab-events">
            <div class="row">
                <div class="col-12 mb-3">
                    <div class="card shadow-sm">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <div><strong>Events</strong></div>
                            <div><a class="btn btn-sm btn-success" href="event_entry.php">New Score Event</a></div>
                        </div>
                        <div class="card-body p-0">
                            <table class="table table-sm table-striped mb-0" id="tblEvents">
                                <thead class="thead-light">
                                    <tr>
                                        <th>ID</th>
                                        <th>Date</th>
                                        <th>Course</th>
                                        <th>CTP</th><th>Status</th>
                                        <th style="width:210px;"></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="col-12 mb-3">
                    <div class="card border-danger shadow-sm">
                        <div class="card-header bg-white text-danger">
                            <strong>Delete Event by Date</strong>
                        </div>
                        <div class="card-body">
                            <div class="form-row align-items-end">
                                <div class="form-group col-12 col-md-3">
                                    <label for="del_play_date">Play Date</label>
                                    <input type="date" class="form-control" id="del_play_date">
                                </div>
                                <div class="form-group col-12 col-md-3">
                                    <label for="del_course">Course (optional)</label>
                                    <select class="form-control" id="del_course">
                                        <option value="">All courses on this date</option>
                                        <?php foreach(golf_course_names() as $course): ?><option value="<?= golf_html($course) ?>"><?= golf_html($course) ?></option><?php endforeach; ?>
                                        <option value="Adjustment">Adjustment</option>
                                    </select>
                                </div>
                                <div class="form-group col-12 col-md-6">
                                    <button class="btn btn-danger" id="btnDeleteByDate">Delete by Date</button>
                                </div>
                            </div>
                            <div class="small text-muted mb-0">
                                Deletes only selected open-season events and their scores, CTP and winnings. Earlier balances are unchanged. Later balances are adjusted only when verified. Closed seasons and accounting events are protected.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="tab-pane fade" id="pane-golfers" role="tabpanel" aria-labelledby="tab-golfers">
            <div class="row">
                <div class="col-12 mb-3">
                    <div class="card shadow-sm">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <div><strong>Golfers</strong></div>
                            <button class="btn btn-sm btn-primary" id="btnAddGolfer">+ Add</button>
                        </div>
                        <div class="card-body p-0">
                            <table class="table table-sm table-striped mb-0" id="tblGolfers">
                                <thead class="thead-light">
                                    <tr>
                                        <th>ID</th>
                                        <th>Last</th>
                                        <th>First</th>
                                        <th>Active</th>
                                        <th>Total Winnings</th>
                                        <th style="width:140px;"></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                            <div class="small text-muted p-2">
                                Totals come from summing the winnings ledger.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="tab-pane fade" id="pane-teams" role="tabpanel" aria-labelledby="tab-teams">
            <div class="row">
                <div class="col-12 mb-3">
                    <div class="card shadow-sm">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <div><strong>Teams</strong></div>
                            <div class="d-flex align-items-center">
                                <select class="form-control form-control-sm mr-2" id="teamsEventSel" style="min-width:340px;"></select>
                                <input type="number" class="form-control form-control-sm mr-2" id="newTeamNo" placeholder="Team #">
                                <a class="btn btn-sm btn-outline-primary" href="event_entry.php">New score event</a>
                            </div>
                        </div>

                        <div class="card-body">
                            <div class="row">
                                <div class="col-12 col-lg-4 mb-3 mb-lg-0">
                                    <div class="list-group" id="teamsList" style="max-height:520px; overflow:auto;"></div>
                                </div>
                                <div class="col-12 col-lg-8">
                                    <div id="teamEditor" class="border rounded bg-white p-2" style="min-height:200px;">
                                        <div class="text-muted">Select a team to edit.</div>
                                    </div>
                                </div>
                            </div>

                            <div class="small text-muted mt-2">
                                Notes: Team players are stored in <span class="mono">event_team_players</span> using
                                <span class="mono">event_team_id</span> (or <span class="mono">team_id</span> if that’s what your table uses).
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="mdlEvent" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Event</h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="ev_id">
                <div class="form-group">
                    <label>Play Date</label>
                    <input type="date" class="form-control" id="ev_play_date">
                </div>
                <div class="form-group">
                    <label>Course</label>
                    <input type="text" class="form-control" id="ev_course" placeholder="Course">
                </div>
                <div class="form-group">
                    <label>CTP Played</label>
                    <select class="form-control" id="ev_ctp_played">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Notes</label>
                    <textarea class="form-control" id="ev_notes" rows="3"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button class="btn btn-primary" id="btnSaveEvent">Save</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="mdlGolfer" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Golfer</h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="g_id">

                <div class="form-row">
                    <div class="form-group col-6">
                        <label>First</label>
                        <input type="text" class="form-control" id="g_first">
                    </div>
                    <div class="form-group col-6">
                        <label>Last</label>
                        <input type="text" class="form-control" id="g_last">
                    </div>
                </div>

                <div class="form-group">
                    <label>Email</label>
                    <input type="text" class="form-control" id="g_email">
                </div>

                <div class="form-row">
                    <div class="form-group col-6">
                        <label>Phone</label>
                        <input type="text" class="form-control" id="g_phone">
                    </div>
                    <div class="form-group col-6">
                        <label>Active</label>
                        <select class="form-control" id="g_active">
                            <option value="1">Yes</option>
                            <option value="0">No</option>
                        </select>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group col-6">
                        <label><?= golf_html(golf_course_names()[0]) ?> Tee</label>
                        <input type="text" class="form-control" id="g_dupont_tee">
                    </div>
                    <div class="form-group col-6">
                        <label><?= golf_html(golf_course_names()[1]??"Unused second course") ?> Tee</label>
                        <input type="text" class="form-control" id="g_nemours_tee">
                    </div>
                </div>

                <hr>

                <div class="form-row">
                    <div class="form-group col-12">
                        <label>Current Total</label>
                        <input type="text" class="form-control" id="g_total" readonly>
                        <div class="table-fixed-note mt-1">Current season balance from latest finalized snapshot.</div>
                    </div>
                </div>

                <hr>

                <h5>Ledger History</h5>
                <div class="history-wrap">
                    <table class="table table-sm table-striped mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>Date</th>
                                <th>Course</th>
                                <th>Notes</th>
                                <th style="text-align:right;">Amount</th>
                            </tr>
                        </thead>
                        <tbody id="historyBody">
                            <tr><td colspan="4" class="text-muted">No history</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button class="btn btn-primary" id="btnSaveGolfer">Save</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/js/bootstrap.bundle.min.js"></script>
<script>
function escHtml(v){ return $('<div>').text(v===undefined||v===null?'':String(v)).html(); }

const adminCsrf=<?= json_encode(golf_csrf()) ?>;
function api(action, data, method='POST'){
    data = data || {};
    data.action = action;
    if (method==='POST') data.csrf=adminCsrf;
    console.log('[API]', action);
    return $.ajax({
        url: location.pathname,
        method: method,
        data: data,
        dataType: 'json'
    }).fail(function(xhr){
        console.error('[API FAIL]', action, xhr.status, xhr.responseText);
        alert('API error (' + action + '): ' + xhr.status + (xhr.responseText ? ("\n" + xhr.responseText) : ''));
    });
}

function loadEvents(){
    api('events_list', {}, 'GET').done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Error');

        const $tb = $('#tblEvents tbody').empty();
        (res.rows || []).forEach(function(r){
            const ctp = (r.ctp_played !== undefined) ? (Number(r.ctp_played) === 1 ? 'Yes' : 'No') : '';
            $tb.append(`
                <tr>
                    <td class="mono">${r.id}</td>
                    <td>${r.play_date || ''}</td>
                    <td>${escHtml(r.course)}</td>
                    <td>${ctp}</td>
                    <td>${Number(r.scoring_version)===2?(Number(r.finalized)===1?'<span class="badge badge-success">Finalized</span>':'<span class="badge badge-warning">Draft: '+Number(r.submitted_count)+' / '+Number(r.team_count)+' submitted</span>'):'Historical'}</td>
                    <td class="text-right">
                        ${Number(r.scoring_version)===2?(Number(r.finalized)===1?`<a class="btn btn-sm btn-outline-primary" href="results.php?event_id=${Number(r.id)}">Results</a>`:`<a class="btn btn-sm btn-success" href="event_entry.php?event_id=${Number(r.id)}">Review / Finalize</a>` ):'<span class="text-muted">Read only</span>'}
                        ${r.course==='End of Season'?'':`<button class="btn btn-sm btn-outline-danger btnEvDel" data-id="${r.id}">Delete</button>`}
                    </td>
                </tr>
            `);
        });
    });
}

$(document).on('click', '#btnAddEvent', function(){
    $('#ev_id').val('');
    $('#ev_play_date').val('');
    $('#ev_course').val('');
    $('#ev_ctp_played').val('0');
    $('#ev_notes').val('');
    $('#mdlEvent').modal('show');
});

$(document).on('click', '.btnEvEdit', function(){
    const id = $(this).data('id');
    api('events_list', {}, 'GET').done(function(res){
        const row = (res.rows || []).find(x => Number(x.id) === Number(id));
        if(!row) return alert('Event not found');

        $('#ev_id').val(row.id);
        $('#ev_play_date').val(row.play_date || '');
        $('#ev_course').val(row.course || '');
        $('#ev_ctp_played').val(String(row.ctp_played || 0));
        $('#ev_notes').val(row.notes || '');
        $('#mdlEvent').modal('show');
    });
});

$(document).on('click', '#btnSaveEvent', function(){
    api('events_save', {
        id: $('#ev_id').val(),
        play_date: $('#ev_play_date').val(),
        course: $('#ev_course').val(),
        ctp_played: $('#ev_ctp_played').val(),
        notes: $('#ev_notes').val()
    }).done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Save failed');
        $('#mdlEvent').modal('hide');
        loadEvents();
        loadTeamsEventPick();
    });
});

$(document).on('click', '.btnEvDel', function(){
    const id = $(this).data('id');
    const typed = prompt('Type DELETE to confirm deleting event ' + id + '.');
    if (typed !== 'DELETE') return;

    api('events_delete', { id:id, confirm:'DELETE' }).done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Delete failed');
        alert(res.message || 'Event deleted.');
        loadEvents();
        loadGolfers();
        loadTeamsEventPick();
        $('#teamsList').empty();
        $('#teamEditor').html('<div class="text-muted">Select a team to edit.</div>');
    });
});

$(document).on('click', '#btnDeleteByDate', function(e){
    e.preventDefault();

    const playDate = $('#del_play_date').val();
    const course = $('#del_course').val();
    if (!playDate) {
        alert('Please choose a play date.');
        return;
    }

    const typed = prompt('Type DELETE to confirm deleting event(s) for ' + playDate + (course ? (' (' + course + ')') : '') + '.');
    if (typed !== 'DELETE') return;

    api('events_delete_by_date', {
        play_date: playDate,
        course: course,
        confirm: 'DELETE'
    }).done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Delete failed');
        alert(res.message || 'Event(s) deleted.');
        loadEvents();
        loadGolfers();
        loadTeamsEventPick();
        $('#teamsList').empty();
        $('#teamEditor').html('<div class="text-muted">Select a team to edit.</div>');
    });
});

function loadGolfers(){
    api('golfers_list', {}, 'GET').done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Error');

        const $tb = $('#tblGolfers tbody').empty();
        (res.rows || []).forEach(function(r){
            const active = (r.active === undefined) ? '' : (Number(r.active) === 1 ? 'Yes' : 'No');
            const rowClass = Number(r.active) === 1 ? '' : ' class="table-secondary"';

            $tb.append(`
                <tr${rowClass}>
                    <td class="mono">${r.id}</td>
                    <td>${escHtml(r.last_name)}</td>
                    <td>${escHtml(r.first_name)}</td>
                    <td>${active}</td>
                    <td>$${escHtml(r.total_winnings || '0.00')}</td>
                    <td>
                        <button class="btn btn-sm btn-outline-primary btnGEdit" data-id="${r.id}">Edit</button>
                        <button class="btn btn-sm btn-outline-danger btnGDel" data-id="${r.id}" ${Number(r.active) === 1 ? '' : 'disabled'}>Del</button>
                    </td>
                </tr>
            `);
        });
    });
}

function loadGolferHistory(id){
    api('golfer_history', { id:id }, 'GET').done(function(res){
        const $tb = $('#historyBody').empty();
        if(!res || !res.ok) return;

        if(!(res.rows || []).length){
            $tb.html('<tr><td colspan="4" class="text-muted">No history</td></tr>');
            return;
        }

        (res.rows || []).forEach(function(r){
            const amt = parseFloat(r.amount || 0).toFixed(2);
            $tb.append(`
                <tr>
                    <td>${r.play_date || ''}</td>
                    <td>${escHtml(r.course || '')}</td>
                    <td>${escHtml(r.notes || '')}</td>
                    <td style="text-align:right;">$${amt}</td>
                </tr>
            `);
        });
    });
}

$(document).on('click', '#btnAddGolfer', function(){
    $('#g_id').val('');
    $('#g_first').val('');
    $('#g_last').val('');
    $('#g_email').val('');
    $('#g_phone').val('');
    $('#g_dupont_tee').val('');
    $('#g_nemours_tee').val('');
    $('#g_active').val('1');
    $('#g_total').val('0.00');
    $('#historyBody').html('<tr><td colspan="4" class="text-muted">No history</td></tr>');
    $('#mdlGolfer').modal('show');
});

$(document).on('click', '.btnGEdit', function(){
    const id = $(this).data('id');

    api('golfer_get', { id:id }, 'GET').done(function(res){
        if(!res || !res.ok || !res.row) {
            return alert((res && res.error) ? res.error : 'Golfer not found');
        }

        const row = res.row;

        $('#g_id').val(row.id);
        $('#g_first').val(row.first_name || '');
        $('#g_last').val(row.last_name || '');
        $('#g_email').val(row.email || '');
        $('#g_phone').val(row.phone || '');
        $('#g_dupont_tee').val(row.dupont_tee || '');
        $('#g_nemours_tee').val(row.nemours_tee || '');
        $('#g_active').val(String(row.active === undefined ? 1 : row.active));
        $('#g_total').val(row.total_winnings || '0.00');

        $('#historyBody').html('<tr><td colspan="4" class="text-muted">Loading...</td></tr>');
        $('#mdlGolfer').modal('show');
        loadGolferHistory(id);
    });
});

$(document).on('click', '#btnSaveGolfer', function(){
    api('golfers_save', {
        id: $('#g_id').val(),
        first_name: $('#g_first').val(),
        last_name: $('#g_last').val(),
        email: $('#g_email').val(),
        phone: $('#g_phone').val(),
        dupont_tee: $('#g_dupont_tee').val(),
        nemours_tee: $('#g_nemours_tee').val(),
        active: $('#g_active').val()
    }).done(function(res){
        if(!res || !res.ok) {
            alert((res && res.error) ? res.error : 'Save failed');
            return;
        }

        $('#mdlGolfer').modal('hide');
        loadGolfers();
    });
});

$(document).on('click', '.btnGDel', function(e){
    e.preventDefault();

    const $btn = $(this);
    const id = $btn.data('id');
    if(!confirm('Make golfer ' + id + ' inactive?')) return;

    api('golfers_delete', { id: id }, 'POST').done(function(res){
        if(!res || !res.ok){
            alert((res && res.error) ? res.error : 'Delete failed');
            return;
        }

        const $tr = $btn.closest('tr');
        $tr.find('td').eq(3).text('No');
        $tr.addClass('table-secondary');
        $btn.prop('disabled', true);
    });
});

let TEAMS_CURRENT_EVENT_ID = 0;
let TEAMS_CURRENT_TEAM_ID = 0;
let TEAMS_FK_COL = 'event_team_id';

function loadTeamsEventPick(){
    api('teams_events_pick', {}, 'GET').done(function(res){
        if(!res || !res.ok) return;

        const $sel = $('#teamsEventSel').empty();
        (res.rows || []).forEach(function(e){
            const lbl = (e.play_date ? e.play_date + ' — ' : '') + (e.course || '') + ' (ID ' + e.id + ')';
            $sel.append(`<option value="${e.id}">${escHtml(lbl)}</option>`);
        });

        if ($sel.children().length) {
            TEAMS_CURRENT_EVENT_ID = parseInt($sel.val(), 10) || 0;
            loadTeamsList();
        } else {
            TEAMS_CURRENT_EVENT_ID = 0;
            $('#teamsList').html('<div class="text-muted p-2">No events found.</div>');
            $('#teamEditor').html('<div class="text-muted">Select a team to edit.</div>');
        }
    });
}

function loadTeamsList(){
    const event_id = parseInt($('#teamsEventSel').val(), 10) || 0;
    TEAMS_CURRENT_EVENT_ID = event_id;
    TEAMS_CURRENT_TEAM_ID = 0;

    if (!event_id) {
        $('#teamsList').html('<div class="text-muted p-2">Pick an event.</div>');
        $('#teamEditor').html('<div class="text-muted">Select a team to edit.</div>');
        return;
    }

    api('teams_list_by_event', { event_id:event_id }, 'GET').done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Error');

        const $list = $('#teamsList').empty();
        if (!(res.rows || []).length) {
            $list.html('<div class="text-muted p-2">No teams for this event.</div>');
            $('#teamEditor').html('<div class="text-muted">Select a team to edit.</div>');
            return;
        }

        (res.rows || []).forEach(function(t){
            const tn = (t.team_number !== undefined && t.team_number !== null && t.team_number !== '') ? t.team_number : t.id;
            $list.append(`
                <a href="#" class="list-group-item list-group-item-action teamPick" data-team-id="${t.id}">
                    <div class="d-flex justify-content-between">
                        <div><strong>Team ${escHtml(tn)}</strong></div>
                        <div class="mono text-muted">#${t.id}</div>
                    </div>
                </a>
            `);
        });
    });
}

$(document).on('change', '#teamsEventSel', function(){
    loadTeamsList();
});

$(document).on('click', '#btnCreateTeam', function(){
    const event_id = parseInt($('#teamsEventSel').val(), 10) || 0;
    const team_number = parseInt($('#newTeamNo').val(), 10) || 0;

    if (!event_id) return alert('Pick an event.');
    if (!team_number) return alert('Enter a team number.');

    api('teams_create', { event_id:event_id, team_number:team_number }, 'POST').done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Create failed');
        $('#newTeamNo').val('');
        loadTeamsList();
    });
});

function golferOptionsHtml(golfers){
    let html = `<option value="">(select)</option>`;
    golfers.forEach(function(g){
        const name = (g.last_name || '') + ', ' + (g.first_name || '');
        html += `<option value="${g.id}">${escHtml(name)}</option>`;
    });
    return html;
}

function loadGolfersForTeamEditor(cb){
    api('golfers_list', {}, 'GET').done(function(res){
        if(!res || !res.ok) return cb([]);
        cb(res.rows || []);
    });
}

$(document).on('click', '.teamPick', function(e){
    e.preventDefault();
    const team_id = parseInt($(this).data('team-id'), 10) || 0;
    if (!team_id) return;

    TEAMS_CURRENT_TEAM_ID = team_id;

    api('teams_get', { team_id: team_id }, 'GET').done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Error');
        TEAMS_FK_COL = res.fk_col || TEAMS_FK_COL;

        loadGolfersForTeamEditor(function(golfers){
            const team = res.team || {};
            if (Number(team.scoring_version)===2) {
                const eid=Number(team.event_id), tid=Number(team.id);
                $('#teamEditor').html(Number(team.finalized)===1
                  ? `<a class="btn btn-outline-primary" href="results.php?event_id=${eid}">View finalized results</a>`
                  : `<a class="btn btn-success" href="event_entry.php?event_id=${eid}">Review / Finalize event</a> <button class="btn btn-outline-danger" id="btnDraftRemove" data-team-id="${tid}">Remove draft team</button>`);
                return;
            }
            $('#teamEditor').text('Historical teams are read only.'); return;
            const players = res.players || [];
            const opts = golferOptionsHtml(golfers);

            let html = `
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <strong>Team</strong> <span class="mono">#${team.id}</span>
                        <span class="text-muted ml-2">(Event <span class="mono">#${team.event_id}</span>)</span>
                    </div>
                    <div>
                        <button class="btn btn-sm btn-outline-danger" id="btnDeleteTeam" data-team-id="${team.id}">Delete Team</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-2">
                        <thead class="thead-light">
                            <tr>
                                <th style="min-width:220px;">Golfer</th>
                                <th style="width:90px;">Holes</th>
                                <th style="width:110px;">CTP Paid</th>
                                <th style="width:180px;">Birdies / Eagles</th>
                                <th style="width:90px;">Medal</th>
                                <th style="width:90px;">Net</th>
                                <th style="width:90px;">Points</th>
                                <th style="width:90px;">Quota</th>
                                <th style="width:90px;">Fee</th>
                                <th style="width:55px;"></th>
                            </tr>
                        </thead>
                        <tbody id="teamPlayersTbody"></tbody>
                    </table>
                </div>

                <button class="btn btn-sm btn-outline-secondary" id="btnAddPlayerRow">+ Add Player</button>
                <button class="btn btn-sm btn-primary float-right" id="btnSaveTeamPlayers" data-team-id="${team.id}">Save</button>
                <div class="clearfix"></div>
            `;

            $('#teamEditor').html(html);

            function addRow(p){
                p = p || {};
                const golfer_id = p.golfer_id || '';
                const holes = (p.holes !== undefined && p.holes !== null && p.holes !== '') ? String(p.holes) : '18';
                const ctp_paid = (p.ctp_paid !== undefined && p.ctp_paid !== null && p.ctp_paid !== '') ? String(p.ctp_paid) : '0';
                const birdies = (p.birdies !== undefined && p.birdies !== null) ? String(p.birdies) : '';
                const medal = (p.medal !== undefined) ? p.medal : '';
                const net = (p.net !== undefined) ? p.net : '';
                const points = (p.points !== undefined) ? p.points : '';
                const quota = (p.quota !== undefined) ? p.quota : '';
                const fee = (p.fee !== undefined) ? p.fee : '';

                $('#teamPlayersTbody').append(`
                    <tr>
                        <td>
                            <select class="form-control form-control-sm tp_golfer_id">
                                ${opts}
                            </select>
                        </td>
                        <td>
                            <select class="form-control form-control-sm tp_holes">
                                <option value="18">18</option>
                                <option value="9">9</option>
                            </select>
                        </td>
                        <td>
                            <select class="form-control form-control-sm tp_ctp_paid">
                                <option value="0">No</option>
                                <option value="1">Yes</option>
                            </select>
                        </td>
                        <td><input class="form-control form-control-sm tp_birdies" type="text" maxlength="50" value="${escHtml(birdies)}" placeholder="#3 #6 #7E"></td>
                        <td><input class="form-control form-control-sm tp_medal" type="number" min="0" value="${medal}"></td>
                        <td><input class="form-control form-control-sm tp_net" type="number" step="0.01" value="${net}"></td>
                        <td><input class="form-control form-control-sm tp_points" type="number" step="0.01" value="${points}"></td>
                        <td><input class="form-control form-control-sm tp_quota" type="number" step="0.01" value="${quota}"></td>
                        <td><input class="form-control form-control-sm tp_fee" type="number" step="0.01" value="${fee}"></td>
                        <td class="text-center"><button class="btn btn-sm btn-outline-danger tp_del">x</button></td>
                    </tr>
                `);

                const $tr = $('#teamPlayersTbody tr:last');
                $tr.find('.tp_golfer_id').val(String(golfer_id));
                $tr.find('.tp_holes').val(String(holes));
                $tr.find('.tp_ctp_paid').val(String(ctp_paid));
            }

            if (!players.length) {
                for (let i = 0; i < 4; i++) addRow({});
            } else {
                players.forEach(function(p){ addRow(p); });
            }
        });
    });
});

$(document).on('click', '#btnAddPlayerRow', function(e){
    e.preventDefault();
    const $tbody = $('#teamPlayersTbody');
    if (!$tbody.length) return;

    const opts = $tbody.find('select.tp_golfer_id:first').html() || '<option value="">(select)</option>';

    $tbody.append(`
        <tr>
            <td><select class="form-control form-control-sm tp_golfer_id">${opts}</select></td>
            <td>
                <select class="form-control form-control-sm tp_holes">
                    <option value="18">18</option>
                    <option value="9">9</option>
                </select>
            </td>
            <td>
                <select class="form-control form-control-sm tp_ctp_paid">
                    <option value="0">No</option>
                    <option value="1">Yes</option>
                </select>
            </td>
            <td><input class="form-control form-control-sm tp_birdies" type="text" maxlength="50" placeholder="#3 #6 #7E"></td>
            <td><input class="form-control form-control-sm tp_medal" type="number" min="0"></td>
            <td><input class="form-control form-control-sm tp_net" type="number" step="0.01"></td>
            <td><input class="form-control form-control-sm tp_points" type="number" step="0.01"></td>
            <td><input class="form-control form-control-sm tp_quota" type="number" step="0.01"></td>
            <td><input class="form-control form-control-sm tp_fee" type="number" step="0.01"></td>
            <td class="text-center"><button class="btn btn-sm btn-outline-danger tp_del">x</button></td>
        </tr>
    `);
});

$(document).on('click', '.tp_del', function(e){
    e.preventDefault();
    $(this).closest('tr').remove();
});

$(document).on('click', '#btnSaveTeamPlayers', function(){
    const team_id = parseInt($(this).data('team-id'), 10) || 0;
    if (!team_id) return;

    const rows = [];
    $('#teamPlayersTbody tr').each(function(){
        rows.push({
            golfer_id: $(this).find('.tp_golfer_id').val(),
            holes: $(this).find('.tp_holes').val(),
            ctp_paid: $(this).find('.tp_ctp_paid').val(),
            birdies: $(this).find('.tp_birdies').val(),
            medal: $(this).find('.tp_medal').val(),
            net: $(this).find('.tp_net').val(),
            points: $(this).find('.tp_points').val(),
            quota: $(this).find('.tp_quota').val(),
            fee: $(this).find('.tp_fee').val()
        });
    });

    api('teams_save_players', {
        team_id: team_id,
        players_json: JSON.stringify(rows)
    }, 'POST').done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Save failed');
        alert('Team saved.');
        loadTeamsList();
    });
});

$(document).on('click','#btnDraftRemove',function(){
    const tid=Number($(this).data('team-id'));
    if (prompt('Remove draft team and invalidate its link? Type DELETE.')!=='DELETE') return;
    api('draft_remove_team',{team_id:tid,confirm:'DELETE'}).done(function(res){
        if(!res.ok) return alert(res.error||'Remove failed');
        $('#teamEditor').empty(); loadTeamsList(); loadEvents();
    });
});

$(document).on('click', '#btnDeleteTeam', function(){
    const team_id = parseInt($(this).data('team-id'), 10) || 0;
    if (!team_id) return;

    const typed = prompt('Type DELETE to confirm deleting team ' + team_id + '.');
    if (typed !== 'DELETE') return;

    api('teams_delete', { team_id: team_id, confirm:'DELETE' }, 'POST').done(function(res){
        if(!res || !res.ok) return alert((res && res.error) ? res.error : 'Delete failed');
        $('#teamEditor').html('<div class="text-muted">Select a team to edit.</div>');
        loadTeamsList();
    });
});

$(function(){
    const tab = new URLSearchParams(window.location.search).get('tab');
    if (['events','golfers','teams'].includes(tab)) $('#tab-'+tab).tab('show');
    loadEvents();
    loadGolfers();
    loadTeamsEventPick();

    $('a[data-toggle="tab"][href="#pane-teams"]').on('shown.bs.tab', function(){
        loadTeamsEventPick();
    });
});
</script>
</body>
</html>
