<?php
require_once __DIR__.'/page.php';
golf_require_admin();
require __DIR__.'/connection/con.php';
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!golf_check_csrf()) throw new RuntimeException('Form expired.');
        $course=golf_course_name((string)($_POST['course']??'')); $tee=trim((string)($_POST['tee']??''));
        if (!$course||$tee===''||strlen($tee)>20) throw new RuntimeException('Select a valid course and enter a tee name (20 characters maximum).');
        $s=$con->prepare('INSERT INTO tees(course,tee_name) VALUES (?,?)'); $s->bind_param('ss',$course,$tee); $s->execute(); $s->close();
        header('Location: tees_admin.php?added=1'); exit;
    } catch(Throwable $e) { $error=$e instanceof mysqli_sql_exception?'Could not add tee. It may already exist.':$e->getMessage(); }
}
$rows=$con->query('SELECT course,tee_name FROM tees WHERE '.golf_round_predicate($con).' ORDER BY course,tee_name')->fetch_all(MYSQLI_ASSOC);
golf_page_header('Course tees',true); ?>
<h1>Course tees</h1>
<?php if ($error) golf_flash($error,'error'); if (isset($_GET['added'])) golf_flash('Tee added.'); ?>
<div class="grid"><section class="panel"><h2>Add a tee</h2><form method="post"><input type="hidden" name="csrf" value="<?= golf_html(golf_csrf()) ?>"><label for="course">Course</label><select id="course" name="course"><?php foreach (golf_course_names() as $course): ?><option><?= golf_html($course) ?></option><?php endforeach; ?></select><label for="tee">Tee name</label><input id="tee" name="tee" maxlength="20" required><div class="actions"><button>Add tee</button></div></form></section><section class="panel"><h2>Available tees</h2><table><thead><tr><th>Course</th><th>Tee</th></tr></thead><tbody><?php foreach ($rows as $r): ?><tr><td><?= golf_html($r['course']) ?></td><td><?= golf_html($r['tee_name']) ?></td></tr><?php endforeach; ?></tbody></table></section></div>
<?php golf_page_footer(); ?>
