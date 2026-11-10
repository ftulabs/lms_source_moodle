<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Privacy provider: the review table stores the grader's user id per reviewed cell.
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_regradetracker\privacy;

use context;
use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\writer;

/**
 * Privacy provider.
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider {

    /** @var string */
    private const TABLE = 'local_regradetracker_review';

    /** @var string Joins a review row (r) to its quiz module context (ctx). */
    private const CTXJOIN = "
          JOIN {quiz_attempts} quiza ON quiza.id = r.quizattemptid
          JOIN {course_modules} cm ON cm.instance = quiza.quiz
          JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
          JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :ctxlevel";

    /**
     * Describe stored data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(self::TABLE, [
            'quizattemptid' => 'privacy:metadata:local_regradetracker_review:quizattemptid',
            'slot' => 'privacy:metadata:local_regradetracker_review:slot',
            'userid' => 'privacy:metadata:local_regradetracker_review:userid',
            'timecreated' => 'privacy:metadata:local_regradetracker_review:timecreated',
            'note' => 'privacy:metadata:local_regradetracker_review:note',
        ], 'privacy:metadata:local_regradetracker_review');
        return $collection;
    }

    /**
     * Quiz contexts where the user marked something reviewed.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql("SELECT ctx.id FROM {" . self::TABLE . "} r " . self::CTXJOIN .
            " WHERE r.userid = :userid", ['ctxlevel' => CONTEXT_MODULE, 'userid' => $userid]);
        return $contextlist;
    }

    /**
     * Graders with review rows in a quiz context.
     *
     * @param userlist $userlist
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if (!$context instanceof context_module) {
            return;
        }
        $userlist->add_from_sql('userid', "SELECT r.userid FROM {" . self::TABLE . "} r " . self::CTXJOIN .
            " WHERE ctx.id = :contextid", ['ctxlevel' => CONTEXT_MODULE, 'contextid' => $context->id]);
    }

    /**
     * Export the user's review rows per quiz context.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_module) {
                continue;
            }
            $rows = $DB->get_records_sql("SELECT r.* FROM {" . self::TABLE . "} r " . self::CTXJOIN .
                " WHERE ctx.id = :contextid AND r.userid = :userid ORDER BY r.timecreated",
                ['ctxlevel' => CONTEXT_MODULE, 'contextid' => $context->id, 'userid' => $userid]);
            if (!$rows) {
                continue;
            }
            $data = array_values(array_map(function($r) {
                return (object)[
                    'quizattemptid' => $r->quizattemptid,
                    'slot' => $r->slot,
                    'timecreated' => transform::datetime($r->timecreated),
                    'note' => $r->note,
                ];
            }, $rows));
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'local_regradetracker')], (object)['reviews' => $data]);
        }
    }

    /**
     * Ids of review rows in a context, optionally limited to some users.
     *
     * @param context $context
     * @param int[]|null $userids
     * @return int[]
     */
    private static function row_ids(context $context, ?array $userids = null): array {
        global $DB;
        if (!$context instanceof context_module) {
            return [];
        }
        $params = ['ctxlevel' => CONTEXT_MODULE, 'contextid' => $context->id];
        $usersql = '';
        if ($userids !== null) {
            if (!$userids) {
                return [];
            }
            [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');
            $usersql = " AND r.userid $insql";
            $params += $inparams;
        }
        return $DB->get_fieldset_sql("SELECT r.id FROM {" . self::TABLE . "} r " . self::CTXJOIN .
            " WHERE ctx.id = :contextid" . $usersql, $params);
    }

    /**
     * Delete rows by id.
     *
     * @param int[] $ids
     * @return void
     */
    private static function delete_ids(array $ids): void {
        global $DB;
        if ($ids) {
            $DB->delete_records_list(self::TABLE, 'id', $ids);
        }
    }

    /**
     * Delete all review rows in a context.
     *
     * @param context $context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        self::delete_ids(self::row_ids($context));
    }

    /**
     * Delete one user's review rows in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_ids(self::row_ids($context, [$userid]));
        }
    }

    /**
     * Delete several users' review rows in one context.
     *
     * @param approved_userlist $userlist
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        self::delete_ids(self::row_ids($userlist->get_context(), $userlist->get_userids()));
    }
}
