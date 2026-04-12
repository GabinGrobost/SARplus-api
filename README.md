# SARplus Interconnect API Server (PHP + Apache + PostgreSQL)

Serveur API compatible avec le contrat SARplus v1 (`POST https://api.sarplus.gnl-solution.fr/interconnect`) pour :

- `publish` : ingestion d'événements d'opérations,
- `list-active` : récupération des opérations actives distantes,
- idempotence via `dedupe_key` SHA-256,
- projection SQL `active_operations`.

## 1) Prérequis

- Apache + PHP 8.1+ (module `pdo_pgsql` activé)
- PostgreSQL 13+

## 2) Structure

- `public/interconnect.php` : endpoint HTTP unique
- `public/healthz.php` : endpoint de santé HTTP (`GET /healthz`)
- `src/ApiHandler.php` : validation, auth, routage `publish/list-active`
- `src/PostgresStore.php` : persistence événementielle + projection
- `sql/schema.sql` : DDL PostgreSQL
- `config/openapi.yaml` : contrat OpenAPI 3.0.3
- `docs/api-clients-developer-guide.md` : guide développeur pour implémenter un client API

## 3) Configuration (variables d'environnement)

```bash
export POSTGRES_HOST=127.0.0.1
export POSTGRES_PORT=5432
export POSTGRES_DB=sarplus
export POSTGRES_USER=sarplus
export POSTGRES_PASSWORD=sarplus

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

Exemple minimal (`/etc/apache2/sites-available/sarplus.conf`) :

```apache
<VirtualHost *:80>
  ServerName sarplus.local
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

`POST https://api.sarplus.gnl-solution.fr/interconnect`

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
    "app": "SARplus",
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
    "app": "SARplus",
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
curl -i -X POST https://api.sarplus.gnl-solution.fr/interconnect \
  -H 'Content-Type: application/json' \
  -d '{"action":"list-active","envelope":{"version":1,"app":"SARplus","updatedAt":"2026-04-11T10:16:00.000Z","entity":{"name":"ADRASEC 25","departement":"25"},"source":{},"payload":{"excludeEntity":"ADRASEC 25","excludeDepartement":"25"}}}'
```

## 10) Évolutions recommandées

- JWT RS256 + validation JWKS
- rate limiting (Apache / reverse proxy)
- traces OpenTelemetry
- cache Redis TTL court pour `list-active`
- worker asynchrone + bus d'événements (Kafka/NATS) pour scale-out

## 11) Déploiement Kubernetes (API + PostgreSQL)

Un manifest prêt à l'emploi est fourni : `k8s/sarplus-stack.yaml`.

URL publique cible: **https://api.sarplus.gnl-solution.fr**.

Il déploie :

- namespace `sarplus`
- API (`Deployment` + `Service`) avec sidecar `git-sync` pour suivre le dépôt en continu
- PostgreSQL (`Deployment` + `PVC` + `Service` + init schema)
- `Secret` et `ConfigMap` pour la configuration
- `Ingress` host `api.sarplus.gnl-solution.fr` (TLS secret `sarplus-api-tls`)


Le pod API utilise `git-sync` (toutes les 30s) et sert le code cloné depuis `GIT_SYNC_REPO` / `GIT_SYNC_BRANCH`.

Les probes Kubernetes (`readiness`/`liveness`) appellent `GET /healthz` pour éviter un échec systématique sur `/interconnect` (qui accepte uniquement `POST`).

### Déploiement

```bash
kubectl apply -f k8s/sarplus-stack.yaml
```

Si besoin, créez le secret TLS (ou laissez cert-manager le gérer) :

```bash
kubectl -n sarplus create secret tls sarplus-api-tls \
  --cert=/path/fullchain.pem \
  --key=/path/privkey.pem
```

### Vérification

```bash
kubectl -n sarplus get pods,svc,pvc
```

> Important: remplacer `GIT_SYNC_REPO` et `GIT_SYNC_BRANCH` par votre URL/branche Git cible avant déploiement.

### Repo privée : Deploy Key (recommandé avec git-sync)

Oui, l'utilisateur peut mettre une **Deploy Key** en place pour une repo privée, et c'est même la méthode la plus propre pour `git-sync`.

Ce que ça apporte :

- **Accès en lecture seule** au dépôt (principe du moindre privilège)
- **Pas de token personnel** à stocker dans le cluster
- **Isolation par dépôt** (une clé compromise n'ouvre pas tous les repos)
- **Rotation simple** (remplacement de la clé sans impacter les comptes humains)

Exemple de secret Kubernetes attendu (`git-sync-ssh`) :

```bash
kubectl -n sarplus create secret generic git-sync-ssh \
  --from-file=ssh=/path/to/id_ed25519 \
  --from-file=known_hosts=/path/to/known_hosts
```

Et configurez ensuite :

- `GIT_SYNC_REPO=git@github.com:your-org/SARplus-map.git`
- `GIT_SYNC_SSH=true`

Le manifest fourni monte ce secret de manière optionnelle sur `/etc/git-secret` pour le sidecar `git-sync`.
