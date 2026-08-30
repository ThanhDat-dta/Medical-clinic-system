<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class MedicalRecordLabResultsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('medical_record_lab_results');
        $this->belongsTo('MedicalRecords');
    }
}