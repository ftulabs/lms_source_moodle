<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Moodle notification (popup, + email when SMTP works) to the teacher the assistant is acting for.
 * Only ever to that teacher: used by the weekly "new classes this semester" check.
 */
class notify_teacher extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher (the recipient)'),
            'subject' => new external_value(PARAM_TEXT, 'Subject'),
            'message' => new external_value(PARAM_RAW, 'Plain-text body'),
            'url' => new external_value(PARAM_URL, 'Link shown with the notification', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['sent' => new external_value(PARAM_BOOL, 'Message id created')]);
    }

    public static function execute($requesteremail, $subject, $message, $url = ''): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'subject', 'message', 'url'));
        $teacher = ws::teacher($p['requesteremail']);
        if (\core_text::strlen($p['message']) > 8000) {
            throw requester::error('Message too long.');
        }
        $m = new \core\message\message();
        $m->component = 'local_moopsext';
        $m->name = 'clonecompleted';
        $m->userfrom = \core_user::get_noreply_user();
        $m->userto = $teacher;
        $m->notification = 1;
        $m->subject = $p['subject'];
        $m->fullmessage = $p['message'];
        $m->fullmessageformat = FORMAT_PLAIN;
        $m->fullmessagehtml = '';
        $m->smallmessage = $p['subject'];
        if ($p['url'] !== '') {
            $m->contexturl = $p['url'];
            $m->contexturlname = 'Mở trợ lý';
        }
        message_send($m); // false when only the email channel failed (SMTP); the popup is still stored
        error_log("local_moopsext notify_teacher user={$teacher->id} subject=" . $p['subject']);
        return ['sent' => true];
    }
}
