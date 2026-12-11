<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Generic, allow-listed record access for the teacher assistant ("script gateway").
 *
 * The model (or a script it wrote) reads rows and proposes field changes; this class enforces:
 *  - only tables in TABLES, only the listed readable / writable fields;
 *  - every row must belong to a course the teacher edits (course_scope::courses);
 *    question rows: every quiz using the question must be in scope (shared bank questions used
 *    by other teachers' quizzes are read-only), and a question VERSION that already has attempts
 *    is never edited in place (op new_question_version first);
 *  - writes are previewed as a before -> after diff and applied in one transaction, then the
 *    right caches/events are refreshed and an audit line is logged.
 * Accounts, roles, enrolments, grades of attempts and site settings are deliberately NOT here.
 */
class record_gateway {

    const MAX_ROWS = 500;
    const MAX_OPS = 200;

    /** table => [scope kind, readable fields ('*' = all except hidden), writable fields, ops allowed] */
    const TABLES = [
        'course' => ['course', 'id,fullname,shortname,startdate,enddate,visible', 'fullname,startdate,enddate', 'update'],
        'course_sections' => ['course', '*', 'name,summary,visible,availability', 'update'],
        'course_modules' => ['course', 'id,course,module,instance,section,visible,availability,completion,idnumber', 'visible,availability', 'update'],
        'modules' => ['global', 'id,name', '', ''],
        'quiz' => ['course', '*', 'name,intro,timeopen,timeclose,timelimit,overduehandling,graceperiod,preferredbehaviour,'
            . 'attempts,grademethod,decimalpoints,questiondecimalpoints,reviewattempt,reviewcorrectness,reviewmaxmarks,reviewmarks,'
            . 'reviewspecificfeedback,reviewgeneralfeedback,reviewrightanswer,reviewoverallfeedback,questionsperpage,navmethod,'
            . 'shuffleanswers,password,subnet,browsersecurity,delay1,delay2,showuserpicture,showblocks', 'update'],
        'quiz_sections' => ['quiz', '*', 'heading,shufflequestions', 'update'],
        'quiz_slots' => ['quiz', '*', 'maxmark,requireprevious', 'update'],
        'quiz_overrides' => ['quiz', '*', '', ''],
        'quiz_attempts' => ['quiz', 'id,quiz,userid,attempt,state,timestart,timefinish,sumgrades,preview', '', ''],
        'quizaccess_seb_quizsettings' => ['quiz', 'id,quizid,cmid,requiresafeexambrowser,showsebtaskbar,allowuserquitseb,'
            . 'quitpassword,linkquitseb,userconfirmquit,allowreloadinexam,showsebdownloadlink',
            'requiresafeexambrowser,quitpassword,allowuserquitseb,userconfirmquit,allowreloadinexam,showsebdownloadlink', 'update'],
        'question_references' => ['qref', '*', '', ''],
        'question_versions' => ['question', '*', '', ''],
        'question' => ['question', 'id,name,questiontext,generalfeedback,defaultmark,qtype,timemodified', 'name,questiontext,generalfeedback,defaultmark', 'update'],
        'question_answers' => ['question', '*', 'answer,fraction,feedback', 'update'],
        'question_coderunner_options' => ['question', '*', 'answer,answerpreload,penaltyregime,precheck,showsource,'
            . 'allornothing,validateonsave,displayfeedback,giveupallowed', 'update'],
        'question_coderunner_tests' => ['question', '*', 'testcode,stdin,expected,extra,useasexample,display,hiderestiffail,mark', 'update,insert,delete'],
        'assign' => ['course', 'id,course,name,duedate,cutoffdate,allowsubmissionsfromdate,gradingduedate,grade,maxattempts',
            'name,duedate,cutoffdate,allowsubmissionsfromdate,gradingduedate', 'update'],
        'grade_items' => ['gradecourse', 'id,courseid,itemname,itemtype,itemmodule,iteminstance,grademax,hidden,locked,sortorder', 'hidden', 'update'],
    ];

    /** question_coderunner_tests insert: required/default fields. */
    const TEST_DEFAULTS = ['testtype' => 0, 'testcode' => '', 'stdin' => '', 'expected' => '', 'extra' => '',
        'useasexample' => 0, 'display' => 'HIDE', 'hiderestiffail' => 0, 'mark' => 1.0];

    private static function spec(string $table): array {
        if (!isset(self::TABLES[$table])) {
            throw requester::error("Table '{$table}' is not available. Tables: " . implode(', ', array_keys(self::TABLES)) . '.');
        }
        [$kind, $read, $write, $ops] = self::TABLES[$table];
        return ['kind' => $kind, 'read' => $read, 'write' => $write === '' ? [] : explode(',', $write),
            'ops' => $ops === '' ? [] : explode(',', $ops)];
    }

    private static function fieldcol(string $table): string {
        return ['question_answers' => 'question'][$table] ?? 'questionid';
    }

    /** Course ids a row belongs to. For question rows: courses of every quiz using it (+ owning course bank). */
    public static function row_courses(string $table, \stdClass $row): array {
        global $DB;
        $kind = self::spec($table)['kind'];
        switch ($kind) {
            case 'global':
                return [];
            case 'course':
                return [(int)($table === 'course' ? $row->id : $row->course)];
            case 'gradecourse':
                return [(int)$row->courseid];
            case 'quiz':
                // quiz_attempts and quiz_overrides name the column 'quiz'; the others 'quizid'.
                $quizid = isset($row->quizid) ? $row->quizid : $row->quiz;
                return [(int)$DB->get_field('quiz', 'course', ['id' => $quizid])];
            case 'qref':
                $ctx = \context::instance_by_id((int)$row->usingcontextid, IGNORE_MISSING);
                $cctx = $ctx ? $ctx->get_course_context(false) : null;
                return $cctx ? [(int)$cctx->instanceid] : [];
            case 'question':
                $qid = (int)($table === 'question' ? $row->id : $row->{self::fieldcol($table)});
                return self::question_courses($qid);
        }
        return [];
    }

    public static function question_courses(int $qid): array {
        global $DB;
        $quizcourses = $DB->get_fieldset_sql("
            SELECT DISTINCT qz.course
              FROM {question_versions} qv
              JOIN {question_references} r ON r.questionbankentryid = qv.questionbankentryid
                   AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
              JOIN {quiz_slots} s ON s.id = r.itemid
              JOIN {quiz} qz ON qz.id = s.quizid
             WHERE qv.questionid = ?", [$qid]);
        $bank = $DB->get_field_sql("
            SELECT ctx.instanceid FROM {question_versions} qv
              JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
              JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
              JOIN {context} ctx ON ctx.id = qc.contextid AND ctx.contextlevel = ?
             WHERE qv.questionid = ?", [CONTEXT_COURSE, $qid]);
        return array_values(array_unique(array_map('intval', array_merge($quizcourses, $bank ? [$bank] : []))));
    }

    /** Readable when ANY owning course is in scope; writable only when ALL are (and there is at least one). */
    private static function check_row(string $table, \stdClass $row, array $scope, bool $write): void {
        if (self::spec($table)['kind'] === 'global') {
            if ($write) {
                throw requester::error("{$table} is read-only.");
            }
            return;
        }
        $courses = self::row_courses($table, $row);
        $in = array_intersect($courses, $scope);
        if (!$in || ($write && count($in) !== count($courses))) {
            throw requester::error("{$table} id {$row->id}: " . ($in ? 'also used by courses you do not teach ('
                . implode(', ', array_diff($courses, $scope)) . '), so it is read-only for you.' : 'not in a course you teach.'));
        }
    }

    private static function visible_fields(string $table, \stdClass $row): array {
        $spec = self::spec($table)['read'];
        $arr = (array)$row;
        return $spec === '*' ? $arr : array_intersect_key($arr, array_flip(explode(',', $spec)));
    }

    /** Read rows. $filter: {field: value | [values]}; must narrow to the teacher's scope after loading. */
    public static function read(\stdClass $teacher, string $table, array $filter, string $fields = '', int $limit = 100): array {
        global $DB;
        self::spec($table);
        $cols = array_keys($DB->get_columns($table));
        if (!$filter) {
            throw requester::error('Give a filter, e.g. {"course": 74} or {"quizid": 971}.');
        }
        $where = [];
        $params = [];
        foreach ($filter as $f => $v) {
            if (!in_array($f, $cols, true)) {
                throw requester::error("{$table} has no column '{$f}'. Columns: " . implode(', ', $cols));
            }
            if (is_array($v)) {
                if (!$v) {
                    return [];
                }
                [$sql, $p] = $DB->get_in_or_equal(array_values($v), SQL_PARAMS_QM);
                $where[] = "{$f} {$sql}";
                $params = array_merge($params, $p);
            } else if ($v === null) {
                $where[] = "{$f} IS NULL";
            } else {
                $where[] = "{$f} = ?";
                $params[] = $v;
            }
        }
        $limit = max(1, min(self::MAX_ROWS, $limit));
        $rows = $DB->get_records_select($table, implode(' AND ', $where), $params, 'id', '*', 0, $limit + 1);
        $scope = course_scope::courses((int)$teacher->id);
        $out = [];
        $skipped = [];
        foreach ($rows as $row) {
            try {
                self::check_row($table, $row, $scope, false);
            } catch (\moodle_exception $e) {
                // Skip rows outside the teacher's courses instead of failing the whole read (the assistant
                // otherwise retries the same list minus one id, round after round).
                $skipped[] = (int)$row->id;
                continue;
            }
            $vis = self::visible_fields($table, $row);
            if ($fields !== '') {
                $vis = array_intersect_key($vis, array_flip(array_merge(['id'], explode(',', $fields))));
            }
            $out[] = $vis;
        }
        return [array_slice($out, 0, $limit), count($rows) > $limit, $skipped];
    }

    /**
     * Validate ops and build the preview. ops: [{op: update|insert|delete|new_question_version, table, id, set: {...}}]
     * Returns [lines, plan]. Nothing is written.
     */
    public static function plan(\stdClass $teacher, array $ops): array {
        global $DB;
        if (!$ops) {
            throw requester::error('No operations given.');
        }
        if (count($ops) > self::MAX_OPS) {
            throw requester::error('At most ' . self::MAX_OPS . ' operations at once.');
        }
        $scope = course_scope::courses((int)$teacher->id);
        $lines = [];
        $plan = [];
        foreach (array_values($ops) as $i => $op) {
            $n = $i + 1;
            $kind = (string)($op['op'] ?? 'update');
            $table = (string)($op['table'] ?? ($kind === 'new_question_version' ? 'question' : ''));
            $spec = self::spec($table);
            if ($kind === 'new_question_version') {
                $q = $DB->get_record('question', ['id' => (int)($op['id'] ?? 0)]);
                if (!$q) {
                    throw requester::error("op {$n}: question " . ($op['id'] ?? '?') . ' not found.');
                }
                self::check_row('question', $q, $scope, true);
                // question_versioner::new_version copies only CodeRunner's option tables, so a
                // new version of any other qtype would be a broken question.
                if ($q->qtype !== 'coderunner') {
                    throw requester::error("op {$n}: question {$q->id} is a {$q->qtype} question; "
                        . 'new_question_version supports CodeRunner questions only. Edit it in Moodle instead.');
                }
                $lines[] = "op {$n}: new version of question {$q->id} \"{$q->name}\" (old attempts keep the old version; "
                    . 'later ops in this batch must use the new id, so run this op ALONE first).';
                $plan[] = ['op' => $kind, 'table' => 'question', 'id' => (int)$q->id];
                continue;
            }
            if (!in_array($kind, $spec['ops'], true)) {
                throw requester::error("op {$n}: '{$kind}' is not allowed on {$table}" . ($spec['ops'] ? ' (allowed: '
                    . implode(', ', $spec['ops']) . ')' : ' (read-only)') . '.');
            }
            $set = (array)($op['set'] ?? []);
            foreach (array_keys($set) as $f) {
                if (!in_array($f, $spec['write'], true) && !($kind === 'insert' && $f === self::fieldcol($table))) {
                    throw requester::error("op {$n}: field {$table}.{$f} cannot be changed. Writable: " . implode(', ', $spec['write']) . '.');
                }
            }
            if ($kind === 'insert') {
                $owner = (int)($set[self::fieldcol($table)] ?? 0);
                $row = (object)array_merge(self::TEST_DEFAULTS, $set, ['id' => 0, self::fieldcol($table) => $owner]);
                self::check_row($table, $row, $scope, true);
                self::guard_question($owner, $n);
                $lines[] = "op {$n}: insert into {$table} " . json_encode($set, JSON_UNESCAPED_UNICODE);
                $plan[] = ['op' => 'insert', 'table' => $table, 'row' => $row];
                continue;
            }
            $row = $DB->get_record($table, ['id' => (int)($op['id'] ?? 0)]);
            if (!$row) {
                throw requester::error("op {$n}: {$table} id " . ($op['id'] ?? '?') . ' not found.');
            }
            self::check_row($table, $row, $scope, true);
            if ($spec['kind'] === 'question') {
                self::guard_question((int)($table === 'question' ? $row->id : $row->{self::fieldcol($table)}), $n);
            }
            if ($kind === 'delete') {
                $lines[] = "op {$n}: delete {$table} id {$row->id}";
                $plan[] = ['op' => 'delete', 'table' => $table, 'id' => (int)$row->id];
                continue;
            }
            if (!$set) {
                throw requester::error("op {$n}: nothing to set.");
            }
            $diff = [];
            foreach ($set as $f => $v) {
                if ((string)$row->$f !== (string)$v) {
                    $diff[] = "{$f}: " . self::short($row->$f) . ' -> ' . self::short($v);
                }
            }
            if ($diff) {
                $lines[] = "op {$n}: {$table} id {$row->id}: " . implode('; ', $diff);
                $plan[] = ['op' => 'update', 'table' => $table, 'id' => (int)$row->id, 'set' => $set];
            } else {
                $lines[] = "op {$n}: {$table} id {$row->id}: already set, skipped";
            }
        }
        return [$lines, $plan];
    }

    private static function guard_question(int $qid, int $n): void {
        global $DB;
        if ($qid && $DB->record_exists('question_attempts', ['questionid' => $qid])) {
            throw requester::error("op {$n}: question {$qid} already has student attempts - editing it would change "
                . "existing grades. First run op new_question_version on it, then edit the NEW question id.");
        }
    }

    private static function short($v): string {
        $s = $v === null ? 'NULL' : (string)$v;
        $s = str_replace(["\r", "\n"], ['', '\\n'], $s);
        return '"' . (\core_text::strlen($s) > 120 ? \core_text::substr($s, 0, 117) . '...' : $s) . '"';
    }

    /** Apply a validated plan in one transaction; returns result lines. */
    public static function apply(\stdClass $teacher, array $plan): array {
        global $DB;
        $out = [];
        $touched = ['course' => [], 'quiz' => [], 'question' => [], 'cm' => []];
        $tx = $DB->start_delegated_transaction();
        foreach ($plan as $p) {
            $t = $p['table'];
            if ($p['op'] === 'new_question_version') {
                [$new, $vno] = question_versioner::new_version($p['id']);
                $out[] = "question {$p['id']}: new version {$vno} = question {$new}";
                $touched['question'][] = $new;
                continue;
            }
            if ($p['op'] === 'insert') {
                $id = $DB->insert_record($t, $p['row']);
                $out[] = "inserted {$t} id {$id}";
                $owner = (int)$p['row']->{self::fieldcol($t)};
                $touched['question'][] = $owner;
                continue;
            }
            $row = $DB->get_record($t, ['id' => $p['id']], '*', MUST_EXIST);
            if ($p['op'] === 'delete') {
                $DB->delete_records($t, ['id' => $p['id']]);
                $out[] = "deleted {$t} id {$p['id']}";
            } else {
                $DB->update_record($t, (object)(['id' => $p['id']] + $p['set']));
                $out[] = "updated {$t} id {$p['id']}";
            }
            $kind = self::spec($t)['kind'];
            if ($kind === 'question') {
                $touched['question'][] = (int)($t === 'question' ? $row->id : $row->{self::fieldcol($t)});
            } else if ($kind === 'quiz' || $t === 'quiz') {
                $touched['quiz'][] = (int)($t === 'quiz' ? $row->id : $row->quizid);
            } else if ($t === 'course_modules') {
                $touched['cm'][] = (int)$row->id;
            }
            foreach (self::row_courses($t, $row) as $c) {
                $touched['course'][] = $c;
            }
        }
        $tx->allow_commit();
        foreach (array_unique($touched['question']) as $qid) {
            \question_bank::notify_question_edited($qid);
        }
        foreach (array_unique($touched['quiz']) as $quizid) {
            $quiz = $DB->get_record('quiz', ['id' => $quizid]);
            $cm = $quiz ? get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course) : null;
            if ($cm) {
                $quiz->coursemodule = $cm->id;
                quiz_update_events($quiz);
                \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
                $touched['course'][] = (int)$quiz->course;
            }
        }
        \cache_helper::purge_by_event('changesinquizaccess');
        foreach (array_unique($touched['course']) as $c) {
            rebuild_course_cache($c, true);
        }
        error_log("local_moopsext records apply by user={$teacher->id}: " . json_encode($plan, JSON_UNESCAPED_UNICODE));
        return $out;
    }
}
