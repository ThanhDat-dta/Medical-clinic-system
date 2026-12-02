<?php
declare(strict_types=1);

namespace App\Integration\Email;

use Cake\Mailer\Message;
use Cake\Mailer\Transport\SmtpTransport;
use Throwable;

class ObservedSmtpTransport extends SmtpTransport
{
    private array $dataResponse = [];

    private bool $dataStarted = false;

    protected function _sendData(Message $message): void
    {
        $this->dataStarted = true;
        try {
            parent::_sendData($message);
        } catch (Throwable $exception) {
            $this->dataResponse = $this->getLastResponse();
            throw $exception;
        }
        $this->dataResponse = $this->getLastResponse();
    }

    public function getDataResponse(): array
    {
        return $this->dataResponse;
    }

    public function hasStartedDataTransfer(): bool
    {
        return $this->dataStarted;
    }
}
