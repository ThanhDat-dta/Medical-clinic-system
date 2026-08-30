<?php
declare(strict_types=1);

namespace App\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * bin/cake seed_demo_data
 *
 * Sinh thêm dữ liệu mẫu cho môi trường development/demo: 20 bệnh nhân,
 * 50 appointments ở nhiều trạng thái khác nhau. KHÔNG chạy lệnh này ở
 * production - chỉ dùng cho dev/demo, dữ liệu hoàn toàn giả lập.
 */
class SeedDemoDataCommand extends Command
{
    use LocatorAwareTrait;

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $usersTable = $this->getTableLocator()->get('Users');
        $patientsTable = $this->getTableLocator()->get('Patients');
        $doctorsTable = $this->getTableLocator()->get('Doctors');
        $appointmentsTable = $this->getTableLocator()->get('Appointments');

        $doctors = $doctorsTable->find()->all()->toList();
        if (empty($doctors)) {
            $io->error('Chưa có bác sĩ nào. Vui lòng chạy database/seeds/seed.sql trước.');
            return static::CODE_ERROR;
        }

        $vietnameseNames = [
            'Nguyễn Văn D', 'Trần Thị E', 'Lê Văn F', 'Phạm Thị G', 'Hoàng Văn H',
            'Vũ Thị I', 'Đặng Văn K', 'Bùi Thị L', 'Đỗ Văn M', 'Ngô Thị N',
            'Dương Văn O', 'Lý Thị P', 'Trịnh Văn Q', 'Đinh Thị R', 'Phan Văn S',
            'Cao Thị T', 'Mai Văn U', 'Lâm Thị V', 'Huỳnh Văn X', 'Tô Thị Y',
        ];

        $patientIds = [];
        foreach ($vietnameseNames as $i => $name) {
            $email = 'demo.patient' . ($i + 4) . '@example.com';
            $user = $usersTable->newEntity([
                'email' => $email,
                'password_hash' => password_hash('Password@123', PASSWORD_BCRYPT),
                'role' => 'patient',
                'email_verified_at' => FrozenTime::now(),
                'is_active' => true,
            ]);
            $usersTable->save($user);

            $patient = $patientsTable->newEntity([
                'user_id' => $user->id,
                'full_name' => $name,
                'gender' => $i % 2 === 0 ? 'male' : 'female',
            ]);
            $patientsTable->save($patient);
            $patientIds[] = $patient->id;
        }

        $statuses = ['pending', 'confirmed', 'completed', 'completed', 'cancelled', 'no_show'];
        $created = 0;
        for ($i = 0; $i < 50; $i++) {
            $doctor = $doctors[array_rand($doctors)];
            $daysOffset = random_int(-15, 15);
            $scheduledAt = FrozenTime::now()->addDays($daysOffset)->setTime(random_int(7, 16), [0, 20, 40][random_int(0, 2)]);

            $appointment = $appointmentsTable->newEntity([
                'patient_id' => $patientIds[array_rand($patientIds)],
                'doctor_id' => $doctor->id,
                'specialty_id' => $doctor->primary_specialty_id,
                'appointment_type' => 'regular',
                'scheduled_at' => $scheduledAt,
                'duration_minutes' => 25,
                'status' => $daysOffset > 0 ? 'pending' : $statuses[array_rand($statuses)],
            ]);

            if ($appointmentsTable->save($appointment)) {
                $created++;
            }
        }

        $io->success("Đã tạo {$created}/50 appointments mẫu và " . count($patientIds) . " bệnh nhân mẫu.");
        return static::CODE_SUCCESS;
    }
}
