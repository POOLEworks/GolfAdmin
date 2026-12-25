<?php
require_once __DIR__ . '/golf_workflow.php';
golf_session();
include 'connection/con.php';

header('Content-Type: application/json; charset=UTF-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$con->set_charset('utf8mb4');

function jexit(array $out, int $code = 200): void {
    global $con, $lockName;
    if (isset($con) && $con instanceof mysqli) {
        if ($code >= 400) { try { $con->rollback(); } catch (Throwable $ignored) {} }
        if (!empty($lockName)) {
            try { golf_query($con,'SELECT RELEASE_LOCK(?)','s',[$lockName]); } catch (Throwable $ignored) {}
        }
    }
    http_response_code($code);
    echo json_encode($out);
    exit;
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

function normalize_course(string $course): string { return golf_course_name($course); }

function normalize_game_type($value): string {
    $v = strtolower(trim((string)($value ?? 'stableford')));
    if ($v === 'stapleford' || $v === 'modified_stableford' || $v === 'modified-stableford') {
        return 'stableford';
    }
    return ($v === 'scramble') ? 'scramble' : 'stableford';
}

function normalize_birdies_text($value): string {
    $v = trim((string)($value ?? ''));
    $v = preg_replace('/\s+/', ' ', $v);
    return $v === '' ? '0' : $v;
}

function parse_money_or_null($value): ?float {
    if ($value === null) return null;
    $v = trim((string)$value);
    if ($v === '') return null;
    $v = str_replace(['$', ','], '', $v);
    if (!is_numeric($v)) return null;
    return round((float)$v, 2);
}

function parse_score_or_null($value): ?int {
    if ($value === null) return null;
    $v = trim((string)$value);
    if ($v === '') return null;
    if (!preg_match('/^-?\d+$/', $v)) return null;
    return (int)$v;
}

function get_ctp_holes(string $course): array { return golf_courses()[$course]["ctp_holes"] ?? []; }

function stableford_base_fee(string $holes): float {
    return golf_fee('stablefordBase');
}

function scramble_player_fee(): float {
    return golf_fee('scrambleBase');
}

function stableford_ctp_fee(bool $ctpPaid, int $madeCtpCount): float {
    if (!$ctpPaid) return 0.00;
    return round(golf_fee("ctpPerMade") * max(0, $madeCtpCount), 2);
}

function first_score_from_array(array $source, array $keys): ?int {
    foreach ($keys as $key) {
        if (array_key_exists($key, $source)) {
            $score = parse_score_or_null($source[$key]);
            if ($score !== null) return $score;
        }
    }
    return null;
}

function get_scramble_scores_from_team(array $teamData): array {
    $source = $teamData;
    if (isset($teamData['scramble']) && is_array($teamData['scramble'])) {
        $source = $teamData['scramble'];
    } elseif (isset($teamData['scramble_scores']) && is_array($teamData['scramble_scores'])) {
        $source = $teamData['scramble_scores'];
    }

    $frontScore = first_score_from_array($source, ['front_score', 'front', 'front9_score', 'front_nine_score']);
    $middleScore = first_score_from_array($source, ['middle_score', 'middle', 'back_score', 'back', 'back9_score', 'back_nine_score']);
    $overallScore = first_score_from_array($source, ['overall_score', 'overall', 'total_score', 'total']);

    if ($overallScore === null && $frontScore !== null && $middleScore !== null) {
        $overallScore = $frontScore + $middleScore;
    }

    return [
        'front_score' => $frontScore,
        'middle_score' => $middleScore,
        'overall_score' => $overallScore,
    ];
}

function calculate_scramble_to_par(int $frontScore, int $middleScore, int $overallScore, string $course): array {
    $par=golf_courses()[$course];
    return [
        'front_to_par' => $frontScore - $par["front_par"],
        'middle_to_par' => $middleScore - $par["back_par"],
        'overall_to_par' => $overallScore - $par["front_par"] - $par["back_par"],
    ];
}


function split_amount_among_golfers(array $winnerGolfers, float $pot): array {
    $winnerGolfers = array_values(array_unique(array_map('intval', $winnerGolfers)));
    if ($pot <= 0 || empty($winnerGolfers)) return [];

    $rows = [];
    $share = round($pot / count($winnerGolfers), 2);
    $distributed = 0.00;
    $lastIdx = count($winnerGolfers) - 1;
    foreach ($winnerGolfers as $idx => $gid) {
        $amt = ($idx === $lastIdx) ? round($pot - $distributed, 2) : $share;
        $distributed = round($distributed + $amt, 2);
        $rows[$gid][] = $amt;
    }
    return $rows;
}

function merge_amount_rows(array &$target, array $rows): void {
    foreach ($rows as $gid => $amounts) {
        if (!isset($target[$gid])) $target[$gid] = [];
        foreach ($amounts as $amount) {
            $target[$gid][] = round((float)$amount, 2);
        }
    }
}

try {
    // Distinguish the request and CSRF failures without exposing any token,
    // session ID, cookie value, credential, or submitted score data.
    $requestProblem = null;
    $requestMethod = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($requestMethod !== 'POST') {
        header('Allow: POST');
        $requestProblem = ['METHOD_NOT_POST', 'The save endpoint did not receive a POST request. Check whether a redirect is converting POST to GET.', 405];
    } elseif (empty($_POST)) {
        $requestProblem = ['POST_EMPTY', 'PHP received no form fields. Check for a redirect, request body filtering or PHP post_max_size.', 400];
    } elseif (!isset($_POST['csrf']) || !is_string($_POST['csrf']) || $_POST['csrf'] === '') {
        $requestProblem = ['CSRF_NOT_SENT', 'The form did not send its CSRF field. Check that the updated event_entry.php is installed.', 403];
    } elseif (session_status() !== PHP_SESSION_ACTIVE) {
        $requestProblem = ['SESSION_NOT_ACTIVE', 'PHP could not open a session. Check the PHP session configuration and error log.', 403];
    } elseif (!isset($_SESSION['golf_csrf']) || !is_string($_SESSION['golf_csrf']) || $_SESSION['golf_csrf'] === '') {
        $requestProblem = ['SESSION_TOKEN_MISSING', 'The session does not contain the form security token. Check whether the session cookie and PHP session storage persist between pages.', 403];
    } elseif (!golf_check_csrf()) {
        $requestProblem = ['CSRF_MISMATCH', 'The submitted security token does not match the current session. Check for a cached form or a changed session.', 403];
    }
    if ($requestProblem !== null) {
        [$reason, $message, $status] = $requestProblem;
        error_log('GolfAdmin request validation: ' . $reason);
        jexit([
            'ok' => false,
            'error' => $message,
            'reason' => $reason,
            'diagnostic_version' => 'request-v2',
        ], $status);
    }
    $token = (string)($_POST['token'] ?? '');
    $teamMode = $token !== '';
    $issueLink = ($_POST['action'] ?? '') === 'issue_link';
    if (!$teamMode && !golf_admin()) jexit(['ok'=>false,'error'=>'Admin login required.'],403);
    if ($teamMode && $issueLink) jexit(['ok'=>false,'error'=>'Not allowed.'],403);
    // Detect an incomplete migration before creating or modifying an event.
    $requiredSchema = [
        'events' => ['scoring_version','finalized','score_revision'],
        'event_teams' => ['submission_token','submitted_at','ctp_nominations'],
        'event_team_players' => ['quota_18'],
    ];
    $missingSchema = [];
    foreach ($requiredSchema as $table => $requiredColumns) {
        $actualColumns = table_cols($con, $table);
        foreach (array_diff($requiredColumns, $actualColumns) as $column) {
            $missingSchema[] = $table . '.' . $column;
        }
    }
    if ($missingSchema) {
        error_log('GolfAdmin save: missing migration columns: ' . implode(', ', $missingSchema));
        jexit([
            'ok' => false,
            'error' => (!$teamMode && golf_admin())
                ? 'Database migrations are incomplete. Missing columns: ' . implode(', ', $missingSchema)
                : 'The administrator needs to finish a database upgrade before scores can be saved.',
        ], 500);
    }

    $linked = $teamMode ? golf_token_team($con,$token) : null;
    if ($teamMode && !$linked) jexit(['ok'=>false,'error'=>'Invalid team link.'],404);
    $play_date = $teamMode ? $linked['play_date'] : trim((string)($_POST['play_date'] ?? ''));
    $course = $teamMode ? $linked['course'] : normalize_course((string)($_POST['course'] ?? ''));
    $game_type = $teamMode ? $linked['game_type'] : normalize_game_type($_POST['game_type'] ?? 'stableford');
    $ctp_played = $teamMode ? (int)$linked['ctp_played'] : (int)(($_POST['ctp_played'] ?? 0) == 1);
    if ($game_type === 'scramble') $ctp_played=0;
    $notes = $teamMode ? (string)$linked['notes'] : trim((string)($_POST['notes'] ?? ''));
    $teams = $_POST['teams'] ?? [];
    $ctpPosted = $teamMode ? [] : ($_POST['ctp_winners'] ?? []);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d',$play_date);
    if (!$date || $date->format('Y-m-d') !== $play_date || !in_array($course,golf_course_names(),true)) {
        jexit(['ok'=>false,'error'=>'Select a valid date and course.'],400);
    }
    if (!$issueLink && (!is_array($teams) || !$teams)) jexit(['ok'=>false,'error'=>'No teams posted.'],400);
    if ($teamMode && (count($teams)!==1 || !isset($teams[(int)$linked['team_number']]))) jexit(['ok'=>false,'error'=>'Only your assigned team may be submitted.'],403);

    // Serialize all app writes to the same date/course, including draft creation.
    $lockName=golf_write_lock_name();
    $lock=golf_query($con,'SELECT GET_LOCK(?,10) AS acquired','s',[$lockName])->fetch_assoc();
    if ((int)$lock['acquired']!==1) throw new RuntimeException('Event is busy. Please retry.');
    $con->begin_transaction();
    $closed=$con->query("SELECT MAX(play_date) AS d FROM events WHERE finalized=1 AND course='End of Season'")->fetch_assoc()['d'];
    if ($closed!==null && $play_date<=$closed) throw new RuntimeException('This date is in a closed season. Enter a later date.');
    $matches=golf_query($con,'SELECT * FROM events WHERE play_date=? AND course=? FOR UPDATE','ss',[$play_date,$course])->fetch_all(MYSQLI_ASSOC);
    if (count($matches)>1) throw new RuntimeException('Multiple events match this date/course. Resolve them before continuing.');
    $event=$matches[0] ?? null;
    if ($teamMode && (!$event || (int)$event['id'] !== (int)$linked['id'])) throw new RuntimeException('Team link no longer exists.');
    if ($event && ((int)$event['scoring_version']!==2 || (int)$event['finalized']!==0)) throw new RuntimeException('This event is historical or finalized. It cannot be changed with this form.');
    if ($event && ($event['game_type']!==$game_type || (int)$event['ctp_played']!==$ctp_played)) throw new RuntimeException('Game and CTP settings are locked for this draft.');
    if (!$event) {
        $stmt=$con->prepare('INSERT INTO events (play_date,course,game_type,ctp_played,notes,scoring_version,finalized) VALUES (?,?,?,?,?,2,0)');
        $stmt->bind_param('sssis',$play_date,$course,$game_type,$ctp_played,$notes);
        $stmt->execute(); $event_id=(int)$stmt->insert_id; $stmt->close();
        $event=['id'=>$event_id,'score_revision'=>0];
    } else $event_id=(int)$event['id'];
    if (!$teamMode && !$issueLink) {
        $later=golf_query($con,'SELECT id FROM events WHERE finalized=1 AND (play_date>? OR (play_date=? AND id>?)) LIMIT 1','ssi',[$play_date,$play_date,$event_id])->fetch_assoc();
        if ($later) throw new RuntimeException('A later event has already been finalized. Finalize events in date and event ID order to protect running balances.');
    }
    if ($teamMode && !golf_token_team($con,$token)) throw new RuntimeException('Team link was removed.');
    $registered=[];
    $r=golf_query($con,'SELECT id,team_number,submission_token,submitted_at FROM event_teams WHERE event_id=? FOR UPDATE','i',[$event_id]);
    while ($t=$r->fetch_assoc()) {
        $n=(int)$t['team_number'];
        if (isset($registered[$n])) throw new RuntimeException('Duplicate team number in event.');
        $registered[$n]=$t;
    }
    if ($issueLink) {
        $n=filter_var($_POST['team_number']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($n===false) throw new RuntimeException('Invalid team number.');
        if (isset($registered[$n])) {
            $tid=(int)$registered[$n]['id']; $linkToken=$registered[$n]['submission_token'];
            if (!$linkToken) {
                $linkToken=bin2hex(random_bytes(32));
                $stmt=$con->prepare('UPDATE event_teams SET submission_token=? WHERE id=?');
                $stmt->bind_param('si',$linkToken,$tid); $stmt->execute(); $stmt->close();
            }
        } else {
            $linkToken=bin2hex(random_bytes(32));
            $stmt=$con->prepare('INSERT INTO event_teams (event_id,team_number,emailed,submission_token) VALUES (?,?,0,?)');
            $stmt->bind_param('iis',$event_id,$n,$linkToken); $stmt->execute(); $stmt->close();
            $con->query("UPDATE events SET score_revision=score_revision+1 WHERE id=$event_id");
        }
        $rev=(int)golf_query($con,'SELECT score_revision FROM events WHERE id=?','i',[$event_id])->fetch_assoc()['score_revision'];
        $con->commit();
        jexit(['ok'=>true,'event_id'=>$event_id,'revision'=>$rev,'path'=>'event_entry.php?token='.$linkToken]);
    }
    if ($teamMode) {
        $n=(int)$linked['team_number'];
        if (!isset($registered[$n]) || !hash_equals((string)$registered[$n]['submission_token'],$token)) throw new RuntimeException('Team link is no longer valid.');
    } else {
        $postedId=(int)($_POST['event_id']??0);
        if ($registered && ($postedId!==$event_id || (int)($_POST['revision']??-1)!==(int)$event['score_revision'])) throw new RuntimeException('The event changed. Reopen the draft from Admin to load the latest submissions.');
        foreach ($registered as $n=>$t) if (!isset($teams[$n])) throw new RuntimeException("Team $n is registered but missing from this form. Reload the draft.");
    }
    // Validate first, including duplicates across independently submitted teams.
    $seen=[]; $ctpEligible=[];
    if ($teamMode) {
        $r=golf_query($con,'SELECT p.golfer_id FROM event_team_players p JOIN event_teams t ON t.id=p.event_team_id WHERE t.event_id=? AND t.id<>?','ii',[$event_id,(int)$linked['team_id']]);
        while ($r1=$r->fetch_assoc()) $seen[(int)$r1['golfer_id']]=true;
    }
    $teamNominations=[];
    $nominationHoles=$game_type==='stableford' && $ctp_played ? get_ctp_holes($course) : [];
    $validTees=array_column(golf_query($con,'SELECT tee_name FROM tees WHERE course=?','s',[$course])->fetch_all(MYSQLI_ASSOC),'tee_name');
    foreach ($teams as $n=>$teamData) {
        if ((int)$n<=0 || !is_array($teamData) || !is_array($teamData['players']??null)) throw new RuntimeException('Invalid team.');
        $count=0; $eligible=[];
        foreach ($teamData['players'] as $p) {
            $gid=(int)($p['golfer_id']??0); if (!$gid) continue;
            $count++;
            if ((int)($p['ctp_paid']??0)===1) { $eligible[$gid]=true; $ctpEligible[$gid]=true; }
            if (isset($seen[$gid])) throw new RuntimeException('A golfer appears on more than one row/team.');
            $seen[$gid]=true;
            if (!in_array((string)($p['tee_used']??''),$validTees,true)) throw new RuntimeException("Team $n: invalid tee.");
            if (filter_var($p['holes']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>18]])===false) throw new RuntimeException("Team $n: holes must be a whole number from 1 to 18.");
            if ($game_type==='stableford') {
                foreach (['quota','points'] as $field) {
                    if (!isset($p[$field]) || !is_numeric($p[$field]) || !is_finite((float)$p[$field]) || (float)$p[$field]<0 || (float)$p[$field]>9999.99) throw new RuntimeException("Team $n: invalid $field.");
                }
            }
        }
        $nominations=$teamData['ctp_nominations']??[];
        if (!is_array($nominations)) throw new RuntimeException('Invalid CTP nominations.');
        $teamNominations[(int)$n]=[];
        foreach ($nominations as $hole=>$value) {
            if ($value === '' || $value === '0') continue;
            $gid=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($gid===false || !in_array((int)$hole,$nominationHoles,true) || !isset($eligible[$gid])) {
                throw new RuntimeException("Team $n: CTP nominees must be CTP participants on that team and on a valid hole.");
            }
            $teamNominations[(int)$n][(int)$hole]=$gid;
        }
        if ($count<2 || $count>4) throw new RuntimeException("Team $n must have 2–4 golfers.");
    }
    if (!$teamMode) {
        $stmt=$con->prepare('UPDATE events SET notes=? WHERE id=?');
        $stmt->bind_param('si',$notes,$event_id); $stmt->execute(); $stmt->close();
    }
    $eventCols = table_cols($con, 'events');
    $hasGameTypeCol = in_array('game_type', $eventCols, true);
    $hasScrambleScoresTable = table_exists($con, 'event_team_scramble_scores');
    $scrambleScoreCols = $hasScrambleScoresTable ? table_cols($con, 'event_team_scramble_scores') : [];
    $scrambleSecondScoreCol = in_array('middle_score', $scrambleScoreCols, true) ? 'middle_score' : (in_array('back_score', $scrambleScoreCols, true) ? 'back_score' : null);
    $scrambleSecondToParCol = in_array('middle_to_par', $scrambleScoreCols, true) ? 'middle_to_par' : (in_array('back_to_par', $scrambleScoreCols, true) ? 'back_to_par' : null);

    if ($game_type === 'scramble') {
        $ctp_played = 0;
        if (!$hasGameTypeCol) {
            jexit(['ok' => false, 'error' => 'Scramble events require events.game_type. Run the game_type migration first.'], 500);
        }
        if (!$hasScrambleScoresTable) {
            jexit(['ok' => false, 'error' => 'Scramble events require event_team_scramble_scores.'], 500);
        }
        foreach (['event_team_id', 'front_score', 'overall_score', 'front_to_par', 'overall_to_par'] as $col) {
            if (!in_array($col, $scrambleScoreCols, true)) {
                jexit(['ok' => false, 'error' => 'Scramble scores table missing required column: ' . $col], 500);
            }
        }
        if ($scrambleSecondScoreCol === null || $scrambleSecondToParCol === null) {
            jexit(['ok' => false, 'error' => 'Scramble scores table needs middle/back score and to-par columns.'], 500);
        }
    }

    $etpCols = table_cols($con, 'event_team_players');
    $hasHolesCol = in_array('holes', $etpCols, true);
    $hasFeeCol = in_array('fee', $etpCols, true);
    $hasTeamTotalsTable = table_exists($con, 'golfer_event_totals');
    $hasAuditedTotalsTable = table_exists($con, 'golfer_audited_totals');

    $ctpHoles = ($game_type === 'stableford' && $ctp_played === 1) ? get_ctp_holes($course) : [];
    $madeCtpCount = 0;
    $finalCtpSelections = [];
    foreach ($ctpHoles as $hole) {
        $gid=(int)($ctpPosted[$hole]??0);
        if ($gid && !isset($ctpEligible[$gid])) throw new RuntimeException('CTP winner must be a golfer who entered CTP in this event.');
        $finalCtpSelections[$hole]=$gid>0?$gid:null;
        if ($gid>0) $madeCtpCount++;
    }
    if (!in_array('quota_18',$etpCols,true)) throw new RuntimeException('The database is missing quota_18. Verify the installation.');
    $stmtTeam = $con->prepare('INSERT INTO event_teams (event_id, team_number, emailed) VALUES (?,?,0)');
    $stmtScramble = null;
    if ($game_type === 'scramble') {
        $stmtScramble = $con->prepare(
            'INSERT INTO event_team_scramble_scores (`event_team_id`, `front_score`, `' . $scrambleSecondScoreCol . '`, `overall_score`, `front_to_par`, `' . $scrambleSecondToParCol . '`, `overall_to_par`) VALUES (?,?,?,?,?,?,?)'
        );
    }

    $insertCols = ['event_team_id', 'golfer_id'];
    $insertTypes = 'ii';
    $dynamicOrder = [];
    foreach (['holes'=>'s','tee_used'=>'s','quota_18'=>'d','quota'=>'d','points'=>'d','net'=>'d','medal'=>'i','birdies'=>'s','ctp_paid'=>'i','fee'=>'d'] as $col => $type) {
        if (in_array($col, $etpCols, true)) {
            $insertCols[] = $col;
            $insertTypes .= $type;
            $dynamicOrder[] = $col;
        }
    }
    $placeholders = implode(',', array_fill(0, count($insertCols), '?'));
    $sqlPlayer = 'INSERT INTO event_team_players (`' . implode('`,`', $insertCols) . '`) VALUES (' . $placeholders . ')';
    $stmtPlayer = $con->prepare($sqlPlayer);

    $playersByGolfer = [];
    $submittedScrambleScores = [];

    foreach ($teams as $teamNumber => $teamData) {
        $team_no = (int)$teamNumber;
        if ($team_no <= 0) continue;

        if (isset($registered[$team_no])) {
            $event_team_id=(int)$registered[$team_no]['id'];
            $con->query("DELETE FROM event_team_players WHERE event_team_id=$event_team_id");
            $con->query("DELETE FROM event_team_scramble_scores WHERE event_team_id=$event_team_id");
        } else {
            $stmtTeam->bind_param('ii', $event_id, $team_no);
            $stmtTeam->execute();
            $event_team_id = (int)$stmtTeam->insert_id;
        }
        $con->query("UPDATE event_teams SET submitted_at=NOW() WHERE id=$event_team_id");
        $nominationJson=json_encode((object)$teamNominations[$team_no], JSON_THROW_ON_ERROR);
        $stmtNom=$con->prepare('UPDATE event_teams SET ctp_nominations=? WHERE id=?');
        $stmtNom->bind_param('si',$nominationJson,$event_team_id);
        $stmtNom->execute(); $stmtNom->close();


        if ($game_type === 'scramble') {
            $scrambleScores = get_scramble_scores_from_team(is_array($teamData) ? $teamData : []);
            $frontScore = $scrambleScores['front_score'];
            $middleScore = $scrambleScores['middle_score'];
            $overallScore = $scrambleScores['overall_score'];
            if ($frontScore === null || $middleScore === null || $overallScore === null || $frontScore < 1 || $middleScore < 1 || $overallScore !== $frontScore + $middleScore) {
                jexit(['ok' => false, 'error' => 'Scramble requires valid front and back/middle scores adding to the overall score for Team ' . $team_no . '.'], 400);
            }
            $toPar = calculate_scramble_to_par($frontScore, $middleScore, $overallScore, $course);
            $submittedScrambleScores[$team_no] = [
                'event_team_id' => $event_team_id,
                'front_score' => $frontScore,
                'middle_score' => $middleScore,
                'overall_score' => $overallScore,
                'front_to_par' => $toPar['front_to_par'],
                'middle_to_par' => $toPar['middle_to_par'],
                'overall_to_par' => $toPar['overall_to_par'],
            ];
            $stmtScramble->bind_param(
                'iiiiiii',
                $event_team_id,
                $frontScore,
                $middleScore,
                $overallScore,
                $toPar['front_to_par'],
                $toPar['middle_to_par'],
                $toPar['overall_to_par']
            );
            $stmtScramble->execute();
        }

        $players = $teamData['players'] ?? [];
        if (!is_array($players)) $players = [];

        foreach ($players as $p) {
            $golfer_id = isset($p['golfer_id']) ? (int)$p['golfer_id'] : 0;
            if ($golfer_id <= 0) continue;

            $holes = (string)(int)$p['holes'];
            $tee_used = trim((string)($p['tee_used'] ?? ''));
            $quotaRaw = (isset($p['quota']) && $p['quota'] !== '') ? round((float)$p['quota'], 2) : 0.00;
            $pointsRaw = (isset($p['points']) && $p['points'] !== '') ? round((float)$p['points'], 2) : 0.00;
            $pointsEffective = ($game_type === 'stableford') ? $pointsRaw : 0.00;
            $quota = ($game_type === 'stableford') ? golf_effective_quota($quotaRaw, (int)$holes) : 0.00;
            $points = ($game_type === 'stableford') ? $pointsEffective : 0.00;
            $net = ($game_type === 'stableford') ? round($points - $quota, 2) : 0.00;
            $medal = (isset($p['medal']) && $p['medal'] !== '') ? (int)$p['medal'] : 0;
            $birdies = normalize_birdies_text($p['birdies'] ?? '0');
            $ctp_paid = ($game_type === 'stableford' && $ctp_played === 1 && (int)($p['ctp_paid'] ?? 0) === 1) ? 1 : 0;
            $feeBase = ($game_type === 'scramble') ? scramble_player_fee() : stableford_base_fee($holes);
            $feeCtp = ($game_type === 'stableford' && $ctp_played === 1) ? stableford_ctp_fee($ctp_paid === 1, $madeCtpCount) : 0.00;
            $fee = round($feeBase + $feeCtp, 2);
            $auditedTotal = null;

            $playersByGolfer[$golfer_id] = [
                'golfer_id' => $golfer_id,
                'team_number' => $team_no,
                'event_team_id' => $event_team_id,
                'holes' => $holes,
                'tee_used' => $tee_used,
                'quota' => $quota,
                'points' => $points,
                'net' => $net,
                'medal' => $medal,
                'birdies' => $birdies,
                'ctp_paid' => $ctp_paid,
                'fee_base' => $feeBase,
                'fee_ctp' => $feeCtp,
                'fee' => $fee,
                'audited_total' => $auditedTotal,
            ];

            $vals = [$event_team_id, $golfer_id];
            foreach ($dynamicOrder as $col) {
                switch ($col) {
                    case 'holes':    $vals[] = $holes; break;
                    case 'tee_used': $vals[] = $tee_used; break;
                    case 'quota_18': $vals[] = $game_type === 'stableford' ? $quotaRaw : null; break;
                    case 'quota':    $vals[] = $quota; break;
                    case 'points':   $vals[] = $points; break;
                    case 'net':      $vals[] = $net; break;
                    case 'medal':    $vals[] = $medal; break;
                    case 'birdies':  $vals[] = $birdies; break;
                    case 'ctp_paid': $vals[] = $ctp_paid; break;
                    case 'fee':      $vals[] = $fee; break;
                }
            }
            $stmtPlayer->bind_param($insertTypes, ...$vals);
            $stmtPlayer->execute();
        }
    }

    $stmtTeam->close();
    $stmtPlayer->close();
    if ($stmtScramble) $stmtScramble->close();

    if ($teamMode) {
        $con->query("UPDATE events SET score_revision=score_revision+1 WHERE id=$event_id");
        $con->commit();
        jexit(['ok'=>true,'event_id'=>$event_id,'report_url'=>'team_confirmation.php?token='.$token,'message'=>'Team saved; event not finalized.']);
    }
    // All registered teams were included and validated above, so finalization
    // can use the existing payout engine. No blind golfer is ever inserted.
    $con->query('DELETE FROM winnings WHERE event_id = ' . (int)$event_id);
    $con->query('DELETE FROM ctp_winners WHERE event_id = ' . (int)$event_id);
    if ($hasTeamTotalsTable) {
        $con->query('DELETE FROM golfer_event_totals WHERE event_id = ' . (int)$event_id);
    }

    $selectCols = ['et.team_number', 'et.id AS event_team_id', 'p.golfer_id', 'p.quota', 'p.points', 'p.net', 'p.ctp_paid'];
    if ($hasHolesCol) $selectCols[] = 'p.holes';
    if ($hasFeeCol) $selectCols[] = 'p.fee';

    $sqlReload = 'SELECT ' . implode(', ', $selectCols) . ' FROM event_teams et JOIN event_team_players p ON p.event_team_id = et.id WHERE et.event_id = ? ORDER BY et.team_number ASC, p.id ASC';
    $stmt = $con->prepare($sqlReload);
    $stmt->bind_param('i', $event_id);
    $stmt->execute();
    $res = $stmt->get_result();

    $teamsData = [];
    $playersNow = [];
    while ($row = $res->fetch_assoc()) {
        $gid = (int)$row['golfer_id'];
        $teamNo = (int)$row['team_number'];
        $holes = $hasHolesCol ? (string)$row['holes'] : (($playersByGolfer[$gid]['holes'] ?? '18'));
        $ctpPaid = (int)$row['ctp_paid'] === 1;
        $feeBase = ($game_type === 'scramble') ? scramble_player_fee() : stableford_base_fee($holes);
        $feeCtp = ($game_type === 'stableford' && $ctp_played === 1) ? stableford_ctp_fee($ctpPaid, $madeCtpCount) : 0.00;
        $computedFee = round($feeBase + $feeCtp, 2);
        $fee = $computedFee;
        if ($hasFeeCol) {
            $tid=(int)$row['event_team_id'];
            $con->query('UPDATE event_team_players SET fee=' . $fee . ' WHERE event_team_id=' . $tid . ' AND golfer_id=' . $gid);
        }

        $playersNow[$gid] = [
            'golfer_id' => $gid,
            'team_number' => $teamNo,
            'event_team_id' => (int)$row['event_team_id'],
            'holes' => $holes,
            'quota' => round((float)$row['quota'], 2),
            'points' => round((float)$row['points'], 2),
            'net' => round((float)$row['net'], 2),
            'ctp_paid' => $ctpPaid,
            'fee_base' => $feeBase,
            'fee_ctp' => $feeCtp,
            'fee' => $fee,
            'audited_total' => $playersByGolfer[$gid]['audited_total'] ?? null,
        ];

        if (!isset($teamsData[$teamNo])) {
            $teamsData[$teamNo] = [
                'team_number' => $teamNo,
                'players' => [],
                'points_sum' => 0.0,
                'quota_sum' => 0.0,
                'effective_count' => 0.0,
                'holes_played' => 0,
                'count' => 0,
                'team_net' => 0.0,
            ];
        }
        $teamsData[$teamNo]['players'][] = $gid;
        $teamsData[$teamNo]['points_sum'] += (float)$row['points'];
        $teamsData[$teamNo]['quota_sum'] += (float)$row['quota'];
        $teamsData[$teamNo]['effective_count'] += (int)$holes/18;
        $teamsData[$teamNo]['holes_played'] += (int)$holes;
        $teamsData[$teamNo]['count']++;
    }
    $stmt->close();

    foreach ($finalCtpSelections as $gid) {
        if ($gid !== null && empty($playersNow[$gid]['ctp_paid'])) throw new RuntimeException('Every CTP winner must be entered in CTP.');
    }
    if ($game_type === 'scramble') {
        foreach ($submittedScrambleScores as $teamNo => $s) {
            if (!isset($teamsData[$teamNo])) continue;
            $teamsData[$teamNo]['front_score'] = $s['front_score'];
            $teamsData[$teamNo]['middle_score'] = $s['middle_score'];
            $teamsData[$teamNo]['overall_score'] = $s['overall_score'];
            $teamsData[$teamNo]['front_to_par'] = $s['front_to_par'];
            $teamsData[$teamNo]['middle_to_par'] = $s['middle_to_par'];
            $teamsData[$teamNo]['overall_to_par'] = $s['overall_to_par'];
        }
    } else {
        foreach ($teamsData as &$teamRef) {
            $blind = golf_72_blind($teamRef['points_sum'],$teamRef['quota_sum'],$teamRef['holes_played']);

            $teamRef['blind_points'] = $blind['blind_points'];
            $teamRef['blind_quota'] = $blind['blind_quota'];
            $teamRef['blind_net'] = $blind['blind_net'];
            $teamRef['team_net'] = $blind['team_net'];
        }
        unset($teamRef);
    }

    $playerEventAmounts = [];
    foreach ($playersNow as $gid => $player) {
        $playerEventAmounts[$gid] = [-1 * round($player['fee'], 2)];
    }

    if (!empty($teamsData)) {
        if ($game_type === 'scramble') {
            $totalPot = 0.0;
            foreach ($playersNow as $player) $totalPot += (float)$player['fee'];
            $categoryPot = round($totalPot / 3, 2);
            $pots = [
                'front_to_par' => $categoryPot,
                'middle_to_par' => $categoryPot,
                'overall_to_par' => round($totalPot - ($categoryPot * 2), 2),
            ];

            // If the same golfers win multiple scramble categories, combine those pots first.
            // That avoids penny drift such as 3.33/3.33/3.34 being applied three separate times
            // when the same winning team swept Front, Back, and Overall.
            $potByWinnerSet = [];
            foreach ($pots as $metric => $pot) {
                $bestScore = null;
                $winningGolfers = [];
                foreach ($teamsData as $teamNo => $teamInfo) {
                    if (!array_key_exists($metric, $teamInfo)) continue;
                    $score = (float)$teamInfo[$metric];
                    if ($bestScore === null || $score < $bestScore) {
                        $bestScore = $score;
                        $winningGolfers = $teamInfo['players'];
                    } elseif (abs($score - $bestScore) < 0.00001) {
                        $winningGolfers = array_merge($winningGolfers, $teamInfo['players']);
                    }
                }
                $winningGolfers = array_values(array_unique(array_map('intval', $winningGolfers)));
                sort($winningGolfers, SORT_NUMERIC);
                if (empty($winningGolfers)) continue;
                $winnerKey = implode(',', $winningGolfers);
                if (!isset($potByWinnerSet[$winnerKey])) {
                    $potByWinnerSet[$winnerKey] = [
                        'golfers' => $winningGolfers,
                        'pot' => 0.0,
                    ];
                }
                $potByWinnerSet[$winnerKey]['pot'] = round($potByWinnerSet[$winnerKey]['pot'] + $pot, 2);
            }

            foreach ($potByWinnerSet as $winnerSet) {
                merge_amount_rows($playerEventAmounts, split_amount_among_golfers($winnerSet['golfers'], (float)$winnerSet['pot']));
            }
        } else {
            $bestNet = null;
            $winningTeamNumbers = [];
            $teamPot = 0.0;
            foreach ($playersNow as $player) $teamPot += (float)$player['fee_base'];
            foreach ($teamsData as $teamNo => $teamInfo) {
                if ($bestNet === null || $teamInfo['team_net'] > $bestNet) {
                    $bestNet = $teamInfo['team_net'];
                    $winningTeamNumbers = [$teamNo];
                } elseif (abs($teamInfo['team_net'] - $bestNet) < 0.00001) {
                    $winningTeamNumbers[] = $teamNo;
                }
            }
            $winningGolfers = [];
            foreach ($winningTeamNumbers as $teamNo) {
                foreach ($teamsData[$teamNo]['players'] as $gid) $winningGolfers[] = $gid;
            }
            merge_amount_rows($playerEventAmounts, split_amount_among_golfers($winningGolfers, $teamPot));
        }
    }

    if ($game_type === 'stableford' && $ctp_played === 1) {
        $ctpPool = 0.0;
        foreach ($playersNow as $player) $ctpPool += (float)$player['fee_ctp'];

        $madeSelections = [];
        foreach ($ctpHoles as $hole) {
            $gid = $finalCtpSelections[$hole] ?? null;
            if ($gid !== null && $gid > 0) $madeSelections[$hole] = (int)$gid;
        }
        $madeCount = count($madeSelections);
        $prizePerHole = ($madeCount > 0) ? round($ctpPool / $madeCount, 2) : 0.00;

        $stmtInsCtp = $con->prepare('INSERT INTO ctp_winners (event_id, hole_number, golfer_id, prize) VALUES (?,?,?,?)');
        foreach ($ctpHoles as $hole) {
            $gid = $finalCtpSelections[$hole] ?? null;
            $holePrize = ($madeCount > 0 && $gid !== null && $gid > 0) ? $prizePerHole : 0.00;
            if ($gid === null || $gid <= 0) {
                $nullGid = null;
                $stmtInsCtp->bind_param('iiid', $event_id, $hole, $nullGid, $holePrize);
            } else {
                $stmtInsCtp->bind_param('iiid', $event_id, $hole, $gid, $holePrize);
            }
            $stmtInsCtp->execute();
        }
        $stmtInsCtp->close();

        if ($madeCount > 0 && $ctpPool > 0) {
            $sumAssigned = round($prizePerHole * $madeCount, 2);
            $delta = round($ctpPool - $sumAssigned, 2);
            if (abs($delta) >= 0.009) {
                $lastWinnerHole = array_key_last($madeSelections);
                $stmtFix = $con->prepare('UPDATE ctp_winners SET prize = ROUND(prize + ?, 2) WHERE event_id = ? AND hole_number = ?');
                $stmtFix->bind_param('dii', $delta, $event_id, $lastWinnerHole);
                $stmtFix->execute();
                $stmtFix->close();
            }

            $stmtRead = $con->prepare('SELECT golfer_id, prize FROM ctp_winners WHERE event_id = ? AND golfer_id IS NOT NULL');
            $stmtRead->bind_param('i', $event_id);
            $stmtRead->execute();
            $res = $stmtRead->get_result();
            while ($row = $res->fetch_assoc()) {
                $gid = (int)$row['golfer_id'];
                $playerEventAmounts[$gid][] = round((float)$row['prize'], 2);
            }
            $stmtRead->close();
        }
    }

    $stmtWin = $con->prepare('INSERT INTO winnings (event_id, golfer_id, amount) VALUES (?,?,?)');
    foreach ($playerEventAmounts as $gid => $rows) {
        foreach ($rows as $amount) {
            $amount = round((float)$amount, 2);
            if (abs($amount) < 0.00001) continue;
            $stmtWin->bind_param('iid', $event_id, $gid, $amount);
            $stmtWin->execute();
        }
    }
    $stmtWin->close();

    if ($hasTeamTotalsTable) {
        $stmtPrev = $con->prepare(
            'SELECT gt.total_winnings
             FROM golfer_event_totals gt
             JOIN events e ON e.id = gt.event_id
             WHERE gt.golfer_id = ? AND e.finalized=1
               AND (e.play_date < ? OR (e.play_date = ? AND e.id < ?))
             ORDER BY e.play_date DESC, e.id DESC, gt.id DESC
             LIMIT 1'
        );
        $stmtUp = $con->prepare(
            'INSERT INTO golfer_event_totals (event_id, golfer_id, total_winnings, notes)
             VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE
               total_winnings = VALUES(total_winnings),
               notes = VALUES(notes),
               updated_at = CURRENT_TIMESTAMP'
        );

        foreach ($playerEventAmounts as $gid => $rows) {
            $eventNet = round(array_sum($rows), 2);
            $manualTotal = $playersNow[$gid]['audited_total'] ?? null;
            if ($manualTotal !== null) {
                $runningTotal = round($manualTotal, 2);
                $note = 'Manual event total entered on save';
            } else {
                $stmtPrev->bind_param('issi', $gid, $play_date, $play_date, $event_id);
                $stmtPrev->execute();
                $resPrev = $stmtPrev->get_result();
                $prevTotal = 0.00;
                if ($prevRow = $resPrev->fetch_assoc()) {
                    $prevTotal = round((float)$prevRow['total_winnings'], 2);
                }
                $runningTotal = round($prevTotal + $eventNet, 2);
                $note = 'Auto-updated from save_event.php';
            }
            $stmtUp->bind_param('iids', $event_id, $gid, $runningTotal, $note);
            $stmtUp->execute();
        }

        $stmtPrev->close();
        $stmtUp->close();
    }

    if ($hasAuditedTotalsTable && !empty($playersNow)) {
        $stmtAudit = $con->prepare(
            'INSERT INTO golfer_audited_totals (golfer_id, audited_total, source_note)
             SELECT g.id, ROUND(COALESCE(SUM(w.amount), 0), 2), ?
             FROM golfers g
             LEFT JOIN winnings w ON w.golfer_id = g.id
             WHERE g.id = ?
             GROUP BY g.id
             ON DUPLICATE KEY UPDATE
               audited_total = VALUES(audited_total),
               source_note = VALUES(source_note),
               updated_at = CURRENT_TIMESTAMP'
        );
        $sourceNote = 'Synced from save_event.php';
        foreach (array_keys($playersNow) as $gid) {
            $stmtAudit->bind_param('si', $sourceNote, $gid);
            $stmtAudit->execute();
        }
        $stmtAudit->close();
    }

    $con->query("UPDATE events SET finalized=1, score_revision=score_revision+1 WHERE id=$event_id");
    $con->commit();

    jexit([
        'ok' => true,
        'event_id' => $event_id,
        'report_url' => 'results.php?event_id=' . $event_id,
        'message' => 'Event saved.',
        'meta' => [
            'game_type' => $game_type,
            'made_ctp_count' => $madeCtpCount,
            'stored_holes' => $hasHolesCol,
            'stored_fee' => $hasFeeCol,
        ],
    ]);
} catch (Throwable $e) {
    error_log('GolfAdmin save: '.$e->getMessage());
    if (isset($con) && $con instanceof mysqli) {
        try { $con->rollback(); } catch (Throwable $rollbackError) {}
    }
    // Full SQL diagnostics are available only in an authenticated administrator
    // submission with a valid CSRF token, never through a team link.
    $adminDiagnostic = isset($teamMode) && !$teamMode && golf_admin() && golf_check_csrf();
    $out = [
        'ok' => false,
        'error' => $e instanceof mysqli_sql_exception && !$adminDiagnostic
            ? 'Database error. Please contact the administrator.'
            : $e->getMessage(),
    ];
    if ($adminDiagnostic) {
        $out['code'] = $e->getCode();
        $out['file'] = basename($e->getFile());
        $out['line'] = $e->getLine();
    }
    jexit($out, 500);
}
