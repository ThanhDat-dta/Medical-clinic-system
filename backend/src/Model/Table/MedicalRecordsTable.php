<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class MedicalRecordsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("medical_records");
        $this->belongsTo("Appointments");
        $this->belongsTo("Doctors");
        $this->hasMany("Prescriptions");
        $this->hasMany("MedicalRecordLabResults", ["className" => "MedicalRecordLabResults"]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence("appointment_id", "create")
            ->requirePresence("doctor_id", "create")
            ->allowEmptyString("clinical_notes")
            ->allowEmptyString("diagnosis");

        return $validator;
    }
}