<?php
// Make a template course own its questions: every quiz slot in <courseid> that points at a question in a
// course-category or system context gets a copy of that question in the course's own bank (same category
// names under "Template bank"), and the slot is repointed to the copy. Random slots are reported, not changed.
// usage: php template_localise_qbank.php <courseid> [--apply]
define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');
\core\session\manager::set_user(get_admin());
$courseid = (int)($argv[1] ?? 0); $apply = in_array('--apply', $argv, true);
$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
$cctx = context_course::instance($courseid);
$slots = $DB->get_records_sql("
    SELECT r.id AS refid, r.questionbankentryid AS beid, r.version, s.slot, q.name AS quiz, be.questioncategoryid AS cat,
           qc.name AS catname, x.contextlevel
      FROM {quiz_slots} s
      JOIN {quiz} q ON q.id = s.quizid
      JOIN {question_references} r ON r.itemid = s.id AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
      JOIN {question_bank_entries} be ON be.id = r.questionbankentryid
      JOIN {question_categories} qc ON qc.id = be.questioncategoryid
      JOIN {context} x ON x.id = qc.contextid
     WHERE q.course = ? AND x.contextlevel IN (?, ?)", [$courseid, CONTEXT_SYSTEM, CONTEXT_COURSECAT]);
$random = $DB->count_records_sql("
    SELECT COUNT(1) FROM {question_set_references} r JOIN {quiz_slots} s ON s.id = r.itemid JOIN {quiz} q ON q.id = s.quizid
     WHERE q.course = ? AND r.component = 'mod_quiz'", [$courseid]);
$byentry = [];
foreach ($slots as $s) { $byentry[$s->beid][] = $s; }
echo json_encode(['course' => $course->shortname, 'shared_slots' => count($slots), 'distinct_questions' => count($byentry),
                  'random_slots_unchanged' => $random]) . "\n";
if (!$apply) { exit(0); }

$top = question_get_top_category($cctx->id, true);
$parent = $DB->get_record('question_categories', ['contextid' => $cctx->id, 'parent' => $top->id, 'name' => 'Template bank'])
    ?: $DB->get_record('question_categories', ['id' => question_make_default_categories([$cctx])->id]);
if ($parent->name !== 'Template bank') {
    $parent = (object)['name' => 'Template bank', 'contextid' => $cctx->id, 'info' => '', 'infoformat' => FORMAT_HTML,
                       'stamp' => make_unique_id_code(), 'parent' => $top->id, 'sortorder' => 999];
    $parent->id = $DB->insert_record('question_categories', $parent);
}
$catmap = []; $copied = [];
function local_cat($srccat) {
    global $DB, $catmap, $cctx, $parent;
    if (isset($catmap[$srccat])) { return $catmap[$srccat]; }
    $name = $DB->get_field('question_categories', 'name', ['id' => $srccat]);
    $c = $DB->get_record('question_categories', ['contextid' => $cctx->id, 'parent' => $parent->id, 'name' => $name]);
    if (!$c) {
        $c = (object)['name' => $name, 'contextid' => $cctx->id, 'info' => '', 'infoformat' => FORMAT_HTML,
                      'stamp' => make_unique_id_code(), 'parent' => $parent->id, 'sortorder' => 999];
        $c->id = $DB->insert_record('question_categories', $c);
    }
    return $catmap[$srccat] = $c;
}
function copy_entry($beid, $version, $srccat) {
    global $DB, $course, $cctx, $copied;
    if (isset($copied[$beid])) { return $copied[$beid]; }
    $qid = $version
        ? $DB->get_field('question_versions', 'questionid', ['questionbankentryid' => $beid, 'version' => $version])
        : $DB->get_field_sql("SELECT questionid FROM {question_versions} WHERE questionbankentryid = ? ORDER BY version DESC",
                             [$beid], IGNORE_MULTIPLE);
    $q = question_bank::load_question_data($qid);
    get_question_options($q, true);
    $exp = new qformat_xml(); $exp->setCourse($course); $exp->setQuestions([$q]);
    $exp->setContexts([context_system::instance(), $cctx]); $exp->setCattofile(false); $exp->setContexttofile(false);
    if (!$exp->exportpreprocess()) { throw new moodle_exception("export failed for question $qid"); }
    $xml = $exp->exportprocess(false);
    $file = make_request_directory() . '/q.xml'; file_put_contents($file, $xml);
    $imp = new qformat_xml(); $imp->setCategory(local_cat($srccat)); $imp->setContexts([$cctx]); $imp->setCourse($course);
    $imp->setFilename($file); $imp->setRealfilename('q.xml'); $imp->setMatchgrades('error'); $imp->setStoponerror(true);
    $imp->setCatfromfile(false); $imp->setContextfromfile(false); $imp->displayprogress = false;
    ob_start(); $ok = $imp->importpreprocess() && $imp->importprocess(); ob_end_clean();
    if (!$ok || empty($imp->questionids)) { throw new moodle_exception("import failed for question $qid"); }
    return $copied[$beid] = $DB->get_field('question_versions', 'questionbankentryid', ['questionid' => reset($imp->questionids)]);
}
$done = 0; $failed = [];
foreach ($byentry as $beid => $refs) {
    $s = $refs[0];
    try { $newbe = copy_entry($beid, $s->version, $s->cat); }
    catch (Throwable $e) { $failed[] = ['entry' => $beid, 'quiz' => $s->quiz, 'error' => $e->getMessage()]; continue; }
    foreach ($refs as $r) { $DB->set_field('question_references', 'questionbankentryid', $newbe, ['id' => $r->refid]);
                            $DB->set_field('question_references', 'version', null, ['id' => $r->refid]); }
    $done++;
}
// Random slots: copy every question of each shared filter category, then point the filter at the local copy.
$rand = 0;
foreach ($DB->get_records_sql("SELECT r.id, r.filtercondition FROM {question_set_references} r JOIN {quiz_slots} s ON s.id = r.itemid
                               JOIN {quiz} q ON q.id = s.quizid WHERE q.course = ? AND r.component = 'mod_quiz'", [$courseid]) as $r) {
    $fc = json_decode($r->filtercondition, true);
    $vals = $fc['filter']['category']['values'] ?? [];
    $new = [];
    foreach ($vals as $cat) {
        $lvl = $DB->get_field_sql("SELECT x.contextlevel FROM {question_categories} qc JOIN {context} x ON x.id = qc.contextid WHERE qc.id = ?", [$cat]);
        if (!in_array((int)$lvl, [CONTEXT_SYSTEM, CONTEXT_COURSECAT], true)) { $new[] = $cat; continue; }
        $local = local_cat($cat);
        $have = array_flip($DB->get_fieldset_sql("SELECT q.name FROM {question} q JOIN {question_versions} v ON v.questionid = q.id
             JOIN {question_bank_entries} be ON be.id = v.questionbankentryid WHERE be.questioncategoryid = ?", [$local->id]));
        $ready = $DB->get_records_sql("SELECT be.id, (SELECT q.name FROM {question_versions} v JOIN {question} q ON q.id = v.questionid
             WHERE v.questionbankentryid = be.id ORDER BY v.version DESC LIMIT 1) AS name
             FROM {question_bank_entries} be WHERE be.questioncategoryid = ? AND EXISTS (SELECT 1 FROM {question_versions} v
             WHERE v.questionbankentryid = be.id AND v.status = 'ready')", [$cat]);
        foreach ($ready as $be => $row) {
            if (isset($have[$row->name])) { continue; }
            try { copy_entry($be, null, $cat); $have[$row->name] = true; }
            catch (Throwable $e) { $failed[] = ['entry' => $be, 'random_cat' => $cat, 'error' => $e->getMessage()]; }
        }
        $new[] = (int)local_cat($cat)->id;
    }
    if ($new !== $vals) {
        $fc['filter']['category']['values'] = $new;
        $DB->set_field('question_set_references', 'filtercondition', json_encode($fc), ['id' => $r->id]);
        $DB->set_field('question_set_references', 'questionscontextid', $cctx->id, ['id' => $r->id]);
        $rand++;
    }
}
rebuild_course_cache($courseid, true);
echo json_encode(['copied_questions' => count($copied), 'fixed_entries' => $done, 'repointed_slots' => count($slots), 'random_slots_repointed' => $rand, 'failed' => $failed]) . "\n";
