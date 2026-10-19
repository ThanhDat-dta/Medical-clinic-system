<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class StockMovementsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('stock_movements');
        $this->belongsTo('Medications');
        $this->belongsTo('Prescriptions');
        $this->belongsTo('Users', ['foreignKey' => 'created_by']);
    }
}
