-- =====================================================================
-- Migration bổ sung lần 4: Tin tức & Kiến thức sức khỏe
-- =====================================================================

CREATE TABLE IF NOT EXISTS articles (
    id                BIGSERIAL PRIMARY KEY,
    title             VARCHAR(255) NOT NULL,
    slug              VARCHAR(255) UNIQUE NOT NULL,
    excerpt           TEXT,
    content           TEXT,
    category          VARCHAR(100) NOT NULL,
    author_type       VARCHAR(20) NOT NULL DEFAULT 'admin' CHECK (author_type IN ('doctor', 'admin')),
    doctor_id         BIGINT REFERENCES doctors(id), -- NULL nếu do admin/biên tập viết
    admin_author_name VARCHAR(150),                  -- dùng khi author_type = 'admin'
    read_minutes      SMALLINT DEFAULT 5,
    view_count        INTEGER NOT NULL DEFAULT 0,
    is_featured       BOOLEAN NOT NULL DEFAULT FALSE,
    is_published      BOOLEAN NOT NULL DEFAULT TRUE,
    published_at      TIMESTAMP DEFAULT NOW(),
    created_at        TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at        TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_articles_category ON articles(category);
CREATE INDEX IF NOT EXISTS idx_articles_published ON articles(is_published, published_at);

-- ---- Bài viết mẫu (demo) ----
INSERT INTO articles (title, slug, excerpt, content, category, author_type, doctor_id, read_minutes, view_count, is_featured, published_at)
SELECT
    '7 Thói quen ăn uống giúp tim mạch khỏe mạnh suốt đời',
    '7-thoi-quen-an-uong-giup-tim-mach-khoe-manh',
    'Những thay đổi nhỏ trong chế độ ăn có thể tạo ra sự khác biệt lớn cho sức khoẻ tim mạch của bạn. Chuyên gia tim mạch chia sẻ 7 thói quen được chứng minh bởi khoa học.',
    'Chế độ ăn uống đóng vai trò quan trọng trong việc phòng ngừa bệnh tim mạch. Dưới đây là 7 thói quen được các chuyên gia khuyến nghị: (1) Tăng cường rau xanh và trái cây tươi mỗi ngày. (2) Hạn chế muối dưới 5g/ngày để kiểm soát huyết áp. (3) Ưu tiên chất béo không bão hòa từ cá, dầu ô liu thay vì mỡ động vật. (4) Hạn chế đường và tinh bột tinh chế. (5) Ăn cá ít nhất 2 lần/tuần để bổ sung Omega-3. (6) Kiểm soát khẩu phần ăn, tránh ăn quá no. (7) Uống đủ nước, hạn chế rượu bia. Áp dụng đều đặn các thói quen này kết hợp vận động thể chất sẽ giúp giảm đáng kể nguy cơ mắc bệnh tim mạch.',
    'Tim mạch', 'doctor', d.id, 6, 12480, true, NOW() - INTERVAL '2 days'
FROM doctors d JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.tranvanb@clinic.local';

INSERT INTO articles (title, slug, excerpt, content, category, author_type, doctor_id, read_minutes, view_count, published_at)
SELECT
    'Đột quỵ: Nhận biết sớm để cứu sống trong "giờ vàng"',
    'dot-quy-nhan-biet-som-gio-vang',
    'Mỗi phút đột quỵ không được điều trị, não mất khoảng 1.9 triệu tế bào thần kinh. Nhận biết dấu hiệu FAST và hành động kịp thời có thể cứu sống người bệnh.',
    'Đột quỵ là một trong những nguyên nhân gây tử vong và tàn phế hàng đầu. Quy tắc FAST giúp nhận biết nhanh: F (Face - Méo miệng), A (Arm - Yếu tay chân), S (Speech - Nói khó), T (Time - Gọi cấp cứu ngay). "Giờ vàng" trong điều trị đột quỵ là 3-4.5 giờ đầu, khi đó các phương pháp tái thông mạch máu não có hiệu quả cao nhất. Nếu nghi ngờ người thân bị đột quỵ, cần đưa đến cơ sở y tế có đơn vị đột quỵ càng sớm càng tốt, tuyệt đối không tự ý cho uống thuốc hoặc chờ đợi triệu chứng tự hết.',
    'Thần kinh', 'doctor', d.id, 5, 9870, NOW() - INTERVAL '4 days'
FROM doctors d JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.nguyenthic@clinic.local';

INSERT INTO articles (title, slug, excerpt, content, category, author_type, doctor_id, read_minutes, view_count, published_at)
SELECT
    'Trẻ em cần bổ sung vitamin D như thế nào cho đúng?',
    'tre-em-bo-sung-vitamin-d-dung-cach',
    'Thiếu vitamin D ảnh hưởng nghiêm trọng đến sự phát triển xương, hệ miễn dịch và não bộ của trẻ. Hướng dẫn đầy đủ về liều lượng và cách bổ sung an toàn.',
    'Vitamin D giúp cơ thể hấp thu canxi, cần thiết cho phát triển xương và hệ miễn dịch của trẻ. Trẻ sơ sinh bú mẹ hoàn toàn nên được bổ sung 400 IU/ngày từ tuần đầu sau sinh. Nguồn vitamin D tự nhiên tốt nhất là ánh nắng mặt trời (tắm nắng 10-15 phút buổi sáng sớm), ngoài ra có thể bổ sung qua sữa công thức, lòng đỏ trứng, cá béo. Phụ huynh nên tham khảo ý kiến bác sĩ nhi khoa trước khi bổ sung vitamin D liều cao, tránh tình trạng thừa vitamin D gây ảnh hưởng đến thận.',
    'Sức khỏe trẻ em', 'doctor', d.id, 7, 7340, NOW() - INTERVAL '6 days'
FROM doctors d JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.hoangvanf@clinic.local';

INSERT INTO articles (title, slug, excerpt, content, category, author_type, admin_author_name, read_minutes, view_count, published_at)
VALUES
(
    'Chăm sóc da mùa hanh khô: 5 bước đơn giản tại nhà',
    'cham-soc-da-mua-hanh-kho-5-buoc',
    'Da khô, bong tróc là vấn đề phổ biến khi thời tiết chuyển mùa. Áp dụng 5 bước chăm sóc da đơn giản dưới đây để giữ làn da luôn khỏe mạnh.',
    'Thời tiết hanh khô khiến da mất nước nhanh chóng. 5 bước chăm sóc da cơ bản: (1) Làm sạch da nhẹ nhàng, tránh sữa rửa mặt có tính tẩy mạnh. (2) Dưỡng ẩm ngay sau khi rửa mặt, khi da còn hơi ẩm. (3) Sử dụng kem chống nắng hàng ngày kể cả khi ở trong nhà. (4) Uống đủ 2 lít nước mỗi ngày. (5) Hạn chế tắm nước quá nóng làm mất lớp dầu tự nhiên bảo vệ da. Nếu tình trạng khô da kéo dài kèm ngứa, đỏ, nên đến khám chuyên khoa da liễu.',
    'Da liễu', 'admin', 'Đội ngũ Phòng Khám Master', 4, 5210, NOW() - INTERVAL '9 days'
),
(
    'Thiền định 10 phút mỗi ngày: Lợi ích khoa học đã chứng minh',
    'thien-dinh-10-phut-moi-ngay',
    'Chỉ với 10 phút thiền định mỗi ngày, bạn có thể cải thiện đáng kể sức khỏe tinh thần và giảm căng thẳng. Khoa học nói gì về thói quen này?',
    'Nhiều nghiên cứu cho thấy thiền định thường xuyên giúp giảm hormone căng thẳng cortisol, cải thiện khả năng tập trung và chất lượng giấc ngủ. Người mới bắt đầu có thể thực hành đơn giản: ngồi thẳng lưng, nhắm mắt, tập trung vào hơi thở trong 5-10 phút mỗi sáng. Kiên trì thực hành trong 4-8 tuần sẽ thấy rõ hiệu quả trong việc kiểm soát cảm xúc và giảm lo âu.',
    'Lối sống lành mạnh', 'admin', 'Đội ngũ Phòng Khám Master', 3, 6890, NOW() - INTERVAL '11 days'
),
(
    'Vaccine cúm hàng năm — Ai cần tiêm và khi nào là đúng lúc?',
    'vaccine-cum-hang-nam-ai-can-tiem',
    'Virus cúm biến đổi mỗi năm, khiến vaccine cúm cũ không còn hiệu quả. Tìm hiểu lịch tiêm chủng, nhóm ưu tiên và những lưu ý quan trọng.',
    'Vaccine cúm cần tiêm nhắc lại hàng năm do virus cúm liên tục biến đổi. Các nhóm nên ưu tiên tiêm: trẻ em từ 6 tháng tuổi, người trên 65 tuổi, phụ nữ mang thai, người có bệnh nền mạn tính (tim mạch, hô hấp, đái tháo đường). Thời điểm tiêm tốt nhất là trước mùa cúm cao điểm khoảng 2-4 tuần. Vaccine cúm không gây bệnh cúm, phản ứng phụ thường gặp chỉ là sốt nhẹ, đau tại chỗ tiêm trong 1-2 ngày.',
    'Phòng ngừa bệnh', 'admin', 'Đội ngũ Phòng Khám Master', 5, 5430, NOW() - INTERVAL '18 days'
),
(
    '5 bài tập đơn giản giúp giảm đau lưng tại nhà trong 15 phút',
    '5-bai-tap-giam-dau-lung-tai-nha',
    'Đau lưng dưới ảnh hưởng đến 80% người trưởng thành ít nhất một lần trong đời. Những bài tập kéo giãn và tăng cường cơ core đơn giản có thể giúp giảm đau hiệu quả.',
    'Đau lưng dưới thường do ngồi lâu, sai tư thế hoặc cơ core yếu. 5 bài tập đơn giản có thể thực hiện tại nhà: (1) Kéo giãn gối chạm ngực. (2) Tư thế con mèo - con bò. (3) Plank giữ 20-30 giây. (4) Kéo giãn cơ hình lê (piriformis stretch). (5) Cầu hông (bridge). Thực hiện đều đặn 15 phút mỗi ngày, kết hợp ngồi đúng tư thế và đứng dậy vận động sau mỗi 45-60 phút làm việc sẽ giúp cải thiện đáng kể tình trạng đau lưng.',
    'Lối sống lành mạnh', 'admin', 'Đội ngũ Phòng Khám Master', 4, 9640, NOW() - INTERVAL '23 days'
);