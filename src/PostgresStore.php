<?php

declare(strict_types=1);

namespace CartoFLU\Interconnect;

use PDO;

final class PostgresStore
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO(
            Config::postgresDsn(),
            Config::postgresUser(),
            Config::postgresPassword(),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    public function insertEvent(array $event): bool
    {
        $sql = <<<'SQL'
            insert into interconnect_events (
              id,
              request_id,
              entity_name,
              departement,
              operation_ref,
              event_type,
              envelope_updated_at,
              dedupe_key,
              payload_json
            ) values (
              :id,
              :request_id,
              :entity_name,
              :departement,
              :operation_ref,
              :event_type,
              :envelope_updated_at,
              :dedupe_key,
              :payload_json::jsonb
            )
            on conflict (dedupe_key) do nothing
        SQL;

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            ':id' => $event['id'],
            ':request_id' => $event['request_id'],
            ':entity_name' => $event['entity_name'],
            ':departement' => $event['departement'],
            ':operation_ref' => $event['operation_ref'],
            ':event_type' => $event['event_type'],
            ':envelope_updated_at' => $event['envelope_updated_at'],
            ':dedupe_key' => $event['dedupe_key'],
            ':payload_json' => $event['payload_json'],
        ]);

        return $stmt->rowCount() > 0;
    }

    public function upsertProjection(array $projection): void
    {
        $sql = <<<'SQL'
            insert into active_operations (
              entity_name,
              departement,
              operation_ref,
              operation_name,
              operation_type,
              status,
              operation_json,
              last_snapshot_json,
              first_seen_at,
              updated_at
            ) values (
              :entity_name,
              :departement,
              :operation_ref,
              :operation_name,
              :operation_type,
              :status,
              :operation_json::jsonb,
              :last_snapshot_json::jsonb,
              :first_seen_at,
              :updated_at
            )
            on conflict (entity_name, departement, operation_ref)
            do update set
              operation_name = excluded.operation_name,
              operation_type = excluded.operation_type,
              status = excluded.status,
              operation_json = excluded.operation_json,
              last_snapshot_json = excluded.last_snapshot_json,
              updated_at = greatest(active_operations.updated_at, excluded.updated_at)
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':entity_name' => $projection['entity_name'],
            ':departement' => $projection['departement'],
            ':operation_ref' => $projection['operation_ref'],
            ':operation_name' => $projection['operation_name'],
            ':operation_type' => $projection['operation_type'],
            ':status' => $projection['status'],
            ':operation_json' => $projection['operation_json'],
            ':last_snapshot_json' => $projection['last_snapshot_json'],
            ':first_seen_at' => $projection['first_seen_at'],
            ':updated_at' => $projection['updated_at'],
        ]);
    }

    public function listActive(string $excludeEntity, string $excludeDepartement): array
    {
        $sql = <<<'SQL'
            select
              entity_name,
              departement,
              operation_ref,
              operation_name,
              operation_type,
              operation_json,
              updated_at
            from active_operations
            where status = 'active'
              and not (entity_name = :exclude_entity and departement = :exclude_departement)
            order by updated_at desc
            limit 500
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':exclude_entity' => $excludeEntity,
            ':exclude_departement' => $excludeDepartement,
        ]);

        $rows = $stmt->fetchAll();
        $result = [];

        foreach ($rows as $row) {
            $operation = json_decode((string) $row['operation_json'], true);

            $result[] = [
                'ref' => $row['operation_ref'],
                'name' => $row['operation_name'],
                'entityName' => $row['entity_name'],
                'departement' => $row['departement'],
                'updatedAt' => (new \DateTimeImmutable($row['updated_at']))->format(DATE_ATOM),
                'operation' => is_array($operation) ? $operation : null,
            ];
        }

        return $result;
    }
}
