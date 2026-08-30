<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class EmailVerificationTokensTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("email_verification_tokens");
        $this->belongsTo("Users");
    }
}
