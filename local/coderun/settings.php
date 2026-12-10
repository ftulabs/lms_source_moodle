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

/**
 * Admin settings.
 *
 * @package    local_coderun
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_coderun', get_string('pluginname', 'local_coderun'));
    $settings->add(new admin_setting_configcheckbox('local_coderun/enabled',
        get_string('enabled', 'local_coderun'), get_string('enabled_desc', 'local_coderun'), 1));
    $settings->add(new admin_setting_configtext('local_coderun/mininterval',
        get_string('mininterval', 'local_coderun'), get_string('mininterval_desc', 'local_coderun'), 3, PARAM_INT));
    $settings->add(new admin_setting_configtext('local_coderun/maxperhour',
        get_string('maxperhour', 'local_coderun'), get_string('maxperhour_desc', 'local_coderun'), 200, PARAM_INT));
    $settings->add(new admin_setting_configtext('local_coderun/keepdays',
        get_string('keepdays', 'local_coderun'), get_string('keepdays_desc', 'local_coderun'), 30, PARAM_INT));
    $ADMIN->add('localplugins', $settings);
}
