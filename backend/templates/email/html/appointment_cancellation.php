<h3>Lịch khám đã bị hủy</h3>
<p>Xin chào <?= htmlspecialchars((string)($appointment['patient_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>,</p>
<p>Lịch khám của bạn đã bị hủy.</p>
<p>Lý do: <?= htmlspecialchars((string)($appointment['cancel_reason'] ?? 'Không có lý do cụ thể'), ENT_QUOTES, 'UTF-8') ?></p>
<p>Mã lịch: <?= htmlspecialchars((string)($appointment['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
