-- Minimum baseline for Phase 3 synthetic DB: one active specialty.
-- Row copied verbatim from database/seeds/seed.sql (first specialty row, line 9). No other seed data.
INSERT INTO specialties (name, slug, description) VALUES
('Nội tổng quát', 'noi-tong-quat', 'Khám và điều trị các bệnh lý nội khoa thông thường')
ON CONFLICT (slug) DO NOTHING;
