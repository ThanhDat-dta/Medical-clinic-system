<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class DoctorScheduleExceptionsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('doctor_schedule_exceptions');
        $this->belongsTo('Doctors');
        $this->belongsTo('Creators', [
            'className' => 'Users',
            'foreignKey' => 'created_by',
        ]);
        $this->belongsTo('Reviewers', [
            'className' => 'Users',
            'foreignKey' => 'reviewed_by',
        ]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('doctor_id', 'create')
            ->requirePresence('starts_at', 'create')
            ->requirePresence('ends_at', 'create')
            ->requirePresence('exception_type', 'create')
            ->requirePresence('reason', 'create')
            ->inList('exception_type', ['leave', 'blocked'])
            ->inList('status', ['pending', 'approved', 'rejected'])
            ->maxLength('reason', 500);

        return $validator;
    }
}
