<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Admin settings: OWUI endpoint and one OWUI credential per site admin.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_ftdsassistant', get_string('pluginname', 'local_ftdsassistant'));
    $ADMIN->add('localplugins', $settings);

    if ($ADMIN->fulltree) {
        $c = 'local_ftdsassistant';
        $settings->add(new admin_setting_heading("$c/heading",
            get_string('settings_heading', $c), get_string('settings_heading_desc', $c)));
        $settings->add(new admin_setting_configcheckbox("$c/enabled",
            get_string('enabled', $c), get_string('enabled_desc', $c), 1));
        $settings->add(new admin_setting_configtext("$c/owuiurl",
            get_string('owuiurl', $c), get_string('owuiurl_desc', $c), 'http://owui.internal:3001', PARAM_URL));
        $settings->add(new admin_setting_configtext("$c/owuipublicurl",
            get_string('owuipublicurl', $c), get_string('owuipublicurl_desc', $c), 'https://swarm.ftds.online', PARAM_URL));
        $settings->add(new admin_setting_configtext("$c/model",
            get_string('model', $c), get_string('model_desc', $c), 'moodle-course-assistant', PARAM_RAW_TRIMMED));
        $settings->add(new admin_setting_configtext("$c/toolids",
            get_string('toolids', $c), get_string('toolids_desc', $c), '', PARAM_RAW_TRIMMED));
        $settings->add(new admin_setting_configtext("$c/turntimeout",
            get_string('turntimeout', $c), get_string('turntimeout_desc', $c), 300, PARAM_INT));
        $settings->add(new admin_setting_configtext("$c/confirmtimeout",
            get_string('confirmtimeout', $c), get_string('confirmtimeout_desc', $c), 180, PARAM_INT));
        $settings->add(new admin_setting_configexecutable("$c/phpcli",
            get_string('phpcli', $c), get_string('phpcli_desc', $c), '/usr/bin/php'));
        $settings->add(new admin_setting_configcheckbox("$c/debuglog",
            get_string('debuglog', $c), get_string('debuglog_desc', $c), 0));

        $settings->add(new admin_setting_heading("$c/tokensheading",
            get_string('tokens_heading', $c), get_string('tokens_heading_desc', $c)));
        foreach (get_admins() as $admin) {
            $token = \local_ftdsassistant\local\credentials::get_token((int)$admin->id);
            if ($token === '') {
                $status = get_string('token_status_none', $c);
            } else {
                $exp = \local_ftdsassistant\local\credentials::jwt_expiry($token);
                $status = $exp ? get_string('token_status_exp', $c, userdate($exp))
                    : get_string('token_status_noexp', $c);
            }
            $settings->add(new admin_setting_configpasswordunmask("$c/token_{$admin->id}",
                get_string('token_for', $c, fullname($admin)),
                get_string('token_for_desc', $c, (object)['email' => s($admin->email), 'status' => $status]),
                ''));
            $settings->add(new admin_setting_configtext("$c/owuiemail_{$admin->id}",
                get_string('owuiemail_for', $c, fullname($admin)),
                get_string('owuiemail_for_desc', $c, s($admin->email)), '', PARAM_EMAIL));
        }
    }
}
