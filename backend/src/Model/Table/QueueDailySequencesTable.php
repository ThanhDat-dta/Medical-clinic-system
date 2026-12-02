<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class QueueDailySequencesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('queue_daily_sequences');
        $this->setPrimaryKey('service_date');
    }
}
