<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

/** Tổng quan cho Admin: bệnh nhân hôm nay, lịch pending, cảnh báo no-show, biểu đồ... */
class DashboardController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(["admin"]);
    }

    public function index()
    {
        $appointmentsTable = $this->fetchTable("Appointments");
        $today = FrozenTime::now()->format("Y-m-d");

        return $this->respond([
            "today_appointments" => $appointmentsTable->find()
                ->where(["scheduled_at >=" => "{$today} 00:00:00", "scheduled_at <=" => "{$today} 23:59:59"])
                ->count(),
            "pending_appointments" => $appointmentsTable->find()->where(["status" => "pending"])->count(),
            "cancelled_today" => $appointmentsTable->find()
                ->where(["status" => "cancelled", "cancelled_at >=" => "{$today} 00:00:00"])
                ->count(),
            "no_show_this_month" => $appointmentsTable->find()
                ->where(["status" => "no_show", "scheduled_at >=" => FrozenTime::now()->startOfMonth()])
                ->count(),
            "total_doctors" => $this->fetchTable("Doctors")->find()->where(["employment_status" => "active"])->count(),
            "total_patients" => $this->fetchTable("Patients")->find()->count(),
            "chart" => $this->appointmentsChartLast14Days(),
            "recent_appointments" => $appointmentsTable->find()
                ->contain(["Patients", "Doctors.DoctorProfiles", "Specialties"])
                ->order(["Appointments.created_at" => "DESC"])
                ->limit(5)
                ->all()->toArray(),
        ]);
    }

    /** Số lịch hẹn từng ngày trong 14 ngày gần nhất - dữ liệu thật cho biểu đồ đường */
    private function appointmentsChartLast14Days(): array
    {
        $appointmentsTable = $this->fetchTable("Appointments");
        $start = FrozenTime::now()->subDays(13)->startOfDay();

        $rows = $appointmentsTable->find()
            ->select([
                'day' => 'DATE(scheduled_at)',
                'total' => $appointmentsTable->find()->func()->count('*'),
            ])
            ->where(['scheduled_at >=' => $start])
            ->group('day')
            ->order(['day' => 'ASC'])
            ->all()
            ->indexBy('day')
            ->toArray();

        $result = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = FrozenTime::now()->subDays($i)->format('Y-m-d');
            $result[] = [
                'date' => $day,
                'total' => isset($rows[$day]) ? (int)$rows[$day]->total : 0,
            ];
        }

        return $result;
    }
}