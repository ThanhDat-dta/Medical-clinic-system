<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use Cake\I18n\FrozenTime;

class ReviewsController extends AppController
{
    protected array $publicActions = ['index'];

    public function index()
    {
        $table = $this->fetchTable('ClinicReviews');
        $summary = $table->find()
            ->select([
                'average' => $table->find()->func()->avg('rating'),
                'count' => $table->find()->func()->count('*'),
            ])
            ->where(['status' => 'approved'])
            ->first();
        $distribution = $table->find()
            ->select([
                'rating' => 'rating',
                'count' => $table->find()->func()->count('*'),
            ])
            ->where(['status' => 'approved'])
            ->group(['rating'])
            ->all()
            ->combine('rating', 'count')
            ->toArray();
        $reviews = $table->find()
            ->contain(['Patients', 'Doctors.DoctorProfiles', 'Appointments.Specialties'])
            ->where(['ClinicReviews.status' => 'approved'])
            ->order(['ClinicReviews.created_at' => 'DESC'])
            ->limit(12)
            ->all()
            ->toArray();

        $publicReviews = array_map(static function ($review): array {
            $patientName = $review->is_anonymous ? 'Bệnh nhân ẩn danh' : $review->patient->full_name;

            return [
                'id' => (int)$review->id,
                'rating' => (int)$review->rating,
                'comment' => $review->comment,
                'tags' => is_array($review->tags) ? $review->tags : [],
                'patient_name' => $patientName,
                'initials' => $review->is_anonymous
                    ? 'BN'
                    : mb_strtoupper(mb_substr($patientName, 0, 1)),
                'is_anonymous' => (bool)$review->is_anonymous,
                'created_at' => $review->created_at,
                'doctor_name' => $review->doctor->doctor_profile->display_name ?? 'Bác sĩ',
                'specialty_name' => $review->appointment->specialty->name ?? null,
                'verified' => true,
            ];
        }, $reviews);

        return $this->respond([
            'summary' => [
                'average' => (int)$summary->count > 0 ? round((float)$summary->average, 1) : 0,
                'count' => (int)$summary->count,
                'distribution' => array_map(
                    static fn(int $rating): int => (int)($distribution[$rating] ?? 0),
                    [1, 2, 3, 4, 5]
                ),
            ],
            'reviews' => $publicReviews,
        ]);
    }

    public function eligible()
    {
        $this->requireRole(['patient']);
        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $reviews = $this->fetchTable('ClinicReviews');
        $reviewedAppointmentIds = $reviews->find()
            ->select(['appointment_id'])
            ->where(['patient_id' => $patient->id, 'status IN' => ['pending', 'approved']]);
        $appointments = $this->fetchTable('Appointments')->find()
            ->contain(['Doctors.DoctorProfiles', 'Specialties'])
            ->where([
                'Appointments.patient_id' => $patient->id,
                'Appointments.status' => 'completed',
                'Appointments.id NOT IN' => $reviewedAppointmentIds,
            ])
            ->order(['Appointments.scheduled_at' => 'DESC'])
            ->all()
            ->toArray();

        return $this->respond(['appointments' => $appointments]);
    }

    public function mine()
    {
        $this->requireRole(['patient']);
        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $reviews = $this->fetchTable('ClinicReviews')->find()
            ->where(['patient_id' => $patient->id])
            ->all()
            ->toArray();

        return $this->respond(['reviews' => $reviews]);
    }

    public function add()
    {
        $this->requireRole(['patient']);
        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $data = $this->request->getData();
        $appointmentId = filter_var($data['appointment_id'] ?? null, FILTER_VALIDATE_INT);
        $rating = filter_var($data['rating'] ?? null, FILTER_VALIDATE_INT);
        $comment = trim((string)($data['comment'] ?? ''));

        if (!$appointmentId || !$rating || $rating < 1 || $rating > 5) {
            return $this->respondError('Hãy chọn lượt khám và số sao từ 1 đến 5.', 422);
        }
        if ($comment === '' || mb_strlen($comment) > 500) {
            return $this->respondError('Nội dung đánh giá bắt buộc và tối đa 500 ký tự.', 422);
        }
        if (array_key_exists('is_anonymous', $data) && !is_bool($data['is_anonymous'])) {
            return $this->respondError('Trạng thái ẩn danh phải là giá trị boolean.', 422);
        }
        $isAnonymous = $data['is_anonymous'] ?? true;

        $allowedTags = ['Bác sĩ tận tâm', 'Đúng giờ hẹn', 'Nhân viên thân thiện', 'Cơ sở sạch sẽ', 'Thủ tục nhanh'];
        $tags = $data['tags'] ?? [];
        if (!is_array($tags) || array_filter($tags, static fn($tag): bool => !is_string($tag) || !in_array($tag, $allowedTags, true))) {
            return $this->respondError('Một hoặc nhiều điểm nổi bật không hợp lệ.', 422);
        }
        foreach (['doctor_rating', 'staff_rating', 'wait_rating', 'facility_rating'] as $field) {
            if (isset($data[$field]) && (
                !filter_var($data[$field], FILTER_VALIDATE_INT) ||
                (int)$data[$field] < 1 ||
                (int)$data[$field] > 5
            )) {
                return $this->respondError('Đánh giá từng tiêu chí phải từ 1 đến 5 sao.', 422);
            }
        }

        $appointment = $this->fetchTable('Appointments')->find()
            ->where([
                'id' => $appointmentId,
                'patient_id' => $patient->id,
                'status' => 'completed',
            ])
            ->first();
        if (!$appointment) {
            return $this->respondError('Chỉ có thể đánh giá lượt khám đã hoàn thành của chính bạn.', 403);
        }

        $table = $this->fetchTable('ClinicReviews');
        $connection = $table->getConnection();
        $review = $connection->transactional(function () use (
            $table,
            $connection,
            $appointment,
            $patient,
            $data,
            $appointmentId,
            $rating,
            $comment,
            $tags,
            $isAnonymous
        ) {
            $connection->execute(
                'SELECT pg_advisory_xact_lock(5, CAST(:appointment_id AS INTEGER))',
                ['appointment_id' => $appointmentId]
            );
            $entity = $table->find()
                ->where(['appointment_id' => $appointmentId, 'patient_id' => $patient->id])
                ->first();

            if ($entity && $entity->status !== 'rejected') {
                return null;
            }

            $fields = [
                'appointment_id' => $appointmentId,
                'patient_id' => $patient->id,
                'doctor_id' => $appointment->doctor_id,
                'rating' => $rating,
                'doctor_rating' => $data['doctor_rating'] ?? null,
                'staff_rating' => $data['staff_rating'] ?? null,
                'wait_rating' => $data['wait_rating'] ?? null,
                'facility_rating' => $data['facility_rating'] ?? null,
                'tags' => array_values(array_unique($tags)),
                'comment' => $comment,
                'is_anonymous' => $isAnonymous,
                'status' => 'pending',
                'moderator_note' => null,
                'moderated_by' => null,
                'moderated_at' => null,
                'updated_at' => FrozenTime::now(),
            ];
            if ($entity) {
                $table->patchEntity($entity, $fields);
            } else {
                $entity = $table->newEntity($fields);
            }

            return $table->save($entity) ? $entity : false;
        });

        if ($review === null) {
            return $this->respondError('Bạn đã gửi đánh giá cho lượt khám này rồi.', 409);
        }
        if ($review === false) {
            return $this->respondError('Không thể lưu đánh giá. Vui lòng kiểm tra lại thông tin.', 422);
        }

        return $this->respond(['review' => $review, 'message' => 'Đánh giá đã được gửi và đang chờ kiểm duyệt.'], 201);
    }
}
