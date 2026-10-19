<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

class ReviewsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $table = $this->fetchTable('ClinicReviews');
        $reviews = $table->find()
            ->contain(['Patients', 'Doctors.DoctorProfiles', 'Appointments.Specialties'])
            ->where(['ClinicReviews.status' => 'pending'])
            ->order(['ClinicReviews.created_at' => 'ASC'])
            ->all()
            ->toArray();

        return $this->respond(['reviews' => $reviews]);
    }

    public function approve($id)
    {
        return $this->moderate((int)$id, 'approved');
    }

    public function reject($id)
    {
        return $this->moderate((int)$id, 'rejected');
    }

    private function moderate(int $id, string $status)
    {
        $table = $this->fetchTable('ClinicReviews');
        $review = $table->get($id);
        if ($review->status !== 'pending') {
            return $this->respondError('Đánh giá này đã được xử lý trước đó.', 409);
        }

        $review->status = $status;
        $review->moderated_by = $this->currentUserId();
        $review->moderated_at = FrozenTime::now();
        $table->saveOrFail($review);

        (new AuditLogger())->log(
            $this->currentUserId(),
            $status === 'approved' ? 'approve_clinic_review' : 'reject_clinic_review',
            'ClinicReview',
            $review->id
        );

        return $this->respond([
            'review' => $review,
            'message' => $status === 'approved' ? 'Đã duyệt đánh giá.' : 'Đã từ chối đánh giá.',
        ]);
    }
}
