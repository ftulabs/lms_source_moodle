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

namespace local_coderun\privacy;

use context;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider. Each run record holds who ran code, when, on which question, and how it ended;
 * the code and input are not stored. Records sit in the quiz's module context.
 *
 * @package    local_coderun
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider {

    /** @var string */
    private const TABLE = 'local_coderun_run';

    /**
     * Describes the stored data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(self::TABLE, [
            'userid' => 'privacy:metadata:run:userid',
            'quizattemptid' => 'privacy:metadata:run:quizattemptid',
            'questionid' => 'privacy:metadata:run:questionid',
            'language' => 'privacy:metadata:run:language',
            'codebytes' => 'privacy:metadata:run:codebytes',
            'inputbytes' => 'privacy:metadata:run:inputbytes',
            'status' => 'privacy:metadata:run:status',
            'timecreated' => 'privacy:metadata:run:timecreated',
        ], 'privacy:metadata:run');
        return $collection;
    }

    /**
     * Contexts holding runs by the user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        $list->add_from_sql('SELECT DISTINCT contextid FROM {' . self::TABLE . '} WHERE userid = :userid',
            ['userid' => $userid]);
        return $list;
    }

    /**
     * Users with runs in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        $userlist->add_from_sql('userid', 'SELECT userid FROM {' . self::TABLE . '} WHERE contextid = :contextid',
            ['contextid' => $userlist->get_context()->id]);
    }

    /**
     * Exports the user's runs, per quiz.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            $records = $DB->get_records(self::TABLE, ['userid' => $userid, 'contextid' => $context->id],
                'timecreated', 'id, quizattemptid, slot, questionid, language, codebytes, inputbytes, status, timecreated');
            if (!$records) {
                continue;
            }
            $runs = array_map(fn($r) => [
                'quizattemptid' => $r->quizattemptid,
                'slot' => $r->slot,
                'questionid' => $r->questionid,
                'language' => $r->language,
                'codebytes' => $r->codebytes,
                'inputbytes' => $r->inputbytes,
                'status' => $r->status,
                'timecreated' => transform::datetime($r->timecreated),
            ], array_values($records));
            writer::with_context($context)->export_data([get_string('pluginname', 'local_coderun')],
                (object) ['runs' => $runs]);
        }
    }

    /**
     * Deletes all runs in a context.
     *
     * @param context $context
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        global $DB;
        $DB->delete_records(self::TABLE, ['contextid' => $context->id]);
    }

    /**
     * Deletes the user's runs in the given contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contextids() as $contextid) {
            $DB->delete_records(self::TABLE, ['userid' => $userid, 'contextid' => $contextid]);
        }
    }

    /**
     * Deletes the runs of the given users in one context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $userids = $userlist->get_userids();
        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['contextid'] = $userlist->get_context()->id;
        $DB->delete_records_select(self::TABLE, "contextid = :contextid AND userid $insql", $params);
    }
}
