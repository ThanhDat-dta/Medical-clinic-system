<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

class ReportsController extends AppController
{
    private const MAX_REPORT_DAYS = 366;

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin', 'doctor']);
    }

    public function appointments()
    {
        try {
            [$from, $toExclusive] = $this->dateRange();
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $table = $this->fetchTable('Appointments');
        $query = $table->find()
            ->select([
                'status',
                'total' => $table->find()->func()->count('*'),
            ])
            ->where([
                'scheduled_at >=' => $from,
                'scheduled_at <' => $toExclusive,
            ])
            ->group('status');
        $this->scopeToCurrentDoctor($query);

        $byStatus = [];
        foreach ($query->all() as $row) {
            $byStatus[(string)$row->status] = (int)$row->total;
        }

        return $this->respond([
            'from' => $from->format('Y-m-d'),
            'to' => $toExclusive->subDays(1)->format('Y-m-d'),
            'total' => array_sum($byStatus),
            'by_status' => $byStatus,
        ]);
    }

    public function noShow()
    {
        try {
            [$from, $toExclusive] = $this->dateRange();
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $table = $this->fetchTable('Appointments');
        $elapsedRange = ['AND' => [
            ['scheduled_at >=' => $from],
            ['scheduled_at <' => $toExclusive],
            ['scheduled_at <' => FrozenTime::now()],
        ]];
        $totalQuery = $table->find()->where($elapsedRange + ['status !=' => 'cancelled']);
        $noShowQuery = $table->find()->where($elapsedRange + ['status' => 'no_show']);
        $this->scopeToCurrentDoctor($totalQuery);
        $this->scopeToCurrentDoctor($noShowQuery);
        $total = $totalQuery->count();
        $noShow = $noShowQuery->count();

        return $this->respond([
            'from' => $from->format('Y-m-d'),
            'to' => $toExclusive->subDays(1)->format('Y-m-d'),
            'total_appointments' => $total,
            'no_show_count' => $noShow,
            'no_show_rate' => $total > 0 ? round($noShow / $total * 100, 2) : 0,
        ]);
    }

    public function export()
    {
        $this->requireRole(['admin']);
        $type = (string)$this->request->getQuery('type', 'appointments');
        if ($type !== 'appointments') {
            return $this->respondError('Loại báo cáo không được hỗ trợ.', 422);
        }
        try {
            [$from, $toExclusive] = $this->dateRange();
        } catch (RuntimeException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }

        $appointments = $this->fetchTable('Appointments')->find()
            ->contain(['Patients', 'Doctors.DoctorProfiles', 'Specialties'])
            ->where([
                'Appointments.scheduled_at >=' => $from,
                'Appointments.scheduled_at <' => $toExclusive,
            ])
            ->order(['Appointments.scheduled_at' => 'ASC'])
            ->limit(10001)
            ->all();
        if (count($appointments) > 10000) {
            return $this->respondError('Khoảng thời gian xuất vượt quá 10.000 lịch. Hãy thu hẹp ngày báo cáo.', 422);
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Danh sách lịch khám');
        $sheet->fromArray(['Mã lịch', 'Bệnh nhân', 'Bác sĩ', 'Chuyên khoa', 'Thời gian', 'Trạng thái'], null, 'A1');
        $row = 2;
        foreach ($appointments as $appointment) {
            $sheet->fromArray([
                $appointment->id,
                $appointment->patient->full_name ?? '',
                $appointment->doctor->doctor_profile->display_name ?? '',
                $appointment->specialty->name ?? '',
                (string)$appointment->scheduled_at,
                $appointment->status,
            ], null, "A{$row}");
            $row++;
        }

        $temporaryFile = tempnam(sys_get_temp_dir(), 'clinic-report-');
        if ($temporaryFile === false) {
            throw new RuntimeException('Không thể tạo tệp báo cáo tạm thời.');
        }
        try {
            (new Xlsx($spreadsheet))->save($temporaryFile);
            $body = file_get_contents($temporaryFile);
            if ($body === false) {
                throw new RuntimeException('Không thể đọc tệp báo cáo đã tạo.');
            }
        } finally {
            unlink($temporaryFile);
        }

        $this->response = $this->response
            ->withType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->withHeader('Content-Disposition', sprintf(
                'attachment; filename="bao-cao-lich-hen-%s-%s.xlsx"',
                $from->format('Ymd'),
                $toExclusive->subDays(1)->format('Ymd')
            ))
            ->withStringBody($body);

        return $this->response;
    }

    private function dateRange(): array
    {
        $today = FrozenTime::now();
        $fromValue = $this->request->getQuery('from', $today->startOfMonth()->format('Y-m-d'));
        $toValue = $this->request->getQuery('to', $today->format('Y-m-d'));
        $fromDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$fromValue);
        $toDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$toValue);

        if (!$fromDate || $fromDate->format('Y-m-d') !== $fromValue
            || !$toDate || $toDate->format('Y-m-d') !== $toValue) {
            throw new RuntimeException('Ngày bắt đầu hoặc kết thúc không hợp lệ.');
        }
        if ($fromDate > $toDate) {
            throw new RuntimeException('Ngày bắt đầu không thể sau ngày kết thúc.');
        }
        if ($fromDate->diff($toDate)->days >= self::MAX_REPORT_DAYS) {
            throw new RuntimeException('Khoảng thời gian báo cáo tối đa là 366 ngày.');
        }

        return [
            FrozenTime::parse($fromDate->format('Y-m-d') . ' 00:00:00'),
            FrozenTime::parse($toDate->modify('+1 day')->format('Y-m-d') . ' 00:00:00'),
        ];
    }

    private function scopeToCurrentDoctor($query): void
    {
        if ($this->currentUserRole() !== 'doctor') {
            return;
        }

        $doctor = $this->fetchTable('Doctors')->find()
            ->select(['id'])
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $query->where(['doctor_id' => $doctor->id]);
    }
}
