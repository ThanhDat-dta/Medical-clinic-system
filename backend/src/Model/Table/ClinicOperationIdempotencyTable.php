<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class ClinicOperationIdempotencyTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('clinic_operation_idempotency');
        $this->belongsTo('Users', ['foreignKey' => 'actor_user_id']);
    }
}
