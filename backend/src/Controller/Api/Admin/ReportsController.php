<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\I18n\FrozenTime;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Cake\Event\EventInterface;

class ReportsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(["admin", "doctor"]);
    }

    public function appointments()
    {
        $table = $this->fetchTable("Appointments");
        $from = $this->request->getQuery("from") ?? FrozenTime::now()->startOfMonth()->toDateString();
        $to = $this->request->getQuery("to") ?? FrozenTime::now()->toDateString();

        $query = $table->find()
            ->select(["status"])
            ->select(["total" => $table->find()->func()->count("*")])
            ->where(["scheduled_at >=" => $from, "scheduled_at <=" => $to])
            ->group("status");

        if ($this->currentUserRole() === "doctor") {
            $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
            $query->where(["doctor_id" => $doctor->id]);
        }

        return $this->respond(["report" => $query->all()->toArray()]);
    }

    public function noShow()
    {
        $table = $this->fetchTable("Appointments");
        $total = $table->find()->count();
        $noShow = $table->find()->where(["status" => "no_show"])->count();

        return $this->respond([
            "total_appointments" => $total,
            "no_show_count" => $noShow,
            "no_show_rate" => $total > 0 ? round($noShow / $total * 100, 2) : 0,
        ]);
    }

    /** Xuất Excel - template khác nhau tùy loại báo cáo (không dùng 1 template cố định) */
    public function export()
    {
        $this->requireRole(["admin"]);
        $type = $this->request->getQuery("type", "appointments");

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        if ($type === "appointments") {
            $sheet->setTitle("Danh sách lịch khám");
            $sheet->fromArray(["Mã lịch", "Bệnh nhân", "Bác sĩ", "Thời gian", "Trạng thái"], null, "A1");
            $appointments = $this->fetchTable("Appointments")->find()->contain(["Patients", "Doctors.DoctorProfiles"])->all();
            $row = 2;
            foreach ($appointments as $a) {
                $sheet->fromArray([
                    $a->id,
                    $a->patient->full_name ?? "",
                    $a->doctor->doctor_profile->display_name ?? "",
                    (string)$a->scheduled_at,
                    $a->status,
                ], null, "A{$row}");
                $row++;
            }
        } else {
            $sheet->setTitle("Báo cáo");
            $sheet->fromArray(["Loại báo cáo không xác định"], null, "A1");
        }

        $writer = new Xlsx($spreadsheet);
        $tmpFile = tempnam(sys_get_temp_dir(), "report") . ".xlsx";
        $writer->save($tmpFile);

        $this->response = $this->response
            ->withType("application/vnd.openxmlformats-officedocument.spreadsheetml.sheet")
            ->withHeader("Content-Disposition", "attachment; filename=\"bao-cao-{$type}.xlsx\"")
            ->withStringBody(file_get_contents($tmpFile));

        unlink($tmpFile);
        return $this->response;
    }
}
