-- =====================================================================
-- Migration bổ sung lần 6: Admin Portal (Phần 1/2 - Quản lý bác sĩ/lịch
-- hẹn/thuốc + biểu đồ Tổng quan). Phần 2 (duyệt ca làm việc, duyệt hồ sơ
-- bác sĩ, đăng bài, cài đặt hệ thống) sẽ ở migration lần sau.
-- =====================================================================

-- Thuốc: thêm tồn kho, đơn giá, hạn dùng, nhóm thuốc (để khớp mockup "Quản lý thuốc")
ALTER TABLE medications ADD COLUMN IF NOT EXISTS stock_quantity INTEGER NOT NULL DEFAULT 0;
ALTER TABLE medications ADD COLUMN IF NOT EXISTS unit_price NUMERIC(10,2) NOT NULL DEFAULT 0;
ALTER TABLE medications ADD COLUMN IF NOT EXISTS expiry_date DATE;
ALTER TABLE medications ADD COLUMN IF NOT EXISTS category VARCHAR(50);
ALTER TABLE medications ADD COLUMN IF NOT EXISTS low_stock_threshold INTEGER NOT NULL DEFAULT 50;

-- Cập nhật dữ liệu mẫu cho 5 thuốc đã seed trước đó
UPDATE medications SET stock_quantity = 1200, unit_price = 1500, expiry_date = '2027-12-01', category = 'Tim mạch' WHERE name = 'Paracetamol 500mg';
UPDATE medications SET stock_quantity = 800,  unit_price = 800,  expiry_date = '2027-06-01', category = 'Kháng sinh' WHERE name = 'Amoxicillin 500mg';
UPDATE medications SET stock_quantity = 95,   unit_price = 2500, expiry_date = '2027-03-01', category = 'Tiêu hóa' WHERE name = 'Omeprazole 20mg';
UPDATE medications SET stock_quantity = 2000, unit_price = 500,  expiry_date = '2028-09-01', category = 'Giảm đau' WHERE name = 'Vitamin C 500mg';
UPDATE medications SET stock_quantity = 0,    unit_price = 1200, expiry_date = '2026-05-01', category = 'Dị ứng' WHERE name = 'Loratadine 10mg';