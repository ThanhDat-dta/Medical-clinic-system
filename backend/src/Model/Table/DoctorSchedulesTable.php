<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Database\Schema\TableSchemaInterface;
use Cake\ORM\Table;

class DoctorSchedulesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("doctor_schedules");
        $this->belongsTo("Doctors");
        $this->hasMany("Appointments");
        $this->hasMany("QueueEntries");
    }

    protected function _initializeSchema(TableSchemaInterface $schema): TableSchemaInterface
    {
        $schema->setColumnType('start_time', 'string');
        $schema->setColumnType('end_time', 'string');

        return $schema;
    }
}