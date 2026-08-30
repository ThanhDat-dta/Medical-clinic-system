<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class PrescriptionsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("prescriptions");
        $this->belongsTo("MedicalRecords");
        $this->hasMany("PrescriptionItems");
    }
}