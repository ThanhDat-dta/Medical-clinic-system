<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class ChatKnowledgeTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('chat_knowledge');
    }

    public function validationDefault(Validator $validator): Validator
    {
        return $validator
            ->requirePresence('title', 'create')
            ->notEmptyString('title')
            ->maxLength('title', 255)
            ->maxLength('category', 100)
            ->requirePresence('content', 'create')
            ->notEmptyString('content')
            ->maxLength('content', 20000);
    }
}
