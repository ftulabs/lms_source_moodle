<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\exam_validator;
use local_moopsext\local\requester;
use local_moopsext\local\sandbox;
use local_moopsext\local\ws;

/**
 * Test cases of a CodeRunner question in a quiz the teacher teaches.
 *  action=list   : the tests (number, shown/hidden, example, code, stdin, expected) + whether a reference exists.
 *  action=update : hide tests and/or add tests. Expected outputs are NEVER typed by anyone: they are produced
 *                  by running a reference solution on Jobe, and that reference must first reproduce every
 *                  existing test. dryrun=1 previews; dryrun=0 applies, then re-grades reference (1.0) and an
 *                  empty stub (< 1.0). If the version already has attempts, the change becomes a new version.
 */
class code_tests extends external_api {

    const MAX_NEW = 20;

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id (0 if cmid is given)', VALUE_DEFAULT, 0),
            'cmid' => new external_value(PARAM_INT, 'Quiz course module id', VALUE_DEFAULT, 0),
            'slot' => new external_value(PARAM_INT, 'Question slot number in the quiz (0 = list coding slots)', VALUE_DEFAULT, 0),
            'action' => new external_value(PARAM_ALPHA, 'list | update', VALUE_DEFAULT, 'list'),
            'hide' => new external_value(PARAM_RAW_TRIMMED, '"" none, "auto" = every non-example test, or test numbers "2,3"', VALUE_DEFAULT, ''),
            'newtests' => new external_value(PARAM_RAW, 'JSON list of {"testcode": "...", "stdin": "..."} (expected is computed)', VALUE_DEFAULT, '[]'),
            'reference' => new external_value(PARAM_RAW, 'Reference solution; "" = the one stored in the question', VALUE_DEFAULT, ''),
            'saveanswer' => new external_value(PARAM_BOOL, 'Store the reference as the question answer', VALUE_DEFAULT, false),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = apply', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'list | preview | done | unchanged'),
            'questionid' => new external_value(PARAM_INT, 'Question id (0 for a slot listing)'),
            'name' => new external_value(PARAM_TEXT, 'Question or quiz name'),
            'summary' => new external_value(PARAM_RAW, 'Human readable result'),
        ]);
    }

    public static function execute($requesteremail, $quizid = 0, $cmid = 0, $slot = 0, $action = 'list', $hide = '',
                                   $newtests = '[]', $reference = '', $saveanswer = false, $dryrun = true): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'quizid', 'cmid', 'slot',
            'action', 'hide', 'newtests', 'reference', 'saveanswer', 'dryrun'));
        if ($p['cmid']) {
            $cm = get_coursemodule_from_id('quiz', $p['cmid']);
        } else if ($p['quizid']) {
            $q = $DB->get_record('quiz', ['id' => $p['quizid']]);
            $cm = $q ? get_coursemodule_from_instance('quiz', $q->id, $q->course) : false;
        } else {
            throw requester::error('Give the quiz id or the quiz link (cmid).');
        }
        if (!$cm) {
            throw requester::error('That quiz does not exist.');
        }
        ws::teacher_course($p['requesteremail'], (int)$cm->course);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $slots = self::coding_slots((int)$quiz->id);
        if (!$p['slot']) {
            $lines = array_map(fn($r) => sprintf('slot %d: question %d "%s" - %d tests, %d hidden, reference %s',
                $r->slot, $r->id, $r->name, $r->ntests, $r->nhidden, trim((string)$r->answer) === '' ? 'none' : 'stored'), $slots);
            return ['status' => 'list', 'questionid' => 0, 'name' => $quiz->name,
                'summary' => $lines ? implode("\n", $lines) : 'This quiz has no coding (CodeRunner) questions.'];
        }
        if (empty($slots[$p['slot']])) {
            throw requester::error("Slot {$p['slot']} of '{$quiz->name}' is not a coding question. Coding slots: "
                . (implode(', ', array_keys($slots)) ?: 'none') . '.');
        }
        $qrow = $slots[$p['slot']];
        $qid = (int)$qrow->id;
        $tests = array_values($DB->get_records('question_coderunner_tests', ['questionid' => $qid], 'id'));
        $opts = $DB->get_record('question_coderunner_options', ['questionid' => $qid], '*', MUST_EXIST);

        if ($p['action'] === 'list') {
            $out = [];
            foreach ($tests as $i => $t) {
                $out[] = sprintf("#%d [%s%s] %s%s\n   expected: %s", $i + 1, $t->display === 'HIDE' ? 'hidden' : 'shown',
                    $t->useasexample ? ', example' : '', trim((string)$t->testcode),
                    trim((string)$t->stdin) !== '' ? ' | stdin: ' . trim($t->stdin) : '', trim((string)$t->expected));
            }
            return ['status' => 'list', 'questionid' => $qid, 'name' => $qrow->name,
                'summary' => "Question {$qid} \"{$qrow->name}\" (reference " . (trim((string)$opts->answer) === '' ? 'NOT stored' : 'stored')
                    . ', used in ' . self::usage($qid) . "):\n" . implode("\n", $out)];
        }
        if ($p['action'] !== 'update') {
            throw requester::error('action must be list or update.');
        }
        $newversion = $DB->record_exists('question_attempts', ['questionid' => $qid]);

        // Which tests to hide.
        $tohide = [];
        if ($p['hide'] === 'auto') {
            foreach ($tests as $i => $t) {
                if (!$t->useasexample && $t->display !== 'HIDE') {
                    $tohide[] = $i;
                }
            }
            if (!array_filter($tests, fn($t) => (int)$t->useasexample === 1) && $tests) {
                throw requester::error('No test is marked as example; "auto" would hide everything. Give test numbers instead.');
            }
        } else if ($p['hide'] !== '') {
            foreach (preg_split('/[\s,;]+/', $p['hide'], -1, PREG_SPLIT_NO_EMPTY) as $n) {
                if (!ctype_digit($n) || (int)$n < 1 || (int)$n > count($tests)) {
                    throw requester::error("Test number {$n} does not exist (1.." . count($tests) . ').');
                }
                if ($tests[(int)$n - 1]->display !== 'HIDE') {
                    $tohide[] = (int)$n - 1;
                }
            }
        }
        $tohide = array_values(array_unique($tohide));
        if ($tests && count($tohide) + count(array_filter($tests, fn($t) => $t->display === 'HIDE')) >= count($tests)) {
            throw requester::error('At least one test must stay visible to students as an example.');
        }

        $new = json_decode($p['newtests'] === '' ? '[]' : $p['newtests'], true);
        if (!is_array($new)) {
            throw requester::error('newtests must be a JSON list of {"testcode": ..., "stdin": ...}.');
        }
        if (count($new) > self::MAX_NEW) {
            throw requester::error('At most ' . self::MAX_NEW . ' new tests at once.');
        }
        $new = array_values(array_map(fn($t) => ['testcode' => (string)($t['testcode'] ?? ''), 'stdin' => (string)($t['stdin'] ?? '')],
            array_filter($new, fn($t) => is_array($t) && trim(($t['testcode'] ?? '') . ($t['stdin'] ?? '')) !== '')));

        $ref = $p['reference'] !== '' ? $p['reference'] : (string)$opts->answer;
        $lines = [];
        if ($new || ($p['reference'] !== '' && $tests)) {
            if (trim($ref) === '') {
                throw requester::error('This question stores no reference solution. To add tests, give a reference '
                    . 'solution (reference=...): it is run on Jobe to produce the expected outputs, after it '
                    . 'reproduces every existing test. Nothing was changed.');
            }
            $all = array_merge(array_map(fn($t) => ['testcode' => (string)$t->testcode, 'stdin' => (string)$t->stdin], $tests), $new);
            $outs = self::run_reference($ref, $all);
            $bad = [];
            foreach ($tests as $i => $t) {
                if (self::norm($outs[$i]) !== self::norm((string)$t->expected)) {
                    $bad[] = sprintf("#%d expected %s, reference printed %s", $i + 1,
                        json_encode(trim((string)$t->expected), JSON_UNESCAPED_UNICODE), json_encode(trim($outs[$i]), JSON_UNESCAPED_UNICODE));
                }
            }
            if ($bad) {
                throw requester::error("The reference solution does not reproduce the existing tests, so it cannot be "
                    . "trusted to compute new expected outputs. Nothing was changed.\n" . implode("\n", $bad));
            }
            if ($tests) {
                $lines[] = 'Reference reproduces all ' . count($tests) . ' existing tests on Jobe.';
            }
            foreach ($new as $j => &$t) {
                $t['expected'] = rtrim($outs[count($tests) + $j]);
                if (preg_match('/^(Traceback|\w+Error\b)/m', $t['expected'])) {
                    throw requester::error('New test ' . ($j + 1) . ' makes the reference crash: ' . \core_text::substr($t['expected'], 0, 300)
                        . "\nNothing was changed.");
                }
                $lines[] = sprintf('+ new hidden test: %s%s  => expected %s', trim($t['testcode']),
                    trim($t['stdin']) !== '' ? ' | stdin: ' . trim($t['stdin']) : '', json_encode($t['expected'], JSON_UNESCAPED_UNICODE));
            }
            unset($t);
        }
        foreach ($tohide as $i) {
            $lines[] = sprintf('hide test #%d: %s', $i + 1, trim((string)$tests[$i]->testcode));
        }
        $savesans = $p['saveanswer'] && $p['reference'] !== '' && trim($p['reference']) !== trim((string)$opts->answer);
        if ($savesans) {
            $lines[] = 'store the reference as the question answer';
        }
        $head = "Question {$qid} \"{$qrow->name}\" (slot {$p['slot']}, used in " . self::usage($qid) . "):\n";
        if ($newversion) {
            $pinned = self::pinned_elsewhere($qid);
            $head .= "Students already answered this version, so the change is saved as a NEW VERSION: existing "
                . "attempts keep their grades, new attempts get the new tests."
                . ($pinned ? " Note: {$pinned} are pinned to an older version and will NOT change." : '') . "\n";
        }
        if (!$new && !$tohide && !$savesans) {
            return ['status' => 'unchanged', 'questionid' => $qid, 'name' => $qrow->name,
                'summary' => $head . implode("\n", $lines ?: ['nothing to change.'])];
        }
        if ($p['dryrun']) {
            return ['status' => 'preview', 'questionid' => $qid, 'name' => $qrow->name, 'summary' => $head . implode("\n", $lines)];
        }

        $tx = $DB->start_delegated_transaction();
        if ($newversion) {
            [$qid, $vno] = \local_moopsext\local\question_versioner::new_version($qid);
            $tests = array_values($DB->get_records('question_coderunner_tests', ['questionid' => $qid], 'id'));
            $head .= "New version {$vno} = question {$qid}.\n";
        }
        foreach ($tohide as $i) {
            $DB->set_field('question_coderunner_tests', 'display', 'HIDE', ['id' => $tests[$i]->id]);
        }
        foreach ($new as $t) {
            $DB->insert_record('question_coderunner_tests', (object)['questionid' => $qid, 'testtype' => 0,
                'testcode' => $t['testcode'], 'stdin' => $t['stdin'], 'expected' => $t['expected'], 'extra' => '',
                'useasexample' => 0, 'display' => 'HIDE', 'hiderestiffail' => 0, 'mark' => 1.0]);
        }
        if ($savesans) {
            $DB->set_field('question_coderunner_options', 'answer', $p['reference'], ['questionid' => $qid]);
        }
        $tx->allow_commit();
        \question_bank::notify_question_edited($qid);
        [$ok, $detail] = exam_validator::check_coderunner($qid, $p['reference'] !== '' ? $p['reference'] : '');
        error_log("local_moopsext code_tests question={$qid} quiz={$quiz->id} hidden=" . count($tohide) . ' added=' . count($new));
        return ['status' => 'done', 'questionid' => $qid, 'name' => $qrow->name,
            'summary' => $head . implode("\n", $lines) . "\nCheck after saving: " . ($ok ? 'OK - ' : 'PROBLEM - ') . $detail];
    }

    /** Quizzes whose slot pins a specific older version of this question's bank entry. */
    private static function pinned_elsewhere(int $qid): string {
        global $DB;
        $rows = $DB->get_records_sql("
            SELECT DISTINCT qz.id, qz.name
              FROM {question_versions} qv
              JOIN {question_references} r ON r.questionbankentryid = qv.questionbankentryid
                   AND r.component = 'mod_quiz' AND r.questionarea = 'slot' AND r.version IS NOT NULL
              JOIN {quiz_slots} s ON s.id = r.itemid
              JOIN {quiz} qz ON qz.id = s.quizid
             WHERE qv.questionid = ?", [$qid]);
        return implode(', ', array_map(fn($r) => "'{$r->name}'", $rows));
    }

    /** Coding slots of a quiz (latest/pinned version), keyed by slot. */
    private static function coding_slots(int $quizid): array {
        global $DB;
        return $DB->get_records_sql("
            SELECT s.slot, q.id, q.name, o.answer,
                   (SELECT COUNT(1) FROM {question_coderunner_tests} t WHERE t.questionid = q.id) AS ntests,
                   (SELECT COUNT(1) FROM {question_coderunner_tests} t WHERE t.questionid = q.id AND t.display = 'HIDE') AS nhidden
              FROM {quiz_slots} s
              JOIN {question_references} r ON r.component = 'mod_quiz' AND r.questionarea = 'slot' AND r.itemid = s.id
              JOIN {question_versions} qv ON qv.questionbankentryid = r.questionbankentryid
              JOIN {question} q ON q.id = qv.questionid AND q.qtype = 'coderunner'
              JOIN {question_coderunner_options} o ON o.questionid = q.id
             WHERE s.quizid = ?
               AND qv.version = COALESCE(r.version, (SELECT MAX(v2.version) FROM {question_versions} v2
                                                      WHERE v2.questionbankentryid = r.questionbankentryid))
          ORDER BY s.slot", [$quizid]);
    }

    /** "quiz 'X' (course Y), ..." for every quiz slot that uses this question's bank entry. */
    private static function usage(int $qid): string {
        global $DB;
        $rows = $DB->get_records_sql("
            SELECT DISTINCT qz.id, qz.name, c.shortname
              FROM {question_versions} qv
              JOIN {question_references} r ON r.questionbankentryid = qv.questionbankentryid
                   AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
              JOIN {quiz_slots} s ON s.id = r.itemid
              JOIN {quiz} qz ON qz.id = s.quizid
              JOIN {course} c ON c.id = qz.course
             WHERE qv.questionid = ?", [$qid]);
        return implode(', ', array_map(fn($r) => "'{$r->name}' ({$r->shortname})", $rows)) ?: 'no quiz';
    }

    private static function norm(string $s): string {
        return trim(implode("\n", array_map('rtrim', explode("\n", str_replace("\r\n", "\n", $s)))));
    }

    /** Run the reference once per test (fresh namespace, stdin fed) in ONE Jobe job. */
    private static function run_reference(string $ref, array $tests): array {
        $payload = base64_encode(json_encode(['ref' => $ref, 'tests' => $tests]));
        $code = <<<PY
import base64, io, json, sys, traceback, contextlib
d = json.loads(base64.b64decode("{$payload}").decode())
res = []
for t in d["tests"]:
    buf = io.StringIO()
    sys.stdin = io.StringIO(t.get("stdin") or "")
    try:
        with contextlib.redirect_stdout(buf):
            g = {"__name__": "__main__"}
            exec(compile(d["ref"] + "\\n" + (t.get("testcode") or ""), "answer.py", "exec"), g)
    except SystemExit:
        pass
    except BaseException as e:
        buf.write("\\n" + "".join(traceback.format_exception_only(type(e), e)))
    res.append(buf.getvalue())
sys.stdin = sys.__stdin__
print("<<<CT>>>" + json.dumps(res))
PY;
        $r = sandbox::run($code, [], 30);
        $pos = strrpos($r['stdout'], '<<<CT>>>');
        if ($pos === false) {
            throw requester::error('Running the reference on Jobe failed: ' . \core_text::substr($r['stderr'] ?: $r['stdout'], 0, 500));
        }
        $outs = json_decode(substr($r['stdout'], $pos + 8), true);
        if (!is_array($outs) || count($outs) !== count($tests)) {
            throw requester::error('Unexpected sandbox output.');
        }
        return $outs;
    }
}
