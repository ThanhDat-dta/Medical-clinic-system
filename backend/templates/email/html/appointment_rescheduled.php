<h3>Lịch khám đã được đổi</h3>
<p>Xin chào <?= htmlspecialchars((string)($appointment['patient_name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>,</p>
<p>Lịch khám của bạn đã được dời sang thời gian mới.</p>
<ul>
    <li>Mã lịch: <?= htmlspecialchars((string)($appointment['id'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
    <li>Thời gian mới: <?= htmlspecialchars((string)($appointment['scheduled_at'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
    <li>Bác sĩ: <?= htmlspecialchars((string)($appointment['doctor_name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
    <li>Chuyên khoa: <?= htmlspecialchars((string)($appointment['specialty_name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
</ul>
