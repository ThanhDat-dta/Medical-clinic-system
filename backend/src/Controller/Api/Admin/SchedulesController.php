<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;

/** Admin/receptionist quản lý quy tắc ca làm việc định kỳ của bác sĩ. */
class SchedulesController extends AppController
{
    private const SHIFT_RANGES = [
        'morning' => ['07:00', '12:00'],
        'afternoon' => ['13:00', '17:00'],
        'evening' => ['18:00', '21:00'],
    ];

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin', 'receptionist']);
    }

    public function index()
    {
        $query = $this->fetchTable('DoctorSchedules')->find()
            ->contain(['Doctors.DoctorProfiles'])
            ->order([
                'DoctorSchedules.doctor_id' => 'ASC',
                'DoctorSchedules.day_of_week' => 'ASC',
                'DoctorSchedules.shift' => 'ASC',
            ]);

        $doctorId = $this->request->getQuery('doctor_id');
        if ($doctorId) {
            $query->where(['doctor_id' => (int)$doctorId]);
        }

        return $this->respond(['schedules' => $query->all()->toArray()]);
    }

    public function add()
    {
        $data = $this->request->getData();
        $doctorId = (int)($data['doctor_id'] ?? 0);
        $days = array_values(array_unique(array_map('intval', (array)($data['days_of_week'] ?? []))));
        $shift = (string)($data['shift'] ?? '');
        $startTime = (string)($data['start_time'] ?? '');
        $endTime = (string)($data['end_time'] ?? '');
        $duration = (int)($data['slot_duration_minutes'] ?? 20);
        $capacity = (int)($data['max_capacity_percent'] ?? 90);

        if (!$doctorId || !$this->fetchTable('Doctors')->find()->where([
            'id' => $doctorId,
            'employment_status' => 'active',
        ])->first()) {
            return $this->respondError('Bác sĩ không tồn tại hoặc đã ngừng hoạt động.', 422);
        }
        if (!$days || array_filter($days, static fn(int $day): bool => $day < 0 || $day > 6)) {
            return $this->respondError('Vui lòng chọn ngày làm việc hợp lệ.', 422);
        }
        if (!isset(self::SHIFT_RANGES[$shift])) {
            return $this->respondError('Ca làm việc không hợp lệ.', 422);
        }
        [$shiftStart, $shiftEnd] = self::SHIFT_RANGES[$shift];
        if (
            !preg_match('/^\d{2}:\d{2}$/', $startTime) ||
            !preg_match('/^\d{2}:\d{2}$/', $endTime) ||
            $startTime < $shiftStart ||
            $endTime > $shiftEnd ||
            $startTime >= $endTime
        ) {
            return $this->respondError('Giờ bắt đầu và kết thúc không hợp lệ.', 422);
        }
        if ($duration < 5 || $duration > 240 || $capacity < 1 || $capacity > 100) {
            return $this->respondError('Thời lượng hoặc công suất ca không hợp lệ.', 422);
        }

        $table = $this->fetchTable('DoctorSchedules');
        $created = [];
        foreach ($days as $day) {
            $existing = $table->find()->where([
                'doctor_id' => $doctorId,
                'day_of_week' => $day,
                'shift' => $shift,
            ])->first();
            $entity = $existing ?: $table->newEmptyEntity();
            $table->patchEntity($entity, [
                'doctor_id' => $doctorId,
                'day_of_week' => $day,
                'shift' => $shift,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'room' => $data['room'] ?? null,
                'slot_duration_minutes' => $duration,
                'max_capacity_percent' => $capacity,
                'is_active' => true,
            ]);
            $table->saveOrFail($entity);
            $created[] = $entity;
        }

        return $this->respond(['schedules' => $created], 201);
    }

    public function delete($id)
    {
        $table = $this->fetchTable('DoctorSchedules');
        $schedule = $table->get($id);
        $table->deleteOrFail($schedule);

        return $this->respond(['message' => 'Đã xóa quy tắc ca làm việc.']);
    }
}
