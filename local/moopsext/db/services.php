<?php
// This file defines external functions (MCP tools) exposed by this plugin.
defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_moopsext_clone_course' => [
        'classname'   => \local_moopsext\external\clone_course::class,
        'methodname'  => 'execute',
        'description' => 'Clone a Moodle course without students, grades, or logs. Optionally schedule start date.',
        'type'        => 'write',
        'capabilities'=> 'moodle/course:create,moodle/backup:backupcourse,moodle/restore:restorecourse',
        'ajax'        => true,
        'services'    => [],
    ],

    'local_moopsext_shift_dates' => [
        'classname'   => \local_moopsext\external\shift_dates::class,
        'methodname'  => 'execute',
        'description' => 'Shift all activity dates (quizzes, assignments, sections) in a course by an offset in days.',
        'type'        => 'write',
        'capabilities'=> 'moodle/course:update',
        'ajax'        => true,
        'services'    => [],
    ],

    'local_moopsext_list_activities' => [
        'classname'   => \local_moopsext\external\list_activities::class,
        'methodname'  => 'execute',
        'description' => 'List all date-bearing activities in a course with their current schedule.',
        'type'        => 'read',
        'capabilities'=> 'moodle/course:view',
        'ajax'        => true,
        'services'    => [],
    ],

    'local_moopsext_set_timeline' => [
        'classname'   => \local_moopsext\external\set_timeline::class,
        'methodname'  => 'execute',
        'description' => 'Set an automatic weekly timeline: distribute activities across weeks starting from a given date.',
        'type'        => 'write',
        'capabilities'=> 'moodle/course:update',
        'ajax'        => true,
        'services'    => [],
    ],

    'local_moopsext_import_quiz_xml' => [
        'classname'   => \local_moopsext\external\import_quiz_xml::class,
        'methodname'  => 'execute',
        'description' => 'Import Moodle Question XML into a course question bank; optionally create a new quiz containing those questions.',
        'type'        => 'write',
        'capabilities'=> 'moodle/question:add,mod/quiz:addinstance',
        'ajax'        => true,
        'services'    => [],
    ],

    'local_moopsext_enroll_users' => [
        'classname'   => \local_moopsext\external\enroll_users::class,
        'methodname'  => 'execute',
        'description' => 'Bulk-enrol users into a course by email / username / user id.',
        'type'        => 'write',
        'capabilities'=> 'enrol/manual:enrol',
        'ajax'        => true,
        'services'    => [],
    ],

    'local_moopsext_generate_groups' => [
        'classname'   => \local_moopsext\external\generate_groups::class,
        'methodname'  => 'execute',
        'description' => 'Auto-generate N groups from enrolled students.',
        'type'        => 'write',
        'capabilities'=> 'moodle/course:managegroups',
        'ajax'        => true,
        'services'    => [],
    ],

    'local_moopsext_broadcast_announcement' => [
        'classname'   => \local_moopsext\external\broadcast_announcement::class,
        'methodname'  => 'execute',
        'description' => 'Post an announcement to the news forum of one or multiple courses.',
        'type'        => 'write',
        'capabilities'=> 'mod/forum:addnews',
        'ajax'        => true,
        'services'    => [],
    ],
];
