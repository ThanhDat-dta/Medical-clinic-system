<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class QueueEntriesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('queue_entries');
        $this->belongsTo('CheckIns');
        $this->belongsTo('Doctors');
        $this->belongsTo('DoctorSchedules');
        $this->hasMany('QueueEntryEvents');
        $this->hasOne('Encounters');
    }
}
