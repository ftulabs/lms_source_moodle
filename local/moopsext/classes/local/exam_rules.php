<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Quiz-level FTDS exam rules (ported from tin314-course/exam_rules_lib.php and
 * deploy_final_real.php). Question-level rules live in the moodle-exam-builder skill.
 *
 *  R1 deferred feedback: MC/TF show nothing until submit; CodeRunner keeps its Check button
 *  R2 review: attempt, correctness, marks, specific feedback during + after; never the right answer
 *  R3 CodeRunner: 10 free checks, then -10 %, -20 %, ...
 *  R4 shuffle questions, 1 attempt
 *  R5 exam password + Safe Exam Browser (configured manually, with a quit password)
 */
class exam_rules {

    const PENALTY_REGIME = '0, 0, 0, 0, 0, 0, 0, 0, 0, 10, 20, ...';

    /** Mock / practice exams keep their content and settings when a course is cloned. */
    const MOCK_RE = '/(mock|sample|practice|thử|luyện|ôn tập|demo)/iu';

    public static function is_mock(string $quizname): bool {
        return (bool)preg_match(self::MOCK_RE, $quizname);
    }

    public static function random_password(int $len = 10): string {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    /**
     * Apply every rule to one quiz. Passwords: keep the existing exam password unless one is
     * given; generate one if the quiz has none. Returns log lines (never the passwords).
     */
    public static function apply(int $quizid, string $password = '', string $quitpassword = '', bool $seb = false,
            bool $browserexam = true): array {
        global $DB;
        $during = 0x10000;
        $after = 0x1000 | 0x100 | 0x10;
        $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $quizid, $quiz->course, false, MUST_EXIST);

        $password = $password !== '' ? $password : ($quiz->password !== '' ? $quiz->password : self::random_password());
        $DB->update_record('quiz', (object)[
            'id' => $quizid,
            'preferredbehaviour' => 'deferredfeedback',
            'reviewattempt' => $during | $after,
            'reviewcorrectness' => $during | $after,
            'reviewmaxmarks' => $during | $after,
            'reviewmarks' => $during | $after,
            'reviewspecificfeedback' => $during | $after,
            'reviewgeneralfeedback' => 0,
            'reviewrightanswer' => 0,
            'reviewoverallfeedback' => 0,
            'attempts' => 1,
            'password' => $password,
            'timemodified' => time(),
        ]);

        $qids = self::question_ids($quizid);
        $ncoding = 0;
        if ($qids) {
            [$in, $params] = $DB->get_in_or_equal($qids);
            $ncoding = $DB->count_records_select('question_coderunner_options', "questionid $in", $params);
            $DB->set_field_select('question_coderunner_options', 'penaltyregime', self::PENALTY_REGIME,
                "questionid $in", $params);
        }
        $DB->set_field('quiz_sections', 'shufflequestions', 1, ['quizid' => $quizid]);

        $sebstate = 'off';
        $browserstate = 'off';
        if ($seb) {
            self::enable_seb($quizid, (int)$cm->id, $quitpassword !== '' ? $quitpassword : self::random_password());
            self::set_browser_exam($quizid, false);
            $sebstate = 'on';
        } else if ($browserexam) {
            $browserstate = self::set_browser_exam($quizid, true) ? 'on' : 'unavailable (quizaccess_examlock not installed)';
            self::disable_seb($quizid);
        }
        return ["'{$quiz->name}': 1 attempt, deferred feedback, review set, shuffle on, password set, "
            . "{$ncoding} coding question(s) on the 10-free-checks regime, SEB {$sebstate}, "
            . "browser exam {$browserstate}"];
    }

    /** Current question ids of a quiz, in slot order. */
    public static function question_ids(int $quizid): array {
        global $DB;
        return $DB->get_fieldset_sql(
            "SELECT qv.questionid
               FROM {quiz_slots} s
               JOIN {question_references} r ON r.component = 'mod_quiz' AND r.questionarea = 'slot' AND r.itemid = s.id
               JOIN {question_versions} qv ON qv.questionbankentryid = r.questionbankentryid
              WHERE s.quizid = ?
                AND qv.version = COALESCE(r.version, (SELECT MAX(v2.version) FROM {question_versions} v2
                                                       WHERE v2.questionbankentryid = r.questionbankentryid))
           ORDER BY s.slot", [$quizid]);
    }

    /** Remove every slot (questions stay in the bank). */
    public static function empty_quiz(int $quizid): int {
        global $DB;
        $quizobj = \mod_quiz\quiz_settings::create($quizid);
        $structure = $quizobj->get_structure();
        $n = 0;
        $slots = $DB->get_fieldset_select('quiz_slots', 'slot', 'quizid = ? ORDER BY slot DESC', [$quizid]);
        foreach ($slots as $slot) {
            $structure->remove_slot((int)$slot);
            $n++;
        }
        \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();
        return $n;
    }

    /**
     * Browser exam (quizaccess_examlock): no-install monitoring (fullscreen, departures, room view)
     * plus CodeRunner "Check" run in the student's browser on the example tests only. Hidden tests
     * are graded once on Jobe at submit, so Jobe does no work during the exam.
     * Turning it on also puts all questions on one page (page changes leave fullscreen).
     *
     * @return bool false if quizaccess_examlock is not installed
     */
    public static function set_browser_exam(int $quizid, bool $on): bool {
        global $DB;
        if (!$DB->get_manager()->table_exists('quizaccess_examlock')) {
            return false;
        }
        $existing = $DB->get_record('quizaccess_examlock', ['quizid' => $quizid]);
        if (!$on) {
            // Monitoring off; the in-browser Check (browsercheck) keeps working on its own.
            if ($existing) {
                $DB->set_field('quizaccess_examlock', 'enabled', 0, ['id' => $existing->id]);
            }
            return true;
        }
        $record = (object)['quizid' => $quizid, 'enabled' => 1, 'browsercheck' => 1];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('quizaccess_examlock', $record);
        } else {
            $DB->insert_record('quizaccess_examlock', $record);
        }
        if ((int)$DB->get_field('quiz', 'questionsperpage', ['id' => $quizid]) !== 0) {
            $DB->set_field('quiz', 'questionsperpage', 0, ['id' => $quizid]);
            quiz_repaginate_questions($quizid, 0);
        }
        return true;
    }

    /** Whether the browser exam is on for a quiz. */
    public static function browser_exam_on(int $quizid): bool {
        global $DB;
        return $DB->get_manager()->table_exists('quizaccess_examlock')
            && $DB->record_exists('quizaccess_examlock', ['quizid' => $quizid, 'enabled' => 1]);
    }

    /** Switch SEB off if it is configured. */
    public static function disable_seb(int $quizid): void {
        $rec = \quizaccess_seb\seb_quiz_settings::get_record(['quizid' => $quizid]);
        if ($rec && (int)$rec->get('requiresafeexambrowser') !== \quizaccess_seb\settings_provider::USE_SEB_NO) {
            $rec->set('requiresafeexambrowser', \quizaccess_seb\settings_provider::USE_SEB_NO);
            $rec->save();
        }
    }

    public static function enable_seb(int $quizid, int $cmid, string $quitpassword): void {
        $settings = (object)[
            'quizid' => $quizid, 'cmid' => $cmid, 'templateid' => 0,
            'requiresafeexambrowser' => \quizaccess_seb\settings_provider::USE_SEB_CONFIG_MANUALLY,
            'showsebtaskbar' => 1, 'showwificontrol' => 0, 'showreloadbutton' => 1, 'showtime' => 1,
            'showkeyboardlayout' => 1, 'allowuserquitseb' => 1, 'quitpassword' => $quitpassword,
            'linkquitseb' => '', 'userconfirmquit' => 1, 'enableaudiocontrol' => 0,
            'muteonstartup' => 0, 'allowspellchecking' => 0, 'allowreloadinexam' => 1,
            'activateurlfiltering' => 0, 'filterembeddedcontent' => 0, 'expressionsallowed' => '',
            'regexallowed' => '', 'expressionsblocked' => '', 'regexblocked' => '',
            'allowedbrowserexamkeys' => '', 'showsebdownloadlink' => 1,
            'allowcapturecamera' => 0, 'allowcapturemicrophone' => 0,
        ];
        $existing = \quizaccess_seb\seb_quiz_settings::get_record(['quizid' => $quizid]);
        if ($existing) {
            $existing->from_record($settings);
            $existing->save();
        } else {
            (new \quizaccess_seb\seb_quiz_settings(0, $settings))->save();
        }
    }
}
