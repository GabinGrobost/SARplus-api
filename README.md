# CartoFLU Interconnect API Server (PHP + Apache + PostgreSQL)

Serveur API compatible avec le contrat CartoFLU v1 (`POST /interconnect`) pour :

- `publish` : ingestion d'événements d'opérations,
- `list-active` : récupération des opérations actives distantes,
- idempotence via `dedupe_key` SHA-256,
- projection SQL `active_operations`.

## 1) Prérequis

- Apache + PHP 8.1+ (module `pdo_pgsql` activé)
- PostgreSQL 13+
- (Optionnel) MongoDB pour archivage secondaire, non requis pour v1

## 2) Structure

- `public/interconnect.php` : endpoint HTTP unique
- `src/ApiHandler.php` : validation, auth, routage `publish/list-active`
- `src/PostgresStore.php` : persistence événementielle + projection
- `sql/schema.sql` : DDL PostgreSQL
- `config/openapi.yaml` : contrat OpenAPI 3.0.3

## 3) Configuration (variables d'environnement)

```bash
export POSTGRES_HOST=127.0.0.1
export POSTGRES_PORT=5432
export POSTGRES_DB=cartoflu
export POSTGRES_USER=cartoflu
export POSTGRES_PASSWORD=cartoflu

# Optionnel : mode auth M2M simple (Bearer statique)
export INTERCONNECT_BEARER_TOKEN="change-me"

# Optionnel : limite payload (défaut 1 MiB)
export INTERCONNECT_MAX_BODY_BYTES=1048576
```

## 4) Initialisation base PostgreSQL

```bash
psql -h "$POSTGRES_HOST" -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f sql/schema.sql
```

## 5) Apache (VirtualHost minimal)

Pointer le `DocumentRoot` vers `public/` et router vers `interconnect.php`.

Exemple minimal (`/etc/apache2/sites-available/cartoflu.conf`) :

```apache
<VirtualHost *:80>
  ServerName cartoflu.local
  DocumentRoot /workspace/SARplus-map/public

  <Directory /workspace/SARplus-map/public>
    AllowOverride All
    Require all granted
  </Directory>

  DirectoryIndex interconnect.php
</VirtualHost>
```

## 6) Contrat API

### Endpoint

`POST /interconnect`

Headers recommandés :

- `Content-Type: application/json`
- `Accept: application/json`
- `Authorization: Bearer <token>` (si `INTERCONNECT_BEARER_TOKEN` défini)
- `X-Request-Id: <uuid>`

### `publish` — exemple

```json
{
  "action": "publish",
  "envelope": {
    "version": 1,
    "kind": "operation-interconnect",
    "app": "CartoFLU",
    "updatedAt": "2026-04-11T10:15:00.000Z",
    "entity": { "name": "ADRASEC 25", "departement": "25" },
    "source": { "path": "/", "mode": "connected", "syncSource": "operation-opened-immediate" },
    "payload": {
      "eventType": "operation-opened",
      "operation": { "ref": "2604110001", "name": "SATER Doubs", "type": "SATER" }
    }
  }
}
```

Réponse :

```json
{
  "ok": true,
  "requestId": "c5e53a66-1f18-4c62-bdb2-c3618e10d6d3",
  "ingested": true,
  "deduplicated": false,
  "eventKey": "ADRASEC 25|25|2604110001|operation-opened|2026-04-11T10:15:00.000Z"
}
```

### `list-active` — exemple

```json
{
  "action": "list-active",
  "envelope": {
    "version": 1,
    "kind": "operation-interconnect-query",
    "app": "CartoFLU",
    "updatedAt": "2026-04-11T10:16:00.000Z",
    "entity": { "name": "ADRASEC 25", "departement": "25" },
    "source": { "path": "/", "mode": "connected", "syncSource": "join-operation" },
    "payload": {
      "excludeEntity": "ADRASEC 25",
      "excludeDepartement": "25"
    }
  }
}
```

Réponse :

```json
{
  "ok": true,
  "requestId": "ba6a2ca6-f8fd-4d11-a7db-4cb68c43da4b",
  "operations": []
}
```

## 7) Règles appliquées côté serveur

- `action` ∈ `publish | list-active`
- `envelope.version` entier >= 1
- `envelope.updatedAt` RFC3339
- `entity.name` + `entity.departement` obligatoires
- `publish.payload.eventType` ∈ `operation-opened | op-active-duplicate | operation-closed`
- payload max par défaut : 1 MiB

## 8) Idempotence et cohérence

- Dédoublonnage : `sha256(entity|departement|operation_ref|event_type|updatedAt)`
- Événements append-only dans `interconnect_events`
- Projection LWW dans `active_operations` (status `active`/`closed`)

## 9) Vérification rapide locale

```bash
php -S 127.0.0.1:8080 -t public
```

Puis appeler :

```bash
curl -i -X POST http://127.0.0.1:8080/interconnect.php \
  -H 'Content-Type: application/json' \
  -d '{"action":"list-active","envelope":{"version":1,"app":"CartoFLU","updatedAt":"2026-04-11T10:16:00.000Z","entity":{"name":"ADRASEC 25","departement":"25"},"source":{},"payload":{"excludeEntity":"ADRASEC 25","excludeDepartement":"25"}}}'
```

## 10) Évolutions recommandées

- JWT RS256 + validation JWKS
- rate limiting (Apache / reverse proxy)
- traces OpenTelemetry
- cache Redis TTL court pour `list-active`
- worker asynchrone + bus d'événements (Kafka/NATS) pour scale-out
