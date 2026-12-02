<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class EncountersTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('encounters');
        $this->belongsTo('QueueEntries');
        $this->belongsTo('CheckIns');
        $this->belongsTo('Doctors');
        $this->belongsTo('Patients');
        $this->hasOne('MedicalRecords');
    }
}
