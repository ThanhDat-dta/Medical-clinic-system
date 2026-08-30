<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\I18n\FrozenTime;
use Cake\Event\EventInterface;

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
        ]);
    }
}
