<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\exam_validator;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Write NEW questions into a course question bank (a new or existing category): multiple-choice / true-false
 * theory questions and CodeRunner questions (SQL, Python, ...).
 *
 * CodeRunner expected outputs are never typed by anyone: each question is imported with its tests, the reference
 * answer is run through the question's own prototype on Jobe, and what it prints becomes the expected output.
 * The question is then re-graded: the reference must score 1.0 and an empty answer less. A question that fails
 * (reference errors, prints nothing, or does not score 1.0) is deleted again and reported, so the bank never
 * keeps a broken question.
 *
 * dryrun=1 validates and lists what would be created (nothing is written); dryrun=0 creates.
 */
class create_questions extends external_api {

    const MAX = 30;
    const PENALTY = '0, 0, 0, 0, 0, 0, 0, 0, 0, 10, ...';

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course whose question bank receives the questions'),
            'categoryname' => new external_value(PARAM_TEXT, 'Category to create or reuse in that course'),
            'questions' => new external_value(PARAM_RAW, 'JSON list of questions (see the tool description)'),
            'dryrun' => new external_value(PARAM_BOOL, '1 = validate and preview, 0 = create', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | done'),
            'categoryid' => new external_value(PARAM_INT, 'Category id (0 in a preview)'),
            'questionids' => new external_multiple_structure(new external_value(PARAM_INT, 'Created question id')),
            'summary' => new external_value(PARAM_RAW, 'Human readable result, one line per question'),
        ]);
    }

    public static function execute($requesteremail, $courseid, $categoryname, $questions, $dryrun = true): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'courseid', 'categoryname',
            'questions', 'dryrun'));
        [$teacher] = ws::teacher_course($p['requesteremail'], (int)$p['courseid']);
        $cat = trim($p['categoryname']);
        if ($cat === '') {
            throw requester::error('categoryname is required.');
        }
        $qs = self::normalise((string)$p['questions'], (int)$p['courseid']);

        $lines = [];
        foreach ($qs as $i => $q) {
            $lines[] = sprintf('%d. [%s] %s', $i + 1, $q['kind'] === 'coderunner' ? $q['prototype'] : $q['kind'],
                $q['name']);
        }
        if ($p['dryrun']) {
            return ['status' => 'preview', 'categoryid' => 0, 'questionids' => [],
                'summary' => "PREVIEW (nothing created). " . count($qs) . " question(s) into category '{$cat}':\n"
                    . implode("\n", $lines)];
        }

        $r = import_quiz_xml::execute((int)$p['courseid'], self::to_xml($qs), $cat, 0, '', '', '', '', 0, 0,
            $p['requesteremail']);
        $ids = array_map('intval', $r['questionids']);
        if (count($ids) !== count($qs)) {
            throw requester::error('Moodle imported ' . count($ids) . ' of ' . count($qs) . ' questions; check the '
                . "category {$r['categoryid']}.\n" . $r['log']);
        }

        $kept = [];
        $out = [];
        foreach ($qs as $i => $q) {
            $qid = $ids[$i];
            if ($q['kind'] !== 'coderunner') {
                $kept[] = $qid;
                $out[] = sprintf('%d. id %d OK  %s', $i + 1, $qid, $q['name']);
                continue;
            }
            try {
                $detail = self::fill_expected($qid, $q['answer']);
                $kept[] = $qid;
                $out[] = sprintf('%d. id %d OK  %s | %s', $i + 1, $qid, $q['name'], $detail);
            } catch (\Throwable $e) {
                question_delete_question($qid);
                $out[] = sprintf('%d. NOT CREATED  %s | %s', $i + 1, $q['name'], $e->getMessage());
            }
        }
        $bad = count($qs) - count($kept);
        return ['status' => 'done', 'categoryid' => (int)$r['categoryid'], 'questionids' => $kept,
            'summary' => sprintf("Created %d question(s) in category '%s' (id %d)%s:\n%s", count($kept), $cat,
                $r['categoryid'], $bad ? ", {$bad} rejected (fix and send only those again)" : '', implode("\n", $out))];
    }

    /**
     * Validate the JSON into a uniform list.
     *
     * @param string $json
     * @param int $courseid
     * @return array
     */
    private static function normalise(string $json, int $courseid): array {
        $in = json_decode($json, true);
        if (!is_array($in) || !$in || array_keys($in) !== range(0, count($in) - 1)) {
            throw requester::error('questions must be a non-empty JSON list.');
        }
        if (count($in) > self::MAX) {
            throw requester::error('At most ' . self::MAX . ' questions per call.');
        }
        $default = null;
        $out = [];
        foreach ($in as $n => $q) {
            $label = 'Question ' . ($n + 1);
            if (!is_array($q)) {
                throw requester::error("{$label}: must be an object.");
            }
            $type = strtolower(trim((string)($q['type'] ?? '')));
            $name = trim((string)($q['name'] ?? ''));
            $text = trim((string)($q['text'] ?? ''));
            if ($name === '' || $text === '') {
                throw requester::error("{$label}: name and text are required.");
            }
            $mark = (float)($q['mark'] ?? 1);
            $base = ['name' => \core_text::substr($name, 0, 250), 'text' => $text, 'mark' => $mark > 0 ? $mark : 1,
                'feedback' => trim((string)($q['feedback'] ?? ''))];
            if ($type === 'multichoice' || $type === 'truefalse') {
                $opts = $type === 'truefalse' ? ['Đúng', 'Sai'] : array_values(array_map('strval', (array)($q['options'] ?? [])));
                $opts = array_values(array_filter(array_map('trim', $opts), fn($o) => $o !== ''));
                if (count($opts) < 2) {
                    throw requester::error("{$label}: needs at least 2 options.");
                }
                $correct = [];
                foreach ((array)($q['correct'] ?? []) as $c) {
                    $c = is_string($c) && preg_match('/^[A-Za-z]$/', $c) ? ord(strtoupper($c)) - 65 : (int)$c;
                    if ($c < 0 || $c >= count($opts)) {
                        throw requester::error("{$label}: correct answer {$c} is not an option (0-based index or letter).");
                    }
                    $correct[$c] = true;
                }
                if (!$correct) {
                    throw requester::error("{$label}: give correct (letters like \"B\" or 0-based indexes).");
                }
                $out[] = $base + ['kind' => 'multichoice', 'options' => $opts, 'correct' => array_keys($correct),
                    'shuffle' => $type !== 'truefalse' && !empty($q['shuffle'] ?? true)];
            } else if ($type === 'coderunner' || $type === 'sql' || $type === 'python') {
                $answer = (string)($q['answer'] ?? '');
                if (trim($answer) === '') {
                    throw requester::error("{$label}: a CodeRunner question needs its reference answer.");
                }
                $proto = trim((string)($q['prototype'] ?? ''));
                if ($proto === '') {
                    $default = $default ?? self::course_prototype($courseid, $type);
                    $proto = $default;
                }
                if (!self::prototype_exists($proto)) {
                    throw requester::error("{$label}: CodeRunner prototype '{$proto}' does not exist on this site.");
                }
                $tests = [];
                foreach ((array)($q['tests'] ?? []) as $t) {
                    if (is_array($t)) {
                        $tests[] = ['testcode' => (string)($t['testcode'] ?? ''), 'stdin' => (string)($t['stdin'] ?? ''),
                            'hidden' => !empty($t['hidden'])];
                    }
                }
                if (!$tests) {
                    // SQL-style prototypes run the answer itself: one shown example plus one hidden check.
                    $tests = [['testcode' => '-- Test 1', 'stdin' => '', 'hidden' => false],
                        ['testcode' => '-- Test 2', 'stdin' => '', 'hidden' => true]];
                }
                if (!array_filter($tests, fn($t) => $t['hidden'])) {
                    $tests[count($tests) - 1]['hidden'] = true;
                }
                $out[] = $base + ['kind' => 'coderunner', 'prototype' => $proto, 'answer' => $answer, 'tests' => $tests,
                    'preload' => (string)($q['preload'] ?? '')];
            } else {
                throw requester::error("{$label}: type must be multichoice, truefalse, sql, python or coderunner.");
            }
        }
        return $out;
    }

    /** The CodeRunner type this course's own coding questions use most (sql_* for SQL, python* for Python). */
    private static function course_prototype(int $courseid, string $type): string {
        global $DB;
        $ctx = \context_course::instance($courseid);
        $like = $type === 'python' ? 'python%' : ($type === 'sql' ? 'sql%' : '%');
        $r = $DB->get_records_sql("
            SELECT o.coderunnertype, COUNT(1) n
              FROM {question_coderunner_options} o
              JOIN {question_versions} qv ON qv.questionid = o.questionid
              JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
              JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
             WHERE qc.contextid = ? AND o.prototypetype = 0 AND o.coderunnertype LIKE ?
          GROUP BY o.coderunnertype ORDER BY n DESC", [$ctx->id, $like], 0, 1);
        if (!$r) {
            throw requester::error("This course has no {$type} CodeRunner question to copy the type from; give "
                . "\"prototype\" (e.g. sql_AdventureWorksLT2019 or python3).");
        }
        return (string)reset($r)->coderunnertype;
    }

    private static function prototype_exists(string $type): bool {
        global $DB;
        return $DB->record_exists_select('question_coderunner_options', 'coderunnertype = ? AND prototypetype <> 0', [$type]);
    }

    /**
     * Run the reference through the question, store what each test printed as its expected output, re-check.
     *
     * @param int $qid
     * @param string $answer
     * @return string detail line
     */
    private static function fill_expected(int $qid, string $answer): string {
        global $DB;
        $tests = array_values($DB->get_records('question_coderunner_tests', ['questionid' => $qid], 'id ASC'));
        // CodeRunner stops at the first failing test and every test fails while its expected output is empty,
        // so fill them one pass at a time: each pass sets the first still-empty test from what the reference printed.
        for ($pass = 0, $filled = 0; $filled < count($tests) && $pass <= count($tests); $pass++) {
            \question_bank::notify_question_edited($qid);
            $quba = \question_engine::make_questions_usage_by_activity('local_moopsext', \context_system::instance());
            $quba->set_preferred_behaviour('deferredfeedback');
            $slot = $quba->add_question(\question_bank::load_question($qid), 1);
            $quba->start_question($slot);
            $quba->process_action($slot, ['answer' => $answer, 'language' => '', '-submit' => 1]);
            $quba->finish_question($slot);
            $outcome = unserialize((string)$quba->get_question_attempt($slot)->get_last_qt_var('_testoutcome', ''));
            if (!$outcome instanceof \qtype_coderunner_testing_outcome) {
                throw new \moodle_exception('no test outcome from CodeRunner');
            }
            if ($outcome->run_failed()) {
                throw new \moodle_exception('the reference did not run: ' . \core_text::substr(strip_tags(
                    (string)($outcome->errormessage ?? '')), 0, 300));
            }
            $results = array_values((array)$outcome->testresults);
            if (!isset($results[$filled])) {
                throw new \moodle_exception('CodeRunner returned no result for test ' . ($filled + 1));
            }
            $got = (string)($results[$filled]->got ?? '');
            if (trim($got) === '') {
                throw new \moodle_exception('the reference printed nothing for test ' . ($filled + 1));
            }
            if (preg_match('/(^\*\*\*|Traceback|\b(Msg \d+|SQL error|Error):)/m', $got)) {
                throw new \moodle_exception('the reference failed: ' . \core_text::substr(trim($got), 0, 300));
            }
            $DB->set_field('question_coderunner_tests', 'expected', $got, ['id' => $tests[$filled]->id]);
            $filled++;
        }
        \question_bank::notify_question_edited($qid);
        [$ok, $detail] = exam_validator::check_coderunner($qid, $answer);
        if (!$ok) {
            throw new \moodle_exception($detail);
        }
        return $detail;
    }

    /**
     * Moodle XML for the questions.
     *
     * @param array $qs
     * @return string
     */
    private static function to_xml(array $qs): string {
        $t = fn(string $s): string => '<text><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $s) . ']]></text>';
        $html = fn(string $s): string => preg_match('/<(p|br|pre|table|ul|ol|code|div)\b/i', $s) ? $s
            : '<p>' . nl2br(s($s)) . '</p>';
        $x = ['<?xml version="1.0" encoding="UTF-8"?>', '<quiz>'];
        foreach ($qs as $q) {
            if ($q['kind'] === 'multichoice') {
                $single = count($q['correct']) === 1;
                $x[] = '<question type="multichoice">';
                $x[] = '<name>' . $t($q['name']) . '</name>';
                $x[] = '<questiontext format="html">' . $t($html($q['text'])) . '</questiontext>';
                $x[] = '<generalfeedback format="html">' . $t($q['feedback'] !== '' ? $html($q['feedback']) : '')
                    . '</generalfeedback>';
                $x[] = '<defaultgrade>' . $q['mark'] . '</defaultgrade><penalty>0</penalty><hidden>0</hidden>';
                $x[] = '<single>' . ($single ? 'true' : 'false') . '</single>';
                $x[] = '<shuffleanswers>' . ($q['shuffle'] ? 'true' : 'false') . '</shuffleanswers>';
                $x[] = '<answernumbering>ABCD</answernumbering>';
                $ncorrect = count($q['correct']);
                $nwrong = count($q['options']) - $ncorrect;
                foreach ($q['options'] as $i => $o) {
                    $right = in_array($i, $q['correct'], true);
                    $frac = $single ? ($right ? 100 : 0) : ($right ? self::frac(100 / $ncorrect)
                        : ($nwrong ? -self::frac(100 / $nwrong) : 0));
                    $x[] = '<answer fraction="' . $frac . '" format="html">' . $t($html($o)) . '<feedback>'
                        . $t('') . '</feedback></answer>';
                }
                $x[] = '</question>';
                continue;
            }
            $x[] = '<question type="coderunner">';
            $x[] = '<name>' . $t($q['name']) . '</name>';
            $x[] = '<questiontext format="html">' . $t($html($q['text'])) . '</questiontext>';
            $x[] = '<generalfeedback format="html">' . $t($q['feedback'] !== '' ? $html($q['feedback']) : '')
                . '</generalfeedback>';
            $x[] = '<defaultgrade>' . $q['mark'] . '</defaultgrade><penalty>0</penalty><hidden>0</hidden>';
            $x[] = '<coderunnertype>' . s($q['prototype']) . '</coderunnertype><prototypetype>0</prototypetype>';
            $x[] = '<allornothing>1</allornothing><penaltyregime>' . self::PENALTY . '</penaltyregime>';
            $x[] = '<precheck>0</precheck><hidecheck>0</hidecheck><showsource>0</showsource>';
            $x[] = '<answerboxlines>12</answerboxlines><useace>1</useace>';
            $x[] = '<answer>' . s($q['answer']) . '</answer>';
            $x[] = '<validateonsave>0</validateonsave>';
            $x[] = '<answerpreload>' . s($q['preload']) . '</answerpreload>';
            $x[] = '<testcases>';
            foreach ($q['tests'] as $i => $tc) {
                $x[] = '<testcase testtype="0" useasexample="' . ($tc['hidden'] ? 0 : 1)
                    . '" hiderestiffail="0" mark="1.0000000">';
                $x[] = '<testcode>' . $t($tc['testcode']) . '</testcode><stdin>' . $t($tc['stdin']) . '</stdin>';
                $x[] = '<expected>' . $t('') . '</expected><extra>' . $t('') . '</extra>';
                $x[] = '<display>' . $t($tc['hidden'] ? 'HIDE' : 'SHOW') . '</display>';
                $x[] = '</testcase>';
            }
            $x[] = '</testcases>';
            $x[] = '</question>';
        }
        $x[] = '</quiz>';
        return implode("\n", $x);
    }

    /** Moodle only accepts these fractions in XML imports. */
    private static function frac(float $v): string {
        $allowed = [100, 90, 83.33333, 80, 75, 70, 66.66667, 60, 50, 40, 33.33333, 30, 25, 20, 16.66667, 14.28571,
            12.5, 11.11111, 10, 5];
        $best = 100;
        foreach ($allowed as $a) {
            if (abs($a - $v) < abs($best - $v)) {
                $best = $a;
            }
        }
        return (string)$best;
    }
}
