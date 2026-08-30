<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;

class SpecialtiesController extends AppController
{
    protected array $publicActions = ["index"];

    public function index()
    {
        $specialties = $this->fetchTable("Specialties")->find()
            ->where(["is_active" => true])
            ->all()->toArray();

        return $this->respond(["specialties" => $specialties]);
    }
}
