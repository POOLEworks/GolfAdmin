<?php
// Common scoring, workflow queries and admin authentication.
require_once __DIR__.'/../config/bootstrap.php';
function golf_session(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_name('GolfAdmin'.substr(hash('sha256',__DIR__),0,12));
        session_start(['cookie_httponly'=>true,'cookie_secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off','cookie_samesite'=>'Lax','use_strict_mode'=>true,'use_only_cookies'=>true]);
    }
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
}
function golf_admin(): bool {
    if (empty($_SESSION['golf_admin']) || time()-(int)($_SESSION['golf_last_active']??0)>7200) {
        unset($_SESSION['golf_admin'],$_SESSION['golf_last_active']); return false;
    }
    $_SESSION['golf_last_active']=time(); return true;
}
function golf_csrf(): string {
    if (empty($_SESSION['golf_csrf'])) $_SESSION['golf_csrf']=bin2hex(random_bytes(32));
    return $_SESSION['golf_csrf'];
}
function golf_check_csrf(): bool {
    return isset($_SESSION['golf_csrf']) && is_string($_POST['csrf']??null) && hash_equals($_SESSION['golf_csrf'],$_POST['csrf']);
}
function golf_require_admin(bool $json=false): void {
    golf_session();
    if (golf_admin()) return;
    if ($json) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Admin login required.']); exit; }
    header('Location: admin.php'); exit;
}
function golf_require_reports(): void {
    golf_session();
    try { if (!empty(golf_config()['public_reports'])) return; } catch(Throwable $ignored) {}
    golf_require_admin();
}
function golf_query(mysqli $con, string $sql, string $types = '', array $args = []): mysqli_result {
    $s=$con->prepare($sql); if ($types !== '') $s->bind_param($types,...$args);
    $s->execute(); $r=$s->get_result(); $s->close(); return $r;
}
function golf_token_team(mysqli $con, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/D',$token)) return null;
    return golf_query($con,'SELECT e.*, t.id AS team_id,t.team_number,t.submitted_at FROM event_teams t JOIN events e ON e.id=t.event_id WHERE t.submission_token=?','s',[$token])->fetch_assoc() ?: null;
}
function golf_load_teams(mysqli $con, int $eventId, ?int $only = null): array {
    $sql='SELECT id,team_number,submitted_at,ctp_nominations FROM event_teams WHERE event_id=?';
    $r=$only===null?golf_query($con,$sql.' ORDER BY team_number','i',[$eventId]):golf_query($con,$sql.' AND id=?','ii',[$eventId,$only]);
    $out=[];
    while ($t=$r->fetch_assoc()) {
        $tid=(int)$t['id'];
        $p=golf_query($con,'SELECT p.*,g.first_name,g.last_name FROM event_team_players p JOIN golfers g ON g.id=p.golfer_id WHERE event_team_id=? ORDER BY p.id','i',[$tid])->fetch_all(MYSQLI_ASSOC);
        $s=golf_query($con,'SELECT front_score,back_score AS middle_score,overall_score,front_to_par,back_to_par AS middle_to_par,overall_to_par FROM event_team_scramble_scores WHERE event_team_id=?','i',[$tid])->fetch_assoc();
        $out[]=['team_number'=>(int)$t['team_number'],'submitted_at'=>$t['submitted_at'],'players'=>$p,'ctp_nominations'=>json_decode($t['ctp_nominations']??'{}',true) ?: [],'scramble'=>$s ?: null];
    }
    return $out;
}
function golf_effective_quota(float $quota, int $holes): float {
    return round($quota * $holes / 18, 1, PHP_ROUND_HALF_UP);
}
function golf_72_blind(float $points, float $quota, int $holes): array {
    if ($holes < 1 || $holes > 72) throw new InvalidArgumentException('Team holes must be between 1 and 72.');
    $missing = 72-$holes;
    $bp=round($points*$missing/$holes,2,PHP_ROUND_HALF_UP);
    $bq=round($quota*$missing/$holes,2,PHP_ROUND_HALF_UP);
    $tp=round($points+$bp,2); $tq=round($quota+$bq,2);
    return ['holes_played'=>$holes,'blind_holes'=>$missing,'blind_multiplier'=>72/$holes,'blind_points'=>$bp,'blind_quota'=>$bq,'blind_net'=>round($bp-$bq,2),'team_points'=>$tp,'team_quota'=>$tq,'team_net'=>round($tp-$tq,2)];
}
