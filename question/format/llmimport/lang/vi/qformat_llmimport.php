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

$string['button_back'] = 'Quay lại trang nhập';
$string['button_cancel'] = 'Huỷ';
$string['button_import'] = 'Xem trước và nhập';
$string['button_import_n'] = 'Xem trước và nhập {count} câu hỏi';
$string['button_viewprogress'] = 'Xem tiến độ';
$string['error_backendunreachable'] = 'Không thể kết nối tới máy chủ (HTTP {$a->code} {$a->detail}).';
$string['error_filenotfound'] = 'Không tìm thấy tệp đã tải lên.';
$string['error_generic'] = 'Không thể chuyển đổi tài liệu.';
$string['error_invalidresponse'] = 'Máy chủ trả về dữ liệu không hợp lệ.';
$string['error_jobcancelled'] = 'Việc nhập đã bị huỷ trước khi hoàn tất.';
$string['error_jobfailed'] = 'Không thể chuyển đổi tài liệu: {$a}';
$string['error_noquestions'] = 'Không tìm thấy câu hỏi nào trong tệp đã tải lên.';
$string['error_serviceunconfigured'] = 'Chưa cấu hình địa chỉ máy chủ (cần thiết lập qformat_llmimport/serviceurl hoặc biến môi trường LLMIMPORT_URL).';
$string['error_unknownjob'] = 'Không còn tìm thấy lượt nhập này. Hãy nhập lại từ ngân hàng câu hỏi.';
$string['file_pages'] = '{pages} trang';
$string['finish_notdone'] = 'Tài liệu chưa xử lý xong nên chưa thể nhập câu hỏi.';
$string['finish_title'] = 'Đang nhập câu hỏi';
$string['found_empty'] = 'Câu hỏi sẽ hiện ở đây ngay khi được tìm thấy.';
$string['found_heading'] = 'Câu hỏi đã tìm thấy';
$string['legend_done'] = 'Xong';
$string['legend_failed'] = 'Lỗi';
$string['legend_retry'] = 'Đang thử lại máy khác';
$string['legend_running'] = 'Đang đọc';
$string['legend_text'] = 'Có sẵn chữ';
$string['notice_fallback'] = 'Trang {page} đã được chuyển sang máy chủ GPU';
$string['notice_jobcontinues'] = 'Tài liệu vẫn đang được xử lý. Tiến độ sẽ hiện ở trang tiếp theo.';
$string['notice_retry'] = 'Trang {page} đang được đọc lại trên máy khác';
$string['notice_reviewrequired'] = 'Lưu ý: Đề thi được trích xuất tự động bằng AI. Giảng viên vui lòng rà soát lại câu hỏi, đáp án và điểm số trước khi sử dụng.';
$string['notice_validationwarnings'] = 'Bộ kiểm tra ghi nhận {$a} cảnh báo cần rà soát (ví dụ: câu hỏi chưa có đáp án hoặc thiếu testcase).';
$string['now_cancelled'] = 'Việc nhập đã bị huỷ';
$string['now_done'] = 'Hoàn tất: tìm thấy {count} câu hỏi';
$string['now_export'] = 'Đang tạo và kiểm tra XML';
$string['now_failed'] = 'Việc nhập đã dừng lại';
$string['now_ingest'] = 'Đang đọc tài liệu';
$string['now_llm'] = 'Đang bóc tách câu hỏi bằng AI';
$string['now_lost'] = 'Mất kết nối với máy chủ, đang thử lại';
$string['now_ocr'] = 'Đang nhận dạng chữ trên {count} trang quét';
$string['now_ocr_sub'] = 'Các trang được đọc cùng lúc trên nhiều máy';
$string['now_queued'] = 'Đang chờ đến lượt';
$string['now_queued_sub'] = '{count} tài liệu đang chạy trước';
$string['now_rules'] = 'Đang bóc tách câu hỏi theo quy tắc';
$string['pluginname'] = 'Nhập đề thi (PDF/DOCX/Hình ảnh)';
$string['pluginname_help'] = 'Tải lên đề thi định dạng PDF, DOCX hoặc hình ảnh để tự động trích xuất câu hỏi và nhập vào ngân hàng câu hỏi dưới dạng Moodle XML.';
$string['privacy:metadata'] = 'Tiện ích Nhập đề AI không lưu trữ dữ liệu cá nhân.';
$string['progress_elapsed'] = 'Thời gian đã chạy';
$string['progress_loading'] = 'Đang tải tiến độ nhập';
$string['progress_title'] = 'Nhập câu hỏi từ tài liệu';
$string['skipped'] = 'Bỏ qua';
$string['step_export'] = 'Tạo và kiểm tra XML';
$string['step_ingest'] = 'Đọc tài liệu';
$string['step_llm'] = 'Bóc tách bằng AI';
$string['step_ocr'] = 'Nhận dạng chữ trên trang quét';
$string['step_rules'] = 'Bóc tách theo quy tắc';
$string['unit_chunks'] = '{done}/{total} đoạn';
$string['unit_pages'] = '{done}/{total} trang';
$string['unit_seconds'] = '{secs} giây';
$string['why_ingest'] = '{text} trang có sẵn chữ, {scan} trang là ảnh quét';
$string['why_skipped_disabled'] = 'Bỏ qua: đã tắt trên máy chủ';
$string['why_skipped_no_pages'] = 'Bỏ qua: không có trang nào cần đọc';
$string['why_skipped_rules_complete'] = 'Bỏ qua: quy tắc đã đủ';
$string['why_skipped_text_layer'] = 'Bỏ qua: mọi trang đều có sẵn chữ';
