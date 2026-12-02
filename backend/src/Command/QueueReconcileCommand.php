<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\QueueService;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Datasource\ConnectionManager;

class QueueReconcileCommand extends Command
{
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Inspect or manually reconcile an email job with an unknown delivery outcome.')
            ->addOption('job-id', ['help' => 'Queue job ID.', 'required' => true])
            ->addOption('decision', ['help' => 'Manual decision: sent or retry.'])
            ->addOption('reason', ['help' => 'Required audit reason for the manual decision.'])
            ->addOption('reviewed-by', ['help' => 'Operator identifier recorded in the audit history.'])
            ->addOption('authorize-duplicate-risk', [
                'help' => 'Explicitly authorize retry even though the previous SMTP outcome is unknown.',
                'boolean' => true,
                'default' => false,
            ]);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $jobId = filter_var($args->getOption('job-id'), FILTER_VALIDATE_INT);
        if (!$jobId || $jobId < 1) {
            $io->err('A positive --job-id is required.');

            return static::CODE_ERROR;
        }

        $decision = (string)($args->getOption('decision') ?? '');
        if ($decision === '') {
            $job = ConnectionManager::get('default')->execute(
                'SELECT id, job_type, status, attempts, max_attempts, dedupe_key,
                        active_attempt_id, last_error
                 FROM queued_jobs WHERE id = :id',
                ['id' => $jobId]
            )->fetch('assoc');
            if (!$job) {
                $io->err(sprintf('Queue job %d was not found.', $jobId));

                return static::CODE_ERROR;
            }
            $io->out(json_encode([
                'job' => $job,
                'attempt_history' => (new QueueService())->getDeliveryHistory($jobId),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return static::CODE_SUCCESS;
        }

        (new QueueService())->reconcileDeliveryUnknown(
            (int)$jobId,
            $decision,
            (string)($args->getOption('reason') ?? ''),
            (string)($args->getOption('reviewed-by') ?? ''),
            (bool)$args->getOption('authorize-duplicate-risk')
        );
        $io->out(sprintf('Queue job %d was reconciled as %s.', $jobId, $decision));

        return static::CODE_SUCCESS;
    }
}
