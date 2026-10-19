-- Knowledge supplied to the clinic assistant. No model training or paid search service required.
CREATE EXTENSION IF NOT EXISTS unaccent;

CREATE TABLE IF NOT EXISTS chat_knowledge (
    id          BIGSERIAL PRIMARY KEY,
    title       VARCHAR(255) NOT NULL,
    category    VARCHAR(100),
    content     TEXT NOT NULL,
    is_active   BOOLEAN NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at  TIMESTAMP NOT NULL DEFAULT NOW()
);

INSERT INTO chat_knowledge (title, category, content)
SELECT
    'Giờ làm việc và liên hệ',
    'Phòng khám',
    format(
        'Phòng khám %s mở cửa từ %s đến %s. Hotline: %s. Địa chỉ: %s.',
        COALESCE(clinic_name, 'Phòng khám'),
        to_char(opening_time, 'HH24:MI'),
        to_char(closing_time, 'HH24:MI'),
        COALESCE(clinic_phone, 'chưa cập nhật'),
        COALESCE(clinic_address, 'chưa cập nhật')
    )
FROM clinic_settings
WHERE id = 1
  AND NOT EXISTS (SELECT 1 FROM chat_knowledge WHERE title = 'Giờ làm việc và liên hệ');

INSERT INTO chat_knowledge (title, category, content)
SELECT v.title, v.category, v.content
FROM (VALUES
  ('Cách đặt lịch khám trên hệ thống', 'Đặt lịch',
   'Đăng nhập tài khoản bệnh nhân, chọn Đặt lịch ngay, sau đó chọn chuyên khoa, bác sĩ, ngày giờ còn trống và điền thông tin khám. Kiểm tra lại thông tin trước khi xác nhận. Trạng thái lịch hẹn phụ thuộc vào cài đặt xác nhận của phòng khám; hãy xem trạng thái hiển thị trong tài khoản.'),
  ('Chính sách hủy và dời lịch khám', 'Đặt lịch',
   'Còn hơn 24 giờ trước giờ khám: bệnh nhân có thể hủy hoặc dời lịch tự do. Còn từ 2 đến 24 giờ: thao tác cần xác nhận lại. Còn dưới 2 giờ: bệnh nhân không tự hủy hoặc dời được, cần liên hệ phòng khám. Lịch đã khám xong không thể thao tác.'),
  ('Chuẩn bị trước khi đi khám', 'Khám bệnh',
   'Mang theo giấy tờ tùy thân, đơn thuốc hoặc kết quả xét nghiệm cũ nếu có. Đến sớm khoảng 15 phút. Ghi lại triệu chứng, thời điểm bắt đầu và các thuốc đang dùng. Chỉ nhịn ăn nếu nhân viên y tế đã hướng dẫn cụ thể.'),
  ('Xem kết quả khám và đơn thuốc', 'Hồ sơ',
   'Kết quả khám chỉ hiển thị cho bệnh nhân sau khi bác sĩ hoàn tất và công bố hồ sơ. Bệnh nhân có thể xem trong tài khoản tại các mục lịch sử khám và đơn thuốc. Nếu chưa thấy kết quả, hãy liên hệ phòng khám.'),
  ('Đăng ký và xác thực tài khoản', 'Tài khoản',
   'Bệnh nhân đăng ký bằng email hoặc số điện thoại và cần xác thực trước khi đăng nhập. Liên kết xác thực email có hiệu lực 24 giờ; mã OTP gồm 6 số và hết hạn sau 5 phút.'),
  ('Nên khám chuyên khoa nào', 'Chuyên khoa',
   'Nội tổng quát phù hợp khi chưa rõ cần khám chuyên khoa nào và với nhiều triệu chứng thường gặp. Nhi khoa dành cho trẻ em; Sản - Phụ khoa dành cho thai sản và sức khỏe phụ khoa; Da liễu dành cho vấn đề về da; Tai - Mũi - Họng và Răng - Hàm - Mặt dành cho các triệu chứng tương ứng. Đây chỉ là gợi ý ban đầu, không thay thế đánh giá của nhân viên y tế.'),
  ('Khi nào cần đi cấp cứu', 'An toàn',
   'Đau ngực dữ dội, khó thở, méo miệng, yếu liệt tay chân, nói khó, co giật, ngất hoặc chảy máu nhiều: gọi 115 hoặc đến cơ sở cấp cứu gần nhất ngay, không chờ đặt lịch khám.'),
  ('Giới hạn của trợ lý AI', 'An toàn',
   'Trợ lý AI chỉ cung cấp thông tin tham khảo, không chẩn đoán, không kê đơn và không thay thế bác sĩ. Khi triệu chứng nặng hoặc kéo dài, hãy liên hệ nhân viên y tế hoặc đặt lịch khám trực tiếp.')
) AS v(title, category, content)
WHERE NOT EXISTS (
    SELECT 1 FROM chat_knowledge AS existing WHERE existing.title = v.title
);

CREATE INDEX IF NOT EXISTS idx_chat_knowledge_active
    ON chat_knowledge (is_active, category);
