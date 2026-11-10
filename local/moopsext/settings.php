<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_moopsext', get_string('pluginname', 'local_moopsext'));
    $settings->add(new admin_setting_heading('local_moopsext/heading', get_string('settings_heading', 'local_moopsext'), ''));
    $settings->add(new admin_setting_configtext('local_moopsext/approvertitle', get_string('approvertitle', 'local_moopsext'),
        get_string('approvertitle_desc', 'local_moopsext'), 'TRƯỞNG BỘ MÔN'));
    $settings->add(new admin_setting_configtext('local_moopsext/approvername', get_string('approvername', 'local_moopsext'),
        get_string('approvername_desc', 'local_moopsext'), ''));
    $settings->add(new admin_setting_configtext('local_moopsext/rendererpath', get_string('rendererpath', 'local_moopsext'),
        get_string('rendererpath_desc', 'local_moopsext'), '/opt/moopsext/render.py'));
    $settings->add(new admin_setting_configtext('local_moopsext/fullaccessemails', get_string('fullaccessemails', 'local_moopsext'),
        get_string('fullaccessemails_desc', 'local_moopsext'), '', PARAM_RAW_TRIMMED));
    $settings->add(new admin_setting_configtext('local_moopsext/rcloneconf', get_string('rcloneconf', 'local_moopsext'),
        get_string('rcloneconf_desc', 'local_moopsext'), '/etc/moopsext/rclone.conf'));
    $ADMIN->add('localplugins', $settings);
}
