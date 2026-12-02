<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class PatientsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("patients");
        $this->belongsTo("Users");
        $this->hasMany("PatientMedicalHistory", ["className" => "PatientMedicalHistory"]);
        $this->hasMany("PatientAllergies", ["className" => "PatientAllergies"]);
        $this->hasMany("PatientMedications", ["className" => "PatientMedications"]);
        $this->hasMany("EmergencyContacts", ["className" => "EmergencyContacts"]);
        $this->hasMany("Appointments");
        $this->hasMany("CheckIns");
        $this->hasMany("Encounters");
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString("full_name", "Vui lòng nhập họ tên")
            ->date("date_of_birth")
            ->allowEmptyDate("date_of_birth")
            ->inList("gender", ["male", "female", "other"])
            ->allowEmptyString("gender");

        return $validator;
    }
}
