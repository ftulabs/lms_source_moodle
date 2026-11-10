<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Persistence for background jobs (table local_moopsext_jobs): template clones and exam archives.
 */
class clone_jobs {

    const TABLE = 'local_moopsext_jobs';

    const QUEUED = 'queued';
    const RUNNING = 'running';
    const DONE = 'done';
    const FAILED = 'failed';

    /** A teacher may have this many jobs queued or running at once. */
    const MAX_ACTIVE_PER_USER = 1;
    /** ...and start this many per rolling 24 h. */
    const MAX_PER_DAY_PER_USER = 5;

    const TYPE_CLONE = 'clone';
    const TYPE_ARCHIVE = 'archive';

    public static function create(int $requesterid, int $templateid, string $shortname, array $params,
            string $jobtype = self::TYPE_CLONE): int {
        global $DB;
        return $DB->insert_record(self::TABLE, (object)[
            'jobtype' => $jobtype,
            'requesterid' => $requesterid,
            'templateid' => $templateid,
            'shortname' => $shortname,
            'status' => self::QUEUED,
            'params' => json_encode($params),
            'newcourseid' => 0,
            'log' => '',
            'timecreated' => time(),
            'timestarted' => 0,
            'timefinished' => 0,
        ]);
    }

    public static function get(int $jobid): ?\stdClass {
        global $DB;
        $job = $DB->get_record(self::TABLE, ['id' => $jobid]);
        return $job ?: null;
    }

    public static function update(int $jobid, array $fields): void {
        global $DB;
        $DB->update_record(self::TABLE, (object)(['id' => $jobid] + $fields));
    }

    public static function append_log(int $jobid, array $lines): void {
        global $DB;
        $old = (string)$DB->get_field(self::TABLE, 'log', ['id' => $jobid]);
        $stamp = userdate(time(), '%H:%M:%S');
        $new = implode("\n", array_map(fn($l) => "[{$stamp}] {$l}", $lines));
        $DB->set_field(self::TABLE, 'log', ltrim($old . "\n" . $new), ['id' => $jobid]);
    }

    /** Throws a user-facing error when this requester may not start another job. */
    public static function assert_quota(int $requesterid): void {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal([self::QUEUED, self::RUNNING]);
        $active = $DB->count_records_select(self::TABLE, "requesterid = ? AND status {$insql}",
            array_merge([$requesterid], $params));
        if ($active >= self::MAX_ACTIVE_PER_USER) {
            throw requester::error('You already have a course being created. Wait for it to finish '
                . '(ask me for its status) before starting another.');
        }
        $today = $DB->count_records_select(self::TABLE, 'requesterid = ? AND timecreated > ?',
            [$requesterid, time() - DAYSECS]);
        if ($today >= self::MAX_PER_DAY_PER_USER) {
            throw requester::error('Daily limit reached (' . self::MAX_PER_DAY_PER_USER
                . ' new courses per 24 h). Ask an admin if you need more.');
        }
    }

    /** True if a queued/running job already claims this shortname. */
    public static function shortname_pending(string $shortname): bool {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal([self::QUEUED, self::RUNNING]);
        return $DB->record_exists_select(self::TABLE, "jobtype = ? AND shortname = ? AND status {$insql}",
            array_merge([self::TYPE_CLONE, $shortname], $params));
    }
}
