<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class MedicalRecordAddendaTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('medical_record_addenda');
        $this->belongsTo('MedicalRecords');
        $this->belongsTo('Users', ['foreignKey' => 'recorded_by']);
    }
}
