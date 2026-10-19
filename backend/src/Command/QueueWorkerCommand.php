<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\QueueService;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

class QueueWorkerCommand extends Command
{
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Xử lý các background job trong queue.')
            ->addOption('queue', [
                'help' => 'Tên queue cần xử lý.',
                'default' => 'default',
            ])
            ->addOption('sleep', [
                'help' => 'Số giây chờ khi queue chưa có job.',
                'default' => '5',
            ])
            ->addOption('max-runs', [
                'help' => 'Số vòng poll rồi thoát; 0 là chạy liên tục.',
                'default' => '0',
            ]);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $queue = (string)$args->getOption('queue');
        $sleepSeconds = max(1, (int)$args->getOption('sleep'));
        $maxRuns = max(0, (int)$args->getOption('max-runs'));

        $service = new QueueService();
        $service->ensureSchema();

        $runs = 0;
        while (true) {
            $runs++;
            $processed = $service->processNext($queue, 10);

            if ($processed > 0) {
                $io->out(sprintf('[queue:%s] Đã xử lý %d job.', $queue, $processed));
            } else {
                $io->out(sprintf('[queue:%s] Chờ job mới trong %d giây...', $queue, $sleepSeconds));
            }

            if ($maxRuns > 0 && $runs >= $maxRuns) {
                break;
            }

            sleep($sleepSeconds);
        }

        return static::CODE_SUCCESS;
    }
}
