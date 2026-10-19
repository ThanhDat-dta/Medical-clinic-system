<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenDate;

class MedicationsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
    }

    public function index()
    {
        $today = FrozenDate::today();
        $medications = $this->fetchTable('Medications')->find()
            ->where([
                'is_active' => true,
                'OR' => [
                    ['expiry_date IS' => null],
                    ['expiry_date >=' => $today],
                ],
            ])
            ->order(['name' => 'ASC'])
            ->all()
            ->toArray();

        return $this->respond(['medications' => $medications]);
    }
}
