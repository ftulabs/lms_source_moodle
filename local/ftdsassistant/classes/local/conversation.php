<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Conversation / turn storage helpers.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class conversation {

    /** @var string */
    public const T_CONV = 'local_ftdsassistant_conv';
    /** @var string */
    public const T_TURN = 'local_ftdsassistant_turn';
    /** Statuses for which a worker is (supposed to be) alive. */
    public const ACTIVE = ['queued', 'running', 'confirm'];
    /** Seconds without a worker heartbeat before a turn is declared dead. */
    private const STALE_RUNNING = 90;
    /** Seconds a turn may stay queued before the worker is declared not started. */
    private const STALE_QUEUED = 30;

    /**
     * Current open conversation of a user.
     *
     * @param int $userid
     * @param bool $create create one when missing
     * @return \stdClass|null
     */
    public static function current(int $userid, bool $create): ?\stdClass {
        global $DB;
        $recs = $DB->get_records(self::T_CONV, ['userid' => $userid, 'closed' => 0], 'id DESC', '*', 0, 1);
        if ($recs) {
            return reset($recs);
        }
        if (!$create) {
            return null;
        }
        $now = time();
        $conv = (object)['userid' => $userid, 'owuichatid' => null, 'parentmsgid' => null, 'closed' => 0,
            'timecreated' => $now, 'timemodified' => $now];
        $conv->id = $DB->insert_record(self::T_CONV, $conv);
        return $conv;
    }

    /**
     * Close the user's open conversations (the OWUI chat stays in the user's OWUI history).
     *
     * @param int $userid
     */
    public static function close_all(int $userid): void {
        global $DB;
        $DB->set_field(self::T_CONV, 'closed', 1, ['userid' => $userid, 'closed' => 0]);
    }

    /**
     * Turns of a conversation, oldest first.
     *
     * @param int $convid
     * @param int $limit
     * @return \stdClass[]
     */
    public static function turns(int $convid, int $limit = 60): array {
        global $DB;
        $recs = $DB->get_records(self::T_TURN, ['convid' => $convid], 'id DESC', '*', 0, $limit);
        return array_map([self::class, 'expire_if_stale'], array_reverse(array_values($recs)));
    }

    /**
     * The user's turn that still has a live worker, if any.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function active_turn(int $userid): ?\stdClass {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(self::ACTIVE, SQL_PARAMS_NAMED);
        $params['userid'] = $userid;
        $recs = $DB->get_records_select(self::T_TURN, "userid = :userid AND status $insql", $params, 'id DESC');
        foreach ($recs as $rec) {
            $rec = self::expire_if_stale($rec);
            if (in_array($rec->status, self::ACTIVE, true)) {
                return $rec;
            }
        }
        return null;
    }

    /**
     * Mark a turn as failed if its worker stopped heartbeating.
     *
     * @param \stdClass $turn
     * @return \stdClass
     */
    public static function expire_if_stale(\stdClass $turn): \stdClass {
        global $DB;
        if (!in_array($turn->status, self::ACTIVE, true)) {
            return $turn;
        }
        $age = time() - (int)$turn->timemodified;
        $limit = $turn->status === 'queued' ? self::STALE_QUEUED : self::STALE_RUNNING;
        if ($age > $limit) {
            $turn->status = 'error';
            $turn->errormsg = get_string('err_stale', 'local_ftdsassistant');
            $turn->timemodified = time();
            $DB->update_record(self::T_TURN, $turn);
        }
        return $turn;
    }

    /**
     * Render assistant markdown to sanitised HTML (HTML Purifier via format_text, no filters).
     *
     * @param string $text
     * @return string
     */
    public static function render_markdown(string $text): string {
        if (trim($text) === '') {
            return '';
        }
        $text = self::rewrite_file_links($text);
        return format_text($text, FORMAT_MARKDOWN, [
            'context' => \context_system::instance(),
            'noclean' => false,
            'filter' => false,
            'para' => false,
            'trusted' => false,
            'allowid' => false,
        ]);
    }

    /**
     * Point OWUI file links (/api/v1/files/<id>/content, relative or absolute) at the Moodle download proxy,
     * turning bare paths into markdown links so they are clickable.
     *
     * @param string $text markdown
     * @return string
     */
    public static function rewrite_file_links(string $text): string {
        $re = '~(?:https?://[^\s/()<>\[\]]+)?/api/v1/files/'
            . '([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/content(?:\?attachment=(?:true|1))?~i';
        return preg_replace_callback($re, function(array $m) use ($text): string {
            [$match, $offset] = $m[0];
            $url = (new \moodle_url('/local/ftdsassistant/file.php',
                ['id' => strtolower($m[1][0]), 'sesskey' => sesskey()]))->out(false);
            $before = $offset >= 2 ? substr($text, $offset - 2, 2) : '';
            if ($before === '](' || substr($before, -1) === '<') {
                return $url;
            }
            return '[' . get_string('downloadfile', 'local_ftdsassistant') . '](' . $url . ')';
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * Shape a turn for the browser.
     *
     * @param \stdClass $turn
     * @return array
     */
    public static function export_turn(\stdClass $turn): array {
        $confirm = null;
        if ($turn->status === 'confirm' && $turn->confirmanswer === null && !empty($turn->confirmdata)) {
            $confirm = json_decode($turn->confirmdata, true) ?: null;
        }
        return [
            'id' => (int)$turn->id,
            'prompt' => (string)$turn->prompt,
            'files' => array_map(fn(array $f) => ['name' => (string)$f['name'], 'type' => (string)$f['type']],
                attachments::of_turn($turn)),
            'html' => self::render_markdown((string)($turn->response ?? '')),
            'status' => (string)$turn->status,
            'statustext' => (string)($turn->statustext ?? ''),
            'error' => (string)($turn->errormsg ?? ''),
            'hasconfirm' => $confirm !== null,
            'confirmtitle' => (string)($confirm['title'] ?? ''),
            'confirmmessage' => (string)($confirm['message'] ?? ''),
            'elapsed' => max(0, (in_array($turn->status, ['done', 'error'], true) ? (int)$turn->timemodified : time())
                - (int)$turn->timecreated),
        ];
    }

    /**
     * External-API structure matching export_turn().
     *
     * @return \core_external\external_single_structure
     */
    public static function turn_structure(): \core_external\external_single_structure {
        $v = fn(string $type, string $desc) => new \core_external\external_value($type, $desc);
        return new \core_external\external_single_structure([
            'id' => $v(PARAM_INT, 'Turn id'),
            'prompt' => $v(PARAM_RAW, 'User message, plain text (render with textContent)'),
            'files' => new \core_external\external_multiple_structure(new \core_external\external_single_structure([
                'name' => $v(PARAM_FILE, 'Attached file name'),
                'type' => $v(PARAM_ALPHA, 'file or image'),
            ]), 'Files attached to the message', VALUE_DEFAULT, []),
            'html' => $v(PARAM_RAW, 'Assistant answer rendered from markdown and sanitised by HTML Purifier'),
            'status' => $v(PARAM_ALPHA, 'queued, running, confirm, done or error'),
            'statustext' => $v(PARAM_TEXT, 'Live tool/progress status'),
            'error' => $v(PARAM_TEXT, 'Error message for status=error'),
            'hasconfirm' => $v(PARAM_BOOL, 'A tool is waiting for confirmation'),
            'confirmtitle' => $v(PARAM_TEXT, 'Confirmation title (plain text)'),
            'confirmmessage' => $v(PARAM_TEXT, 'Confirmation message (plain text)'),
            'elapsed' => $v(PARAM_INT, 'Seconds since the turn was sent (until it ended)'),
        ]);
    }
}
