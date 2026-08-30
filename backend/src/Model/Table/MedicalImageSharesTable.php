<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class MedicalImageSharesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("medical_image_shares");
        $this->belongsTo("MedicalImages");
        $this->belongsTo("Doctors");
    }
}
