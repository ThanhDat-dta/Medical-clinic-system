<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;

class MedicationsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(["admin"]);
    }

    public function index()
    {
        return $this->respond(["medications" => $this->fetchTable("Medications")->find()->all()->toArray()]);
    }

    public function add()
    {
        $table = $this->fetchTable("Medications");
        $entity = $table->newEntity($this->request->getData());
        $table->saveOrFail($entity);

        return $this->respond(["medication" => $entity], 201);
    }

    public function edit($id)
    {
        $table = $this->fetchTable("Medications");
        $entity = $table->get($id);
        $entity = $table->patchEntity($entity, $this->request->getData());
        $table->saveOrFail($entity);

        return $this->respond(["medication" => $entity]);
    }

    public function delete($id)
    {
        $table = $this->fetchTable("Medications");
        $entity = $table->get($id);
        $entity->is_active = false;
        $table->saveOrFail($entity);

        return $this->respond(["message" => "Đã ẩn thuốc khỏi danh mục."]);
    }
}
