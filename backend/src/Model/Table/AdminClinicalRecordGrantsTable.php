<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

final class AdminClinicalRecordGrantsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('admin_clinical_record_grants');
        $this->belongsTo('Admins', [
            'className' => 'Users',
            'foreignKey' => 'admin_user_id',
        ]);
        $this->belongsTo('Patients');
        $this->belongsTo('Grantors', [
            'className' => 'Users',
            'foreignKey' => 'granted_by',
        ]);
    }
}
