<?php
declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function golf_config(): array {
    static $config;
    if ($config !== null) return $config;
    $file = __DIR__.'/settings.php';
    if (!is_file($file)) throw new RuntimeException('Copy config/settings.example.php to config/settings.php and edit it.');
    $c = require $file;
    if (!is_array($c)) throw new RuntimeException('Invalid settings file.');
    foreach (['db_host','db_name','db_user','db_password','league_name','setup_key','timezone'] as $key) {
        if (!isset($c[$key]) || !is_string($c[$key])) throw new RuntimeException('Missing or invalid setting: '.$key);
    }
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $c['db_name'])) throw new RuntimeException('Use only letters, numbers and underscores in db_name.');
    if (!in_array($c['timezone'], timezone_identifiers_list(), true)) throw new RuntimeException('Invalid timezone.');
    if (trim($c['league_name'])==='' || strlen($c['league_name'])>120) throw new RuntimeException('Invalid league name.');
    if (!is_array($c['courses']??null) || count($c['courses'])<1 || count($c['courses'])>2) throw new RuntimeException('Configure one or two courses.');
    $seen=[];
    foreach ($c['courses'] as $name=>$course) {
        if (!is_string($name) || !preg_match("/^[A-Za-z][A-Za-z0-9 .&'()-]{0,19}$/D",$name) || trim($name)!==$name || in_array(strtolower($name),['adjustment','end of season','season reset','settlement'],true) || isset($seen[strtolower($name)]) || !is_array($course)) throw new RuntimeException('Invalid or duplicate course name.');
        $seen[strtolower($name)]=true;
        foreach (['front_par','back_par'] as $k) if (!is_int($course[$k]??null) || $course[$k]<9 || $course[$k]>54) throw new RuntimeException('Invalid course par.');
        if (!is_array($course['ctp_holes']??null) || count(array_unique($course['ctp_holes']))!==count($course['ctp_holes'])) throw new RuntimeException('Invalid CTP list.');
        foreach ($course['ctp_holes'] as $h) if (!is_int($h)||$h<1||$h>18) throw new RuntimeException('Invalid CTP hole.');
        if (!is_array($course['tees']??null)) throw new RuntimeException('Invalid tees list.');
        foreach ($course['tees'] as $t) if (!is_string($t)||trim($t)===''||strlen($t)>20) throw new RuntimeException('Invalid tee name.');
    }
    foreach (['stablefordBase','scrambleBase','ctpPerMade'] as $k) {
        $v=$c['fees'][$k]??null;
        if (!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>999||abs((float)$v-round((float)$v,2))>0.00001) throw new RuntimeException('Invalid fee: '.$k);
        $c['fees'][$k]=(float)$v;
    }
    date_default_timezone_set($c['timezone']);
    return $config=$c;
}
function golf_connect(bool $selectDatabase=true): mysqli {
    $c=golf_config();
    $db=new mysqli($c['db_host'],$c['db_user'],$c['db_password'],$selectDatabase?$c['db_name']:null,(int)($c['db_port']??3306));
    $db->set_charset('utf8mb4');
    return $db;
}
function golf_courses(): array { return golf_config()['courses']; }
function golf_course_names(): array { return array_keys(golf_courses()); }
function golf_course_name(string $name): string {
    foreach (golf_course_names() as $v) if (strcasecmp(trim($name),$v)===0) return $v;
    return '';
}
function golf_round_predicate(mysqli $db,string $alias=''): string {
    if ($alias!=='' && !preg_match('/^[a-z][a-z0-9_]*$/iD',$alias)) throw new InvalidArgumentException('Invalid alias.');
    $names=array_map(static function($name) use ($db) { return "'".$db->real_escape_string($name)."'"; },golf_course_names());
    return ($alias!==''?$alias.'.':'').'course IN ('.implode(',',$names).')';
}
function golf_fee(string $key): float { return golf_config()['fees'][$key]; }
function golf_html($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function golf_json($v): string { return json_encode($v,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR); }
function golf_write_lock_name(): string { return 'golfadmin:'.substr(hash('sha256',golf_config()['db_name']),0,54); }
function golf_lock(mysqli $db): void {
    $s=$db->prepare('SELECT GET_LOCK(?,10) AS acquired'); $name=golf_write_lock_name(); $s->bind_param('s',$name); $s->execute(); $r=$s->get_result()->fetch_assoc(); $s->close();
    if ((int)($r['acquired']??0)!==1) throw new RuntimeException('Another update is running. Please try again.');
}
function golf_unlock(mysqli $db): void {
    try { $s=$db->prepare('SELECT RELEASE_LOCK(?)'); $name=golf_write_lock_name(); $s->bind_param('s',$name); $s->execute(); $s->close(); } catch(Throwable $ignored) {}
}
