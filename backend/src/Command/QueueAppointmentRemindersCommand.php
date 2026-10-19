<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\AppointmentNotificationService;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;

class QueueAppointmentRemindersCommand extends Command
{
    use LocatorAwareTrait;

    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Đưa email nhắc lịch 24 giờ vào queue.')
            ->addOption('hours', [
                'help' => 'Khoảng thời gian phía trước cần tìm lịch.',
                'default' => '24',
            ]);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $hours = max(1, (int)$args->getOption('hours'));
        $now = FrozenTime::now();
        $until = $now->addHours($hours);
        $appointmentsTable = $this->getTableLocator()->get('Appointments');
        $notifications = new AppointmentNotificationService();
        $connection = ConnectionManager::get('default');
        $queued = 0;

        $appointments = $appointmentsTable->find()
            ->where([
                'scheduled_at >=' => $now,
                'scheduled_at <=' => $until,
                'status' => 'confirmed',
            ])
            ->all();

        foreach ($appointments as $appointment) {
            $alreadyQueued = (int)$connection->execute(
                "SELECT COUNT(*) FROM queued_jobs
                 WHERE job_type = :job_type
                   AND payload->'appointment'->>'id' = :appointment_id",
                [
                    'job_type' => 'email_appointment_reminder',
                    'appointment_id' => (string)$appointment->id,
                ]
            )->fetchColumn() > 0;

            if ($alreadyQueued) {
                continue;
            }

            $notifications->queueReminder((int)$appointment->id);
            $queued++;
        }

        $io->success(sprintf('Đã đưa %d email nhắc lịch vào queue.', $queued));
        return static::CODE_SUCCESS;
    }
}
