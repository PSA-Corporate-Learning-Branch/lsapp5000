<?php

require __DIR__ . '/bootstrap.php';
/** @var string $repo Path supplied by the demo bootstrap. */
/** @var string $sampleRoot Isolated data directory supplied by the demo bootstrap. */
foreach (['', '/logs/intranet', '/logs/public'] as $dir) {
    if (!is_dir($sampleRoot . $dir)) {
        mkdir($sampleRoot . $dir, 0700, true);
    }
}
if (file_exists(TEST_DB_PATH)) {
    fwrite(STDERR, "Demo already exists at $sampleRoot. Reusing it.\n");
    exit(0);
}
$db = new PDO('sqlite:' . TEST_DB_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('audit_actor', fn() => 'demo', 0);
$db->sqliteCreateFunction('audit_ip', fn() => 'demo', 0);
$db->sqliteCreateFunction('audit_diff', fn($a, $b) => null, 2);
$db->exec(file_get_contents($repo . '/tests/setup.sql'));
$db->exec("INSERT INTO people (idir, first_name, last_name, name, email, status, super, role_level) VALUES ('DEMO', 'Demo', 'Presenter', 'Demo Presenter', 'presenter@example.test', 'Active', '1', 2)");
$courses = [
 ['DEMO-101', 'Coaching conversations', 'coaching'],
 ['DEMO-102', 'Accessible documents', 'accessibility'],
 ['DEMO-103', 'Planning a project', 'projects'],
 ['DEMO-104', 'Working with information', 'information'],
 ['DEMO-105', 'Welcome to the public service', 'welcome'],
];
$insert = $db->prepare("INSERT INTO courses (course_id, course_name, course_name_slug, status, course_description, legacy_content_folder, legacy_content_source, platform) VALUES (?, ?, ?, 'Active', 'Fictional course for the leadership demonstration. All traffic shown is synthetic.', ?, 'learning', 'PSA Learning System')");
foreach ($courses as [$id, $name, $slug]) {
    $insert->execute([$id, $name, $slug, $slug]);
}
require $repo . '/includes/analytics_jobs_service.php';
$aDb = new PDO('sqlite:' . $sampleRoot . '/analytics.db');
$aDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$aDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
// @phpstan-ignore function.notFound (Provided by the separate analytics worktree.)
analyticsEnsureSchema($aDb);
$rule = $aDb->prepare("INSERT INTO course_paths (course_id, host, path_prefix, origin) VALUES (?, ?, ?, ?)");
foreach ($courses as [$id, $name, $slug]) {
    $rule->execute([$id, 'gww.bcpublicservice.gov.bc.ca', '/learning/' . $slug . '/', 'auto:legacy']);
    $rule->execute([$id, '*', $id, 'auto:site_key']);
}
$hit = $aDb->prepare("INSERT INTO hits (source,via,ts_utc,date_local,host,path,hit_type,status,title,referrer_host,referrer_path,site_key,course_id,visitor_key,ministry,ua_browser,ua_os,ua_device) VALUES (?,?,?,?,?,?,?,200,?,?,?,?,?,?,?,?,?,?)");
$ministries = ['Ministry A (sample)', 'Ministry B (sample)', 'Ministry C (sample)', 'Ministry D (sample)', 'Ministry E (sample)'];
mt_srand(424);
$aDb->beginTransaction();
for ($day = 89; $day >= 0; $day--) {
    $date = date('Y-m-d', strtotime("-$day days"));
    $count = (int)(90 + (89 - $day) * 1.8 + mt_rand(0, 75));
    if ((int)date('N', strtotime($date)) >= 6) {
        $count = (int)($count * .22);
    }
    for ($i = 0; $i < $count; $i++) {
        $choice = mt_rand(1, 100);
        $c = $choice <= 40 ? 0 : ($choice <= 62 ? 1 : ($choice <= 79 ? 2 : ($choice <= 91 ? 3 : 4)));
        [$id, $name, $slug] = $courses[$c];
        $public = mt_rand(1, 100) <= 15;
        $beacon = !$public && mt_rand(1, 100) <= 12;
        $unassigned = !$beacon && mt_rand(1, 100) <= 6;
        $download = !$beacon && mt_rand(1, 100) <= 14;
        $page = $download ? 'conversation-guide.pdf' : ['','preparing.html','practice.html','reflection.html'][mt_rand(0, 3)];
        $host = $beacon ? 'partner-learning.example' : ($public ? 'learn.bcpublicservice.gov.bc.ca' : 'gww.bcpublicservice.gov.bc.ca');
        $path = $unassigned ? '/learning/shared-resources/guide.html' : '/learning/' . $slug . '/' . $page;
        $visitor = mt_rand(1, 175);
        $hit->execute([$public ? 'public' : 'intranet',$beacon ? 'beacon' : 'log', $date . sprintf(' %02d:%02d:00', mt_rand(15, 22), mt_rand(0, 59)), $date,$host,$path,$download ? 'download' : 'page', $beacon ? $name : null, mt_rand(1, 10) > 3 ? 'learninghub.gov.bc.ca' : null, null,$beacon ? $id : null,$unassigned ? null : $id,$public ? null : hash('sha256', 'fictional-visitor-' . $visitor),$public ? null : $ministries[$visitor % 5],['Edge','Chrome','Safari'][mt_rand(0, 2)],mt_rand(1, 10) > 2 ? 'Windows' : 'iOS',mt_rand(1, 10) > 2 ? 'Desktop' : 'Mobile']);
    }
}
$aDb->commit();
foreach (['intranet','public'] as $source) {
    $log = $sampleRoot . '/logs/' . $source . '/u_ex' . date('ymd') . '.log';
    file_put_contents($log, "# Synthetic demonstration only. Not a production log.\n");
    $aDb->prepare("INSERT INTO ingest_runs (started_at,finished_at,source,lines_read,hits_stored) VALUES (?,?,?,?,?)")->execute([gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s'),$source,500,420]);
}
// @phpstan-ignore function.notFound (Provided by the separate analytics worktree.)
$result = analyticsMaintenanceRun($aDb, ['require_ingest_caught_up' => false], date('Y-m-d'));
$db->exec("UPDATE courses SET item_code=course_id, elm_course_id=substr(course_id,6), platform='PSA Learning System'");
$db->exec("UPDATE scheduled_tasks SET enabled=0");
$a = new PDO('sqlite:' . $sampleRoot . '/analytics.db');
foreach (['intranet','public'] as $s) {
    $a->prepare("INSERT OR REPLACE INTO log_files(source,log_dir,filename,byte_offset,size_seen,last_ts,updated_at) VALUES (?,?,?,50,50,?,?)")->execute([$s,$sampleRoot . '/logs/' . $s,'u_ex' . date('ymd') . '.log',gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s')]);
}

echo 'Sample hits: ' . $aDb->query('SELECT COUNT(*) FROM hits')->fetchColumn() . "\n";
echo "Isolated data: $sampleRoot\n";
