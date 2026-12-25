<?php
require_once __DIR__.'/../public/golf_workflow.php';
function same($actual,$expected,string $label): void {
    if (abs((float)$actual-(float)$expected)>0.000001) throw new RuntimeException("$label: expected $expected, got $actual");
}
same(golf_effective_quota(20,14),15.6,'14-hole quota');
same(golf_effective_quota(20,9),10,'9-hole quota');
same(golf_effective_quota(21,7),8.2,'7-hole quota');
foreach ([36,45,63,72] as $holes) {
    $p=$holes*1.25;$q=$holes;
    $b=golf_72_blind($p,$q,$holes);
    same($b['blind_holes'],72-$holes,'blind holes');
    same($b['team_points'],90,'normalized points');
    same($b['team_quota'],72,'normalized quota');
    same($b['team_net'],18,'normalized net');
}
$b=golf_72_blind(40,38,36);
same($b['blind_points'],40,'twosome blind points');
same($b['blind_quota'],38,'twosome blind quota');
try { golf_72_blind(1,1,0); throw new RuntimeException('Zero holes accepted'); } catch(InvalidArgumentException $ok){}
echo "Scoring tests passed.\n";
