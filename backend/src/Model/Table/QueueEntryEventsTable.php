<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class QueueEntryEventsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('queue_entry_events');
        $this->belongsTo('QueueEntries');
        $this->belongsTo('Users', ['foreignKey' => 'actor_user_id']);
    }
}
