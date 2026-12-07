<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\clone_jobs;
use local_moopsext\local\drive_archive;
use local_moopsext\local\exam_builder;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Preview (dryrun=1) or queue the Drive archive of a final exam: paper + answer key (.docx) per
 * paper and one answer file per student, into <term>/<class> of the exam archive folder.
 */
class archive_final_exam extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'papers' => new external_multiple_structure(new external_single_structure([
                'quizids' => new external_multiple_structure(new external_value(PARAM_INT, 'Quiz id')),
            ]), 'Papers (each = quizzes of one paper). Empty = every non-mock final quiz with questions, one paper each.',
                VALUE_DEFAULT, []),
            'drivefolder' => new external_value(PARAM_TEXT, '"<term folder>/<class folder>" to override the automatic match',
                VALUE_DEFAULT, ''),
            'approvername' => new external_value(PARAM_TEXT, 'Approver name on the paper', VALUE_DEFAULT, ''),
            'khoahoc' => new external_value(PARAM_TEXT, '"Khóa" line on the paper', VALUE_DEFAULT, ''),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = archive', VALUE_DEFAULT, true),
            'kind' => new external_value(PARAM_ALPHA, 'final | midterm', VALUE_DEFAULT, 'final'),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'jobid' => new external_value(PARAM_INT, 'Job id for clone_status (0 for a preview)'),
            'target' => new external_value(PARAM_TEXT, 'Drive path'),
            'summary' => new external_value(PARAM_RAW, 'What will be / was queued'),
        ]);
    }

    public static function execute($requesteremail, $courseid, $papers = [], $drivefolder = '', $approvername = '',
            $khoahoc = '', $dryrun = true, $kind = 'final'): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'courseid', 'papers',
            'drivefolder', 'approvername', 'khoahoc', 'dryrun', 'kind'));
        [$teacher, $course] = ws::teacher_course($p['requesteremail'], $p['courseid']);

        $groups = array_values(array_filter(array_map(fn($x) => $x['quizids'], $p['papers'])));
        $kind = $p['kind'] === 'midterm' ? 'midterm' : 'final';
        if (!$groups) {
            $section = exam_builder::exam_section($course->id, $kind);
            foreach (exam_builder::section_quizzes($course->id, $section) as $q) {
                if ($q->slots > 0 && !\local_moopsext\local\exam_rules::is_mock($q->name)) {
                    $groups[] = [(int)$q->id];
                }
            }
        }
        if (!$groups) {
            throw requester::error("No {$kind} exam quiz with questions found in this course.");
        }
        $all = [];
        foreach ($groups as $g) {
            if (ws::exam_kind($course->id, $g) !== $kind) {
                throw requester::error("Paper " . implode('+', $g) . " is not in the {$kind} section.");
            }
            $all = array_merge($all, array_map('intval', $g));
        }
        [$insql, $params] = $DB->get_in_or_equal($all);
        $students = $DB->count_records_sql("SELECT COUNT(DISTINCT userid) FROM {quiz_attempts}
                                             WHERE quiz {$insql} AND state = 'finished' AND preview = 0", $params);
        $open = $DB->count_records_sql("SELECT COUNT(1) FROM {quiz_attempts}
                                         WHERE quiz {$insql} AND state IN ('inprogress', 'overdue') AND preview = 0", $params);

        if ($p['drivefolder'] !== '') {
            $parts = array_map('trim', explode('/', $p['drivefolder'], 2));
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw requester::error('drivefolder must look like "<term folder>/<class folder>".');
            }
            [$term, $class] = $parts;
            $exists = isset(drive_archive::folders($term)[$class]);
        } else {
            [$term, $class, $exists] = drive_archive::target($course);
        }
        if ($kind === 'midterm') {
            $class .= '/Giữa kỳ';
        }
        $names = array_map(fn($g) => implode(' + ', array_map(fn($id) => $DB->get_field('quiz', 'name', ['id' => $id]), $g)),
            $groups);
        $summary = sprintf("%s: %d paper(s) [%s] as .docx (đề + đáp án) and answer files of %d student(s) -> Drive \"%s/%s\" (%s).",
            $p['dryrun'] ? 'Preview' : 'Queued', count($groups), implode('; ', $names), $students, $term, $class,
            $exists ? 'existing folder' : 'new folder will be created');
        if ($open) {
            $summary .= " WARNING: {$open} attempt(s) are still in progress; they will not be included.";
        }
        $jobid = 0;
        if (!$p['dryrun']) {
            clone_jobs::assert_quota((int)$teacher->id);
            $jobid = clone_jobs::create((int)$teacher->id, 0, $course->shortname, [
                'fullname' => "Lưu trữ đề thi " . ($kind === 'midterm' ? 'giữa kỳ' : 'cuối kỳ') . " {$course->shortname}",
                'courseid' => $course->id, 'papers' => $groups, 'termfolder' => $term, 'classfolder' => $class,
                'header' => array_filter(['approvername' => $p['approvername'], 'khoahoc' => $p['khoahoc'],
                    'examtitle' => $kind === 'midterm' ? ws::MIDTERM_TITLE : '']),
            ], clone_jobs::TYPE_ARCHIVE);
            $task = new \local_moopsext\task\archive_final_exam();
            $task->set_custom_data(['jobid' => $jobid]);
            \core\task\manager::queue_adhoc_task($task);
            $summary .= " Job {$jobid}; the teacher is notified when it is done.";
        }
        return ['jobid' => $jobid, 'target' => "{$term}/{$class}", 'summary' => $summary];
    }
}
