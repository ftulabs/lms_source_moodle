<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/format/xml/format.php');
require_once($CFG->dirroot . '/question/engine/bank.php');
require_once($CFG->dirroot . '/lib/questionlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\ws;

/**
 * Import a Moodle Question XML blob into a course's question bank,
 * then optionally create a new quiz containing those questions.
 *
 * Main entry point for automated quiz creation from teacher materials
 * (docx/pdf/image → Xavier → XML → this function → live quiz).
 */
class import_quiz_xml extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'     => new external_value(PARAM_INT,  'Target course ID'),
            'xmlcontent'   => new external_value(PARAM_RAW,  'Moodle question XML as a string'),
            'categoryname' => new external_value(PARAM_TEXT, 'Question bank category name (created if missing)', VALUE_DEFAULT, 'Imported'),
            'createquiz'   => new external_value(PARAM_INT,  '1 = also create a quiz with these questions', VALUE_DEFAULT, 1),
            'quizname'     => new external_value(PARAM_TEXT, 'Name of the quiz (required when createquiz=1)', VALUE_DEFAULT, ''),
            'quizintro'    => new external_value(PARAM_RAW,  'HTML intro for the quiz', VALUE_DEFAULT, ''),
            'timeopen'     => new external_value(PARAM_TEXT, 'Quiz open date YYYY-MM-DD HH:MM (empty = not set)', VALUE_DEFAULT, ''),
            'timeclose'    => new external_value(PARAM_TEXT, 'Quiz close date YYYY-MM-DD HH:MM (empty = not set)', VALUE_DEFAULT, ''),
            'timelimit'    => new external_value(PARAM_INT,  'Time limit in seconds (0 = none)', VALUE_DEFAULT, 0),
            'sectionnum'   => new external_value(PARAM_INT,  'Course section number to place the quiz in', VALUE_DEFAULT, 0),
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED,
                'Verified email of the teacher (OWUI bot): must teach the course; import runs as that teacher', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'categoryid'   => new external_value(PARAM_INT,  'Question category ID'),
            'imported'     => new external_value(PARAM_INT,  'Number of questions imported'),
            'questionids'  => new external_multiple_structure(new external_value(PARAM_INT, 'Question ID')),
            'quizid'       => new external_value(PARAM_INT,  'New quiz ID (0 if not created)'),
            'quizurl'      => new external_value(PARAM_URL,  'URL to the new quiz (empty if not created)'),
            'log'          => new external_value(PARAM_RAW,  'Operation log'),
        ]);
    }

    public static function execute(
        $courseid, $xmlcontent, $categoryname = 'Imported', $createquiz = 1,
        $quizname = '', $quizintro = '', $timeopen = '', $timeclose = '',
        $timelimit = 0, $sectionnum = 0, $requesteremail = ''
    ): array {
        global $USER;
        $email = trim((string)$requesteremail);
        if ($email === '') {
            return self::do_import($courseid, $xmlcontent, $categoryname, $createquiz, $quizname, $quizintro,
                $timeopen, $timeclose, $timelimit, $sectionnum);
        }
        [$teacher] = ws::teacher_course($email, (int)$courseid);
        $bot = $USER;
        try {
            \core\session\manager::set_user($teacher);
            return self::do_import($courseid, $xmlcontent, $categoryname, $createquiz, $quizname, $quizintro,
                $timeopen, $timeclose, $timelimit, $sectionnum);
        } finally {
            \core\session\manager::set_user($bot);
        }
    }

    private static function do_import(
        $courseid, $xmlcontent, $categoryname, $createquiz, $quizname, $quizintro, $timeopen, $timeclose,
        $timelimit, $sectionnum
    ): array {
        global $CFG, $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid'     => $courseid,
            'xmlcontent'   => $xmlcontent,
            'categoryname' => $categoryname,
            'createquiz'   => $createquiz,
            'quizname'     => $quizname,
            'quizintro'    => $quizintro,
            'timeopen'     => $timeopen,
            'timeclose'    => $timeclose,
            'timelimit'    => $timelimit,
            'sectionnum'   => $sectionnum,
        ]);

        $courseid = $params['courseid'];
        self::validate_context(\context_course::instance($courseid));
        require_capability('moodle/question:add', \context_course::instance($courseid));

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $coursecontext = \context_course::instance($courseid);
        $log = [];
        $log[] = "=== Import quiz XML into course [{$courseid}] {$course->shortname} ===";

        // ── Get or create question category ──
        $parentcat = question_get_top_category($coursecontext->id, true);
        $category = $DB->get_record('question_categories', [
            'contextid' => $coursecontext->id,
            'name'      => $params['categoryname'],
        ]);

        if (!$category) {
            $category = new \stdClass();
            $category->name         = $params['categoryname'];
            $category->info         = 'Auto-imported by local_moopsext';
            $category->infoformat   = FORMAT_HTML;
            $category->contextid    = $coursecontext->id;
            $category->parent       = $parentcat->id;
            $category->sortorder    = 999;
            $category->stamp        = make_unique_id_code();
            $category->idnumber     = null;
            $category->id = $DB->insert_record('question_categories', $category);
            $log[] = "Created question category '{$category->name}' (id={$category->id})";
        } else {
            $log[] = "Using existing category '{$category->name}' (id={$category->id})";
        }

        // ── Import XML using Moodle's qformat_xml ──
        $qformat = new \qformat_xml();
        $qformat->setCategory($category);
        $qformat->setContexts([$coursecontext]);
        $qformat->setCourse($course);
        $qformat->setFilename(''); // we pass content directly
        $qformat->setRealfilename('imported.xml');
        $qformat->setMatchgrades('error');
        $qformat->setCatfromfile(false);
        $qformat->setContextfromfile(false);
        $qformat->setStoponerror(true);

        // qformat_xml expects to read from a file; write to a temp file
        $tmpfile = tempnam(sys_get_temp_dir(), 'qimport');
        file_put_contents($tmpfile, $params['xmlcontent']);
        $qformat->setFilename($tmpfile);

        // Capture any PHP output Moodle emits during import
        ob_start();
        try {
            if (!$qformat->importpreprocess()) {
                throw new \moodle_exception('Import preprocess failed');
            }
            if (!$qformat->importprocess()) {
                throw new \moodle_exception('Import process failed');
            }
            $qformat->importpostprocess();
        } catch (\Throwable $e) {
            ob_end_clean();
            @unlink($tmpfile);
            throw new \moodle_exception('XML import failed: ' . $e->getMessage());
        }
        ob_end_clean();
        @unlink($tmpfile);

        // Collect imported question IDs from the target category
        $sql = "SELECT q.id
                FROM {question} q
                JOIN {question_versions} qv ON qv.questionid = q.id
                JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                WHERE qbe.questioncategoryid = :catid
                ORDER BY q.id DESC
                LIMIT :lim";
        $limit = max(1, count($qformat->questionids ?? []));
        $questionids = [];
        if (!empty($qformat->questionids)) {
            $questionids = array_values($qformat->questionids);
        } else {
            // Fallback: pick the most recently created questions in this category
            $records = $DB->get_records_sql($sql, ['catid' => $category->id, 'lim' => $limit]);
            $questionids = array_map(fn($r) => (int)$r->id, $records);
        }

        $imported = count($questionids);
        $log[] = "Imported {$imported} questions";

        // ── Optionally create a quiz ──
        $quizid = 0;
        $quizurl = '';
        if ($params['createquiz'] && $imported > 0) {
            if (empty($params['quizname'])) {
                throw new \moodle_exception('quizname is required when createquiz=1');
            }

            // Find the quiz module ID in modules table
            $module = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);

            // Create quiz record
            $quiz = new \stdClass();
            $quiz->course       = $courseid;
            $quiz->name         = $params['quizname'];
            $quiz->intro        = $params['quizintro'];
            $quiz->introformat  = FORMAT_HTML;
            $quiz->timeopen     = $params['timeopen']  ? strtotime($params['timeopen'])  : 0;
            $quiz->timeclose    = $params['timeclose'] ? strtotime($params['timeclose']) : 0;
            $quiz->timelimit    = (int)$params['timelimit'];
            $quiz->overduehandling = 'autosubmit';
            $quiz->preferredbehaviour = 'deferredfeedback';
            $quiz->attempts     = 0;
            $quiz->grademethod  = 1;
            $quiz->decimalpoints = 2;
            $quiz->questiondecimalpoints = -1;
            $quiz->reviewattempt = 0x10000 | 0x1000 | 0x100 | 0x10; // default review options
            $quiz->reviewcorrectness = 0x10000 | 0x1000 | 0x100 | 0x10;
            $quiz->reviewmarks = 0x10000 | 0x1000 | 0x100 | 0x10;
            $quiz->reviewspecificfeedback = 0x10000 | 0x1000 | 0x100 | 0x10;
            $quiz->reviewgeneralfeedback = 0x10000 | 0x1000 | 0x100 | 0x10;
            $quiz->reviewrightanswer = 0x10000 | 0x1000 | 0x100 | 0x10;
            $quiz->reviewoverallfeedback = 0x10000 | 0x1000 | 0x100 | 0x10;
            $quiz->questionsperpage = 1;
            $quiz->navmethod    = 'free';
            $quiz->shuffleanswers = 1;
            $quiz->sumgrades    = 0;
            $quiz->grade        = 10;
            $quiz->timecreated  = time();
            $quiz->timemodified = time();
            $quiz->password     = '';
            $quiz->subnet       = '';
            $quiz->browsersecurity = '-';
            $quiz->delay1       = 0;
            $quiz->delay2       = 0;
            $quiz->showuserpicture = 0;
            $quiz->showblocks   = 0;
            $quiz->completionattemptsexhausted = 0;
            $quiz->completionpass = 0;
            $quiz->allowofflineattempts = 0;

            $quizid = $DB->insert_record('quiz', $quiz);
            $quiz->id = $quizid;

            // Create course_modules entry
            $cm = new \stdClass();
            $cm->course   = $courseid;
            $cm->module   = $module->id;
            $cm->instance = $quizid;
            $cm->section  = 0; // will be set by course_add_cm_to_section
            $cm->visible  = 1;
            $cm->groupmode = 0;
            $cm->groupingid = 0;
            $cm->added    = time();
            $cm->id = add_course_module($cm);

            // Add to section
            course_add_cm_to_section($course, $cm->id, $params['sectionnum']);

            // Add questions to the quiz as a new section with random slot numbers
            $slot = 1;
            foreach ($questionids as $qid) {
                quiz_add_quiz_question($qid, $quiz, 0);
            }

            // Recalculate sumgrades
            quiz_update_sumgrades($quiz);

            rebuild_course_cache($courseid, true);
            purge_all_caches();

            $quizurl = $CFG->wwwroot . '/mod/quiz/view.php?id=' . $cm->id;
            $log[] = "Created quiz '{$params['quizname']}' (id={$quizid}, cmid={$cm->id})";
            $log[] = "URL: {$quizurl}";
        }

        return [
            'categoryid'  => (int)$category->id,
            'imported'    => $imported,
            'questionids' => array_map('intval', $questionids),
            'quizid'      => (int)$quizid,
            'quizurl'     => $quizurl,
            'log'         => implode("\n", $log),
        ];
    }
}
