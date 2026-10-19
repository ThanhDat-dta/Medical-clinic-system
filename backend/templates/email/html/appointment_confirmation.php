<h3>Lịch khám đã được xác nhận</h3>
<p>Xin chào <?= htmlspecialchars((string)($appointment['patient_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>,</p>
<p>Lịch khám của bạn đã được xác nhận.</p>
<ul>
    <li>Mã lịch: <?= htmlspecialchars((string)($appointment['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></li>
    <li>Thời gian: <?= htmlspecialchars((string)($appointment['scheduled_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></li>
    <li>Bác sĩ: <?= htmlspecialchars((string)($appointment['doctor_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></li>
    <li>Chuyên khoa: <?= htmlspecialchars((string)($appointment['specialty_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></li>
</ul>
