<h3>Lịch khám đã bị hủy</h3>
<p>Xin chào <?= h($appointment['patient_name'] ?? '') ?>,</p>
<p>Lịch khám của bạn đã bị hủy.</p>
<p>Lý do: <?= h($appointment['cancel_reason'] ?? 'Không có lý do cụ thể') ?></p>
<p>Mã lịch: <?= h((string)($appointment['id'] ?? '')) ?></p>
