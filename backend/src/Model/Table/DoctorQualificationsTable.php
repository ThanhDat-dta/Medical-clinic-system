<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class DoctorQualificationsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('doctor_qualifications');
        $this->belongsTo('Doctors');
        $this->hasMany('DoctorQualificationReviews', [
            'foreignKey' => 'qualification_id',
            'dependent' => false,
            'cascadeCallbacks' => false,
        ]);
    }
}