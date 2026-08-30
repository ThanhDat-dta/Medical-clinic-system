<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class PhoneOtpCodesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("phone_otp_codes");
        $this->belongsTo("Users");
    }
}
