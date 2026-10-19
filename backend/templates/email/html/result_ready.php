<h3>Kết quả khám đã sẵn sàng</h3>
<p>Xin chào <?= htmlspecialchars((string)($appointment['patient_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>,</p>
<p>Kết quả khám của bạn đã được bác sĩ công bố trên hệ thống.</p>
<p>Mã lịch: <?= htmlspecialchars((string)($appointment['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
