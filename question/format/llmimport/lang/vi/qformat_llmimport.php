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
 * Strings for component 'qformat_llmimport', language 'vi'.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['button_viewprogress'] = 'Xem tiến độ';
$string['error_backendunreachable'] = 'Không thể kết nối tới máy chủ (HTTP {$a->code} {$a->detail}).';
$string['error_filenotfound'] = 'Không tìm thấy tệp đã tải lên.';
$string['error_invalidresponse'] = 'Máy chủ trả về dữ liệu không hợp lệ.';
$string['error_jobcancelled'] = 'Việc nhập đã bị huỷ trước khi hoàn tất.';
$string['error_jobfailed'] = 'Không thể chuyển đổi tài liệu: {$a}';
$string['error_noquestions'] = 'Không tìm thấy câu hỏi nào trong tệp đã tải lên.';
$string['error_serviceunconfigured'] = 'Chưa cấu hình địa chỉ máy chủ (cần thiết lập qformat_llmimport/serviceurl hoặc biến môi trường LLMIMPORT_URL).';
$string['error_unknownjob'] = 'Không còn tìm thấy lượt nhập này. Hãy nhập lại từ ngân hàng câu hỏi.';
$string['notice_jobcontinues'] = 'Tài liệu vẫn đang được xử lý. Tiến độ sẽ hiện ở trang tiếp theo.';
$string['notice_reviewrequired'] = 'Lưu ý: Đề thi được trích xuất tự động bằng AI. Giảng viên vui lòng rà soát lại câu hỏi, đáp án và điểm số trước khi sử dụng.';
$string['notice_validationwarnings'] = 'Bộ kiểm tra ghi nhận {$a} cảnh báo cần rà soát (ví dụ: câu hỏi chưa có đáp án hoặc thiếu testcase).';
$string['pluginname'] = 'Nhập đề thi (PDF/DOCX/Hình ảnh)';
$string['pluginname_help'] = 'Tải lên đề thi định dạng PDF, DOCX hoặc hình ảnh để tự động trích xuất câu hỏi và nhập vào ngân hàng câu hỏi dưới dạng Moodle XML.';
$string['privacy:metadata'] = 'Tiện ích Nhập đề AI không lưu trữ dữ liệu cá nhân.';
