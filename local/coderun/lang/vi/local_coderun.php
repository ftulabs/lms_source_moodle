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
 * Vietnamese strings.
 *
 * @package    local_coderun
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Chạy thử mã';
$string['busy'] = 'Máy chấm đang bận. Bạn thử lại sau ít phút.';
$string['compileerror'] = 'Lỗi biên dịch';
$string['custominput'] = 'Dữ liệu vào';
$string['disabled'] = 'Tính năng chạy thử mã đang tắt trên trang này.';
$string['done'] = 'Chạy xong · {$a} s trên máy chấm';
$string['enabled'] = 'Bật';
$string['enabled_desc'] = 'Hiện nút Chạy dưới các câu hỏi CodeRunner khi sinh viên làm bài.';
$string['error'] = 'Không chạy được mã';
$string['inputhelp'] = 'Nội dung chương trình đọc từ đầu vào chuẩn.';
$string['keepdays'] = 'Giữ bản ghi lượt chạy (ngày)';
$string['keepdays_desc'] = 'Bản ghi ai chạy mã và lúc nào sẽ bị xóa sau số ngày này. Mã nguồn không bao giờ được lưu.';
$string['maxperhour'] = 'Số lượt chạy mỗi giờ của một sinh viên';
$string['maxperhour_desc'] = 'Số lượt chạy tối đa của một sinh viên trong một giờ bất kỳ. 0 là không giới hạn theo giờ.';
$string['memory'] = 'Vượt quá giới hạn bộ nhớ';
$string['mininterval'] = 'Số giây giữa hai lượt chạy';
$string['mininterval_desc'] = 'Thời gian ngắn nhất sinh viên phải chờ giữa hai lượt chạy.';
$string['nooutput'] = '(Không có đầu ra)';
$string['notcoderunner'] = 'Câu hỏi này không chạy thử được.';
$string['notgraded'] = 'Không tính vào số lần nộp';
$string['notyourattempt'] = 'Bạn chỉ chạy thử được trong bài làm của chính mình khi bài đang làm dở.';
$string['privacy:metadata:run'] = 'Mỗi lần sinh viên chạy thử mã ở câu hỏi CodeRunner có một bản ghi. Mã nguồn và dữ liệu vào không được lưu.';
$string['privacy:metadata:run:codebytes'] = 'Kích thước mã đã chạy';
$string['privacy:metadata:run:inputbytes'] = 'Kích thước dữ liệu vào';
$string['privacy:metadata:run:language'] = 'Ngôn ngữ lập trình';
$string['privacy:metadata:run:questionid'] = 'Câu hỏi';
$string['privacy:metadata:run:quizattemptid'] = 'Lượt làm bài';
$string['privacy:metadata:run:status'] = 'Kết quả của lượt chạy';
$string['privacy:metadata:run:timecreated'] = 'Thời điểm chạy mã';
$string['privacy:metadata:run:userid'] = 'Sinh viên đã chạy mã';
$string['run'] = 'Chạy';
$string['running'] = 'Đang chạy…';
$string['runquery'] = 'Chạy truy vấn';
$string['runtimeerror'] = 'Lỗi khi chạy';
$string['scratch'] = 'Mã thử';
$string['scratchhelp'] = 'Mã chạy sau bài làm của bạn, ví dụ lời gọi hàm bạn viết. Mã này không được lưu và không được chấm.';
$string['stderr'] = 'Thông báo lỗi';
$string['stdout'] = 'Đầu ra';
$string['taskpurgeruns'] = 'Xóa bản ghi lượt chạy cũ';
$string['throttled'] = 'Bạn chạy quá nhanh, thử lại sau {$a} giây.';
$string['timeout'] = 'Quá thời gian (giới hạn {$a} s)';
$string['toolarge'] = 'Mã hoặc dữ liệu vào quá lớn để chạy.';
$string['truncated'] = 'Đầu ra quá dài nên đã bị cắt bớt.';
