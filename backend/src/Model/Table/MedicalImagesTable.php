<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class MedicalImagesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("medical_images");
        $this->belongsTo("Patients");
        $this->belongsTo("Appointments");
        $this->belongsTo("Encounters");
        $this->hasMany("MedicalImageShares");
    }
}
