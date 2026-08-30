<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class ChatConversationsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("chat_conversations");
        $this->belongsTo("Patients");
        $this->hasMany("ChatMessages", ["className" => "ChatMessages", "sort" => ["ChatMessages.created_at" => "ASC"]]);
    }
}
