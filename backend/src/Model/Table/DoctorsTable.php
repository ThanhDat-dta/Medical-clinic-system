<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class DoctorsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("doctors");
        $this->belongsTo("Users");
        $this->belongsTo("Specialties", ["foreignKey" => "primary_specialty_id"]);
        $this->hasOne("DoctorProfiles");
        $this->hasMany("DoctorQualifications");
        $this->hasMany("DoctorExperiences");
        $this->hasMany("DoctorSchedules");
        $this->hasMany("Appointments");
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString("license_number", "Vui lòng nhập số chứng chỉ hành nghề")
            ->inList("employment_status", ["active", "on_leave", "inactive"]);

        return $validator;
    }
}
