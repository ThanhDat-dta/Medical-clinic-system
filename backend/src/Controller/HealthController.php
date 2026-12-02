<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Controller\Controller;
use Cake\Datasource\ConnectionManager;
use Cake\Log\Log;
use Throwable;

class HealthController extends Controller
{
    public function initialize(): void
    {
        parent::initialize();
        $this->viewBuilder()->setClassName('Json');
    }

    public function index()
    {
        try {
            ConnectionManager::get('default')->execute('SELECT 1');
        } catch (Throwable) {
            Log::error('Backend readiness check failed.');
            $this->set('status', 'unavailable');
            $this->viewBuilder()->setOption('serialize', ['status']);
            $this->response = $this->response->withStatus(503);
            return;
        }

        $this->set('status', 'ok');
        $this->viewBuilder()->setOption('serialize', ['status']);
    }
}
