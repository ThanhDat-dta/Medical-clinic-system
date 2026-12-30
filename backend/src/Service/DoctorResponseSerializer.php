<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Datasource\EntityInterface;

final class DoctorResponseSerializer
{
    private const PUBLIC_DOCTOR_FIELDS = [
        'id',
        'license_number',
        'primary_specialty_id',
        'employment_status',
        'rating_average',
        'rating_count',
        'patient_count',
        'has_slot_today',
    ];

    private const PUBLIC_PROFILE_FIELDS = [
        'display_name',
        'years_of_experience',
        'consultation_fee',
        'hospital_name',
        'specialty_tags',
        'biography',
    ];

    private const SPECIALTY_FIELDS = [
        'id',
        'name',
        'slug',
    ];

    private const PUBLIC_QUALIFICATION_FIELDS = [
        'id',
        'qualification_type',
        'institution',
        'title',
        'year',
        'verified_status',
    ];

    private const PUBLIC_EXPERIENCE_FIELDS = [
        'id',
        'organization',
        'position',
    ];

    private const PUBLIC_SCHEDULE_FIELDS = [
        'id',
        'day_of_week',
        'shift',
        'start_time',
        'end_time',
        'room',
    ];

    private const ADMIN_DOCTOR_FIELDS = [
        'id',
        'license_number',
        'primary_specialty_id',
        'employment_status',
        'rating_average',
        'rating_count',
        'total_patients',
        'patient_count',
        'appointments_this_week',
    ];

    private const ADMIN_USER_FIELDS = [
        'email',
        'phone',
    ];

    private const ADMIN_PROFILE_FIELDS = [
        'display_name',
        'years_of_experience',
        'consultation_fee',
        'hospital_name',
        'specialty_tags',
        'default_room',
        'biography',
    ];

    private const ADMIN_QUALIFICATION_FIELDS = [
        'id',
        'qualification_type',
        'institution',
        'title',
        'year',
        'verified_status',
    ];

    private const ADMIN_SCHEDULE_FIELDS = [
        'id',
        'day_of_week',
        'shift',
        'start_time',
        'end_time',
        'room',
        'status',
        'is_active',
    ];

    /**
     * Serialize a doctor for public directory/detail responses.
     */
    public function serializePublicDoctor(mixed $doctor): array
    {
        $result = $this->project($doctor, self::PUBLIC_DOCTOR_FIELDS);

        $profile = $this->value($doctor, 'doctor_profile');
        if ($profile !== null) {
            $result['doctor_profile'] = $this->project(
                $profile,
                self::PUBLIC_PROFILE_FIELDS
            );
        }

        $specialty = $this->value($doctor, 'specialty');
        if ($specialty !== null) {
            $result['specialty'] = $this->project(
                $specialty,
                self::SPECIALTY_FIELDS
            );
        }

        $qualifications = $this->collection(
            $this->value($doctor, 'doctor_qualifications')
        );

        $result['doctor_qualifications'] = [];

        foreach ($qualifications as $qualification) {
            if ($this->value($qualification, 'verified_status') !== 'verified') {
                continue;
            }

            $item = $this->project(
                $qualification,
                self::PUBLIC_QUALIFICATION_FIELDS
            );

            $item['has_certificate_file'] = (bool)$this->value(
                $qualification,
                'certificate_file'
            );

            $result['doctor_qualifications'][] = $item;
        }

        $experiences = $this->collection(
            $this->value($doctor, 'doctor_experiences')
        );

        if ($experiences !== []) {
            $result['doctor_experiences'] = array_map(
                fn ($experience): array => $this->project(
                    $experience,
                    self::PUBLIC_EXPERIENCE_FIELDS
                ),
                $experiences
            );
        }

        $schedules = $this->collection(
            $this->value($doctor, 'doctor_schedules')
        );

        $result['doctor_schedules'] = [];

        foreach ($schedules as $schedule) {
            if (
                $this->value($schedule, 'status') !== 'approved'
                || $this->value($schedule, 'is_active') !== true
            ) {
                continue;
            }

            $result['doctor_schedules'][] = $this->project(
                $schedule,
                self::PUBLIC_SCHEDULE_FIELDS
            );
        }

        return $result;
    }

    /**
     * Serialize a doctor for the Admin doctors list.
     */
    public function serializeAdminDoctorListItem(mixed $doctor): array
    {
        $result = $this->project($doctor, self::ADMIN_DOCTOR_FIELDS);

        $user = $this->value($doctor, 'user');
        if ($user !== null) {
            $result['user'] = $this->project(
                $user,
                self::ADMIN_USER_FIELDS
            );
        }

        $specialty = $this->value($doctor, 'specialty');
        if ($specialty !== null) {
            $result['specialty'] = $this->project(
                $specialty,
                self::SPECIALTY_FIELDS
            );
        }

        $profile = $this->value($doctor, 'doctor_profile');
        if ($profile !== null) {
            $result['doctor_profile'] = $this->project(
                $profile,
                self::ADMIN_PROFILE_FIELDS
            );
        }

        return $result;
    }

    /**
     * Serialize a doctor for Admin detail responses.
     *
     * Includes qualifications regardless of verification status.
     * Never exposes certificate storage paths or internal entity fields.
     */
    public function serializeAdminDoctorDetail(mixed $doctor): array
    {
        $result = $this->project($doctor, self::ADMIN_DOCTOR_FIELDS);

        $user = $this->value($doctor, 'user');
        if ($user !== null) {
            $result['user'] = $this->project(
                $user,
                self::ADMIN_USER_FIELDS
            );
        }

        $specialty = $this->value($doctor, 'specialty');
        if ($specialty !== null) {
            $result['specialty'] = $this->project(
                $specialty,
                self::SPECIALTY_FIELDS
            );
        }

        $profile = $this->value($doctor, 'doctor_profile');
        if ($profile !== null) {
            $result['doctor_profile'] = $this->project(
                $profile,
                self::ADMIN_PROFILE_FIELDS
            );
        }

        $result['doctor_qualifications'] = [];

        foreach (
            $this->collection(
                $this->value($doctor, 'doctor_qualifications')
            ) as $qualification
        ) {
            $item = $this->project(
                $qualification,
                self::ADMIN_QUALIFICATION_FIELDS
            );

            $item['has_certificate_file'] = (bool)$this->value(
                $qualification,
                'certificate_file'
            );

            $result['doctor_qualifications'][] = $item;
        }

        $experiences = $this->collection(
            $this->value($doctor, 'doctor_experiences')
        );

        $result['doctor_experiences'] = array_map(
            fn ($experience): array => $this->project(
                $experience,
                self::PUBLIC_EXPERIENCE_FIELDS
            ),
            $experiences
        );

        $result['doctor_schedules'] = [];

        foreach (
            $this->collection(
                $this->value($doctor, 'doctor_schedules')
            ) as $schedule
        ) {
            $result['doctor_schedules'][] = $this->project(
                $schedule,
                self::ADMIN_SCHEDULE_FIELDS
            );
        }

        return $result;
    }

    private function project(mixed $source, array $fields): array
    {
        $result = [];

        foreach ($fields as $field) {
            [$exists, $value] = $this->read($source, $field);

            if ($exists) {
                $result[$field] = $value;
            }
        }

        return $result;
    }

    private function value(mixed $source, string $field): mixed
    {
        [, $value] = $this->read($source, $field);

        return $value;
    }

    private function read(mixed $source, string $field): array
    {
        if ($source instanceof EntityInterface) {
            if (!$source->has($field)) {
                return [false, null];
            }

            return [true, $source->get($field)];
        }

        if (is_array($source) && array_key_exists($field, $source)) {
            return [true, $source[$field]];
        }

        return [false, null];
    }

    private function collection(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof \Traversable) {
            return iterator_to_array($value, false);
        }

        return [];
    }
}
