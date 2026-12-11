<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace qformat_llmimport;

defined('MOODLE_INTERNAL') || die();

/**
 * Keeps track of the import jobs a user started and resolves the question bank target of a job.
 *
 * A job id alone is never enough to read a job or to import its questions: the id must be in the session of the user
 * who started it, and that user must still be allowed to import into the category that was chosen.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class job_access {

    /** @var string Session key holding the jobs of this user. */
    const SESSION_KEY = 'qformat_llmimport_jobs';

    /** @var int Number of jobs remembered per session. */
    const MAX_JOBS = 20;

    /**
     * Remember a job that was started in this session.
     *
     * @param string $job Job id.
     * @param array $info Keys: categoryid, matchgrades, stoponerror, filename.
     */
    public static function remember(string $job, array $info): void {
        global $SESSION, $USER;
        $jobs = isset($SESSION->{self::SESSION_KEY}) ? (array)$SESSION->{self::SESSION_KEY} : [];
        $info['userid'] = (int)$USER->id;
        $info['started'] = time();
        $jobs[$job] = $info;
        if (count($jobs) > self::MAX_JOBS) {
            $jobs = array_slice($jobs, -self::MAX_JOBS, null, true);
        }
        $SESSION->{self::SESSION_KEY} = $jobs;
    }

    /**
     * Return what was remembered about a job of the current user.
     *
     * @param string $job Job id.
     * @return array The info given to remember().
     * @throws \moodle_exception When the job is not one of this user's.
     */
    public static function recall(string $job): array {
        global $SESSION, $USER;
        $jobs = isset($SESSION->{self::SESSION_KEY}) ? (array)$SESSION->{self::SESSION_KEY} : [];
        if (!service_client::is_valid_job_id($job) || empty($jobs[$job]) || (int)$jobs[$job]['userid'] !== (int)$USER->id) {
            throw new \moodle_exception('error_unknownjob', 'qformat_llmimport');
        }
        return $jobs[$job];
    }

    /**
     * Forget a job once its questions were imported or it was cancelled.
     *
     * @param string $job Job id.
     */
    public static function forget(string $job): void {
        global $SESSION;
        if (isset($SESSION->{self::SESSION_KEY})) {
            $jobs = (array)$SESSION->{self::SESSION_KEY};
            unset($jobs[$job]);
            $SESSION->{self::SESSION_KEY} = $jobs;
        }
    }

    /**
     * Log the user in for the category of a job and check that they may import into it.
     *
     * This repeats what question/bank/importquestions/import.php does when it is called with a category only.
     *
     * @param int $categoryid Question category id.
     * @return \stdClass With category (including context), contexts (those allowing import), course and
     *     editparams (the course or module identifier question/edit.php expects).
     */
    public static function load_import_target(int $categoryid): \stdClass {
        global $DB, $COURSE, $PAGE;

        $category = $DB->get_record('question_categories', ['id' => $categoryid], '*', MUST_EXIST);
        $categorycontext = \context::instance_by_id($category->contextid);
        $category->context = $categorycontext;

        $contexts = new \core_question\local\bank\question_edit_contexts($categorycontext);
        $thiscontext = $contexts->lowest();
        $editparams = [];
        if ($thiscontext->contextlevel == CONTEXT_COURSE) {
            require_login($thiscontext->instanceid, false);
            $editparams['courseid'] = $thiscontext->instanceid;
        } else if ($thiscontext->contextlevel == CONTEXT_MODULE) {
            [$module, $cm] = get_module_from_cmid($thiscontext->instanceid);
            require_login($cm->course, false, $cm);
            $editparams['cmid'] = $cm->id;
        } else {
            require_login();
            $PAGE->set_context(\context_system::instance());
        }
        $contexts->require_one_edit_tab_cap('import');

        return (object)[
            'category' => $category,
            'contexts' => $contexts->having_one_edit_tab_cap('import'),
            'course' => $COURSE,
            'editparams' => $editparams,
        ];
    }
}
