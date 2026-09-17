<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/group/lib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Auto-generate N groups from enrolled students, distributing them randomly or by order.
 */
class generate_groups extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'    => new external_value(PARAM_INT, 'Course ID'),
            'count'       => new external_value(PARAM_INT, 'Number of groups'),
            'nameprefix'  => new external_value(PARAM_TEXT, 'Group name prefix (default "Group")', VALUE_DEFAULT, 'Group'),
            'random'      => new external_value(PARAM_INT, '1 = shuffle students, 0 = alphabetical', VALUE_DEFAULT, 1),
            'clearexisting' => new external_value(PARAM_INT, '1 = delete existing groups with same prefix first', VALUE_DEFAULT, 0),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'groups'   => new external_multiple_structure(
                new external_single_structure([
                    'groupid' => new external_value(PARAM_INT, 'Group ID'),
                    'name'    => new external_value(PARAM_TEXT, 'Group name'),
                    'members' => new external_value(PARAM_INT, 'Member count'),
                ])
            ),
            'log' => new external_value(PARAM_RAW, 'Operation log'),
        ]);
    }

    public static function execute($courseid, $count, $nameprefix = 'Group', $random = 1, $clearexisting = 0): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'count' => $count,
            'nameprefix' => $nameprefix, 'random' => $random, 'clearexisting' => $clearexisting,
        ]);

        $courseid = $params['courseid'];
        self::validate_context(\context_course::instance($courseid));
        require_capability('moodle/course:managegroups', \context_course::instance($courseid));

        $n = max(1, (int)$params['count']);
        $log = ["Generating {$n} groups in course {$courseid}"];

        if ($params['clearexisting']) {
            $existing = $DB->get_records_select('groups',
                'courseid = ? AND name LIKE ?',
                [$courseid, $params['nameprefix'] . '%']
            );
            foreach ($existing as $g) {
                groups_delete_group($g->id);
            }
            $log[] = "Cleared " . count($existing) . " existing groups";
        }

        // Fetch enrolled students
        $coursecontext = \context_course::instance($courseid);
        $enrolled = get_enrolled_users($coursecontext, 'mod/assign:submit');
        $students = [];
        foreach ($enrolled as $u) {
            // Only include users with the 'student' archetype
            $roles = get_user_roles($coursecontext, $u->id);
            foreach ($roles as $r) {
                if ($r->shortname === 'student') {
                    $students[] = $u;
                    break;
                }
            }
        }

        if ($params['random']) {
            shuffle($students);
        } else {
            usort($students, fn($a, $b) => strcmp($a->lastname, $b->lastname));
        }

        $log[] = "Distributing " . count($students) . " students across {$n} groups";

        $groups = [];
        for ($i = 0; $i < $n; $i++) {
            $data = new \stdClass();
            $data->courseid = $courseid;
            $data->name     = $params['nameprefix'] . ' ' . ($i + 1);
            $data->description = '';
            $data->descriptionformat = FORMAT_HTML;
            $gid = groups_create_group($data);
            $groups[] = ['id' => $gid, 'name' => $data->name, 'members' => 0];
        }

        // Round-robin assign
        foreach ($students as $i => $u) {
            $gindex = $i % $n;
            groups_add_member($groups[$gindex]['id'], $u->id);
            $groups[$gindex]['members']++;
        }

        return [
            'courseid' => $courseid,
            'groups'   => array_map(fn($g) => [
                'groupid' => (int)$g['id'],
                'name'    => $g['name'],
                'members' => $g['members'],
            ], $groups),
            'log' => implode("\n", $log),
        ];
    }
}
