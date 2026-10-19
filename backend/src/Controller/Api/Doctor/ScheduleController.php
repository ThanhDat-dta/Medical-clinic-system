<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use Cake\Event\EventInterface;

/** Bác sĩ xem/cấu hình lịch làm việc riêng của mình theo ca sáng/chiều/tối */
class ScheduleController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(["doctor"]);
    }

    public function index()
    {
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
        $schedules = $this->fetchTable("DoctorSchedules")->find()
            ->where(["doctor_id" => $doctor->id])
            ->order(["day_of_week" => "ASC", "shift" => "ASC"])
            ->all()->toArray();

        return $this->respond(["schedules" => $schedules]);
    }

    /**
     * Thêm quy tắc ca làm việc định kỳ mới (có thể áp cho nhiều thứ cùng lúc).
     * QUAN TRỌNG: ca mới đăng ký ở trạng thái "pending" - chưa có hiệu lực
     * (không tính vào available-slots) cho tới khi admin duyệt ở mục
     * "Xác nhận ca làm việc".
     */
    public function add()
    {
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
        $data = $this->request->getData();
        $table = $this->fetchTable("DoctorSchedules");

        $days = (array)($data['days_of_week'] ?? []);
        if (empty($days)) {
            return $this->respondError('Vui lòng chọn ít nhất 1 ngày trong tuần.', 422);
        }

        $created = [];
        foreach ($days as $day) {
            $entity = $table->newEntity([
                'doctor_id' => $doctor->id,
                'day_of_week' => (int)$day,
                'shift' => $data['shift'],
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
                'room' => $data['room'] ?? null,
                'slot_duration_minutes' => $data['slot_duration_minutes'] ?? 20,
                'is_active' => true,
                'status' => 'pending',
                'doctor_note' => $data['note'] ?? null,
            ]);
            if ($table->save($entity)) {
                $created[] = $entity;
            }
        }

        return $this->respond([
            'schedules' => $created,
            'message' => 'Đã gửi yêu cầu đăng ký ca làm việc, đang chờ admin xác nhận.',
        ], 201);
    }

    public function delete($id)
    {
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
        $table = $this->fetchTable("DoctorSchedules");
        $schedule = $table->find()->where(['id' => $id, 'doctor_id' => $doctor->id])->firstOrFail();
        $table->delete($schedule);

        return $this->respond(['message' => 'Đã xóa quy tắc ca làm việc.']);
    }
}