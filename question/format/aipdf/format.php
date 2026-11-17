<?php
defined('MOODLE_INTERNAL') || die();

class qformat_aipdf extends qformat_default {
    
    public function provide_import() {                                                                                                                                         
        return true;                                                                                                                                                           
    }
    
    public function mime_type() {
        return 'application/pdf';
    }
        
    public function export_file_extension() {
        return '.pdf';
    }

                 
    public function importprocess() {
        global $USER;
        
        // Lấy đường dẫn thật của file PDF vừa upload
        $filename = !empty($this->filename) ? $this->filename : $this->realfilename;
        if (empty($filename) || !file_exists($filename)) {
            $this->error('Không tìm thấy file PDF.');
            return false;
        }
        
        // Khởi tạo cURL gửi file sang Go Server (chạy ở localhost:8000)
        $ch = curl_init();
        $cfile = new CURLFile($filename, 'application/pdf', 'exam.pdf');
        $data = array('image' => $cfile);
        
        $api_url = getenv('MOODLE_AI_IMPORT_URL');
        if (empty($api_url)) {
            $api_url = 'http://aipdf.internal:8000/api/v1/generate-xml-image';
        }
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        
        $response = curl_exec($ch);
        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpcode != 200 || empty($response)) {
            $this->error('Lỗi khi kết nối với AI Server nội bộ. HTTP Code: ' . $httpcode);
            return false;
        }
        
        // Server Go trả về JSON chứa field "xml"
        $json = json_decode($response, true);
        if (!$json || empty($json['xml'])) {
            $this->error('AI Server trả về dữ liệu không hợp lệ.');
            return false;
        }
        
        $xml_string = $json['xml'];
        if (!str_contains($xml_string, '<question')) {
            $this->error('AI Server không tìm thấy câu hỏi nào trong file PDF đã upload.');
            return false;
        }
        
        // MẸO: Lưu chuỗi XML ra một file tạm, rồi dùng lại plugin qformat_xml có sẵn của Moodle để đọc!
        $temp_xml_file = make_request_directory() . '/temp_ai_parsed.xml';
        file_put_contents($temp_xml_file, $xml_string);
        
        // Gọi qformat_xml để xử lý tiếp
        $xml_format = new qformat_xml();
        $xml_format->setCategory($this->category);
        $xml_format->setContexts($this->contexts);
        $xml_format->setCourse($this->course);
        $xml_format->setFilename($temp_xml_file);
        $xml_format->realfilename = $temp_xml_file;
        $xml_format->matchgrades = $this->matchgrades;
        $xml_format->stoponerror = $this->stoponerror;
        
        $result = $xml_format->importprocess();
        
        if ($result) {
            \core\notification::warning('Lưu ý: Đề thi được bóc tách tự động bằng AI. Giảng viên vui lòng rà soát lại (double-check) câu hỏi, đáp án và điểm số trước khi kích hoạt bài kiểm tra.');
        }
        
        // Xóa file tạm
        @unlink($temp_xml_file);
        
        return $result;
    }
}
