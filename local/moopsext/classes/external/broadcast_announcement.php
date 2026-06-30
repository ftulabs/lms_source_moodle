<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/forum/lib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Post an announcement to the news forum of one or multiple courses.
 */
class broadcast_announcement extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseids' => new external_multiple_structure(new external_value(PARAM_INT, 'Course ID')),
            'subject'   => new external_value(PARAM_TEXT, 'Announcement subject'),
            'message'   => new external_value(PARAM_RAW,  'Announcement body (HTML allowed)'),
            'pinned'    => new external_value(PARAM_INT,  '1 = pin the post', VALUE_DEFAULT, 0),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'posted' => new external_multiple_structure(
                new external_single_structure([
                    'courseid'    => new external_value(PARAM_INT,  'Course ID'),
                    'discussionid'=> new external_value(PARAM_INT,  'Discussion ID'),
                    'postid'      => new external_value(PARAM_INT,  'Post ID'),
                    'ok'          => new external_value(PARAM_INT,  '1 if posted'),
                    'error'       => new external_value(PARAM_TEXT, 'Error if any'),
                ])
            ),
        ]);
    }

    public static function execute($courseids, $subject, $message, $pinned = 0): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseids' => $courseids, 'subject' => $subject, 'message' => $message, 'pinned' => $pinned,
        ]);

        $results = [];

        foreach ($params['courseids'] as $cid) {
            $row = ['courseid' => $cid, 'discussionid' => 0, 'postid' => 0, 'ok' => 0, 'error' => ''];
            try {
                self::validate_context(\context_course::instance($cid));

                // Find the news (announcements) forum for this course
                $forum = $DB->get_record('forum', ['course' => $cid, 'type' => 'news']);
                if (!$forum) {
                    $row['error'] = 'No news forum in this course';
                    $results[] = $row;
                    continue;
                }

                $cm = get_coursemodule_from_instance('forum', $forum->id, $cid, false, MUST_EXIST);
                $modcontext = \context_module::instance($cm->id);
                require_capability('mod/forum:addnews', $modcontext);

                $discussion = new \stdClass();
                $discussion->course       = $cid;
                $discussion->forum        = $forum->id;
                $discussion->name         = $params['subject'];
                $discussion->message      = $params['message'];
                $discussion->messageformat = FORMAT_HTML;
                $discussion->messagetrust = 0;
                $discussion->mailnow      = 1;
                $discussion->groupid      = -1;
                $discussion->attachments  = null;
                $discussion->pinned       = $params['pinned'] ? FORUM_DISCUSSION_PINNED : FORUM_DISCUSSION_UNPINNED;

                $message = null;
                $did = forum_add_discussion($discussion, null, $message);

                if ($did) {
                    $post = $DB->get_record('forum_posts', ['discussion' => $did], 'id', IGNORE_MULTIPLE);
                    $row['discussionid'] = $did;
                    $row['postid'] = $post ? (int)$post->id : 0;
                    $row['ok'] = 1;
                }
            } catch (\Throwable $e) {
                $row['error'] = substr($e->getMessage(), 0, 200);
            }
            $results[] = $row;
        }

        return ['posted' => $results];
    }
}
