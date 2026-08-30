<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;

class DiseasesController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(["admin"]);
    }

    public function index()
    {
        return $this->respond(["diseases" => $this->fetchTable("Diseases")->find()->contain(["Specialties"])->all()->toArray()]);
    }

    public function add()
    {
        $table = $this->fetchTable("Diseases");
        $entity = $table->newEntity($this->request->getData());
        $table->saveOrFail($entity);

        return $this->respond(["disease" => $entity], 201);
    }

    public function edit($id)
    {
        $table = $this->fetchTable("Diseases");
        $entity = $table->get($id);
        $entity = $table->patchEntity($entity, $this->request->getData());
        $table->saveOrFail($entity);

        return $this->respond(["disease" => $entity]);
    }

    public function delete($id)
    {
        $table = $this->fetchTable("Diseases");
        $entity = $table->get($id);
        $entity->is_active = false;
        $table->saveOrFail($entity);

        return $this->respond(["message" => "Đã ẩn bệnh khỏi danh mục."]);
    }
}
