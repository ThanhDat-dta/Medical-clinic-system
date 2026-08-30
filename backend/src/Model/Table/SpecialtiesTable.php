<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class SpecialtiesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("specialties");
        $this->hasMany("Doctors", ["foreignKey" => "primary_specialty_id"]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString("name", "Vui lòng nhập tên chuyên khoa")
            ->notEmptyString("slug");

        return $validator;
    }
}
