<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Connection;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeImmutable;
use Normalizer;
use RuntimeException;

final class PatientSearchService
{
    use LocatorAwareTrait;

    private const MAX_REVIEW_CANDIDATES = 100;
    private const DEFAULT_LIMIT = 25;
    private const MAX_LIMIT = 100;

    public function searchAdminLegacy(array $params): array
    {
        $page = filter_var($params['page'] ?? 1, FILTER_VALIDATE_INT);
        $pageSize = filter_var(
            $params['page_size'] ?? self::DEFAULT_LIMIT,
            FILTER_VALIDATE_INT
        );

        $search = trim((string)($params['search'] ?? ''));
        $gender = trim((string)($params['gender'] ?? ''));
        $status = trim((string)($params['status'] ?? ''));

        if (
            $page === false ||
            $page < 1 ||
            $pageSize === false ||
            $pageSize < 1 ||
            $pageSize > self::MAX_LIMIT
        ) {
            throw new RuntimeException('INVALID_PATIENT_PAGINATION');
        }

        if ($search !== '' && mb_strlen($search) > 100) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        if ($gender !== '' && !in_array($gender, ['male', 'female', 'other'], true)) {
            throw new RuntimeException('INVALID_PATIENT_GENDER');
        }

        if ($status !== '' && !in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('INVALID_PATIENT_STATUS');
        }

        $patientsTable = $this->getTableLocator()->get('Patients');

        // Chỉ truy vấn các cột có trong schema Phase 1–2.
        $query = $patientsTable->find()
            ->select([
                'Patients.id',
                'Patients.user_id',
                'Patients.full_name',
                'Patients.date_of_birth',
                'Patients.gender',
                'Patients.address',
                'Patients.avatar',
                'Patients.created_at',
            ])
            ->contain([
                'Users' => function ($usersQuery) {
                    return $usersQuery->select([
                        'Users.id',
                        'Users.email',
                        'Users.phone',
                        'Users.is_active',
                    ]);
                },
            ])
            ->order([
                'Patients.full_name' => 'ASC',
                'Patients.id' => 'ASC',
            ]);

        if ($search !== '') {
            $query->leftJoinWith('Users');

            $term = '%' . $search . '%';

            $conditions = [
                'Patients.full_name ILIKE' => $term,
                'Users.email ILIKE' => $term,
                'Users.phone ILIKE' => $term,
            ];

            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $search);

            if ($date && $date->format('Y-m-d') === $search) {
                $conditions['Patients.date_of_birth'] = $search;
            }

            $query->where(['OR' => $conditions]);
        }

        if ($gender !== '') {
            $query->where(['Patients.gender' => $gender]);
        }

        if ($status !== '') {
            $query->leftJoinWith('Users');
            $query->where(['Users.is_active' => $status === 'active']);
        }

        $total = (clone $query)->count();

        return [
            'patients' => $query
                ->limit($pageSize)
                ->offset(($page - 1) * $pageSize)
                ->all()
                ->toArray(),

            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => $total,
                'pages' => (int)ceil($total / $pageSize),
            ],
        ];
    }

    public function searchReceptionist(array $request, int $actorId): array
    {
        $allowed = [
            'query', 'full_name', 'patient_code', 'date_of_birth',
            'contact_phone', 'contact_email', 'gender', 'page', 'limit',
        ];
        if (array_diff(array_keys($request), $allowed) !== []) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        $criteria = $this->normalizeCriteria($request, true);
        $page = $this->positiveInteger($request['page'] ?? 1, 'INVALID_PATIENT_PAGINATION');
        $limit = $this->positiveInteger($request['limit'] ?? self::DEFAULT_LIMIT, 'INVALID_PATIENT_PAGINATION');
        if ($limit > self::MAX_LIMIT) {
            throw new RuntimeException('INVALID_PATIENT_PAGINATION');
        }

        $rows = $this->findCandidates($this->getConnection(), $criteria);
        $patients = array_values(array_filter(array_map(
            fn(array $row): ?array => $this->toReceptionCandidate($row, $criteria),
            $rows
        )));
        $total = count($patients);
        $reviewMode = $this->isReviewMode($criteria);
        if ($reviewMode && $total > self::MAX_REVIEW_CANDIDATES) {
            throw new RuntimeException('REVIEW_CANDIDATE_SET_TOO_LARGE');
        }

        $response = [
            'patients' => array_slice($patients, ($page - 1) * $limit, $limit),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'pages' => (int)ceil($total / $limit),
            ],
        ];
        if ($reviewMode) {
            $ids = array_column($patients, 'id');
            sort($ids, SORT_NUMERIC);
            $fingerprints = [];
            foreach ($patients as $patient) {
                $fingerprints[(string)$patient['id']] = $this->candidateFingerprint($patient);
            }
            $response += (new PatientIdentityReviewTokenService())->issue(
                $actorId,
                $this->criteriaHash($criteria),
                $ids,
                $fingerprints
            );
        }

        return $response;
    }

    public function normalizeReviewCriteria(array $criteria): array
    {
        $allowed = [
            'query', 'full_name', 'patient_code', 'date_of_birth',
            'contact_phone', 'contact_email', 'gender',
        ];
        if (array_diff(array_keys($criteria), $allowed) !== []) {
            throw new RuntimeException('INVALID_REVIEW_CRITERIA');
        }
        try {
            $normalized = $this->normalizeCriteria($criteria, false);
        } catch (RuntimeException $exception) {
            if (in_array($exception->getMessage(), [
                'INVALID_PATIENT_SEARCH',
                'INVALID_PATIENT_GENDER',
            ], true)) {
                throw new RuntimeException('INVALID_REVIEW_CRITERIA', 0, $exception);
            }
            throw $exception;
        }
        if (!$this->isReviewMode($normalized)) {
            throw new RuntimeException('IDENTITY_REVIEW_REQUIRED');
        }

        return $normalized;
    }

    public function criteriaHash(array $criteria): string
    {
        return hash('sha256', json_encode($criteria, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function validateCreateAgainstCriteria(array $criteria, array $fields): void
    {
        if ($this->normalizeName((string)$fields['full_name']) !== $criteria['full_name']
            || $this->dateValue($fields['date_of_birth'] ?? null) !== $criteria['date_of_birth']
            || $this->normalizePhone((string)($fields['contact_phone'] ?? '')) !== ($criteria['contact_phone'] ?? '')
            || $this->normalizeEmail((string)($fields['contact_email'] ?? '')) !== ($criteria['contact_email'] ?? '')
            || ($criteria['gender'] !== null && ($fields['gender'] ?? null) !== $criteria['gender'])
        ) {
            throw new RuntimeException('REVIEW_CRITERIA_MISMATCH');
        }
    }

    public function findReviewCandidates(Connection $connection, array $criteria): array
    {
        if (!$this->isReviewMode($criteria)) {
            throw new RuntimeException('IDENTITY_REVIEW_REQUIRED');
        }
        $rows = $this->findCandidates($connection, $criteria);
        $patients = array_values(array_filter(array_map(
            fn(array $row): ?array => $this->toReceptionCandidate($row, $criteria),
            $rows
        )));
        if (count($patients) > self::MAX_REVIEW_CANDIDATES) {
            throw new RuntimeException('REVIEW_CANDIDATE_SET_TOO_LARGE');
        }

        return $patients;
    }

    public function acquireIdentityLocks(Connection $connection, array $criteria): void
    {
        $keys = [
            'name_dob:' . $criteria['full_name'] . "\0" . $criteria['date_of_birth'],
        ];
        foreach (['patient_code', 'contact_phone', 'contact_email'] as $field) {
            if ($criteria[$field] !== null) {
                $keys[] = $field . ':' . $criteria[$field];
            }
        }
        sort($keys, SORT_STRING);
        $key = $this->lockKey();
        $fingerprints = array_unique(array_map(
            static fn(string $identity): string => hash_hmac('sha256', $identity, $key),
            $keys
        ));
        sort($fingerprints, SORT_STRING);
        foreach ($fingerprints as $fingerprint) {
            $connection->execute(
                'SELECT pg_advisory_xact_lock(hashtextextended(:lock_key, 0))',
                ['lock_key' => $fingerprint]
            );
        }
    }

    public function candidateFingerprint(array $candidate): string
    {
        $fingerprint = [
            'id' => (int)$candidate['id'],
            'patient_code' => $this->normalizePatientCode((string)$candidate['patient_code']),
            'full_name' => $this->normalizeName((string)$candidate['full_name']),
            'date_of_birth' => $this->dateValue($candidate['date_of_birth'] ?? null),
            'gender' => $candidate['gender'] !== null ? (string)$candidate['gender'] : null,
            'contact_phone' => $this->normalizePhone((string)($candidate['contact_phone'] ?? '')),
            'contact_email' => $this->normalizeEmail((string)($candidate['contact_email'] ?? '')),
            'user_phone' => $this->normalizePhone((string)($candidate['user']['phone'] ?? '')),
            'user_email' => $this->normalizeEmail((string)($candidate['user']['email'] ?? '')),
        ];

        return hash('sha256', json_encode($fingerprint, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function warningSnapshot(array $candidates): array
    {
        return array_map(static fn(array $candidate): array => [
            'id' => $candidate['id'],
            'patient_code' => $candidate['patient_code'],
            'full_name' => $candidate['full_name'],
            'date_of_birth' => $candidate['date_of_birth'],
            'match_reasons' => $candidate['match_reasons'],
        ], $candidates);
    }

    private function normalizeCriteria(array $request, bool $requireSearch): array
    {
        $criteria = [
            'query' => null,
            'full_name' => null,
            'patient_code' => null,
            'date_of_birth' => null,
            'contact_phone' => null,
            'contact_email' => null,
            'gender' => null,
        ];
        foreach (['query', 'full_name', 'patient_code', 'date_of_birth', 'contact_phone', 'contact_email', 'gender'] as $field) {
            if (!array_key_exists($field, $request) || $request[$field] === null) {
                continue;
            }
            if (!is_string($request[$field])) {
                throw new RuntimeException('INVALID_PATIENT_SEARCH');
            }
            $value = trim($request[$field]);
            if ($value === '') {
                continue;
            }
            $criteria[$field] = match ($field) {
                'query' => $this->normalizeName($this->bounded($value, 100, 'INVALID_PATIENT_SEARCH')),
                'full_name' => $this->normalizeName($this->bounded($value, 150, 'INVALID_PATIENT_SEARCH')),
                'patient_code' => $this->normalizePatientCode($this->bounded($value, 32, 'INVALID_PATIENT_SEARCH')),
                'date_of_birth' => $this->normalizeDate($value),
                'contact_phone' => $this->normalizePhoneForSearch($this->bounded($value, 32, 'INVALID_PATIENT_SEARCH')),
                'contact_email' => $this->normalizeEmailForSearch($this->bounded($value, 255, 'INVALID_PATIENT_SEARCH')),
                'gender' => $this->validateGender($value),
            };
        }
        if ($criteria['contact_phone'] === '') {
            $criteria['contact_phone'] = null;
        }
        if ($criteria['contact_email'] === '') {
            $criteria['contact_email'] = null;
        }
        if ($requireSearch
            && !array_filter($criteria, static fn($value, string $key): bool => $key !== 'gender' && $value !== null, ARRAY_FILTER_USE_BOTH)
        ) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        return $criteria;
    }

    private function findCandidates(Connection $connection, array $criteria): array
    {
        $conditions = [];
        $params = [];
        if ($criteria['query'] !== null) {
            $pattern = '%' . $this->escapeLike($criteria['query']) . '%';
            $conditions[] = "(
                p.full_name ILIKE :query_name ESCAPE E'\\\\'
                OR p.patient_code ILIKE :query_code ESCAPE E'\\\\'
                OR p.contact_phone ILIKE :query_contact_phone ESCAPE E'\\\\'
                OR p.contact_email ILIKE :query_contact_email ESCAPE E'\\\\'
                OR u.phone ILIKE :query_user_phone ESCAPE E'\\\\'
                OR u.email ILIKE :query_user_email ESCAPE E'\\\\'
                OR p.date_of_birth::text ILIKE :query_dob ESCAPE E'\\\\'
            )";
            foreach ([
                'query_name', 'query_code', 'query_contact_phone', 'query_contact_email',
                'query_user_phone', 'query_user_email', 'query_dob',
            ] as $parameter) {
                $params[$parameter] = $pattern;
            }
        }
        if ($criteria['full_name'] !== null) {
            if ($criteria['date_of_birth'] !== null) {
                $conditions[] = 'p.date_of_birth = :review_dob';
                $params['review_dob'] = $criteria['date_of_birth'];
            } else {
                $conditions[] = 'lower(btrim(p.full_name)) = :full_name';
                $params['full_name'] = $criteria['full_name'];
            }
        } elseif ($criteria['date_of_birth'] !== null) {
            $conditions[] = 'p.date_of_birth = :date_of_birth';
            $params['date_of_birth'] = $criteria['date_of_birth'];
        }
        if ($criteria['patient_code'] !== null) {
            $conditions[] = 'upper(btrim(p.patient_code)) = :patient_code';
            $params['patient_code'] = $criteria['patient_code'];
        }
        if ($criteria['contact_phone'] !== null) {
            $conditions[] = "(
                regexp_replace(COALESCE(p.contact_phone, ''), '[^0-9]', '', 'g') = :patient_phone
                OR regexp_replace(COALESCE(u.phone, ''), '[^0-9]', '', 'g') = :user_phone
            )";
            $params['patient_phone'] = $criteria['contact_phone'];
            $params['user_phone'] = $criteria['contact_phone'];
        }
        if ($criteria['contact_email'] !== null) {
            $conditions[] = "(
                lower(btrim(COALESCE(p.contact_email, ''))) = :patient_email
                OR lower(btrim(COALESCE(u.email, ''))) = :user_email
            )";
            $params['patient_email'] = $criteria['contact_email'];
            $params['user_email'] = $criteria['contact_email'];
        }
        if ($conditions === []) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        $where = '(' . implode(' OR ', $conditions) . ')';
        if ($criteria['gender'] !== null) {
            $where .= ' AND p.gender = :gender';
            $params['gender'] = $criteria['gender'];
        }

        return $connection->execute(
            "SELECT p.id, p.user_id, p.patient_code, p.full_name, p.date_of_birth,
                    p.gender, p.address, p.contact_phone, p.contact_email,
                    u.phone AS account_phone, u.email AS account_email
             FROM patients p
             LEFT JOIN users u ON u.id = p.user_id
             WHERE {$where}
             ORDER BY lower(p.full_name), p.id",
            $params
        )->fetchAll('assoc');
    }

    private function toReceptionCandidate(array $row, array $criteria): ?array
    {
        $dateOfBirth = $this->dateValue($row['date_of_birth'] ?? null);
        $matchReasons = [];
        if ($criteria['full_name'] !== null && $criteria['date_of_birth'] !== null
            && $this->normalizeName((string)$row['full_name']) === $criteria['full_name']
            && $dateOfBirth === $criteria['date_of_birth']) {
            $matchReasons[] = 'name_dob';
        } elseif ($criteria['full_name'] !== null && $criteria['date_of_birth'] === null
            && $this->normalizeName((string)$row['full_name']) === $criteria['full_name']) {
            $matchReasons[] = 'full_name';
        }
        if ($criteria['date_of_birth'] !== null && $criteria['full_name'] === null
            && $dateOfBirth === $criteria['date_of_birth']) {
            $matchReasons[] = 'date_of_birth';
        }
        if ($criteria['patient_code'] !== null
            && $this->normalizePatientCode((string)$row['patient_code']) === $criteria['patient_code']) {
            $matchReasons[] = 'patient_code';
        }
        $phone = $criteria['contact_phone'];
        if ($phone !== null && ($this->normalizePhone((string)($row['contact_phone'] ?? '')) === $phone
            || $this->normalizePhone((string)($row['account_phone'] ?? '')) === $phone)) {
            $matchReasons[] = 'contact_phone';
        }
        $email = $criteria['contact_email'];
        if ($email !== null && ($this->normalizeEmail((string)($row['contact_email'] ?? '')) === $email
            || $this->normalizeEmail((string)($row['account_email'] ?? '')) === $email)) {
            $matchReasons[] = 'contact_email';
        }
        if ($criteria['query'] !== null && $this->matchesQuery($row, $criteria['query'])) {
            $matchReasons[] = 'query';
        }
        if ($matchReasons === []) {
            return null;
        }

        $patient = [
            'id' => (int)$row['id'],
            'patient_code' => (string)$row['patient_code'],
            'full_name' => (string)$row['full_name'],
            'date_of_birth' => $dateOfBirth,
            'gender' => $row['gender'],
            'address' => $row['address'],
            'contact_phone' => $row['contact_phone'],
            'contact_email' => $row['contact_email'],
            'user' => [
                'phone' => $row['account_phone'],
                'email' => $row['account_email'],
                'has_account' => $row['user_id'] !== null,
            ],
            'match_reasons' => array_values(array_unique($matchReasons)),
        ];

        return $patient;
    }

    private function matchesQuery(array $row, string $query): bool
    {
        $values = [
            $row['full_name'] ?? '',
            $row['patient_code'] ?? '',
            $row['contact_phone'] ?? '',
            $row['contact_email'] ?? '',
            $row['account_phone'] ?? '',
            $row['account_email'] ?? '',
            $this->dateValue($row['date_of_birth'] ?? null) ?? '',
        ];
        foreach ($values as $value) {
            if (mb_strpos($this->normalizeName((string)$value), $query, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }

    private function isReviewMode(array $criteria): bool
    {
        return $criteria['full_name'] !== null && $criteria['date_of_birth'] !== null;
    }

    private function normalizeName(string $value): string
    {
        if (!class_exists(Normalizer::class) || !defined('MB_CASE_FOLD')) {
            throw new RuntimeException('UNICODE_NORMALIZATION_UNAVAILABLE');
        }
        $normalized = Normalizer::normalize(trim($value), Normalizer::FORM_C);
        if ($normalized === false) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }
        $collapsed = preg_replace('/\s+/u', ' ', $normalized);
        if ($collapsed === null) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        return mb_convert_case($collapsed, MB_CASE_FOLD, 'UTF-8');
    }

    private function normalizePatientCode(string $value): string
    {
        return mb_strtoupper(trim($value), 'UTF-8');
    }

    private function normalizePhoneForSearch(string $value): string
    {
        if (!preg_match('/^\+?[0-9][0-9 ()-]{6,31}$/', $value)) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        return $this->normalizePhone($value);
    }

    private function normalizePhone(string $value): string
    {
        return preg_replace('/[^0-9]/', '', $value) ?? '';
    }

    private function normalizeEmailForSearch(string $value): string
    {
        $email = $this->normalizeEmail($value);
        if (mb_strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        return $email;
    }

    private function normalizeEmail(string $value): string
    {
        return mb_strtolower(trim($value), 'UTF-8');
    }

    private function normalizeDate(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || $date > new DateTimeImmutable('today')) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        return $date->format('Y-m-d');
    }

    private function validateGender(string $value): string
    {
        if (!in_array($value, ['male', 'female', 'other'], true)) {
            throw new RuntimeException('INVALID_PATIENT_SEARCH');
        }

        return $value;
    }

    private function bounded(string $value, int $limit, string $errorCode): string
    {
        if (mb_strlen($value, 'UTF-8') > $limit) {
            throw new RuntimeException($errorCode);
        }

        return $value;
    }

    private function positiveInteger(mixed $value, string $errorCode): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false || $integer < 1) {
            throw new RuntimeException($errorCode);
        }

        return $integer;
    }

    private function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    private function dateValue(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string)$value, 0, 10);
    }

    private function getConnection(): Connection
    {
        return $this->getTableLocator()->get('Patients')->getConnection();
    }

    private function lockKey(): string
    {
        $secret = (string)\Cake\Core\Configure::read('Jwt.secret');
        if (strlen($secret) < 32) {
            throw new RuntimeException('REVIEW_TOKEN_CONFIGURATION_ERROR');
        }

        return hash_hmac('sha256', 'clinic-patient-identity-lock-v1', $secret, true);
    }
}
