<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class ClinicReviewsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('clinic_reviews');
        $this->belongsTo('Appointments');
        $this->belongsTo('Patients');
        $this->belongsTo('Doctors');
        $this->belongsTo('Moderators', [
            'className' => 'Users',
            'foreignKey' => 'moderated_by',
        ]);
    }
}
