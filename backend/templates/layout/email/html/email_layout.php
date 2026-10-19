<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title><?= htmlspecialchars((string)$this->fetch('title'), ENT_QUOTES, 'UTF-8') ?></title>
</head>
<body style="font-family:Arial,sans-serif;color:#1f2937;line-height:1.6">
    <div style="max-width:640px;margin:0 auto;padding:24px">
        <h2 style="color:#2563eb">Phòng Khám Master</h2>
        <?= $this->fetch('content') ?>
        <p style="color:#6b7280;font-size:12px">Email tự động, vui lòng không trả lời.</p>
    </div>
</body>
</html>
