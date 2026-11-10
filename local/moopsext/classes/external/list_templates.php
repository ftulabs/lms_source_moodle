<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\clone_request;
use local_moopsext\local\course_plan;

/**
 * List courses that teachers may clone (idnumber starts with "template:").
 */
class list_templates extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    public static function execute_returns(): external_multiple_structure {
        return new external_multiple_structure(new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Template course id'),
            'shortname' => new external_value(PARAM_TEXT, 'Short name'),
            'fullname' => new external_value(PARAM_TEXT, 'Full name'),
            'tag' => new external_value(PARAM_TEXT, 'Template tag (idnumber without the "template:" prefix)'),
            'category' => new external_value(PARAM_TEXT, 'Category name'),
            'lecturesections' => new external_value(PARAM_INT, 'Lecture sections = default number of sessions'),
            'sections' => new external_value(PARAM_RAW, 'Section names, one per line'),
        ]));
    }

    public static function execute(): array {
        global $DB;
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/moopsext:createfromtemplate', $context);

        $out = [];
        foreach (clone_request::templates() as $c) {
            $names = $DB->get_fieldset_select('course_sections', 'name', 'course = ? AND section > 0 ORDER BY section',
                [$c->id]);
            $out[] = [
                'id' => (int)$c->id,
                'shortname' => $c->shortname,
                'fullname' => $c->fullname,
                'tag' => substr($c->idnumber, strlen(clone_request::TEMPLATE_PREFIX)),
                'category' => (string)$DB->get_field('course_categories', 'name', ['id' => $c->category]),
                'lecturesections' => course_plan::lecture_count((int)$c->id),
                'sections' => implode("\n", array_map(fn($n) => (string)$n, $names)),
            ];
        }
        return $out;
    }
}
