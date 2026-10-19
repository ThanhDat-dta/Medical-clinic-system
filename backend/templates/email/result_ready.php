<h3>Kết quả khám đã sẵn sàng</h3>
<p>Xin chào <?= h($appointment['patient_name'] ?? '') ?>,</p>
<p>Kết quả khám của bạn đã được bác sĩ công bố trên hệ thống.</p>
<p>Mã lịch: <?= h((string)($appointment['id'] ?? '')) ?></p>
