<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class DoctorReviewsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('doctor_reviews');
        $this->belongsTo('Doctors');
        $this->belongsTo('Patients');
        $this->belongsTo('Appointments');
    }
}