<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\AppointmentService;
use App\Service\DoctorResponseSerializer;
use Cake\I18n\FrozenTime;

/** Danh sách bác sĩ công khai cho bệnh nhân duyệt & đặt lịch */
class DoctorsController extends AppController
{
    protected array $publicActions = ["index", "view", "availableSlots"];

    public function index()
    {
        $specialtyId = $this->request->getQuery("specialty_id");
        $query = $this->fetchTable("Doctors")->find()
            ->where(["Doctors.employment_status" => "active"])
            ->contain(["DoctorProfiles", "Specialties", "DoctorQualifications", "DoctorExperiences"]);

        if ($specialtyId) {
            $query->where(["primary_specialty_id" => $specialtyId]);
        }

        $doctors = $query->all()->toArray();
        $this->attachRatings($doctors);
        $this->attachPatientCounts($doctors);
        $this->attachTodayAvailability($doctors);

        $serializer = new DoctorResponseSerializer();

        return $this->respond([
            "doctors" => array_map(
                fn ($doctor): array => $serializer->serializePublicDoctor($doctor),
                $doctors
            ),
        ]);
    }

    public function view($id)
    {
        $doctor = $this->fetchTable("Doctors")->get($id, contain: [
            "DoctorProfiles", "Specialties", "DoctorQualifications", "DoctorExperiences", "DoctorSchedules",
        ]);

        $doctors = [$doctor];
        $this->attachRatings($doctors);
        $this->attachPatientCounts($doctors);
        $this->attachTodayAvailability($doctors);

        $serializer = new DoctorResponseSerializer();

        return $this->respond([
            "doctor" => $serializer->serializePublicDoctor($doctors[0]),
        ]);
    }

    public function availableSlots($id)
    {
        $date = $this->request->getQuery("date"); // Y-m-d
        if (!$date) {
            return $this->respondError("Vui lòng cung cấp ngày cần xem (date=YYYY-MM-DD).", 422);
        }

        try {
            $appointmentType = (string)$this->request->getQuery("appointment_type", "regular");
            $slots = (new AppointmentService())->findAvailableSlots(
                (int)$id,
                new FrozenTime($date),
                $appointmentType
            );
        } catch (\RuntimeException $e) {
            return $this->respondError(
                $e->getMessage() === 'INVALID_APPOINTMENT_TYPE'
                    ? 'Loại khám không hợp lệ.'
                    : 'Không thể tải khung giờ trống.',
                422
            );
        } catch (\InvalidArgumentException $e) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }

        return $this->respond(["slots" => $slots]);
    }

    /**
     * Gắn thêm điểm đánh giá trung bình + số lượt đánh giá thật (từ bảng
     * doctor_reviews) vào từng bác sĩ, thay vì hiển thị số sao giả cố định.
     */
    private function attachRatings(array &$doctors): void
    {
        if (empty($doctors)) {
            return;
        }

        $ids = array_map(fn($d) => $d->id, $doctors);
        $reviewsTable = $this->fetchTable('DoctorReviews');

        $stats = $reviewsTable->find()
            ->select([
                'doctor_id' => 'doctor_id',
                'avg_rating' => $reviewsTable->find()->func()->avg('rating'),
                'review_count' => $reviewsTable->find()->func()->count('*'),
            ])
            ->where(['doctor_id IN' => $ids])
            ->group('doctor_id')
            ->all()
            ->indexBy('doctor_id')
            ->toArray();

        foreach ($doctors as $doctor) {
            $stat = $stats[$doctor->id] ?? null;
            $doctor->rating_average = $stat ? round((float)$stat->avg_rating, 1) : null;
            $doctor->rating_count = $stat ? (int)$stat->review_count : 0;
        }
    }

    /**
     * Số bệnh nhân thật đã từng khám (đếm số bệnh nhân khác nhau có lịch
     * khám trạng thái "completed" với bác sĩ này) - thay cho số "3.200" giả.
     */
    private function attachPatientCounts(array &$doctors): void
    {
        if (empty($doctors)) {
            return;
        }

        $ids = array_map(fn($d) => $d->id, $doctors);
        $appointmentsTable = $this->fetchTable('Appointments');

        $counts = $appointmentsTable->find()
            ->select([
                'doctor_id' => 'doctor_id',
                'patient_count' => $appointmentsTable->find()->func()->count('DISTINCT patient_id'),
            ])
            ->where(['doctor_id IN' => $ids, 'status' => 'completed'])
            ->group('doctor_id')
            ->all()
            ->indexBy('doctor_id')
            ->toArray();

        foreach ($doctors as $doctor) {
            $doctor->patient_count = isset($counts[$doctor->id]) ? (int)$counts[$doctor->id]->patient_count : 0;
        }
    }

    /**
     * Có còn slot trống hôm nay không (thật, tính qua AppointmentService) -
     * thay cho badge "Hôm nay/Ngày mai" ngẫu nhiên trong bản thiết kế gốc.
     */
    private function attachTodayAvailability(array &$doctors): void
    {
        $service = new AppointmentService();
        $today = FrozenTime::now();

        foreach ($doctors as $doctor) {
            $slots = $service->findAvailableSlots((int)$doctor->id, $today);
            $doctor->has_slot_today = count($slots) > 0;
        }
    }
}