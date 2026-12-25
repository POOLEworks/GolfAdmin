<?php
require_once __DIR__ . '/golf_workflow.php';
golf_session();
include 'connection/con.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$con->set_charset('utf8mb4');
function h($s){ return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
$token = (string)($_GET['token'] ?? '');
$linked = null;
$event = null;
if ($token !== '') {
    $linked = golf_token_team($con,$token);
    if (!$linked) { http_response_code(404); exit('Invalid team link.'); }
    if ((int)$linked['finalized']===1) { header('Location: team_confirmation.php?token='.$token); exit; }
    $event=$linked;
} else {
    golf_require_admin();
    if (isset($_GET['event_id'])) {
        $event=golf_query($con,'SELECT * FROM events WHERE id=?','i',[(int)$_GET['event_id']])->fetch_assoc();
        if (!$event || (int)$event['finalized']===1 || (int)$event['scoring_version']!==2) { http_response_code(400); exit('Select an open 72-hole draft from Admin.'); }
    }
}
$pre_team_no=$linked ? (int)$linked['team_number'] : null;
$pre_play_date=$event['play_date'] ?? ($_GET['play_date'] ?? '');
$pre_course=$event['course'] ?? ($_GET['course'] ?? '');
$pre_game_type=($event['game_type'] ?? ($_GET['game_type'] ?? 'stableford'))==='scramble'?'scramble':'stableford';
$pre_ctp=$pre_game_type==='scramble'?0:(int)($event['ctp_played'] ?? ($_GET['ctp'] ?? 1));
$pre_teams=$event?golf_load_teams($con,(int)$event['id'],$linked?(int)$linked['team_id']:null):[];
$golfers=[];
$gq=$con->query("SELECT id,first_name,last_name,dupont_tee,nemours_tee,active FROM golfers ORDER BY last_name,first_name");
while ($row=$gq->fetch_assoc()) {
    $existing=false;
    foreach ($pre_teams as $team) foreach ($team['players'] as $player) if ((int)$player['golfer_id']===(int)$row['id']) $existing=true;
    if ((int)$row['active']===1 || $existing) $golfers[]=$row;
}
$teesByCourse=array_fill_keys(golf_course_names(),[]);
$tq=$con->query("SELECT course,tee_name FROM tees ORDER BY course,tee_name");
while ($t=$tq->fetch_assoc()) if (isset($teesByCourse[$t['course']])) $teesByCourse[$t['course']][]=$t['tee_name'];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Golf Event Entry</title>
<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/twitter-bootstrap/4.6.2/css/bootstrap.min.css">
<style>
  body{background:#f7f7f8;}
  .team-card{border:1px solid #e3e6ea;border-radius:.75rem;padding:1rem;margin-bottom:1rem;background:#fff;}
  .player-row{border:1px solid #bbb;border-radius:.5rem;padding:.75rem;margin:.75rem 0;background:#fcfcff;}
  .player-row.player-row--inactive{opacity:.6;filter:grayscale(12%);}
  .player-head{font-weight:600;color:#495057;margin-bottom:.35rem;}
  .small-note{font-size:.92rem;color:#666;}
  .sticky-footer{position:sticky;bottom:0;background:#fff;border-top:1px solid #eee;padding:.75rem;z-index:20;}
  .is-invalid{border-color:#dc3545;}
  .team-submit-panel{border:2px solid #218838;border-radius:.75rem;background:#f3fbf5;padding:1.15rem;margin-top:1rem;}
  .team-submit-panel .btn-submit-team{width:100%;min-height:3.4rem;font-size:1.1rem;font-weight:700;letter-spacing:.015em;white-space:normal;}
  .team-submit-panel .btn-submit-team:focus{box-shadow:0 0 0 .25rem rgba(40,167,69,.28);}
  .team-submit-panel #saveResult:not(:empty){margin-top:1rem;}
  .team-submit-panel #saveResult .alert{margin-bottom:0;}
  .score-field-error{font-weight:600;}
  #eventForm .is-invalid{scroll-margin-top:1.5rem;}
  .team-submit-panel #saveResult{scroll-margin-top:1.5rem;}
  @media (max-width:575.98px){
    .team-submit-panel{padding:.9rem;}
  }
  .ctp-winners-card{border:1px dashed #c8cdd3;border-radius:.75rem;padding:1rem;background:#fcfcfc;}
  .form-control{min-height:2.6rem;}
  .btn{min-height:2.6rem;}
  .team-tools .btn{margin-left:.5rem;}
  .mode-banner{background:#fff3cd;border:1px solid #ffeeba;color:#856404;border-radius:.5rem;padding:.5rem .75rem;margin-bottom:1rem;}
  .toast-mini{position:fixed;left:50%;bottom:18px;transform:translateX(-50%);background:#333;color:#fff;padding:.45rem .75rem;border-radius:.5rem;font-size:.9rem;display:none;z-index:9999;}
  .fee-pill{font-weight:600;}
  .scramble-score-card{border:1px solid #d6e0eb;border-radius:.6rem;background:#f8fbff;padding:.85rem;margin-bottom:.85rem;}
  .scramble-to-par{font-weight:700;min-height:1.5rem;}
  .scramble-good{color:#155724;}
  .scramble-bad{color:#721c24;}
  .row-net-nonneg{background:#fff8e1;}
  .game-help{font-size:.9rem;color:#666;margin-top:.25rem;}
  @media (max-width: 575.98px){
    .team-tools .btn{margin-left:0;margin-right:.35rem;margin-top:.35rem;}
  }
</style>
</head>
<body>

<div class="container my-3 my-sm-4">

  <div class="d-flex justify-content-between align-items-center flex-wrap mb-2">
    <h1 class="h4 mb-2">Enter Event Scores</h1><?php if (!$linked): ?><a href="admin.php" class="btn btn-outline-secondary btn-sm">Admin</a><?php endif; ?>
  </div>

  <?php if ($pre_team_no !== null): ?>
    <div class="mode-banner">
      <strong>Team <?= (int)$pre_team_no ?> — score entry</strong>
      <div>Enter all player scores and any CTP nominations, then tap <strong>Submit Team Scores</strong> at the bottom. You will see a confirmation page after submitting.</div>
    </div>
  <?php endif; ?>

  <div class="card mb-4">
    <div class="card-body">
      <form id="eventForm" method="post" novalidate>
        <input type="hidden" name="csrf" value="<?= h(golf_csrf()) ?>">
        <input type="hidden" name="token" value="<?= h($token) ?>">
        <input type="hidden" name="event_id" id="eventId" value="<?= (int)($event['id']??0) ?>">
        <input type="hidden" name="revision" id="revision" value="<?= (int)($event['score_revision']??0) ?>">

        <div class="form-row">
          <div class="form-group col-12 col-sm-3">
            <label class="mb-1">Date</label>
            <input type="date" name="play_date" class="form-control" value="<?= h($pre_play_date) ?>">
          </div>

          <div class="form-group col-6 col-sm-2">
            <label class="mb-1">Course</label>
            <select name="course" class="form-control" id="courseSel">
              <option value="">Choose...</option>
              <?php foreach (golf_course_names() as $course): ?>
              <option value="<?= h($course) ?>" <?= $pre_course===$course?'selected':'' ?>><?= h($course) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group col-6 col-sm-2">
            <label class="mb-1">Game</label>
            <select name="game_type" class="form-control" id="gameTypeSel">
              <option value="stableford" <?= ($pre_game_type==='stableford'?'selected':'') ?>>Stableford</option>
              <option value="scramble" <?= ($pre_game_type==='scramble'?'selected':'') ?>>Scramble</option>
            </select>
            <div class="game-help" id="gameHelp"></div>
          </div>

          <div class="form-group col-6 col-sm-2">
            <label class="mb-1">CTP played?</label>
            <select name="ctp_played" class="form-control" id="ctpPlayedSel">
              <option value="1" <?= ($pre_ctp===1 || $pre_ctp===null ? 'selected' : '') ?>>Yes</option>
              <option value="0" <?= ($pre_ctp===0 ? 'selected' : '') ?>>No</option>
            </select>
          </div>

          <div class="form-group col-12 col-sm-3">
            <label class="mb-1">Notes</label>
            <input type="text" name="notes" class="form-control" placeholder="Optional" value="<?= h($event['notes']??'') ?>">
          </div>
        </div>

        <hr class="my-3">

        <div id="teamsWrap"></div>

        <?php if ($pre_team_no === null): ?>
          <div class="my-2 d-flex flex-wrap align-items-center">
            <button type="button" id="addTeam" class="btn btn-outline-primary mr-2 mb-2 mb-sm-0">Add Team</button>
            <span class="small-note">2-somes, 3-somes, and 4-somes are supported.</span>
          </div>
        <?php endif; ?>

        <hr class="my-3">

        <div class="ctp-winners-card" id="ctpWinnersCard">
          <h5 class="mb-3">CTP Winners (by hole)</h5>
          <p class="small-note mb-2"><?= h(implode(" • ",array_map(static function($name,$details){return $name.": ".implode(", ",array_map(static function($h){return "#".$h;},$details["ctp_holes"]));},golf_course_names(),array_values(golf_courses())))) ?></p>
          <p class="small-note mb-2">CTP fee is $<?= number_format(golf_fee("ctpPerMade"),2) ?> per awarded hole, regardless of holes played.</p>
          <div id="ctpWinnersWrap"></div>
        </div>

        <?php if ($linked): ?>
          <section class="team-submit-panel" aria-labelledby="submitTeamHeading">
            <h2 class="h5 font-weight-bold mb-2" id="submitTeamHeading">Finished entering your scores?</h2>
            <p class="mb-2">Review each golfer's scores and any closest-to-the-pin selections before submitting.</p>
            <p class="small-note mb-3" id="footerSummary"></p>
            <button type="submit" class="btn btn-success btn-lg btn-block btn-submit-team">
              <span aria-hidden="true">&#10003;</span> <span class="submit-team-label">SUBMIT TEAM SCORES</span>
            </button>
            <p class="small text-muted mt-2 mb-0">You can review and correct your scores until the administrator finalizes the event.</p>
            <div id="saveResult" role="status" aria-live="polite" aria-atomic="true" tabindex="-1"></div>
          </section>
        <?php else: ?>
          <div class="sticky-footer d-flex justify-content-between align-items-center flex-wrap">
            <div class="small-note mr-2" id="footerSummary"></div>
            <button type="submit" class="btn btn-success">Save &amp; Finalize Event</button>
          </div>
        <?php endif; ?>
      </form>
    </div>
  </div>

  <?php if (!$linked): ?><div id="saveResult"></div><?php endif; ?>
</div>

<div class="toast-mini" id="toastMini">Copied</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
const golfers = <?php echo json_encode($golfers, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);?>;
const teesByCourse = <?php echo json_encode($teesByCourse, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);?>;
const preTeamNo = <?= json_encode($pre_team_no) ?>;
const preTeams = <?= json_encode($pre_teams, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
const teamMode = preTeamNo !== null;
const csrf = <?= json_encode(golf_csrf()) ?>;
const lockedEvent = <?= json_encode((bool)$event) ?>;

function escapeHtml(value){
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

function golferLabel(g){ return `${g.last_name}, ${g.first_name}`; }
const golferById = {};
golfers.forEach(g => golferById[String(g.id)] = g);

function makeTeeSet(list){
  const s = new Set();
  (list || []).forEach(v => s.add(String(v).toLowerCase()));
  return s;
}
const courses = <?= golf_json(golf_courses()) ?>;
const courseNames = Object.keys(courses);
const teeSet = Object.fromEntries(courseNames.map(name=>[name,makeTeeSet(teesByCourse[name])]));
const CTP_HOLES = Object.fromEntries(courseNames.map(name=>[name,courses[name].ctp_holes]));
const FEES = <?= golf_json(golf_config()['fees']) ?>;
function scramblePar(){
  const c=courses[getCourse()]||courses[courseNames[0]];
  return {front:c.front_par,middle:c.back_par,overall:c.front_par+c.back_par};
}
let teamCounter = 0;
function normalizeCourse(v){ return courseNames.includes(v) ? v : courseNames[0]; }
function currentCourse(){ return $('#courseSel').val(); }
function getCourse(){ return normalizeCourse(currentCourse()); }
function getGameType(){ return $('#gameTypeSel').val() === 'scramble' ? 'scramble' : 'stableford'; }
function getBaseFee(){ return getGameType() === 'scramble' ? FEES.scrambleBase : FEES.stablefordBase; }
function money(n){ return '$' + Number(n || 0).toFixed(2); }
function parseNum(v){
  const n = parseFloat(String(v ?? '').replace(/,/g,''));
  return isNaN(n) ? 0 : n;
}
function parseMaybeNum(v){
  const s = String(v ?? '').trim();
  if (s === '') return null;
  const n = parseFloat(s.replace(/,/g,''));
  return isNaN(n) ? null : n;
}
function formatToPar(value){
  const n = Number(value);
  if (n < 0) return String(n);
  if (n > 0) return '+' + String(n);
  return 'E';
}
function toParClass(value){
  const n = Number(value);
  if (n < 0) return 'scramble-good';
  if (n > 0) return 'scramble-bad';
  return '';
}

function buildGolferOptions(){
  return ['<option value="">Choose golfer...</option>']
    .concat(golfers.map(g => `<option value="${escapeHtml(g.id)}">${escapeHtml(golferLabel(g))}</option>`))
    .join('');
}

function buildTeeOptions(course){
  const tees = teesByCourse[course] || [];
  return ['<option value="">Choose tee...</option>']
    .concat(tees.map(t => `<option value="${escapeHtml(t)}">${escapeHtml(t)}</option>`))
    .join('');
}

function toastMini(msg){
  const el = $('#toastMini');
  el.text(msg || 'Copied').fadeIn(120);
  setTimeout(() => el.fadeOut(180), 900);
}

function getMadeCtpCount(){
  if ($('#ctpPlayedSel').val() !== '1') return 0;
  let count = 0;
  $('#ctpWinnersWrap select').each(function(){
    if ($(this).val()) count++;
  });
  return count;
}

function ctpCostNow(){
  if (getGameType() === 'scramble' || teamMode) return 0;
  return FEES.ctpPerMade * getMadeCtpCount();
}

function ctpLabelText(){
  if (teamMode && getGameType() !== 'scramble' && $('#ctpPlayedSel').val()==='1') return 'CTP (fee finalized later)';
  if (getGameType() === 'scramble') return 'CTP ($0.00)';
  if ($('#ctpPlayedSel').val() !== '1') return 'CTP ($0.00)';
  const made = getMadeCtpCount();
  return `CTP (${money(FEES.ctpPerMade * made)})`;
}

function computePlayerFee(ctp){
  const base = getBaseFee();
  if (getGameType() === 'scramble') return base;
  return base + (ctp ? ctpCostNow() : 0);
}

function getRowHoles($row){
  const v=$row.find('.holes-input').val();
  return v==='' ? null : Number(v);
}
function roundScore(n,d=2){
  const f=10**d; return Math.sign(n)*Math.round(Math.abs(n)*f+1e-9)/f;
}
function effectiveQuota(q,h){ return roundScore(roundScore(q,2)*h/18,1); }
function issueTeamLink(teamNo){
  return $.post('save_event.php', {
    action:'issue_link',csrf,team_number:teamNo,
    play_date:$('[name="play_date"]').val(),course:currentCourse(),
    game_type:getGameType(),ctp_played:$('#ctpPlayedSel').val(),notes:$('[name="notes"]').val()
  }, null,'json').then(function(res){
    if (!res.ok) throw new Error(res.error || 'Unable to generate link');
    const oldId=Number($('#eventId').val());
    // Do not advance a loaded form's revision past team submissions.
    // Reload the draft after generating links before finalizing.
    $('#eventId').val(res.event_id);
    if (!oldId) $('#revision').val(res.revision);
    lockHeader();
    return new URL(res.path,window.location.href).href;
  });
}
function linkError(xhr){ alert(xhr.responseJSON?.error || xhr.message || 'Unable to generate link.'); }
function lockHeader(){
  $('[name="play_date"]').prop('readonly',true);
  $('#courseSel,#gameTypeSel,#ctpPlayedSel').css('pointer-events','none').attr('tabindex','-1').on('keydown',e=>e.preventDefault());
}
function refreshAllTeeSelects(){
  const course = currentCourse();
  const options = buildTeeOptions(course || courseNames[0]);
  $('.tee-select').each(function(){
    const prev = $(this).val();
    $(this).html(options);
    if (prev && teeSet[course] && teeSet[course].has(String(prev).toLowerCase())) {
      $(this).val(prev);
    } else {
      $(this).val('');
    }
  });
}

function syncCtpPaidCheckboxes(){
  const scramble = (getGameType() === 'scramble');
  const ctpOn = (!scramble && $('#ctpPlayedSel').val() === '1');
  $('input[type="checkbox"][name*="[ctp_paid]"]').each(function(){
    if (ctpOn) {
      $(this).prop('disabled', false).prop('checked', true);
    } else {
      $(this).prop('checked', false).prop('disabled', true);
    }
  });
  recalcAllRows();
}

function playerRow(teamId, idx){
  const golferName = `teams[${teamId}][players][${idx}][golfer_id]`;
  const teeName    = `teams[${teamId}][players][${idx}][tee_used]`;
  const quotaName  = `teams[${teamId}][players][${idx}][quota]`;
  const pointsName = `teams[${teamId}][players][${idx}][points]`;
  const netName    = `teams[${teamId}][players][${idx}][net]`;
  const medalName  = `teams[${teamId}][players][${idx}][medal]`;
  const birdName   = `teams[${teamId}][players][${idx}][birdies]`;
  const ctpName    = `teams[${teamId}][players][${idx}][ctp_paid]`;
  const holesName  = `teams[${teamId}][players][${idx}][holes]`;
  const feeName    = `teams[${teamId}][players][${idx}][fee]`;


  const rowUid = `${teamId}_${idx}`;

  return `
  <div class="player-row" data-player-idx="${idx}">
    <div class="d-flex justify-content-between align-items-center mb-1">
      <div class="player-head mb-0">Player ${idx}</div>
      <div class="player-tools">
        <button type="button" class="btn btn-sm btn-outline-danger"
                data-remove-player="${idx}" data-team-id="${teamId}"
                style="${(idx===3 || idx===4) ? '' : 'display:none;'}">Remove This Player</button>
      </div>
    </div>

    <div class="form-row">
      <div class="form-group col-12 col-md-4">
        <label>Golfer</label>
        <select class="form-control golfer-select" name="${golferName}">
          ${buildGolferOptions()}
        </select>
      </div>

      <div class="form-group col-6 col-md-4">
        <label>Tee</label>
        <select class="form-control tee-select" name="${teeName}">
          <option value="">Choose tee...</option>
        </select>
      </div>

      <div class="form-group col-6 col-md-2">
        <label class="mb-1 d-block">Holes</label>
        <input type="number" min="1" max="18" step="1" inputmode="numeric" class="form-control holes-input" name="${holesName}" value="18" aria-label="Holes played">
      </div>

      <div class="form-group col-7 col-md-2">
        <div class="form-check mt-3 mt-md-0 text-md-center justify-content-center">
          <input class="form-check-input ctp-check" type="checkbox" name="${ctpName}" value="1" id="ctp_${rowUid}">
          <label class="form-check-label" for="ctp_${rowUid}" data-ctp-label>${ctpLabelText()}</label>
        </div>
      </div>
    </div>

    <div class="form-row stableford-fields">
      <div class="form-group col-6 col-md-2">
        <label>Quota (18 holes)</label>
        <input type="number" step="0.01" inputmode="decimal" class="form-control quota" min="0" name="${quotaName}" placeholder="0">
      </div>

      <div class="form-group col-6 col-md-2">
        <label>Effective Quota</label>
        <input type="text" class="form-control effective-quota" readonly tabindex="-1" placeholder="Auto">
      </div>
      <div class="form-group col-6 col-md-2">
        <label>Points</label>
        <input type="number" step="0.01" min="0" inputmode="decimal" class="form-control points" name="${pointsName}" placeholder="0">

      </div>

      <div class="form-group col-6 col-md-2">
        <label>Net</label>
        <input type="text" class="form-control net" name="${netName}" placeholder="Auto" readonly tabindex="-1">
      </div>

      <div class="form-group col-6 col-md-2">
        <label>Medal</label>
        <input type="number" inputmode="numeric" class="form-control" name="${medalName}" placeholder="0">
      </div>

      <div class="form-group col-6 col-md-2">
        <label>Birdies / Eagles</label>
        <input type="text" class="form-control" name="${birdName}" placeholder="#Hole">
      </div>

      <div class="col-12 small-note effective-points-note mb-2" aria-live="polite"></div>
    </div>

    <div class="form-row align-items-center">
      <div class="form-group col-6 col-md-2 text-md-center d-flex align-items-center">
        <div class="small text-muted mr-1">Fee</div>
        <div class="h6 mb-0 fee-pill" data-fee-display>$0.00</div>
        <input type="hidden" name="${feeName}" value="0.00" data-fee-input>
      </div>
    </div>
  </div>`;
}

function scrambleScoreBlock(teamId){
  return `
  <div class="scramble-score-card" data-scramble-team="${teamId}">
    <div class="d-flex justify-content-between align-items-center flex-wrap mb-2">
      <h6 class="mb-1">Scramble Team Scores</h6>
      <div class="small-note">Lower is better. Scores are compared with the selected course par.</div>
    </div>
    <div class="form-row">
      <div class="form-group col-12 col-md-4">
        <label>Front Score</label>
        <input type="number" inputmode="numeric" class="form-control scramble-front" name="teams[${teamId}][scramble][front_score]" placeholder="Front">
        <div class="scramble-to-par" data-front-to-par></div>
      </div>
      <div class="form-group col-12 col-md-4">
        <label>Middle/Back Score</label>
        <input type="number" inputmode="numeric" class="form-control scramble-middle" name="teams[${teamId}][scramble][middle_score]" placeholder="Back">
        <div class="scramble-to-par" data-middle-to-par></div>
      </div>
      <div class="form-group col-12 col-md-4">
        <label>Overall Score</label>
        <input type="number" inputmode="numeric" class="form-control scramble-overall" name="teams[${teamId}][scramble][overall_score]" placeholder="Total" data-auto-overall="1">
        <div class="scramble-to-par" data-overall-to-par></div>
      </div>
    </div>
  </div>`;
}

function teamCard(teamNo=null, hideTools=false){
  const id = (teamNo !== null) ? teamNo : (++teamCounter);

  const toolsHtml = hideTools ? '' : `
    <button type="button" class="btn btn-sm btn-outline-secondary btn-copy-link" data-team="${id}">Share Link</button>
    <button type="button" class="btn btn-sm btn-outline-primary btn-email-link" data-team="${id}">Email Link</button>
    ${ (teamNo===null) ? '<button type="button" class="btn btn-sm btn-outline-danger remove-team">Remove</button>' : '' }
  `;

  return `
  <div class="team-card" data-team-id="${id}">
    <div class="d-flex justify-content-between align-items-center flex-wrap mb-2">
      <h5 class="mb-2 mb-sm-0">Team ${id}</h5>
      <div class="team-tools">${toolsHtml}</div>
    </div>

    <div class="scramble-only-wrap">
      ${scrambleScoreBlock(id)}
    </div>

    ${playerRow(id,1)}
    ${playerRow(id,2)}
    ${playerRow(id,3)}
    ${playerRow(id,4)}

    <div class="team-ctp-nominations border rounded p-3 mt-3"></div>
    <div class="team-math alert alert-light border mt-3" aria-live="polite"></div><div class="small-note">2–4 golfers; unused rows may be left blank.</div>
  </div>`;
}

function recalcNetForRow(rowEl){
  const $row=$(rowEl), q=parseMaybeNum($row.find('.quota').val()), p=parseMaybeNum($row.find('.points').val()), h=getRowHoles($row);
  const valid=Number.isInteger(h)&&h>=1&&h<=18&&q!==null&&q>=0;
  const eff=valid?effectiveQuota(q,h):null;
  $row.find('.effective-quota').val(eff===null?'':eff.toFixed(1));
  const net=valid&&p!==null&&p>=0?roundScore(roundScore(p,2)-eff):null;
  $row.find('.net').val(net===null?'':net.toFixed(2));
  $row.find('.effective-points-note').text(valid?`Effective quota: ${roundScore(q,2)} × ${h} ÷ 18 = ${eff.toFixed(1)}`+(net===null?'':` • Net: ${roundScore(p,2)} − ${eff.toFixed(1)} = ${net.toFixed(2)}`):'');
  $row.toggleClass('row-net-nonneg',net!==null&&net>=0);
}
function recalcTeamMath(teamEl){
  const $t=$(teamEl), $out=$t.find('.team-math');
  if (getGameType()==='scramble') { $out.hide(); return; }
  $out.show();
  let H=0,Q=0,P=0,count=0,valid=true;
  $t.find('.player-row').each(function(){
    const $r=$(this); if (!$r.find('.golfer-select').val()) return;
    count++;
    const h=getRowHoles($r), q=parseMaybeNum($r.find('.quota').val()), p=parseMaybeNum($r.find('.points').val());
    if (!Number.isInteger(h)||h<1||h>18||q===null||q<0||p===null||p<0) {valid=false;return;}
    H+=h;Q+=effectiveQuota(q,h);P+=roundScore(p,2);
  });
  if (!valid||count<2||count>4) { $out.text('Team calculation appears when 2–4 golfers have complete scores.');return; }
  Q=roundScore(Q,2);P=roundScore(P,2);
  const m=72-H,bq=roundScore(Q*m/H),bp=roundScore(P*m/H);
  const tq=roundScore(Q+bq),tp=roundScore(P+bp),net=roundScore(tp-tq);
  $out.html(`<strong>Team scoring — ${H} played + ${m} blind = 72 holes</strong>
    <div>Actual quota: ${Q.toFixed(1)} • Actual points: ${P.toFixed(2)} • Actual net: ${(P-Q).toFixed(2)}</div>
    <div>Blind quota: (${Q.toFixed(1)} ÷ ${H}) × ${m} = ${bq.toFixed(2)}</div>
    <div>Blind points: (${P.toFixed(2)} ÷ ${H}) × ${m} = ${bp.toFixed(2)}</div>
    <div><strong>72-hole net: ${tp.toFixed(2)} − ${tq.toFixed(2)} = ${net.toFixed(2)}</strong></div>`);
}
function recalcOnePlayerRow(rowEl){
  const $row = $(rowEl);
  const golferId = $row.find('.golfer-select').val();
  const ctp = $row.find('input[name$="[ctp_paid]"]').is(':checked');

  $row.find('[data-ctp-label]').text(ctpLabelText());


  if (!golferId) {
    $row.addClass('player-row--inactive');
    $row.find('[data-fee-display]').text('$0.00');
    $row.find('[data-fee-input]').val('0.00');
    $row.find('.net,.effective-quota').val('');
    $row.find('.effective-points-note').text('');
    return { fee:0 };
  }

  $row.removeClass('player-row--inactive');

  if (getGameType() === 'stableford') {
    recalcNetForRow(rowEl);
  } else {
    $row.find('.net,.effective-quota').val('');
    $row.find('.effective-points-note').text('');
  }

  const fee = computePlayerFee(ctp);
  $row.find('[data-fee-display]').text(money(fee));
  $row.find('[data-fee-input]').val(fee.toFixed(2));

  return { fee };
}

function recalcScrambleForTeam(teamEl){
  const $team = $(teamEl);
  const front = parseMaybeNum($team.find('.scramble-front').val());
  const middle = parseMaybeNum($team.find('.scramble-middle').val());
  const $overall = $team.find('.scramble-overall');
  let overall = parseMaybeNum($overall.val());

  if (front !== null && middle !== null && ($overall.attr('data-auto-overall') === '1' || $overall.val() === '')) {
    overall = front + middle;
    $overall.val(overall);
    $overall.attr('data-auto-overall', '1');
  }

  const writeToPar = function(selector, val, par){
    const $el = $team.find(selector);
    if (val === null) {
      $el.text('').removeClass('scramble-good scramble-bad');
      return;
    }
    const toPar = Number(val) - Number(par);
    $el.text(formatToPar(toPar)).removeClass('scramble-good scramble-bad').addClass(toParClass(toPar));
  };

  writeToPar('[data-front-to-par]', front, scramblePar().front);
  writeToPar('[data-middle-to-par]', middle, scramblePar().middle);
  writeToPar('[data-overall-to-par]', overall, scramblePar().overall);
}

function recalcAllRows(){
  $('.player-row').each(function(){
    recalcOnePlayerRow(this);
  });
  $('.team-card').each(function(){
    recalcScrambleForTeam(this);
    recalcTeamMath(this);
  });
  refreshTeamNominations();
  updateFooterSummary();
}

function updateFooterSummary(){
  let totalPlayers = 0;
  let totalFees = 0;
  $('.player-row').each(function(){
    const gid = $(this).find('.golfer-select').val();
    if (gid) {
      totalPlayers++;
      totalFees += parseNum($(this).find('[data-fee-input]').val());
    }
  });
  const madeCtp = getMadeCtpCount();
  const gameLabel = getGameType() === 'scramble' ? 'Scramble' : 'Stableford';
  const feeNote = getGameType() === 'scramble' ? 'flat $3/player' : 'base $2 + made CTP';
  if (teamMode) { $('#footerSummary').text(`${gameLabel} • ${totalPlayers} players • CTP fees and winnings finalized by administrator`); return; }
  $('#footerSummary').text(`${gameLabel} • ${totalPlayers} players • CTP made: ${madeCtp} • Fees: ${money(totalFees)} • ${feeNote}`);
}

function refreshGameMode(){
  const game = getGameType();
  const $ctpSel = $('#ctpPlayedSel');
  const $ctpCard = $('#ctpWinnersCard');

  if (game === 'scramble') {
    if (!$ctpSel.data('stableford-prev')) {
      $ctpSel.data('stableford-prev', $ctpSel.val());
    }
    $ctpSel.val('0').prop('disabled', true);
    $('.scramble-only-wrap').show();
    $('.stableford-fields').hide();
    $ctpCard.hide();
    $('#gameHelp').text('Scramble uses team golf scores, no CTP, and a flat '+money(FEES.scrambleBase)+' fee per player.');
  } else {
    const prevCtp = $ctpSel.data('stableford-prev');
    $ctpSel.prop('disabled', false);
    if (typeof prevCtp !== 'undefined' && prevCtp !== null && prevCtp !== '') {
      $ctpSel.val(String(prevCtp));
    }
    $('.scramble-only-wrap').hide();
    $('.stableford-fields').show();
    $ctpCard.toggle(!teamMode);
    $('#gameHelp').text('Stableford uses player points. Base fee is '+money(FEES.stablefordBase)+' plus '+money(FEES.ctpPerMade)+' per awarded CTP for players who entered CTP.');
  }

  rebuildCtpWinners();
  syncCtpPaidCheckboxes();
  recalcAllRows();
}

// Nominations are team-specific; final CTP winner selections remain separate.
function refreshTeamNominations(){
  const active=getGameType()==='stableford' && $('#ctpPlayedSel').val()==='1';
  const holes=active ? (CTP_HOLES[currentCourse()]||[]) : [];
  $('.team-card').each(function(){
    const $team=$(this), $wrap=$team.find('.team-ctp-nominations'), id=$team.data('team-id');
    const previous={};
    $wrap.find('select').each(function(){previous[$(this).data('hole')]=$(this).val();});
    const eligible=[];
    $team.find('.player-row').each(function(){
      const gid=$(this).find('.golfer-select').val();
      if(gid && $(this).find('.ctp-check').is(':checked') && golferById[String(gid)]) eligible.push(golferById[String(gid)]);
    });
    $wrap.empty().toggle(holes.length>0);
    if(!holes.length) return;
    $wrap.append('<h6>Closest to the Pin — Team '+Number(id)+'</h6><p class="small-note">Report markers held by your team. Leave blank if none. The administrator confirms final winners.</p>');
    holes.forEach(h=>{
      const $row=$('<div class="form-row align-items-center mb-2"><label class="col-3 col-form-label">Hole #'+h+'</label><div class="col-9"></div></div>');
      const $sel=$('<select class="form-control ctp-nomination-select">').attr({name:'teams['+id+'][ctp_nominations]['+h+']','aria-label':'Team '+id+' CTP hole '+h}).data('hole',h);
      $sel.append(new Option('None',''));
      eligible.forEach(g=>$sel.append(new Option(golferLabel(g),String(g.id))));
      $sel.val(previous[h]||'');
      if(!$sel.val()) $sel.val('');
      $row.find('.col-9').append($sel); $wrap.append($row);
    });
  });
  refreshNominationSummary();
}
function refreshNominationSummary(){
  if(teamMode) return;
  $('#ctpWinnersWrap .ctp-winner-select').each(function(){
    const $sel=$(this), h=Number($sel.data('hole')), labels=[];
    $('.ctp-nomination-select').each(function(){
      if(Number($(this).data('hole'))===h && $(this).val()){
        labels.push('Team '+$(this).closest('.team-card').data('team-id')+': '+$(this).find('option:selected').text());
      }
    });
    $sel.siblings('.nomination-summary').text(labels.length?'Reported: '+labels.join(' • '):'No team nominations reported.');
  });
}
$(document).on('change','.ctp-nomination-select',refreshNominationSummary);

function ctpWinnerBlock(hole){
  const selectName = `ctp_winners[${hole}]`;
  return `
    <div class="form-row align-items-end mb-2">
      <div class="col-3 col-sm-2">
        <div class="font-weight-bold">Hole</div>
        <div>#${hole}</div>
      </div>
      <div class="col-9 col-sm-10">
        <label class="mb-1">Winner</label>
        <select class="form-control ctp-winner-select" data-hole="${hole}" name="${selectName}">
          ${buildGolferOptions()}
        </select>
        <div class="small text-muted nomination-summary"></div>
      </div>
    </div>`;
}

function rebuildCtpWinners(){
  const course = $('#courseSel').val();
  const ctpPlayed = $('#ctpPlayedSel').val() === '1';
  const wrap = $('#ctpWinnersWrap');
  const previous={}; wrap.find('select').each(function(){previous[this.name]=$(this).val();});
  wrap.empty();
  if (teamMode) return;

  if (!ctpPlayed || !course || !CTP_HOLES[course]) {
    wrap.html('<div class="text-muted">CTP not active or no course selected.</div>');
    recalcAllRows();
    return;
  }

  let html = '';
  CTP_HOLES[course].forEach(h => { html += ctpWinnerBlock(h); });
  wrap.html(html);
  wrap.find("select").each(function(){ if(previous[this.name]) $(this).val(previous[this.name]); });
  recalcAllRows();
}

function refreshGolferOptions(){
  const used = $('.golfer-select').map(function(){
    const v = $(this).val();
    return v ? String(v) : null;
  }).get().filter(Boolean);

  $('.golfer-select').each(function(){
    const current = $(this).val() ? String($(this).val()) : null;
    $(this).find('option').each(function(){
      const val = $(this).attr('value');
      if (!val) return;
      if (current && val === current) {
        $(this).prop('disabled', false);
      } else if (used.includes(String(val))) {
        $(this).prop('disabled', true);
      } else {
        $(this).prop('disabled', false);
      }
    });
  });
}

function initializeNewTeam($team){
  refreshAllTeeSelects();
  $team.find('.ctp-check').prop('checked', getGameType()==='stableford' && $('#ctpPlayedSel').val()==='1');
  $team.find('.stableford-fields').toggle(getGameType()==='stableford');
  $team.find('.scramble-only-wrap').toggle(getGameType()==='scramble');
  refreshGolferOptions();
  $team.find('.player-row').each(function(){

    recalcOnePlayerRow(this);
  });
  recalcScrambleForTeam($team.get(0));
  recalcAllRows();
}

// Main events
$(document).on('change', '#gameTypeSel', function(){
  refreshGameMode();
});

$('#courseSel').on('change', function(){
  refreshAllTeeSelects();
  rebuildCtpWinners();
  recalcAllRows();
});

$('#ctpPlayedSel').on('change', function(){
  rebuildCtpWinners();
  syncCtpPaidCheckboxes();
});

$(document).on('change', '.ctp-winner-select', function(){
  recalcAllRows();
});

$(document).on('input change', '.holes-input, .ctp-check, .quota, .points', function(){
  recalcOnePlayerRow($(this).closest('.player-row').get(0));
  recalcTeamMath($(this).closest('.team-card').get(0));
  if ($(this).hasClass('ctp-check')) refreshTeamNominations();
  updateFooterSummary();
});
$(document).on('input change', '.scramble-front, .scramble-middle', function(){
  const $team = $(this).closest('.team-card');
  const $overall = $team.find('.scramble-overall');
  if ($overall.attr('data-auto-overall') !== '0') {
    $overall.attr('data-auto-overall', '1');
  }
  recalcScrambleForTeam($team.get(0));
});

$(document).on('input change', '.scramble-overall', function(){
  $(this).attr('data-auto-overall', '0');
  recalcScrambleForTeam($(this).closest('.team-card').get(0));
});

$(document).on('change', '.golfer-select', function(){
  const selected = $(this).val();
  if (selected) {
    let count = 0;
    $('.golfer-select').each(function(){
      if ($(this).val() === selected) count++;
    });
    if (count > 1) {
      alert('This golfer is already assigned on another row.');
      $(this).val('');
    }
  }

  const gid = String($(this).val() || '');
  const g = golferById[gid];
  if (g) {
    const course = currentCourse();
    const teeDefault = (course === courseNames[1]) ? (g.nemours_tee || '') : (g.dupont_tee || '');
    const $tee = $(this).closest('.player-row').find('.tee-select');
    if (teeDefault && teeSet[course] && teeSet[course].has(String(teeDefault).toLowerCase()) && !$tee.val()) {
      $tee.val(teeDefault);
    }
  }

  refreshGolferOptions();
  recalcAllRows();
});

$(document).on('click', '#addTeam', function(){
  const $team = $(teamCard());
  $('#teamsWrap').append($team);
  initializeNewTeam($team);
});

$(document).on('click', '.remove-team', function(){
  $(this).closest('.team-card').remove();
  refreshGolferOptions();
  recalcAllRows();
});

$(document).on('click', '[data-remove-player]', function(e){
  e.preventDefault();
  e.stopPropagation();
  const $row = $(this).closest('.player-row');
  if ($row.length) {
    $row.remove();
    refreshGolferOptions();
    recalcAllRows();
  }
});

$(document).on('click', '.btn-copy-link,.btn-email-link', function(){
  const $btn=$(this), email=$btn.hasClass('btn-email-link');
  $btn.prop('disabled',true);
  issueTeamLink($btn.data('team')).done(function(url){
    if (email) {
      window.location.href='mailto:?subject='+encodeURIComponent('Golf score entry — Team '+$btn.data('team'))+'&body='+encodeURIComponent('Please enter your team scores using this link. You can return to it to correct them until the event is finalized.\n\n'+url);
    } else if (navigator.clipboard?.writeText) {
      navigator.clipboard.writeText(url).then(()=>toastMini('Copied full link')).catch(()=>prompt('Copy team link:',url));
    } else prompt('Copy team link:',url);
    $('#footerSummary').append(' • To finalize after sharing links, reopen the draft from Admin.');
  }).fail(linkError).always(()=> $btn.prop('disabled',false));
});
function clearScoreValidation(){
  $('#eventForm .score-field-error').each(function(){
    const $message=$(this), $field=$message.prev();
    const existing=String($field.attr('aria-describedby') || '').split(/\s+/).filter(Boolean);
    const remaining=existing.filter(id=>id!==$message.attr('id'));
    if (remaining.length) $field.attr('aria-describedby',remaining.join(' '));
    else $field.removeAttr('aria-describedby');
    $message.remove();
  });
  $('#eventForm .is-invalid').removeClass('is-invalid').removeAttr('aria-invalid');
}

let scoreErrorId=0;
function markScoreInvalid($field, message){
  $field.addClass('is-invalid').attr('aria-invalid','true');
  if (!teamMode || !$field.length || $field.next('.score-field-error').length) return;
  const id='score-field-error-'+(++scoreErrorId);
  const existing=String($field.attr('aria-describedby') || '').trim();
  $field.attr('aria-describedby',existing ? existing+' '+id : id);
  $('<div>',{id,class:'invalid-feedback score-field-error'}).text(message).insertAfter($field);
}

function focusScoreTarget(element){
  if (!element) return;
  const reduced=window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  try { element.focus({preventScroll:true}); } catch (err) { element.focus(); }
  element.scrollIntoView({behavior:reduced?'auto':'smooth',block:'center'});
}

function showTeamSaveResult(){
  if (teamMode) focusScoreTarget(document.getElementById('saveResult'));
}

function validateFormBeforeSubmit(){
  clearScoreValidation();

  let ok = true;
  let msg = [];

  const playDate = $('[name="play_date"]').val();
  const course = $('#courseSel').val();
  const game = getGameType();

  if (!playDate) { ok = false; msg.push('Please select a Date.'); markScoreInvalid($('[name="play_date"]'),'Please select a date.'); }
  if (!course) { ok = false; msg.push('Please select a Course.'); markScoreInvalid($('#courseSel'),'Please select a course.'); }

  const courseSet = teeSet[course] || new Set();

  $('.team-card').each(function(){
    const $team = $(this);
    let filled = 0;

    $team.find('.player-row').each(function(){
      const gid = parseInt($(this).find('.golfer-select').val() || '0', 10);
      if (gid) filled++;
    });

    if (filled === 0) {
      ok = false;
      msg.push('A team has no golfers.');
      markScoreInvalid($team.find('.golfer-select:visible').first(),'Select at least two golfers.');
      return;
    }
    if (filled !== 2 && filled !== 3 && filled !== 4) {
      ok = false;
      msg.push('Each team must have 2, 3, or 4 golfers.');
      markScoreInvalid($team.find('.golfer-select:visible').filter(function(){ return !$(this).val(); }).first(),'Select another golfer.');
    }

    if (game === 'scramble') {
      const $front = $team.find('.scramble-front');
      const $middle = $team.find('.scramble-middle');
      const $overall = $team.find('.scramble-overall');
      if ($front.val() === '') { ok = false; markScoreInvalid($front,'Enter the front score.'); }
      if ($middle.val() === '') { ok = false; markScoreInvalid($middle,'Enter the middle/back score.'); }
      if ($overall.val() === '') { ok = false; markScoreInvalid($overall,'Enter the overall score.'); }
    }

    $team.find('.player-row').each(function(){
      const $row = $(this);
      const gid = parseInt($row.find('.golfer-select').val() || '0', 10);

      if (!gid) {
        $row.find('input:enabled,select:enabled').addClass('temporarily-disabled').prop('disabled', true);
      } else {
        const $tee = $row.find('.tee-select');
        const h=getRowHoles($row); if (!Number.isInteger(h)||h<1||h>18) {ok=false;markScoreInvalid($row.find('.holes-input'),'Enter a whole number from 1 to 18.');msg.push('Holes must be a whole number from 1 to 18.');}
        if (!$tee.val()) {
          ok = false;
          markScoreInvalid($tee,'Select a tee.');
        }
        if ($tee.val()) {
          const val = String($tee.val()).toLowerCase();
          if (!courseSet.has(val)) {
            ok = false;
            markScoreInvalid($tee,'Select a tee for this course.');
          }
        }

        if (game === 'stableford') {
          const $q = $row.find('.quota');
          const $p = $row.find('.points');
          if ($q.val()===''||Number($q.val())<0) { ok = false; markScoreInvalid($q,'Enter the 18-hole quota (0 or more).'); }
          if ($p.val()===''||Number($p.val())<0) { ok = false; markScoreInvalid($p,'Enter the points earned (0 or more).'); }
        }
      }
    });
  });

  if (!ok && msg.length === 0) {
    msg.push('Please fill in the highlighted fields.');
  }

  return { ok, msg };
}

$('#eventForm').on('submit', function(e){
  e.preventDefault();

  const $form=$(this);
  if ($form.data('submitting')) return;
  $('#saveResult').empty();
  recalcAllRows();

  if (!teamMode && !confirm('Finalize this event and calculate winnings? Team links will become read-only.')) return;
  const validation = validateFormBeforeSubmit();
  if (!validation.ok) {
    $('#saveResult').html(
      '<div class="alert alert-danger"><strong>Please fix:</strong><ul><li>' +
      validation.msg.join('</li><li>') +
      '</li></ul></div>'
    );
    $('.temporarily-disabled').prop('disabled', false).removeClass('temporarily-disabled');
    if (teamMode) {
      const firstInvalid=$form.find('.is-invalid:visible:enabled').get(0);
      focusScoreTarget(firstInvalid || document.getElementById('saveResult'));
    }
    return;
  }

  const payload = $form.serialize();
  const $submit=$form.find('button[type=submit]').prop('disabled',true);
  $form.data('submitting',true);
  $submit.attr('aria-busy','true');
  let redirecting=false;
  if (teamMode) $submit.find('.submit-team-label').text('SUBMITTING SCORES...');
  $('.temporarily-disabled').prop('disabled', false).removeClass('temporarily-disabled');

  $('#saveResult').html(teamMode
    ? '<div class="alert alert-info">Submitting your team scores. Please wait for confirmation.</div>'
    : '<div class="alert alert-info">Saving...</div>');

  $.post('save_event.php', payload, function(res){
    if (res && res.ok) {
      if (res.report_url) {
        redirecting=true;
        window.location.href = res.report_url;
      } else {
        $('#saveResult').html(res.html || '<div class="alert alert-success">Saved.</div>');
      }
    } else {
      $('#saveResult').html('<div class="alert alert-danger"><strong>Submission not confirmed.</strong> ' + escapeHtml(res?.error || 'Save failed') + '</div>');
      showTeamSaveResult();
    }
  }, 'json').fail(function(xhr, status){
    if (teamMode) {
      const message=xhr.responseJSON?.error || 'We could not confirm that your scores were saved. Please try submitting again, or contact the administrator if this continues.';
      $('#saveResult').html('<div class="alert alert-danger"><strong>Submission not confirmed.</strong> ' + escapeHtml(message) + '</div>');
      showTeamSaveResult();
    } else {
      $('#saveResult').html(
        '<div class="alert alert-danger"><b>Save failed</b><br>' +
        'HTTP ' + xhr.status + ' (' + escapeHtml(status) + ')<br>' +
        '<pre style="white-space:pre-wrap;">' + escapeHtml(xhr.responseText || '(empty)') + '</pre></div>'
      );
    }
  }).always(function(){
    if (redirecting) return;
    $form.data('submitting',false);
    $submit.prop('disabled',false).removeAttr('aria-busy');
    if (teamMode) $submit.find('.submit-team-label').text('SUBMIT TEAM SCORES');
  });
});

// Boot: initialize all cards, then restore persisted values without rescaling quotas.
$(function(){
  if (preTeams.length) {
    preTeams.forEach(t=>{
      $('#teamsWrap').append(teamCard(t.team_number,teamMode));
      teamCounter=Math.max(teamCounter,t.team_number);
    });
  } else {
    $('#teamsWrap').append(teamCard(preTeamNo,teamMode));
    if (preTeamNo!==null) teamCounter=Number(preTeamNo);
  }
  refreshAllTeeSelects();
  refreshGameMode();
  preTeams.forEach(t=>{
    const $team=$('.team-card[data-team-id="'+t.team_number+'"]');
    $team.find('h5').append(t.submitted_at?' <span class="badge badge-success">Submitted</span>':' <span class="badge badge-warning">Awaiting scores</span>');
    t.players.forEach((p,i)=>{
      const $r=$team.find('.player-row').eq(i);
      $r.find('.golfer-select').val(String(p.golfer_id));
      $r.find('.tee-select').val(p.tee_used);
      $r.find('.holes-input').val(p.holes);
      $r.find('.quota').val(p.quota_18 ?? p.quota);
      $r.find('.points').val(p.points);
      $r.find('input[name$="[medal]"]').val(p.medal);
      $r.find('input[name$="[birdies]"]').val(p.birdies);
      $r.find('.ctp-check').prop('checked',Number(p.ctp_paid)===1);
    });
    if (t.scramble) {
      $team.find('.scramble-front').val(t.scramble.front_score);
      $team.find('.scramble-middle').val(t.scramble.middle_score);
      $team.find('.scramble-overall').val(t.scramble.overall_score).attr('data-auto-overall','0');
    }
  });
  if (lockedEvent) lockHeader();
  if (teamMode) {
    $('[name="notes"]').closest('.form-group').hide();
    $('#ctpWinnersCard').hide();
  }
  refreshGolferOptions();
  recalcAllRows();
  preTeams.forEach(t=>{
    const $team=$('.team-card[data-team-id="'+t.team_number+'"]');
    $team.find('.ctp-nomination-select').each(function(){
      $(this).val(String((t.ctp_nominations||{})[$(this).data('hole')]||''));
      if(!$(this).val()) $(this).val('');
    });
  });
  refreshNominationSummary();
});
</script>

</body>
</html>
