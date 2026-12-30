<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class DoctorQualificationReviewsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('doctor_qualification_reviews');

        $this->belongsTo('DoctorQualifications', [
            'foreignKey' => 'qualification_id',
        ]);

        $this->belongsTo('Reviewers', [
            'className' => 'Users',
            'foreignKey' => 'reviewer_id',
        ]);
    }
}