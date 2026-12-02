<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Phase3IdentityEndpoint;
use Cake\Controller\Controller;
use Cake\Datasource\ConnectionManager;
use Throwable;

final class Phase3IdentityController extends Controller
{
    public function initialize(): void
    {
        parent::initialize();
        $this->viewBuilder()->setClassName('Json');
    }

    public function index()
    {
        $this->request->allowMethod(['post']);

        $config = [
            'enabled' => self::environmentValue('PHASE3_IDENTITY_ENABLED') === 'true',
            'secret' => self::environmentValue('PHASE3_IDENTITY_HMAC_SECRET'),
            'key_id' => self::environmentValue('PHASE3_IDENTITY_KEY_ID'),
            'environment_id' => self::environmentValue(
                'PHASE3_IDENTITY_ENVIRONMENT_ID'
            ),
            'instance_id' => self::environmentValue(
                'PHASE3_IDENTITY_INSTANCE_ID'
            ),
            'database_name' => self::environmentValue(
                'PHASE3_IDENTITY_DB_DATABASE'
            ),
        ];

        $headers = [
            'key_id' => $this->request->getHeaderLine('X-Phase3-Key-Id'),
            'timestamp' => $this->request->getHeaderLine('X-Phase3-Timestamp'),
            'signature' => $this->request->getHeaderLine('X-Phase3-Signature'),
        ];

        $requestBody = $this->request->getData();
        $requestBody = is_array($requestBody) ? $requestBody : [];

        $fetchAll = static function (
            string $query,
            array $parameters = []
        ): array {
            /** @var \Cake\Database\Connection $connection */
            $connection = ConnectionManager::get('phase3_identity');

            return $connection
                ->execute($query, $parameters)
                ->fetchAll('assoc');
        };

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $headers,
            $requestBody,
            time(),
            $fetchAll
        );

        $this->set($result['body']);
        $this->viewBuilder()->setOption(
            'serialize',
            array_keys($result['body'])
        );

        $this->response = $this->response->withStatus($result['http_status']);

        if (is_string($result['signature'])) {
            $this->response = $this->response->withHeader(
                'X-Phase3-Response-Signature',
                $result['signature']
            );
        }

    }

    private static function environmentValue(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : '';
    }
}
