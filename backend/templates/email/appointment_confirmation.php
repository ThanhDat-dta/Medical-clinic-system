<h3>Lịch khám đã được xác nhận</h3>
<p>Xin chào <?= h($appointment['patient_name'] ?? '') ?>,</p>
<p>Lịch khám của bạn đã được xác nhận.</p>
<ul>
    <li>Mã lịch: <?= h((string)($appointment['id'] ?? '')) ?></li>
    <li>Thời gian: <?= h($appointment['scheduled_at'] ?? '') ?></li>
    <li>Bác sĩ: <?= h($appointment['doctor_name'] ?? '') ?></li>
    <li>Chuyên khoa: <?= h($appointment['specialty_name'] ?? '') ?></li>
</ul>
