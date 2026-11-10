<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Moodle Operations Extensions';
$string['moopsext:use'] = 'Use Moodle operations extensions';
$string['moopsext:createfromtemplate'] = 'Create courses from templates on behalf of teachers';
$string['error'] = '{$a}';
$string['task_clonefromtemplate'] = 'Create a course from a template';
$string['messageprovider:clonecompleted'] = 'Course created from a template is ready';
$string['task_archivefinalexam'] = 'Archive a final exam to Google Drive';
$string['settings_heading'] = 'Teacher assistant (exams, archive, grade sheet)';
$string['approvertitle'] = 'Exam approver title';
$string['approvertitle_desc'] = 'Printed in the "DUYỆT ĐỀ THI" block of exam papers, e.g. TRƯỞNG BỘ MÔN.';
$string['approvername'] = 'Exam approver name';
$string['approvername_desc'] = 'Printed under the signature line, e.g. TS. Nguyễn Văn Tăng. Teachers can override it per paper.';
$string['rendererpath'] = 'Renderer script';
$string['rendererpath_desc'] = 'Path of render.py (python3 with python-docx and openpyxl), outside the web root.';
$string['rcloneconf'] = 'rclone config';
$string['rcloneconf_desc'] = 'rclone config holding the remote "archive" rooted at the exam archive Drive folder. Must be owned by the web server user and not web-readable.';
$string['fullaccessemails'] = 'Assistant full-access accounts';
$string['fullaccessemails_desc'] = 'Comma-separated emails of SITE ADMINS whose teacher-assistant calls are not limited to their own courses: any web-service function, any course, site level (courseid 0). Writes still need confirmation in the chat. Everyone else stays course-scoped.';
