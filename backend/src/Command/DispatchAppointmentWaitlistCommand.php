<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\WaitlistService;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

class DispatchAppointmentWaitlistCommand extends Command
{
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $offered = (new WaitlistService())->dispatchOffers();
        $io->success(sprintf('Đã gửi %d lời mời từ hàng chờ.', $offered));
        return static::CODE_SUCCESS;
    }
}
