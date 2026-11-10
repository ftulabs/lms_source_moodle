<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Site rule: every course is reachable by self-enrolment with a key. New and restored-as-new courses get an
 * enabled "Self enrolment" method with DEFAULT_KEY (an existing key is kept). Templates (idnumber template:*)
 * are never opened. Courses where a teacher later turns it off are not touched again.
 */
class self_enrol_rule {

    const DEFAULT_KEY = 'ftds.online';

    /** @return string what changed ('' = nothing) */
    public static function ensure(int $courseid): string {
        global $DB;
        if ($courseid == SITEID || !enrol_is_enabled('self')) {
            return '';
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course || str_starts_with((string)$course->idnumber, clone_request::TEMPLATE_PREFIX)) {
            return '';
        }
        $plugin = enrol_get_plugin('self');
        $instances = array_values(array_filter(enrol_get_instances($courseid, false), fn($i) => $i->enrol === 'self'));
        foreach ($instances as $i) {
            if ((int)$i->status === ENROL_INSTANCE_ENABLED && (string)$i->password !== ''
                    && (!$i->enrolenddate || $i->enrolenddate > time())) {
                return '';
            }
        }
        if (!$instances) {
            $plugin->add_instance($course, ['status' => ENROL_INSTANCE_ENABLED, 'password' => self::DEFAULT_KEY,
                'customint6' => 1, 'roleid' => $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST)]);
            return 'self enrolment added, key ' . self::DEFAULT_KEY;
        }
        // update_status() saves the whole record, so put every change on the same object.
        $i = $instances[0];
        if ((string)$i->password === '') {
            $i->password = self::DEFAULT_KEY;
        }
        if ($i->enrolenddate && $i->enrolenddate <= time()) {
            $i->enrolenddate = 0;
        }
        $i->customint6 = 1;
        $i->timemodified = time();
        $plugin->update_status($i, ENROL_INSTANCE_ENABLED);
        return 'self enrolment enabled, key ' . $i->password;
    }
}
