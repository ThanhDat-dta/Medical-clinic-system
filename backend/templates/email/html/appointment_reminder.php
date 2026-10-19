<h3>Nhắc lịch khám</h3>
<p>Xin chào <?= htmlspecialchars((string)($appointment['patient_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>,</p>
<p>Bạn có lịch khám sắp tới với <?= htmlspecialchars((string)($appointment['doctor_name'] ?? 'bác sĩ'), ENT_QUOTES, 'UTF-8') ?> vào <?= htmlspecialchars((string)($appointment['scheduled_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>.</p>
