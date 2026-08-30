<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class ChatMessagesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("chat_messages");
        $this->belongsTo("ChatConversations", ["className" => "ChatConversations"]);
    }
}
