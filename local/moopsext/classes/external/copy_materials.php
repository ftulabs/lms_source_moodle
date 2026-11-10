<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\course_content;
use local_moopsext\local\ws;

/**
 * Preview (dryrun=1) or run a copy of activities/resources from a source course (one the teacher
 * teaches, or a template) into a course they teach. Synchronous: resources take ~0.3 s each and
 * quizzes are cloned without backup (quiz_copier), so MAX_ITEMS fits well inside a web request.
 */
class copy_materials extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'sourcecourseid' => new external_value(PARAM_INT, 'Course to copy from (taught by the teacher, or a template)'),
            'targetcourseid' => new external_value(PARAM_INT, 'Course to copy into (taught by the teacher)'),
            'cmids' => new external_multiple_structure(new external_value(PARAM_INT, 'Activity cmid'), 'Activities', VALUE_DEFAULT, []),
            'sections' => new external_multiple_structure(new external_value(PARAM_INT, 'Section number'),
                'Whole source sections', VALUE_DEFAULT, []),
            'targetsection' => new external_value(PARAM_TEXT,
                "'' = same-named section (created if missing); a number or a name = put everything there", VALUE_DEFAULT, ''),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = copy', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | done'),
            'source' => new external_value(PARAM_TEXT, 'Source course'),
            'target' => new external_value(PARAM_TEXT, 'Target course'),
            'summary' => new external_value(PARAM_RAW, 'Counts'),
            'report' => new external_value(PARAM_RAW, 'One line per item'),
            'warnings' => new external_multiple_structure(new external_value(PARAM_RAW, 'Warning')),
            'failed' => new external_value(PARAM_INT, 'Items that could not be copied (see report)'),
        ]);
    }

    public static function execute($requesteremail, $sourcecourseid, $targetcourseid, $cmids = [], $sections = [],
            $targetsection = '', $dryrun = true): array {
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'sourcecourseid', 'targetcourseid', 'cmids', 'sections', 'targetsection', 'dryrun'));
        [$teacher, $target] = ws::teacher_course($p['requesteremail'], (int)$p['targetcourseid']);
        $source = ws::source_course($teacher, (int)$p['sourcecourseid']);
        if (!$p['dryrun']) {
            \core_php_time_limit::raise(600);
            $plan = course_content::apply_copy($source, $target, $p['cmids'], $p['sections'], $p['targetsection'],
                (int)get_admin()->id);
        } else {
            $plan = course_content::plan_copy($source, $target, $p['cmids'], $p['sections'], $p['targetsection']);
        }
        $c = $plan['counts'] + ['copy' => 0, 'replace' => 0, 'skip' => 0];
        $failed = count(array_filter($plan['rows'], fn($r) => isset($r['done']) && !$r['done']));
        $verb = $p['dryrun'] ? 'will be ' : '';
        $quizzes = count(array_filter($plan['rows'], fn($r) => $r['action'] !== 'skip' && $r['modname'] === 'quiz'));
        $summary = "{$c['copy']} item(s) {$verb}copied, {$c['replace']} empty quiz(zes) {$verb}replaced, {$c['skip']} skipped"
            . ($failed ? ", {$failed} FAILED" : '') . '.'
            . ($quizzes ? ' Quizzes reuse the questions of the shared bank; questions private to the source course are shared'
                . ' once into the course-category bank and reused by every later copy. Copied quizzes have no open/close date'
                . ' (they open with their section).' : '');
        $report = implode("\n", array_map(fn($r) => sprintf('%s | %s | %s | %s -> %s%s',
            isset($r['done']) ? ($r['done'] ? ($r['action'] === 'replace' ? 'replaced' : 'copied') : 'FAILED') : $r['action'],
            $r['modname'], $r['name'], $r['from'], $r['to'] !== '' ? $r['to'] : '-', $r['note'] !== '' ? " | {$r['note']}" : ''),
            $plan['rows']));
        return ['status' => $p['dryrun'] ? 'preview' : 'done', 'source' => $source->fullname, 'target' => $target->fullname,
            'summary' => $summary, 'report' => $report, 'warnings' => $plan['warnings'], 'failed' => $failed];
    }
}
