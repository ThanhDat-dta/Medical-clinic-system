<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class ClinicSettingsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('clinic_settings');
    }
}