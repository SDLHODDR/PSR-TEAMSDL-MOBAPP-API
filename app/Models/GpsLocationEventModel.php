<?php

declare(strict_types=1);

namespace App\Models;

use InvalidArgumentException;
use SDL\Framework\Database;
use SDL\Framework\Model;

final class GpsLocationEventModel extends Model
{
    private const EVENT_CODES = ['L', 'P', 'O'];
    private const DEFAULT_INTERVAL_MINUTES = 30;

    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    public function save(int $employeeId, array $input): array
    {
        $latitude = $this->coordinate($input['latitude'] ?? null, 'latitude', -90, 90);
        $longitude = $this->coordinate($input['longitude'] ?? null, 'longitude', -180, 180);
        $deviceId = trim((string) ($input['device_id'] ?? ''));
        if (strlen($deviceId) > 50) throw new InvalidArgumentException('device_id must be no longer than 50 characters.');
        $eventCode = $this->eventCode($input['event_type'] ?? null);
        $employeeCode = trim((string) ($input['employee_code'] ?? ''));
        $requestId = $this->positiveId($input['request_id'] ?? null, 'request_id');
        $syncInterval = $this->positiveId($input['sync_interval_minutes'] ?? null, 'sync_interval_minutes');

        if ($eventCode === 'O' && $requestId !== null) {
            $this->completeOnDemand($requestId, $employeeId, $latitude, $longitude, $deviceId);
        } else {
            $this->saveLog($employeeId, $employeeCode, $eventCode, $latitude, $longitude, $deviceId);
        }

        return [
            'employee_id' => (string) $employeeId,
            'event_type' => $this->eventName($eventCode),
            'event_code' => $eventCode,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'sync_interval_minutes' => $syncInterval ?? $this->syncIntervalMinutes(),
            'recorded_at' => date(DATE_ATOM),
        ];
    }

    private function saveLog(int $employeeId, string $employeeCode, string $eventCode, float $latitude, float $longitude, string $deviceId): void
    {
        $this->transaction(function () use ($employeeId, $employeeCode, $eventCode, $latitude, $longitude, $deviceId): void {
            $this->execute(<<<'SQL'
                INSERT INTO SFM_EMP_GEO_LOGS (device_id, emp_id, emp_code, ason_date, event_type, latitude, longitude)
                VALUES (:device_id, :employee_id, :employee_code, SYSDATE, :event_code, :latitude, :longitude)
                SQL, [
                    'device_id' => $deviceId === '' ? null : $deviceId,
                    'employee_id' => $employeeId,
                    'employee_code' => $employeeCode === '' ? null : $employeeCode,
                    'event_code' => $eventCode,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ]);
        });
    }

    private function completeOnDemand(int $requestId, int $employeeId, float $latitude, float $longitude, string $deviceId): void
    {
        $this->transaction(function () use ($requestId, $employeeId, $latitude, $longitude, $deviceId): void {
            $updated = $this->execute(<<<'SQL'
                UPDATE SFM_EMP_GEO_LOGS
                SET latitude = :latitude, longitude = :longitude, device_id = :device_id
                WHERE id = :request_id AND emp_id = :employee_id AND event_type = 'O'
                  AND latitude IS NULL
                  AND longitude IS NULL
                SQL, [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'device_id' => $deviceId === '' ? null : $deviceId,
                    'request_id' => $requestId,
                    'employee_id' => $employeeId,
                ]);
            if ($updated !== 1) throw new InvalidArgumentException('The GPS location request is no longer pending.');
        });
    }

    public function requestRefresh(string $employeeCode, int $managerId): array
    {
        $employee = $this->resolveEmployee($employeeCode);
        if ($employee === null || empty($employee['ID'])) {
            throw new InvalidArgumentException('The employee code was not found.');
        }
        $employeeId = (int) $employee['ID'];
        $employeeCode = trim((string) $employee['EMP_CODE']);

        $requestId = $this->transaction(function () use ($employeeId, $employeeCode, $managerId): string {
            return $this->executeReturning(<<<'SQL'
                INSERT INTO SFM_EMP_GEO_LOGS (device_id, emp_id, emp_code, ason_date, event_type, latitude, longitude)
                VALUES (:device_id, :employee_id, :employee_code, SYSDATE, 'O', NULL, NULL)
                RETURNING id INTO :return_id
                SQL, [
                    'employee_id' => $employeeId,
                    'employee_code' => $employeeCode,
                    'device_id' => 'manager:' . $managerId,
                ], ':return_id');
        });

        return [
            'request_id' => (int) $requestId,
            'employee_id' => $employeeCode,
            'employee_code' => $employeeCode,
            'event_type' => 'on_demand',
            'event_code' => 'O',
            'status' => 'pending',
        ];
    }

    public function pendingRefreshRequests(int $employeeId): array
    {
        $rows = $this->fetchAll(<<<'SQL'
            SELECT r.id, r.emp_id,
                   TO_CHAR(r.ason_date, 'YYYY-MM-DD"T"HH24:MI:SS') AS requested_at
            FROM SFM_EMP_GEO_LOGS r
            WHERE r.emp_id = :employee_id AND r.event_type = 'O'
              AND r.latitude IS NULL
              AND r.longitude IS NULL
            ORDER BY r.ason_date ASC, r.id ASC
            SQL, ['employee_id' => $employeeId]);

        return ['requests' => array_map(static fn (array $row): array => [
            'request_id' => (int) $row['ID'],
            'employee_id' => (string) $row['EMP_ID'],
            'requested_at' => $row['REQUESTED_AT'],
        ], $rows)];
    }

    public function overview(string $employeeCode, ?string $date = null): array
    {
        $employee = $this->resolveEmployee($employeeCode);
        if ($employee === null || empty($employee['ID'])) {
            throw new InvalidArgumentException('The employee code was not found.');
        }
        $employeeId = (int) $employee['ID'];
        $employeeCode = trim((string) $employee['EMP_CODE']);
        $selectedDate = $date ?? date('Y-m-d');
        $rows = $this->fetchAll(<<<'SQL'
            SELECT id, emp_id, emp_code, event_type, latitude, longitude, device_id,
                   TO_CHAR(ason_date, 'YYYY-MM-DD"T"HH24:MI:SS') AS captured_at
            FROM SFM_EMP_GEO_LOGS
            WHERE emp_id = :employee_id
              AND TRUNC(ason_date) = TO_DATE(:selected_date, 'YYYY-MM-DD')
              AND latitude IS NOT NULL AND longitude IS NOT NULL
            ORDER BY ason_date ASC, id ASC
            SQL, [
                'employee_id' => $employeeId,
                'selected_date' => $selectedDate,
            ]);

        $events = array_map(fn (array $row): array => $this->mapRow($row), $rows);
        $latest = $events === [] ? null : $events[count($events) - 1];
        $login = $this->firstEvent($events, 'login');
        $periodic = array_values(array_filter($events, static fn (array $event): bool => $event['event_code'] === 'P'));
        $onDemand = array_values(array_filter($events, static fn (array $event): bool => $event['event_code'] === 'O'));

        return [
            'employee' => ['employee_id' => $employeeCode, 'employee_code' => $employeeCode],
            'date' => $selectedDate,
            'login_location' => $login,
            'latest_location' => $latest,
            'events' => $events,
            'periodic_locations' => $periodic,
            'on_demand_locations' => $onDemand,
            'path' => array_map(static fn (array $event): array => [
                'latitude' => $event['latitude'],
                'longitude' => $event['longitude'],
                'event_type' => $event['event_type'],
                'captured_at' => $event['captured_at'],
            ], $events),
        ];
    }

    private function resolveEmployee(string $identifier): ?array
    {
        $normalizedIdentifier = ltrim($identifier, '0');
        $normalizedIdentifier = $normalizedIdentifier === '' ? '0' : $normalizedIdentifier;
        $employee = $this->fetchOne(<<<'SQL'
            SELECT ID, EMP_CODE
            FROM (
                SELECT ID, EMP_CODE
                FROM SFM_EMPLOYEE_INFO
                WHERE STATUS = 'A'
                  AND (
                      EMP_CODE = :identifier
                      OR TO_CHAR(ID) = :identifier
                      OR LTRIM(EMP_CODE, '0') = :normalized_identifier
                  )
            )
            WHERE ROWNUM = 1
            SQL, [
                'identifier' => $identifier,
                'normalized_identifier' => $normalizedIdentifier,
            ]);
        if ($employee !== null) {
            return $employee;
        }

        return $this->fetchOne(<<<'SQL'
            SELECT ID, EMP_CODE
            FROM (
                SELECT emp_id AS ID, MAX(emp_code) AS EMP_CODE
                FROM SFM_EMP_GEO_LOGS
                WHERE emp_code = :identifier
                   OR TO_CHAR(emp_id) = :identifier
                   OR LTRIM(emp_code, '0') = :normalized_identifier
                GROUP BY emp_id
            )
            WHERE ROWNUM = 1
            SQL, [
                'identifier' => $identifier,
                'normalized_identifier' => $normalizedIdentifier,
            ]);
    }

    private function mapRow(array $row): array
    {
        return [
            'id' => (int) $row['ID'],
            'employee_id' => (string) $row['EMP_ID'],
            'employee_code' => $row['EMP_CODE'] ?? null,
            'event_code' => (string) $row['EVENT_TYPE'],
            'event_type' => $this->eventName((string) $row['EVENT_TYPE']),
            'latitude' => $row['LATITUDE'] === null ? null : (float) $row['LATITUDE'],
            'longitude' => $row['LONGITUDE'] === null ? null : (float) $row['LONGITUDE'],
            'device_id' => $row['DEVICE_ID'] ?? null,
            'captured_at' => $row['CAPTURED_AT'] ?? null,
        ];
    }

    public function syncIntervalMinutes(): int
    {
        $row = $this->fetchOne("SELECT SYS_VAL FROM SFM_SYS_PARAM WHERE SYS_LBL = 'geo_log' AND ROWNUM = 1");
        $value = (int) ($row['SYS_VAL'] ?? self::DEFAULT_INTERVAL_MINUTES);
        return $value > 0 && $value <= 1440 ? $value : self::DEFAULT_INTERVAL_MINUTES;
    }

    private function eventCode(mixed $value): string
    {
        $value = strtoupper(trim((string) $value));
        $code = match ($value) {
            'LOGIN', 'L' => 'L',
            'PERIODIC', 'P' => 'P',
            'ON_DEMAND', 'MANUAL_REFRESH', 'O' => 'O',
            default => '',
        };
        if (!in_array($code, self::EVENT_CODES, true)) throw new InvalidArgumentException('event_type must be login, periodic, or on_demand.');
        return $code;
    }

    private function eventName(string $code): string
    {
        return match ($code) {
            'L' => 'login',
            'P' => 'periodic',
            'O' => 'on_demand',
            default => 'unknown',
        };
    }

    private function firstEvent(array $events, string $eventType): ?array
    {
        foreach ($events as $event) if ($event['event_type'] === $eventType) return $event;
        return null;
    }

    private function coordinate(mixed $value, string $name, float $min, float $max): float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric((string) $value)) {
            throw new InvalidArgumentException($name . ' must be numeric.');
        }
        $number = (float) $value;
        if ($number < $min || $number > $max) throw new InvalidArgumentException($name . ' is outside the valid range.');
        return $number;
    }

    private function positiveId(mixed $value, string $name): ?int
    {
        if ($value === null || $value === '') return null;
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value) || (int) $value <= 0) {
            throw new InvalidArgumentException($name . ' must be a positive integer.');
        }
        return (int) $value;
    }
}
