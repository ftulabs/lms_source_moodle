<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Access gate shared by all external functions.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {

    /**
     * Require a real (not logged-in-as) site admin with moodle/site:config, plugin enabled.
     *
     * @return \context_system
     */
    public static function require_admin(): \context_system {
        $context = \context_system::instance();
        \core_external\external_api::validate_context($context);
        require_capability('moodle/site:config', $context);
        if (!is_siteadmin() || \core\session\manager::is_loggedinas()) {
            throw new \moodle_exception('err_notadmin', 'local_ftdsassistant');
        }
        if (!get_config('local_ftdsassistant', 'enabled')) {
            throw new \moodle_exception('err_disabled', 'local_ftdsassistant');
        }
        return $context;
    }

    /**
     * Load a turn owned by the current user.
     *
     * @param int $turnid
     * @return \stdClass
     */
    public static function own_turn(int $turnid): \stdClass {
        global $DB, $USER;
        $turn = $DB->get_record(conversation::T_TURN, ['id' => $turnid, 'userid' => $USER->id]);
        if (!$turn) {
            throw new \moodle_exception('err_noturn', 'local_ftdsassistant');
        }
        return $turn;
    }
}
