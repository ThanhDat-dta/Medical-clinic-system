<?php
declare(strict_types=1);

namespace App\Service;

interface ClinicOperationsGateway
{
    public function createPatient(
        array $data,
        int $actorId,
        string $key,
        ?string $ipAddress,
        ?string $requestId = null
    ): array;

    public function createReceptionPatient(
        array $data,
        int $actorId,
        string $key,
        ?string $ipAddress,
        ?string $requestId = null
    ): array;

    public function checkInAppointment(
        int $appointmentId,
        int $actorId,
        string $key,
        ?string $ipAddress,
        ?string $lateArrivalDisposition = null,
        ?string $lateArrivalReason = null
    ): array;

    public function createWalkIn(array $data, int $actorId, string $key, ?string $ipAddress): array;

    public function queueEntry(int $entryId): ?array;
}
