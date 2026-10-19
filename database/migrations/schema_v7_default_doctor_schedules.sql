-- =====================================================================
-- Migration bổ sung lần 7: Lịch khám mặc định cho bác sĩ đang hoạt động
-- =====================================================================

-- Mỗi bác sĩ hoạt động có lịch mặc định từ thứ 2 đến thứ 6:
-- ca sáng 07:30-11:30 và ca chiều 13:30-17:30, mỗi slot 20 phút.
-- ON CONFLICT giúp migration an toàn khi chạy lại.
INSERT INTO doctor_schedules (
    doctor_id,
    day_of_week,
    shift,
    start_time,
    end_time,
    slot_duration_minutes,
    max_capacity_percent,
    is_active,
    room
)
SELECT
    d.id,
    weekdays.day_of_week,
    shifts.shift,
    shifts.start_time::TIME,
    shifts.end_time::TIME,
    20,
    90,
    TRUE,
    'Phòng khám ' || (1 + (d.id % 3))
FROM doctors d
CROSS JOIN generate_series(1, 5) AS weekdays(day_of_week)
CROSS JOIN (
    VALUES
        ('morning', '07:30', '11:30'),
        ('afternoon', '13:30', '17:30')
) AS shifts(shift, start_time, end_time)
WHERE d.employment_status = 'active'
ON CONFLICT (doctor_id, day_of_week, shift) DO NOTHING;
