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
 * CTAS (G2): announcement banner settings (tab "Announcement").
 *
 * Rendered by theme_almondb\output\ctas_ui::announcement_html().
 *
 * @package    theme_almondb
 * @copyright  2026 CTAS, Foreign Trade University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$page = new admin_settingpage('theme_almondb_ctasannounce', get_string('ctasannounce', 'theme_almondb'));

$page->add(new admin_setting_heading('theme_almondb/ctasannounceheading', '',
    get_string('ctasannounce_desc', 'theme_almondb')));

$page->add(new admin_setting_configcheckbox('theme_almondb/ctasannounceenabled',
    get_string('ctasannounceenabled', 'theme_almondb'), get_string('ctasannounceenabled_desc', 'theme_almondb'), 0));

$page->add(new admin_setting_configselect('theme_almondb/ctasannouncelevel',
    get_string('ctasannouncelevel', 'theme_almondb'), get_string('ctasannouncelevel_desc', 'theme_almondb'), 'info', [
        'info' => get_string('ctasannouncelevelinfo', 'theme_almondb'),
        'important' => get_string('ctasannouncelevelimportant', 'theme_almondb'),
    ]));

$page->add(new admin_setting_confightmleditor('theme_almondb/ctasannouncetext',
    get_string('ctasannouncetext', 'theme_almondb'), get_string('ctasannouncetext_desc', 'theme_almondb'), ''));

$page->add(new admin_setting_configstoredfile('theme_almondb/ctasannounceimagedesktop',
    get_string('ctasannounceimagedesktop', 'theme_almondb'), get_string('ctasannounceimagedesktop_desc', 'theme_almondb'),
    'imgctasannouncedesktop', 0, ['maxfiles' => 1, 'accepted_types' => ['web_image']]));

$page->add(new admin_setting_configstoredfile('theme_almondb/ctasannounceimagemobile',
    get_string('ctasannounceimagemobile', 'theme_almondb'), get_string('ctasannounceimagemobile_desc', 'theme_almondb'),
    'imgctasannouncemobile', 0, ['maxfiles' => 1, 'accepted_types' => ['web_image']]));

$page->add(new admin_setting_configtext('theme_almondb/ctasannouncelinkurl',
    get_string('ctasannouncelinkurl', 'theme_almondb'), get_string('ctasannouncelinkurl_desc', 'theme_almondb'), '', PARAM_URL));

$page->add(new admin_setting_configtext('theme_almondb/ctasannouncelinktext',
    get_string('ctasannouncelinktext', 'theme_almondb'), get_string('ctasannouncelinktext_desc', 'theme_almondb'), '', PARAM_TEXT));

$settings->add($page);
