<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Language strings (Vietnamese values: the graders are Vietnamese).
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Regrade tracker';
$string['regradetracker:use'] = 'Dùng bảng theo dõi chấm lại';
$string['navlink'] = 'Regrade tracker';
$string['pageheading'] = 'Theo dõi chấm lại: {$a}';

$string['student'] = 'Sinh viên';
$string['mssv'] = 'MSSV';
$string['attemptgrade'] = 'Điểm bài';
$string['progress'] = 'Đã xem';
$string['progressvalue'] = '{$a->done}/{$a->total} đã xem';

$string['status_manual'] = 'Chấm tay';
$string['status_reviewed'] = 'Đã xem';
$string['status_pending'] = 'Chưa xem';
$string['statusby'] = '{$a->name}, {$a->date}';

$string['markreviewed'] = 'Đánh dấu đã xem';
$string['unmarkreviewed'] = 'Bỏ đánh dấu';
$string['markrow'] = 'Đánh dấu cả dòng';
$string['markrow_help'] = 'Đánh dấu đã xem mọi câu chưa xem của bài này (chỉ các câu đang hiển thị)';
$string['opengrading'] = 'Mở form chấm tay câu {$a->q} của {$a->name} (tab mới)';

$string['filter_show'] = 'Hiển thị';
$string['filter_all'] = 'Tất cả bài';
$string['filter_pending'] = 'Chỉ bài còn câu chưa xem';
$string['filter_slot'] = 'Câu';
$string['filter_allslots'] = 'Tất cả câu';
$string['filter_apply'] = 'Lọc';
$string['downloadcsv'] = 'Tải CSV';

$string['summary_total'] = 'Tổng ô: {$a}';
$string['summary_reviewed'] = 'Đã xem: {$a->total} (chấm tay {$a->manual} + đánh dấu {$a->tracked})';
$string['summary_pending'] = 'Chưa xem: {$a}';
$string['summary_perslot'] = 'Chưa xem theo câu:';
$string['summary_rows'] = 'Hiển thị {$a->shown}/{$a->total} bài đã nộp';
$string['inprogressskipped'] = '{$a} bài đang làm dở (chưa nộp) không được hiển thị.';
$string['noattempts'] = 'Chưa có bài nộp nào khớp bộ lọc.';
$string['randomslot'] = 'Câu ngẫu nhiên: {$a}';

$string['legend'] = 'Chú thích: bấm vào điểm để mở form chấm tay của Moodle (tab mới). "Đánh dấu đã xem" chỉ ghi nhận việc kiểm tra, không thay đổi điểm. Câu đã chấm tay được tính là đã xem.';
$string['invalidcell'] = 'Bài làm hoặc câu hỏi không hợp lệ cho quiz này.';

$string['csv_attempt'] = 'Lần làm';
$string['csv_mark'] = '{$a} điểm';
$string['csv_status'] = '{$a} trạng thái';
$string['csv_by'] = '{$a} người xem / thời gian';

$string['privacy:metadata:local_regradetracker_review'] = 'Ghi nhận giảng viên chấm đã xem lại một câu trong bài làm quiz.';
$string['privacy:metadata:local_regradetracker_review:quizattemptid'] = 'Bài làm quiz được xem lại.';
$string['privacy:metadata:local_regradetracker_review:slot'] = 'Câu hỏi (slot) được xem lại.';
$string['privacy:metadata:local_regradetracker_review:userid'] = 'Người chấm đã đánh dấu đã xem.';
$string['privacy:metadata:local_regradetracker_review:timecreated'] = 'Thời điểm đánh dấu.';
$string['privacy:metadata:local_regradetracker_review:note'] = 'Ghi chú của người chấm.';
$string['regradesource_auto'] = 'Done (auto)';
$string['regradesource_auto_help'] = 'Điểm thay đổi do chấm lại tự động (Regrade).';
$string['regradesource_manual'] = 'Done (manual)';
$string['regradesource_manual_help'] = 'Điểm thay đổi do chấm tay.';
$string['regradesource_both'] = 'Done (auto + manual)';
$string['regradesource_both_help'] = 'Điểm thay đổi do chấm lại tự động, sau đó được chấm tay.';
