<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Strings. The site only has the English pack installed, so the user-facing
 * labels are written in Vietnamese here on purpose.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Trợ lý Moodle (sidebar quản trị)';

// Drawer UI.
$string['drawertitle'] = 'Trợ lý Moodle';
$string['drawersubtitle'] = 'Trợ lý giảng viên · Open WebUI';
$string['toggle'] = 'Mở/đóng Trợ lý Moodle';
$string['close'] = 'Đóng';
$string['newconversation'] = 'Cuộc trò chuyện mới';
$string['newconversationdone'] = 'Đã bắt đầu cuộc trò chuyện mới.';
$string['inputlabel'] = 'Tin nhắn cho Trợ lý Moodle';
$string['placeholder'] = 'Nhập câu hỏi… (Enter để gửi, Shift+Enter để xuống dòng)';
$string['send'] = 'Gửi';
$string['you'] = 'Bạn';
$string['assistant'] = 'Trợ lý';
$string['thinking'] = 'Đang xử lý…';
$string['connecting'] = 'Đang kết nối tới Open WebUI…';
$string['welcome'] = 'Xin chào! Đây là cùng một Trợ lý Moodle mà giảng viên dùng trong Open WebUI: xem khoá mẫu, xem trước và tạo lớp mới từ khoá mẫu. Có thể đính kèm tệp (PDF, Word, Excel, ảnh…) bằng nút kẹp giấy. Thử hỏi: “Khoá mẫu nào có sẵn?”';
$string['example1'] = 'Khoá mẫu nào có sẵn?';
$string['confirmheading'] = 'Cần bạn xác nhận';
$string['confirmyes'] = 'Xác nhận';
$string['confirmno'] = 'Huỷ';
$string['confirmsent_yes'] = 'Bạn đã xác nhận.';
$string['confirmsent_no'] = 'Bạn đã huỷ.';
$string['downloadfile'] = 'Tải tệp';
$string['linkedas'] = 'Đang dùng tài khoản OWUI: {$a}';
$string['busy'] = 'Trợ lý đang trả lời câu trước. Vui lòng đợi xong rồi gửi tiếp.';
$string['emptymessage'] = 'Tin nhắn trống.';
$string['history'] = 'Các cuộc trò chuyện';
$string['historyempty'] = 'Chưa có cuộc trò chuyện nào.';
$string['historyback'] = 'Quay lại cuộc trò chuyện';
$string['openinowui'] = 'Mở trong Open WebUI';
$string['deleteconv'] = 'Xoá khỏi sidebar (vẫn còn trong Open WebUI)';
$string['currentconv'] = 'Đang mở';
$string['turnscount'] = '{$a} tin nhắn';
$string['err_noconv'] = 'Không tìm thấy cuộc trò chuyện.';
$string['owuipublicurl'] = 'Địa chỉ Open WebUI cho người dùng';
$string['owuipublicurl_desc'] = 'Dùng để tạo link "Mở trong Open WebUI" cho từng cuộc trò chuyện. Để trống để ẩn link.';
$string['step'] = 'Bước {$a}';
$string['attach'] = 'Đính kèm tệp';
$string['attachedonly'] = 'Xem tệp đính kèm.';
$string['uploading'] = 'Đang tải lên…';
$string['removefile'] = 'Bỏ tệp';
$string['err_upload'] = 'Không tải tệp lên được: {$a}';
$string['err_filetoobig'] = 'Tệp quá lớn (tối đa {$a}).';
$string['err_toomanyfiles'] = 'Tối đa {$a} tệp mỗi tin nhắn.';
$string['err_uploading'] = 'Đợi tải tệp xong rồi gửi.';
$string['messagetoolong'] = 'Tin nhắn quá dài (tối đa {$a} ký tự).';

// Errors.
$string['err_disabled'] = 'Trợ lý đang bị tắt trong phần cài đặt plugin.';
$string['err_notlinked'] = 'Tài khoản Moodle của bạn ({$a}) chưa được liên kết với tài khoản Open WebUI cùng email. Quản trị viên cần dán khoá OWUI của bạn tại Quản trị trang › Plugin › Plugin cục bộ › Trợ lý Moodle.';
$string['err_tokenexpired'] = 'Khoá Open WebUI của bạn đã hết hạn ({$a}). Cần cấp khoá mới.';
$string['err_tokeninvalid'] = 'Open WebUI từ chối khoá truy cập của bạn (HTTP {$a}). Cần cấp khoá mới.';
$string['err_emailmismatch'] = 'Khoá OWUI đang thuộc về {$a->owui}, không trùng email Moodle {$a->moodle}. Vì lý do ghi nhận đúng người thực hiện, trợ lý từ chối dùng khoá này.';
$string['err_owuidown'] = 'Không kết nối được Open WebUI ({$a}). Thử lại sau ít phút.';
$string['err_owuierror'] = 'Open WebUI báo lỗi: {$a}';
$string['err_spawn'] = 'Không khởi động được tiến trình xử lý nền trên máy chủ Moodle.';
$string['err_stale'] = 'Tiến trình xử lý đã dừng bất thường. Hãy gửi lại câu hỏi.';
$string['err_timeout'] = 'Không nhận được tiến triển trong {$a} giây (hoặc lượt quá 30 phút). Mô hình hoặc công cụ có thể đang quá tải.';
$string['err_confirmtimeout'] = 'Không có xác nhận trong {$a} giây nên thao tác đã được huỷ.';
$string['err_cancelled'] = 'Open WebUI đã huỷ lượt trả lời này.';
$string['err_filenotfound'] = 'Không tìm thấy tệp này trong các câu trả lời của trợ lý dành cho bạn.';
$string['err_noturn'] = 'Không tìm thấy lượt trò chuyện.';
$string['err_notadmin'] = 'Chỉ quản trị viên hệ thống mới dùng được Trợ lý Moodle.';

// Settings.
$string['settings_heading'] = 'Kết nối Open WebUI';
$string['settings_heading_desc'] = 'Sidebar chỉ hiện cho quản trị viên hệ thống. Mọi câu hỏi được chuyển phía máy chủ tới Open WebUI (model <code>moodle-course-assistant</code> với các công cụ của model đó). Khoá OWUI không bao giờ được gửi xuống trình duyệt.';
$string['enabled'] = 'Bật sidebar';
$string['enabled_desc'] = 'Hiện nút Trợ lý Moodle trên thanh điều hướng cho quản trị viên.';
$string['owuiurl'] = 'Địa chỉ Open WebUI';
$string['owuiurl_desc'] = 'URL gốc mà máy chủ Moodle dùng để gọi OWUI (không có dấu / ở cuối). Mạng nội bộ: http://owui.internal:3001; công khai: https://swarm.ftds.online.';
$string['model'] = 'Model OWUI';
$string['model_desc'] = 'ID model preset trong Open WebUI.';
$string['toolids'] = 'Tool OWUI';
$string['toolids_desc'] = 'Tool thêm vào (cách nhau bởi dấu phẩy), ngoài các tool đã gắn với model trong OWUI. Để trống = đúng tool của model.';
$string['turntimeout'] = 'Thời gian chờ khi không có tiến triển (giây)';
$string['turntimeout_desc'] = 'Lượt bị dừng nếu Open WebUI không gửi tiến triển nào trong khoảng này. Lượt dài nhiều bước công cụ vẫn chạy tiếp (tối đa 30 phút).';
$string['confirmtimeout'] = 'Thời gian chờ xác nhận (giây)';
$string['confirmtimeout_desc'] = 'Nếu quá thời gian này mà quản trị viên chưa bấm Xác nhận/Huỷ, thao tác được coi là huỷ.';
$string['phpcli'] = 'Đường dẫn PHP CLI';
$string['phpcli_desc'] = 'Dùng để chạy tiến trình nền giữ phiên socket với OWUI trong lúc trả lời.';
$string['debuglog'] = 'Ghi log gỡ lỗi';
$string['debuglog_desc'] = 'Ghi các bước của tiến trình nền vào moodledata/temp/local_ftdsassistant/worker.log (không ghi khoá và nội dung).';
$string['tokens_heading'] = 'Khoá OWUI của từng quản trị viên';
$string['tokens_heading_desc'] = 'Mỗi quản trị viên Moodle phải dùng tài khoản OWUI của chính mình (cùng email) để thao tác được ghi đúng người. Dán JWT của tài khoản OWUI có cùng email. Trợ lý kiểm tra email với OWUI trước mỗi lượt và từ chối khoá của người khác.';
$string['token_for'] = 'Khoá OWUI: {$a}';
$string['token_for_desc'] = 'Email Moodle: <code>{$a->email}</code>. {$a->status}';
$string['token_status_none'] = 'Chưa có khoá.';
$string['token_status_exp'] = 'Khoá hiện tại hết hạn: {$a}.';
$string['token_status_noexp'] = 'Khoá hiện tại không có hạn dùng.';
$string['privacy:metadata'] = 'Plugin lưu câu hỏi và câu trả lời của quản trị viên trong sidebar và gửi chúng tới Open WebUI.';
$string['privacy:metadata:local_ftdsassistant_turn'] = 'Các lượt hỏi/đáp trong sidebar.';
$string['privacy:metadata:local_ftdsassistant_turn:prompt'] = 'Câu hỏi đã gửi.';
$string['privacy:metadata:local_ftdsassistant_turn:response'] = 'Câu trả lời nhận được.';
$string['privacy:metadata:owui'] = 'Câu hỏi được gửi tới Open WebUI dưới tài khoản OWUI cùng email của quản trị viên.';
$string['privacy:metadata:owui:prompt'] = 'Nội dung câu hỏi.';
$string['owuiemail_for'] = 'Tài khoản OWUI được liên kết: {$a}';
$string['owuiemail_for_desc'] = 'Để trống = dùng đúng email Moodle (<code>{$a}</code>). Điền một email OWUI khác (ví dụ admin@example.edu.vn) để admin này dùng trợ lý dưới danh nghĩa tài khoản đó; khoá OWUI ở trên phải thuộc về email này.';
