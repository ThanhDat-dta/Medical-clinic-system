<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class PrescriptionItemsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("prescription_items");
        $this->belongsTo("Prescriptions");
        $this->belongsTo("Medications");
    }
}
