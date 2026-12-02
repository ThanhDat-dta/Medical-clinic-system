<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class CheckInsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('check_ins');
        $this->belongsTo('Patients');
        $this->belongsTo('Doctors');
        $this->belongsTo('Appointments');
        $this->belongsTo('Users', ['foreignKey' => 'recorded_by']);
        $this->belongsTo('PreviousCheckIns', [
            'className' => 'CheckIns',
            'foreignKey' => 'previous_check_in_id',
        ]);
        $this->hasOne('QueueEntries');
    }
}
