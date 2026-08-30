<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class DoctorProfilesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("doctor_profiles");
        $this->setPrimaryKey("doctor_id");
        $this->belongsTo("Doctors");
    }
}
