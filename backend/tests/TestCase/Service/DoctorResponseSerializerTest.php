<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\DoctorResponseSerializer;
use Cake\ORM\Entity;
use PHPUnit\Framework\TestCase;

final class DoctorResponseSerializerTest extends TestCase
{
    private function entity(array $fields): Entity
    {
        return new Entity($fields, ['guard' => false]);
    }

    public function testPublicDoctorExcludesInternalFieldsAndUnverifiedQualifications(): void
    {
        $doctor = $this->entity([
            'id' => 10,
            'license_number' => 'LIC-TEST-010',
            'primary_specialty_id' => 2,
            'employment_status' => 'active',
            'internal_note' => 'must not be exposed',
            'user' => $this->entity([
                'id' => 20,
                'password_hash' => 'secret-hash',
                'email' => 'doctor@example.test',
            ]),
            'doctor_profile' => $this->entity([
                'display_name' => 'Test Doctor',
                'years_of_experience' => 5,
                'consultation_fee' => 250000,
                'hospital_name' => 'Test Hospital',
                'specialty_tags' => 'general',
                'biography' => 'Test biography',
                'internal_note' => 'private',
            ]),
            'specialty' => $this->entity([
                'id' => 2,
                'name' => 'General Medicine',
            ]),
            'doctor_qualifications' => [
                $this->entity([
                    'id' => 101,
                    'qualification_type' => 'Certificate',
                    'institution' => 'Verified Institution',
                    'title' => 'Verified Title',
                    'year' => 2024,
                    'verified_status' => 'verified',
                    'certificate_file' => 'private/storage/key-101',
                ]),
                $this->entity([
                    'id' => 102,
                    'qualification_type' => 'Certificate',
                    'institution' => 'Pending Institution',
                    'title' => 'Pending Title',
                    'year' => 2025,
                    'verified_status' => 'pending',
                    'certificate_file' => 'private/storage/key-102',
                ]),
                $this->entity([
                    'id' => 103,
                    'qualification_type' => 'Certificate',
                    'institution' => 'Rejected Institution',
                    'title' => 'Rejected Title',
                    'year' => 2023,
                    'verified_status' => 'rejected',
                    'certificate_file' => 'private/storage/key-103',
                ]),
            ],
        ]);

        $result = (new DoctorResponseSerializer())
            ->serializePublicDoctor($doctor);

        self::assertSame(10, $result['id']);
        self::assertSame('LIC-TEST-010', $result['license_number']);

        self::assertArrayNotHasKey('internal_note', $result);
        self::assertArrayNotHasKey('user', $result);

        self::assertCount(1, $result['doctor_qualifications']);
        self::assertSame(
            101,
            $result['doctor_qualifications'][0]['id']
        );
        self::assertSame(
            'verified',
            $result['doctor_qualifications'][0]['verified_status']
        );

        self::assertArrayNotHasKey(
            'certificate_file',
            $result['doctor_qualifications'][0]
        );
        self::assertArrayHasKey(
            'has_certificate_file',
            $result['doctor_qualifications'][0]
        );
    }

    public function testPublicDoctorIncludesOnlyApprovedActiveScheduleFields(): void
    {
        $doctor = $this->entity([
            'id' => 12,
            'doctor_schedules' => [
                $this->entity([
                    'id' => 201,
                    'doctor_id' => 12,
                    'day_of_week' => 1,
                    'shift' => 'morning',
                    'start_time' => '08:00:00',
                    'end_time' => '11:30:00',
                    'room' => 'Room 1',
                    'status' => 'approved',
                    'is_active' => true,
                    'doctor_note' => 'private note',
                    'reviewed_by' => 99,
                    'created_at' => '2026-01-01 00:00:00',
                ]),
                $this->entity([
                    'id' => 202,
                    'day_of_week' => 2,
                    'shift' => 'afternoon',
                    'start_time' => '13:00:00',
                    'end_time' => '17:00:00',
                    'room' => 'Room 2',
                    'status' => 'pending',
                    'is_active' => true,
                ]),
                $this->entity([
                    'id' => 203,
                    'day_of_week' => 3,
                    'shift' => 'morning',
                    'start_time' => '08:00:00',
                    'end_time' => '11:30:00',
                    'room' => 'Room 3',
                    'status' => 'approved',
                    'is_active' => false,
                ]),
                $this->entity([
                    'id' => 204,
                    'day_of_week' => 4,
                    'shift' => 'morning',
                    'start_time' => '08:00:00',
                    'end_time' => '11:30:00',
                    'room' => 'Room 4',
                    'status' => 'rejected',
                    'is_active' => true,
                ]),
            ],
        ]);

        $result = (new DoctorResponseSerializer())
            ->serializePublicDoctor($doctor);

        self::assertCount(1, $result['doctor_schedules']);
        self::assertSame(
            [
                'id' => 201,
                'day_of_week' => 1,
                'shift' => 'morning',
                'start_time' => '08:00:00',
                'end_time' => '11:30:00',
                'room' => 'Room 1',
            ],
            $result['doctor_schedules'][0]
        );

        self::assertArrayNotHasKey(
            'doctor_id',
            $result['doctor_schedules'][0]
        );
        self::assertArrayNotHasKey(
            'doctor_note',
            $result['doctor_schedules'][0]
        );
        self::assertArrayNotHasKey(
            'reviewed_by',
            $result['doctor_schedules'][0]
        );
        self::assertArrayNotHasKey(
            'created_at',
            $result['doctor_schedules'][0]
        );
    }
    public function testAdminDoctorListPreservesFrontendFieldsWithoutCredentials(): void
    {
        $doctor = $this->entity([
            'id' => 11,
            'license_number' => 'LIC-TEST-011',
            'primary_specialty_id' => 3,
            'employment_status' => 'active',
            'rating_average' => 4.8,
            'rating_count' => 25,
            'total_patients' => 120,
            'patient_count' => 120,
            'appointments_this_week' => 18,
            'internal_note' => 'must not be exposed',
            'user' => $this->entity([
                'id' => 21,
                'email' => 'admin-view@example.test',
                'phone' => '0900000000',
                'password_hash' => 'secret-hash',
                'email_verified_at' => '2026-01-01 00:00:00',
                'reset_token' => 'secret-token',
            ]),
            'specialty' => $this->entity([
                'id' => 3,
                'name' => 'Cardiology',
                'internal_note' => 'private',
            ]),
            'doctor_profile' => $this->entity([
                'display_name' => 'Admin List Doctor',
                'years_of_experience' => 8,
                'consultation_fee' => 300000,
                'hospital_name' => 'Test Hospital',
                'specialty_tags' => 'cardiology',
                'default_room' => 'Room 2',
                'biography' => 'Test biography',
                'internal_note' => 'private',
            ]),
        ]);

        $result = (new DoctorResponseSerializer())
            ->serializeAdminDoctorListItem($doctor);

        self::assertSame(11, $result['id']);
        self::assertSame('LIC-TEST-011', $result['license_number']);
        self::assertSame(3, $result['primary_specialty_id']);
        self::assertSame('active', $result['employment_status']);

        self::assertSame(
            'admin-view@example.test',
            $result['user']['email']
        );
        self::assertSame(
            '0900000000',
            $result['user']['phone']
        );

        self::assertSame('Cardiology', $result['specialty']['name']);
        self::assertSame(
            'Admin List Doctor',
            $result['doctor_profile']['display_name']
        );
        self::assertSame(
            8,
            $result['doctor_profile']['years_of_experience']
        );
        self::assertSame(
            300000,
            $result['doctor_profile']['consultation_fee']
        );
        self::assertSame(
            'Test Hospital',
            $result['doctor_profile']['hospital_name']
        );
        self::assertSame(
            'Room 2',
            $result['doctor_profile']['default_room']
        );

        self::assertSame(
            'cardiology',
            $result['doctor_profile']['specialty_tags']
        );
        self::assertSame(
            'Test biography',
            $result['doctor_profile']['biography']
        );

        self::assertSame(4.8, $result['rating_average']);
        self::assertSame(25, $result['rating_count']);
        self::assertSame(120, $result['total_patients']);
        self::assertSame(120, $result['patient_count']);
        self::assertSame(18, $result['appointments_this_week']);

        self::assertArrayNotHasKey('internal_note', $result);
        self::assertArrayNotHasKey('password_hash', $result['user']);
        self::assertArrayNotHasKey('email_verified_at', $result['user']);
        self::assertArrayNotHasKey('reset_token', $result['user']);
    }
    
    public function testAdminDoctorDetailIncludesAllQualificationStatusesWithoutSensitiveFields(): void
    {
        $doctor = $this->entity([
            'id' => 30,
            'license_number' => 'LIC-DETAIL-030',
            'primary_specialty_id' => 4,
            'employment_status' => 'active',
            'rating_average' => 4.5,
            'rating_count' => 10,
            'total_patients' => 50,
            'patient_count' => 50,
            'appointments_this_week' => 6,
            'internal_notes' => 'MUST_NOT_LEAK',
            'user' => $this->entity([
                'email' => 'detail@example.test',
                'phone' => '0900000030',
                'password_hash' => 'MUST_NOT_LEAK',
                'reset_token' => 'MUST_NOT_LEAK',
            ]),
            'doctor_qualifications' => [
                $this->entity([
                    'id' => 301,
                    'qualification_type' => 'Degree',
                    'institution' => 'Institution A',
                    'title' => 'Degree A',
                    'year' => 2020,
                    'verified_status' => 'verified',
                    'certificate_file' => 'private/key-301',
                    'internal_notes' => 'MUST_NOT_LEAK',
                ]),
                $this->entity([
                    'id' => 302,
                    'qualification_type' => 'Certificate',
                    'institution' => 'Institution B',
                    'title' => 'Certificate B',
                    'year' => 2022,
                    'verified_status' => 'pending',
                    'certificate_file' => 'private/key-302',
                ]),
                $this->entity([
                    'id' => 303,
                    'qualification_type' => 'Certificate',
                    'institution' => 'Institution C',
                    'title' => 'Certificate C',
                    'year' => 2021,
                    'verified_status' => 'rejected',
                    'certificate_file' => null,
                ]),
            ],
            'doctor_schedules' => [
                $this->entity([
                    'id' => 401,
                    'day_of_week' => 1,
                    'shift' => 'morning',
                    'start_time' => '08:00:00',
                    'end_time' => '11:30:00',
                    'room' => 'Room 1',
                    'status' => 'pending',
                    'is_active' => true,
                    'doctor_note' => 'MUST_NOT_LEAK',
                ]),
            ],
        ]);

        $result = (new DoctorResponseSerializer())
            ->serializeAdminDoctorDetail($doctor);

        self::assertSame(30, $result['id']);
        self::assertSame(4.5, $result['rating_average']);
        self::assertSame(6, $result['appointments_this_week']);

        self::assertCount(3, $result['doctor_qualifications']);

        self::assertSame(
            ['verified', 'pending', 'rejected'],
            array_column($result['doctor_qualifications'], 'verified_status')
        );

        self::assertTrue(
            $result['doctor_qualifications'][0]['has_certificate_file']
        );

        self::assertFalse(
            $result['doctor_qualifications'][2]['has_certificate_file']
        );

        foreach ($result['doctor_qualifications'] as $qualification) {
            self::assertArrayNotHasKey('certificate_file', $qualification);
            self::assertArrayNotHasKey('internal_notes', $qualification);
        }

        self::assertCount(1, $result['doctor_schedules']);
        self::assertSame(
            'pending',
            $result['doctor_schedules'][0]['status']
        );

        self::assertArrayNotHasKey(
            'doctor_note',
            $result['doctor_schedules'][0]
        );

        self::assertArrayNotHasKey('internal_notes', $result);
        self::assertArrayNotHasKey('password_hash', $result['user']);
        self::assertArrayNotHasKey('reset_token', $result['user']);
    }
}
