<?php

declare(strict_types=1);

namespace CartoFLU\Interconnect;

use DateTimeImmutable;
use Exception;

final class ApiHandler
{
    private const ALLOWED_ACTIONS = ['publish', 'list-active'];
    private const ALLOWED_EVENT_TYPES = ['operation-opened', 'op-active-duplicate', 'operation-closed'];

    public function handle(): void
    {
        $requestId = $this->resolveRequestId();

        try {
            $this->assertMethod();
            $this->assertAuthorization();
            $payload = $this->readBody();
            $this->validatePayload($payload);

            if ($payload['action'] === 'publish') {
                $this->handlePublish($requestId, $payload);
                return;
            }

            $this->handleListActive($requestId, $payload);
        } catch (HttpException $e) {
            $this->respond($e->statusCode, [
                'ok' => false,
                'requestId' => $requestId,
                'error' => $e->getMessage(),
                'code' => $e->codeName,
            ]);
        } catch (Exception $e) {
            $this->respond(500, [
                'ok' => false,
                'requestId' => $requestId,
                'error' => 'Internal server error',
                'code' => 'internal_error',
            ]);
        }
    }

    private function assertMethod(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new HttpException(405, 'method_not_allowed', 'Only POST is supported.');
        }
    }

    private function assertAuthorization(): void
    {
        $expectedToken = Config::bearerToken();

        if ($expectedToken === null) {
            return;
        }

        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!str_starts_with($header, 'Bearer ')) {
            throw new HttpException(401, 'missing_token', 'Missing bearer token.');
        }

        $token = substr($header, 7);
        if (!hash_equals($expectedToken, $token)) {
            throw new HttpException(403, 'invalid_token', 'Invalid bearer token.');
        }
    }

    private function readBody(): array
    {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false) {
            throw new HttpException(400, 'body_read_error', 'Unable to read request body.');
        }

        if (strlen($rawBody) > Config::maxBodyBytes()) {
            throw new HttpException(413, 'payload_too_large', 'Payload too large.');
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            throw new HttpException(400, 'invalid_json', 'Invalid JSON body.');
        }

        return $data;
    }

    private function validatePayload(array $payload): void
    {
        if (!isset($payload['action']) || !in_array($payload['action'], self::ALLOWED_ACTIONS, true)) {
            throw new HttpException(400, 'invalid_action', 'action must be publish or list-active.');
        }

        if (!isset($payload['envelope']) || !is_array($payload['envelope'])) {
            throw new HttpException(400, 'invalid_envelope', 'envelope is required.');
        }

        $envelope = $payload['envelope'];

        if (!isset($envelope['version']) || !is_int($envelope['version']) || $envelope['version'] < 1) {
            throw new HttpException(400, 'invalid_version', 'envelope.version must be an integer >= 1.');
        }

        if (!isset($envelope['updatedAt']) || !$this->isRfc3339((string) $envelope['updatedAt'])) {
            throw new HttpException(400, 'invalid_updated_at', 'envelope.updatedAt must be RFC3339 date-time.');
        }

        if (!isset($envelope['entity']) || !is_array($envelope['entity'])) {
            throw new HttpException(400, 'invalid_entity', 'envelope.entity is required.');
        }

        $entityName = trim((string) ($envelope['entity']['name'] ?? ''));
        $departement = trim((string) ($envelope['entity']['departement'] ?? ''));

        if ($entityName === '' || $departement === '') {
            throw new HttpException(400, 'invalid_entity_fields', 'entity.name and entity.departement are required.');
        }

        if (!isset($envelope['payload']) || !is_array($envelope['payload'])) {
            throw new HttpException(400, 'invalid_payload', 'envelope.payload is required.');
        }

        if ($payload['action'] === 'publish') {
            $eventType = (string) ($envelope['payload']['eventType'] ?? '');
            if (!in_array($eventType, self::ALLOWED_EVENT_TYPES, true)) {
                throw new HttpException(400, 'invalid_event_type', 'Unsupported publish payload.eventType.');
            }
        }
    }

    private function handlePublish(string $requestId, array $payload): void
    {
        $envelope = $payload['envelope'];
        $entityName = (string) $envelope['entity']['name'];
        $departement = (string) $envelope['entity']['departement'];
        $operation = $envelope['payload']['operation'] ?? [];
        $operationRef = (string) ($operation['ref'] ?? '');
        $eventType = (string) ($envelope['payload']['eventType'] ?? '');
        $updatedAt = (string) $envelope['updatedAt'];

        $dedupeKey = hash('sha256', implode('|', [$entityName, $departement, $operationRef, $eventType, $updatedAt]));

        $store = new PostgresStore();
        $inserted = $store->insertEvent([
            'id' => $this->uuidV4(),
            'request_id' => $requestId,
            'entity_name' => $entityName,
            'departement' => $departement,
            'operation_ref' => $operationRef,
            'event_type' => $eventType,
            'envelope_updated_at' => $updatedAt,
            'dedupe_key' => $dedupeKey,
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if ($inserted) {
            $status = $eventType === 'operation-closed' ? 'closed' : 'active';

            $store->upsertProjection([
                'entity_name' => $entityName,
                'departement' => $departement,
                'operation_ref' => $operationRef,
                'operation_name' => (string) ($operation['name'] ?? null),
                'operation_type' => (string) ($operation['type'] ?? null),
                'status' => $status,
                'operation_json' => json_encode($operation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'last_snapshot_json' => json_encode($envelope['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'first_seen_at' => $updatedAt,
                'updated_at' => $updatedAt,
            ]);
        }

        $this->respond(200, [
            'ok' => true,
            'requestId' => $requestId,
            'ingested' => true,
            'deduplicated' => !$inserted,
            'eventKey' => implode('|', [$entityName, $departement, $operationRef, $eventType, $updatedAt]),
        ]);
    }

    private function handleListActive(string $requestId, array $payload): void
    {
        $queryPayload = $payload['envelope']['payload'];
        $excludeEntity = (string) ($queryPayload['excludeEntity'] ?? '');
        $excludeDepartement = (string) ($queryPayload['excludeDepartement'] ?? '');

        $store = new PostgresStore();
        $operations = $store->listActive($excludeEntity, $excludeDepartement);

        $this->respond(200, [
            'ok' => true,
            'requestId' => $requestId,
            'operations' => $operations,
        ]);
    }

    private function resolveRequestId(): string
    {
        $header = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
        if ($header !== '' && preg_match('/^[a-f0-9\-]{36}$/i', $header) === 1) {
            return strtolower($header);
        }

        return $this->uuidV4();
    }

    private function respond(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function isRfc3339(string $value): bool
    {
        try {
            new DateTimeImmutable($value);
            return str_contains($value, 'T');
        } catch (Exception) {
            return false;
        }
    }

    private function uuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
