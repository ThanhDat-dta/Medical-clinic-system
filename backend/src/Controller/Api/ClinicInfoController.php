<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;

class ClinicInfoController extends AppController
{
    protected array $publicActions = ['index'];

    public function index(): void
    {
        $settings = $this->fetchTable('ClinicSettings')
            ->find()
            ->select([
                'clinic_address',
                'clinic_phone',
            ])
            ->first();

        $this->respond([
            'clinic_info' => [
                'clinic_address' => $settings?->clinic_address,
                'clinic_phone' => $settings?->clinic_phone,
            ],
        ]);
    }
}
