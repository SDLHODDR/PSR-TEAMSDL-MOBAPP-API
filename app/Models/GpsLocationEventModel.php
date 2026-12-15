<?php

declare(strict_types=1);

namespace App\Models;

use InvalidArgumentException;
use SDL\Framework\Database;
use SDL\Framework\Model;

final class GpsLocationEventModel extends Model
{
    private const EVENT_TYPES = [
        'login', 'manual_refresh', 'visit', 'scheduled', 'logout',
        'verification', 'pob_sob', 'field_work', 'non_field_work',
        'day_plan_view', 'day_plan_checklist',
    ];

    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    public function save(int $employeeId, array $input): array
    {
        $eventType = strtolower(trim((string) ($input['event_type'] ?? '')));
        if (!in_array($eventType, self::EVENT_TYPES, true)) {
            throw new InvalidArgumentException('event_type is not supported.');
        }

        $latitude = $this->coordinate($input['latitude'] ?? null, 'latitude', -90, 90);
        $longitude = $this->coordinate($input['longitude'] ?? null, 'longitude', -180, 180);
        $accuracy = $this->optionalNumber($input['accuracy_meters'] ?? null, 'accuracy_meters', 0, 100000);
        $deviceId = trim((string) ($input['device_id'] ?? ''));
        if (strlen($deviceId) > 255) throw new InvalidArgumentException('device_id must be no longer than 255 characters.');

        $customerId = $this->positiveId($input['customer_id'] ?? null, 'customer_id');
        if (in_array($eventType, ['visit', 'verification', 'pob_sob'], true) && $customerId === null) {
            throw new InvalidArgumentException('customer_id is required for this event_type.');
        }

        $requestId = $this->positiveId($input['request_id'] ?? null, 'request_id');
        if ($requestId !== null && $eventType !== 'manual_refresh') {
            throw new InvalidArgumentException('request_id is only supported for manual_refresh.');
        }

        if ($requestId !== null) {
            $this->completeRefresh($requestId, $employeeId, $latitude, $longitude, $accuracy);
        } else {
            $this->saveEvent($employeeId, $eventType, $latitude, $longitude, $customerId, $accuracy, $deviceId);
        }

        return [
            'employee_id' => (string) $employeeId,
            'location_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'event_type' => $eventType,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'customer_id' => $customerId,
            'recorded_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
        ];
    }

    private function saveEvent(
        int $employeeId,
        string $eventType,
        float $latitude,
        float $longitude,
        ?int $customerId,
        ?float $accuracy,
        string $deviceId,
    ): void {
        $this->transaction(function () use ($employeeId, $eventType, $latitude, $longitude, $customerId, $accuracy, $deviceId): void {
            $this->execute(<<<'SQL'
                INSERT INTO gps_location_events (
                    employee_id, location_date, event_type, latitude, longitude,
                    login_at, customer_id, visited_at, accuracy_meters, device_id, created_at
                ) VALUES (
                    :employee_id, TRUNC(SYSDATE), :event_type, :latitude, :longitude,
                    CASE WHEN :login_event = 1 THEN SYSDATE ELSE NULL END,
                    :customer_id,
                    CASE WHEN :visit_event = 1 THEN SYSDATE ELSE NULL END,
                    :accuracy_meters, :device_id, SYSDATE
                )
                SQL, [
                    'employee_id' => $employeeId,
                    'event_type' => $eventType,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'login_event' => $eventType === 'login' ? 1 : 0,
                    'customer_id' => $customerId,
                    'visit_event' => $eventType === 'visit' ? 1 : 0,
                    'accuracy_meters' => $accuracy,
                    'device_id' => $deviceId === '' ? null : $deviceId,
                ]);
        });
    }

    private function completeRefresh(
        int $requestId,
        int $employeeId,
        float $latitude,
        float $longitude,
        ?float $accuracy,
    ): void {
        $this->transaction(function () use ($requestId, $employeeId, $latitude, $longitude, $accuracy): void {
            $updated = $this->execute(<<<'SQL'
                UPDATE gps_location_events
                SET latitude = :latitude, longitude = :longitude,
                    accuracy_meters = :accuracy_meters, created_at = SYSDATE
                WHERE id = :request_id
                  AND employee_id = :employee_id
                  AND location_date = TRUNC(SYSDATE)
                  AND event_type = 'manual_refresh'
                  AND latitude IS NULL
                  AND longitude IS NULL
                SQL, [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'accuracy_meters' => $accuracy,
                    'request_id' => $requestId,
                    'employee_id' => $employeeId,
                ]);
            if ($updated !== 1) {
                throw new InvalidArgumentException('The GPS refresh request is no longer pending.');
            }
        });
    }

    /** Uses the same table as a lightweight request queue; coordinates remain null until the PSR responds. */
    public function requestRefresh(int $employeeId, int $managerId): array
    {
        $requestId = $this->transaction(function () use ($employeeId, $managerId): string {
            return $this->executeReturning(<<<'SQL'
                INSERT INTO gps_location_events (
                    employee_id, location_date, event_type,
                    latitude, longitude, device_id, created_at
                ) VALUES (
                    :employee_id, TRUNC(SYSDATE), 'manual_refresh',
                    NULL, NULL, :device_id, SYSDATE
                )
                RETURNING id INTO :return_id
                SQL, [
                    'employee_id' => $employeeId,
                    'device_id' => 'manager:' . $managerId,
                ], ':return_id');
        });

        return [
            'request_id' => (int) $requestId,
            'employee_id' => (string) $employeeId,
            'event_type' => 'manual_refresh',
            'status' => 'pending',
        ];
    }

    /** The PSR app polls this endpoint; a push provider is not required. */
    public function pendingRefreshRequests(int $employeeId): array
    {
        $rows = $this->fetchAll(<<<'SQL'
            SELECT r.id, r.employee_id,
                   TO_CHAR(r.created_at, 'YYYY-MM-DD"T"HH24:MI:SS') AS requested_at
            FROM gps_location_events r
            WHERE r.employee_id = :employee_id
              AND r.location_date = TRUNC(SYSDATE)
              AND r.event_type = 'manual_refresh'
              AND r.latitude IS NULL
              AND r.longitude IS NULL
            ORDER BY r.created_at ASC, r.id ASC
            SQL, ['employee_id' => $employeeId]);

        return ['requests' => array_map(static fn (array $row): array => [
            'request_id' => (int) $row['ID'],
            'employee_id' => (string) $row['EMPLOYEE_ID'],
            'requested_at' => $row['REQUESTED_AT'],
        ], $rows)];
    }

    public function todayOverview(int $employeeId): array
    {
        $rows = $this->fetchAll(<<<'SQL'
            SELECT id, employee_id,
                   TO_CHAR(location_date, 'YYYY-MM-DD') AS location_date,
                   event_type, latitude, longitude,
                   TO_CHAR(login_at, 'YYYY-MM-DD"T"HH24:MI:SS') AS login_at,
                   customer_id,
                   TO_CHAR(visited_at, 'YYYY-MM-DD"T"HH24:MI:SS') AS visited_at,
                   accuracy_meters, device_id,
                   TO_CHAR(created_at, 'YYYY-MM-DD"T"HH24:MI:SS') AS created_at
            FROM gps_location_events
            WHERE employee_id = :employee_id
              AND location_date = TRUNC(SYSDATE)
              AND latitude IS NOT NULL
              AND longitude IS NOT NULL
            ORDER BY created_at ASC, id ASC
            SQL, ['employee_id' => $employeeId]);

        $events = array_map(fn (array $row): array => $this->mapRow($row), $rows);
        $latest = $events === [] ? null : $events[count($events) - 1];
        $login = null;
        $visits = [];
        foreach ($events as $event) {
            if ($event['event_type'] === 'login' && $login === null) $login = $event;
            if ($event['customer_id'] !== null) $visits[] = $event;
        }

        return [
            'employee' => ['employee_id' => (string) $employeeId],
            'login_location' => $login,
            'latest_location' => $latest,
            'events' => $events,
            'visits' => $visits,
            'path' => array_map(static fn (array $event): array => [
                'latitude' => $event['latitude'],
                'longitude' => $event['longitude'],
                'event_type' => $event['event_type'],
                'captured_at' => $event['created_at'],
            ], $events),
        ];
    }

    private function mapRow(array $row): array
    {
        return [
            'id' => (int) $row['ID'],
            'employee_id' => (string) $row['EMPLOYEE_ID'],
            'location_date' => (string) $row['LOCATION_DATE'],
            'event_type' => (string) $row['EVENT_TYPE'],
            'latitude' => $row['LATITUDE'] === null ? null : (float) $row['LATITUDE'],
            'longitude' => $row['LONGITUDE'] === null ? null : (float) $row['LONGITUDE'],
            'login_at' => $row['LOGIN_AT'] ?? null,
            'customer_id' => $row['CUSTOMER_ID'] === null ? null : (int) $row['CUSTOMER_ID'],
            'visited_at' => $row['VISITED_AT'] ?? null,
            'accuracy_meters' => $row['ACCURACY_METERS'] === null ? null : (float) $row['ACCURACY_METERS'],
            'device_id' => $row['DEVICE_ID'] ?? null,
            'created_at' => $row['CREATED_AT'] ?? null,
        ];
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

    private function optionalNumber(mixed $value, string $name, float $min, float $max): ?float
    {
        if ($value === null || $value === '') return null;
        return $this->coordinate($value, $name, $min, $max);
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
