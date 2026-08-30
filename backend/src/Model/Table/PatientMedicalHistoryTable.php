<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class PatientMedicalHistoryTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("patient_medical_history");
        $this->belongsTo("Patients");
    }
}
