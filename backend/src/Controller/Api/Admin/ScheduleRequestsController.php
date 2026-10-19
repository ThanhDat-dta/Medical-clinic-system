<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

/**
 * "Xác nhận ca làm việc" - admin duyệt/từ chối các ca làm việc bác sĩ tự
 * đăng ký thêm. Các dòng cùng bác sĩ + đăng ký cùng ngày được nhóm lại
 * thành 1 "đợt đăng ký" để duyệt/từ chối hàng loạt cho tiện.
 */
class ScheduleRequestsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $schedulesTable = $this->fetchTable('DoctorSchedules');
        $rows = $schedulesTable->find()
            ->contain(['Doctors.DoctorProfiles', 'Doctors.Specialties'])
            ->where(['DoctorSchedules.status' => 'pending'])
            ->order(['DoctorSchedules.created_at' => 'DESC'])
            ->all()
            ->toArray();

        // Nhóm theo bác sĩ + ngày đăng ký (theo yêu cầu: 1 đợt đăng ký = các
        // dòng cùng bác sĩ nộp trong cùng 1 ngày).
        $groups = [];
        foreach ($rows as $row) {
            $groupKey = $row->doctor_id . '_' . $row->created_at->format('Y-m-d');
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'group_key' => $groupKey,
                    'doctor_id' => $row->doctor_id,
                    'doctor' => $row->doctor,
                    'submitted_date' => $row->created_at->format('Y-m-d'),
                    'note' => $row->doctor_note,
                    'rows' => [],
                ];
            }
            $groups[$groupKey]['rows'][] = $row;
        }

        return $this->respond(['requests' => array_values($groups)]);
    }

    public function approve($id)
    {
        $table = $this->fetchTable('DoctorSchedules');
        $schedule = $table->get($id);
        $schedule->status = 'approved';
        $schedule->reviewed_at = FrozenTime::now();
        $schedule->reviewed_by = $this->currentUserId();
        $table->saveOrFail($schedule);

        (new AuditLogger())->log($this->currentUserId(), 'approve_schedule', 'DoctorSchedule', $schedule->id);

        return $this->respond(['message' => 'Đã duyệt ca làm việc.']);
    }

    public function reject($id)
    {
        $table = $this->fetchTable('DoctorSchedules');
        $schedule = $table->get($id);
        $schedule->status = 'rejected';
        $schedule->reviewed_at = FrozenTime::now();
        $schedule->reviewed_by = $this->currentUserId();
        $table->saveOrFail($schedule);

        return $this->respond(['message' => 'Đã từ chối ca làm việc.']);
    }

    /** Duyệt toàn bộ các dòng trong 1 đợt đăng ký (cùng bác sĩ + cùng ngày nộp) */
    public function approveAll()
    {
        $doctorId = (int)$this->request->getData('doctor_id');
        $date = $this->request->getData('submitted_date');

        $table = $this->fetchTable('DoctorSchedules');
        $rows = $table->find()
            ->where(['doctor_id' => $doctorId, 'status' => 'pending', 'DATE(created_at)' => $date])
            ->all();

        foreach ($rows as $row) {
            $row->status = 'approved';
            $row->reviewed_at = FrozenTime::now();
            $row->reviewed_by = $this->currentUserId();
            $table->save($row);
        }

        return $this->respond(['message' => 'Đã duyệt toàn bộ đợt đăng ký ca làm việc.']);
    }

    public function rejectAll()
    {
        $doctorId = (int)$this->request->getData('doctor_id');
        $date = $this->request->getData('submitted_date');

        $table = $this->fetchTable('DoctorSchedules');
        $rows = $table->find()
            ->where(['doctor_id' => $doctorId, 'status' => 'pending', 'DATE(created_at)' => $date])
            ->all();

        foreach ($rows as $row) {
            $row->status = 'rejected';
            $row->reviewed_at = FrozenTime::now();
            $row->reviewed_by = $this->currentUserId();
            $table->save($row);
        }

        return $this->respond(['message' => 'Đã từ chối toàn bộ đợt đăng ký ca làm việc.']);
    }
}