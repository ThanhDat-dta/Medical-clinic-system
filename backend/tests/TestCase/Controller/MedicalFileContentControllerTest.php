<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\MedicalImagesController;
use App\Controller\Api\Admin\DoctorVerificationsController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;

final class MedicalFileContentControllerTest extends TestCase
{
    private string $root;
    private string $jpeg;

    protected function setUp(): void
    {
        parent::setUp();

        Configure::write('App.encoding', 'UTF-8');

        $this->root = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'phase2-private-files-'
            . bin2hex(random_bytes(8));

        self::assertTrue(mkdir($this->root, 0700, true));
        chmod($this->root, 0700);

        Configure::write('Storage.provider', 'local');
        Configure::write('Storage.localRoot', $this->root);
        Configure::write('Storage.maxFileSizeMb', 30);

        $image = imagecreatetruecolor(2, 2);
        self::assertNotFalse($image);

        ob_start();
        imagejpeg($image);
        $this->jpeg = (string)ob_get_clean();
        imagedestroy($image);

        self::assertNotSame('', $this->jpeg);

        $this->writeStorageFile(
            'medical-images/3/test.jpg',
            $this->jpeg
        );
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testPatientCanReadOwnMedicalImage(): void
    {
        $image = new Entity([
            'id' => 41,
            'patient_id' => 3,
            'storage_key' => 'medical-images/3/test.jpg',
        ]);

        $medicalImages = $this->tableReturningEntity($image);
        $patients = $this->tableReturningQuery(
            $this->queryReturning(new Entity(['id' => 3]))
        );

        $controller = $this->medicalImagesController('patient', 7);
        $controller->setTableLocator($this->locator([
            'MedicalImages' => $medicalImages,
            'Patients' => $patients,
        ]));

        $controller->content(41);

        $response = $controller->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($this->jpeg, (string)$response->getBody());
        self::assertSame('image/jpeg', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            (string)strlen($this->jpeg),
            $response->getHeaderLine('Content-Length')
        );
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString(
            'private',
            $response->getHeaderLine('Cache-Control')
        );

        self::assertSame([
            ['download_medical_image', 'MedicalImage', 41, true],
        ], $controller->audit);
    }

    public function testPatientCannotReadAnotherPatientsImage(): void
    {
        $image = new Entity([
            'id' => 42,
            'patient_id' => 4,
            'storage_key' => 'medical-images/3/test.jpg',
        ]);

        $controller = $this->medicalImagesController('patient', 7);
        $controller->setTableLocator($this->locator([
            'MedicalImages' => $this->tableReturningEntity($image),
            'Patients' => $this->tableReturningQuery(
                $this->queryReturning(new Entity(['id' => 3]))
            ),
        ]));

        $controller->content(42);

        self::assertSame(403, $controller->getResponse()->getStatusCode());
        self::assertSame([
            ['download_medical_image', 'MedicalImage', 42, false],
        ], $controller->audit);
    }

    public function testAdminCanReadDoctorVerificationDocument(): void
    {
        $qualification = new Entity([
            'id' => 51,
            'certificate_file' => 'medical-images/3/test.jpg',
        ]);

        $controller = $this->doctorVerificationsController();
        $controller->setTableLocator($this->locator([
            'DoctorQualifications' => $this->tableReturningEntity($qualification),
        ]));

        $controller->documentContent(51);

        $response = $controller->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($this->jpeg, (string)$response->getBody());
        self::assertSame('image/jpeg', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            (string)strlen($this->jpeg),
            $response->getHeaderLine('Content-Length')
        );
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));

        self::assertSame([
            ['download_doctor_qualification_document', 'DoctorQualification', 51, true],
        ], $controller->audit);
    }

    public function testMissingCertificateFileReturnsNotFound(): void
    {
        $qualification = new Entity([
            'id' => 52,
            'certificate_file' => null,
        ]);

        $controller = $this->doctorVerificationsController();
        $controller->setTableLocator($this->locator([
            'DoctorQualifications' => $this->tableReturningEntity($qualification),
        ]));

        $controller->documentContent(52);

        self::assertSame(404, $controller->getResponse()->getStatusCode());
        self::assertSame([
            ['download_doctor_qualification_document', 'DoctorQualification', 52, false],
        ], $controller->audit);
    }

    public function testMissingStorageFileReturnsServerError(): void
    {
        $image = new Entity([
            'id' => 43,
            'patient_id' => 3,
            'storage_key' => 'medical-images/3/not-present.jpg',
        ]);

        $controller = $this->medicalImagesController('patient', 7);
        $controller->setTableLocator($this->locator([
            'MedicalImages' => $this->tableReturningEntity($image),
            'Patients' => $this->tableReturningQuery(
                $this->queryReturning(new Entity(['id' => 3]))
            ),
        ]));

        $controller->content(43);

        self::assertSame(500, $controller->getResponse()->getStatusCode());

        // Audit hiện tại ghi nhận quyết định phân quyền trước khi đọc storage.
        self::assertSame([
            ['download_medical_image', 'MedicalImage', 43, true],
        ], $controller->audit);
    }

    public function testInvalidConfiguredReadLimitReturnsServiceUnavailable(): void
    {
        Configure::write('Storage.maxFileSizeMb', 0);

        $image = new Entity([
            'id' => 44,
            'patient_id' => 3,
            'storage_key' => 'medical-images/3/test.jpg',
        ]);

        $controller = $this->medicalImagesController('patient', 7);
        $controller->setTableLocator($this->locator([
            'MedicalImages' => $this->tableReturningEntity($image),
            'Patients' => $this->tableReturningQuery(
                $this->queryReturning(new Entity(['id' => 3]))
            ),
        ]));

        $controller->content(44);

        self::assertSame(503, $controller->getResponse()->getStatusCode());
    }

    private function medicalImagesController(string $role, int $userId): MedicalImagesController
    {
        return new class(new ServerRequest(), $role, $userId) extends MedicalImagesController {
            public array $audit = [];

            public function __construct(ServerRequest $request, string $role, int $userId)
            {
                parent::__construct($request);
                $this->currentUser = ['sub' => $userId, 'role' => $role];
            }

            protected function logSensitiveAccess(
                string $action,
                string $resourceType,
                ?int $resourceId,
                bool $allowed,
                ?Connection $connection = null
            ): void {
                $this->audit[] = [$action, $resourceType, $resourceId, $allowed];
            }
        };
    }

    private function doctorVerificationsController(): DoctorVerificationsController
    {
        return new class(new ServerRequest()) extends DoctorVerificationsController {
            public array $audit = [];

            public function __construct(ServerRequest $request)
            {
                parent::__construct($request);
                $this->currentUser = ['sub' => 1, 'role' => 'admin'];
            }

            protected function logSensitiveAccess(
                string $action,
                string $resourceType,
                ?int $resourceId,
                bool $allowed,
                ?Connection $connection = null
            ): void {
                $this->audit[] = [$action, $resourceType, $resourceId, $allowed];
            }
        };
    }

    private function tableReturningEntity(Entity $entity): Table
    {
        $table = $this->createStub(Table::class);
        $table->method('get')->willReturn($entity);

        return $table;
    }

    private function tableReturningQuery(SelectQuery $query): Table
    {
        $table = $this->createStub(Table::class);
        $table->method('find')->willReturn($query);

        return $table;
    }

    private function queryReturning(?Entity $entity): SelectQuery
    {
        $query = $this->createStub(SelectQuery::class);
        $query->method('where')->willReturnSelf();
        $query->method('select')->willReturnSelf();
        $query->method('first')->willReturn($entity);

        return $query;
    }

    private function locator(array $tables): LocatorInterface
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(
            static fn(string $alias) => $tables[$alias]
                ?? throw new \RuntimeException("Unexpected table alias: {$alias}")
        );

        return $locator;
    }

    private function writeStorageFile(string $key, string $contents): void
    {
        $path = $this->root
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $key);

        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
            chmod($directory, 0700);
        }

        file_put_contents($path, $contents);
        chmod($path, 0600);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            if (file_exists($path) || is_link($path)) {
                unlink($path);
            }
            return;
        }

        $items = scandir($path);
        foreach ($items === false ? [] : $items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->removeTree($path . DIRECTORY_SEPARATOR . $item);
        }

        rmdir($path);
    }
}