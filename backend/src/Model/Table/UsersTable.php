<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class UsersTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable("users");
        $this->hasOne("Patients");
        $this->hasOne("Doctors");
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->email("email", false, "Email không hợp lệ")
            ->allowEmptyString("email")
            ->add("phone", "validFormat", [
                "rule" => ["custom", "/^0[0-9]{9,10}$/"],
                "message" => "Số điện thoại không hợp lệ",
            ])
            ->allowEmptyString("phone")
            ->notEmptyString("password_hash")
            ->inList("role", ["patient", "doctor", "admin", "receptionist"]);

        $validator->add("email", "emailOrPhone", [
            "rule" => function ($value, $context) {
                return !empty($value) || !empty($context["data"]["phone"] ?? null);
            },
            "message" => "Cần ít nhất email hoặc số điện thoại",
        ]);

        return $validator;
    }
}
