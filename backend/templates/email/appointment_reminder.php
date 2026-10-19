<h3>Nhắc lịch khám</h3>
<p>Xin chào <?= h($appointment['patient_name'] ?? '') ?>,</p>
<p>Bạn có lịch khám sắp tới với <?= h($appointment['doctor_name'] ?? 'bác sĩ') ?> vào <?= h($appointment['scheduled_at'] ?? '') ?>.</p>
