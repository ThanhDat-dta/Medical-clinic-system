<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class AppointmentsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("appointments");
        $this->belongsTo("Patients");
        $this->belongsTo("Doctors");
        $this->belongsTo("DoctorSchedules");
        $this->belongsTo("Specialties");
        $this->hasOne("MedicalRecords");
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence("patient_id", "create")
            ->requirePresence("doctor_id", "create")
            ->requirePresence("scheduled_at", "create")
            ->inList("appointment_type", [
                "quick_followup", "regular", "first_visit", "deep_consultation", "emergency", "internal",
            ])
            ->inList("status", [
                "pending", "confirmed", "checked_in", "in_progress", "completed", "cancelled", "no_show", "late",
            ]);

        return $validator;
    }
}
