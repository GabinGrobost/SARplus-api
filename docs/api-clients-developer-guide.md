# Documentation développeur — clients API SARplus Interconnect

Ce guide s’adresse aux équipes qui développent un **client API** vers l’endpoint `POST /interconnect`.

## 1. Endpoint et conventions

- **URL**: `https://api.sarplus.gnl-solution.fr/interconnect`
- **Méthode**: `POST`
- **Content-Type**: `application/json`
- **Réponse**: JSON

En-têtes recommandés:

- `Content-Type: application/json`
- `Accept: application/json`
- `X-Request-Id: <uuid-v4>`
- `Authorization: Bearer <token>` (si activé côté serveur)

## 2. Actions supportées

Le champ racine `action` doit valoir:

- `publish`: publie un événement d’opération
- `list-active`: récupère la liste des opérations actives

Le champ `envelope` est obligatoire pour les deux actions.

## 3. Schéma minimal de l’enveloppe

```json
{
  "action": "publish",
  "envelope": {
    "version": 1,
    "kind": "operation-interconnect",
    "app": "SARplus",
    "updatedAt": "2026-04-11T10:15:00.000Z",
    "entity": {
      "name": "ADRASEC 25",
      "departement": "25"
    },
    "source": {
      "path": "/",
      "mode": "connected",
      "syncSource": "operation-opened-immediate"
    },
    "payload": {}
  }
}
```

Contraintes importantes:

- `envelope.version` est un entier `>= 1`
- `envelope.updatedAt` est une date RFC3339/ISO-8601 valide
- `entity.name` et `entity.departement` sont requis
- taille payload par défaut côté serveur: **1 MiB**

## 4. Action `publish`

### 4.1 Exemple de requête

```json
{
  "action": "publish",
  "envelope": {
    "version": 1,
    "kind": "operation-interconnect",
    "app": "SARplus",
    "updatedAt": "2026-04-11T10:15:00.000Z",
    "entity": {
      "name": "ADRASEC 25",
      "departement": "25"
    },
    "source": {
      "path": "/",
      "mode": "connected",
      "syncSource": "operation-opened-immediate"
    },
    "payload": {
      "eventType": "operation-opened",
      "operation": {
        "ref": "2604110001",
        "name": "SATER Doubs",
        "type": "SATER"
      }
    }
  }
}
```

`payload.eventType` doit être l’un de:

- `operation-opened`
- `op-active-duplicate`
- `operation-closed`

### 4.2 Exemple de réponse

```json
{
  "ok": true,
  "requestId": "c5e53a66-1f18-4c62-bdb2-c3618e10d6d3",
  "ingested": true,
  "deduplicated": false,
  "eventKey": "ADRASEC 25|25|2604110001|operation-opened|2026-04-11T10:15:00.000Z"
}
```

## 5. Action `list-active`

### 5.1 Exemple de requête

```json
{
  "action": "list-active",
  "envelope": {
    "version": 1,
    "kind": "operation-interconnect-query",
    "app": "SARplus",
    "updatedAt": "2026-04-11T10:16:00.000Z",
    "entity": {
      "name": "ADRASEC 25",
      "departement": "25"
    },
    "source": {
      "path": "/",
      "mode": "connected",
      "syncSource": "join-operation"
    },
    "payload": {
      "excludeEntity": "ADRASEC 25",
      "excludeDepartement": "25"
    }
  }
}
```

### 5.2 Exemple de réponse

```json
{
  "ok": true,
  "requestId": "ba6a2ca6-f8fd-4d11-a7db-4cb68c43da4b",
  "operations": []
}
```

## 6. Gestion des erreurs côté client

Recommandations:

1. Générer un `X-Request-Id` par appel pour corrélation logs.
2. Traiter toute réponse non 2xx comme un échec applicatif.
3. Journaliser:
   - statut HTTP,
   - `requestId` retourné par l’API,
   - payload envoyé (en masquant les secrets).
4. Prévoir des retries exponentiels pour erreurs réseau/5xx.
5. Ne pas retry en boucle sur 4xx sans correction du payload.

## 7. Idempotence et retries

L’API applique un mécanisme d’idempotence serveur (`dedupe_key`) basé sur:

`entity|departement|operation_ref|event_type|updatedAt`

Bonnes pratiques client:

- réémettre **le même événement** avec les mêmes champs métiers en cas de retry,
- conserver un identifiant local de message pour éviter les doublons côté émetteur,
- ne pas modifier `updatedAt` lors d’un retry d’un même événement.

## 8. Exemples clients

### 8.1 cURL (`publish`)

```bash
curl -X POST 'https://api.sarplus.gnl-solution.fr/interconnect' \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -H 'X-Request-Id: 3d1e7d5b-01cb-47b3-8a30-e6ff23b66301' \
  -d '{
    "action":"publish",
    "envelope":{
      "version":1,
      "kind":"operation-interconnect",
      "app":"SARplus",
      "updatedAt":"2026-04-11T10:15:00.000Z",
      "entity":{"name":"ADRASEC 25","departement":"25"},
      "source":{"path":"/","mode":"connected","syncSource":"operation-opened-immediate"},
      "payload":{"eventType":"operation-opened","operation":{"ref":"2604110001","name":"SATER Doubs","type":"SATER"}}
    }
  }'
```

### 8.2 JavaScript (Node.js, `fetch` natif)

```js
const body = {
  action: "list-active",
  envelope: {
    version: 1,
    kind: "operation-interconnect-query",
    app: "SARplus",
    updatedAt: new Date().toISOString(),
    entity: { name: "ADRASEC 25", departement: "25" },
    source: { path: "/", mode: "connected", syncSource: "join-operation" },
    payload: { excludeEntity: "ADRASEC 25", excludeDepartement: "25" }
  }
};

const response = await fetch("https://api.sarplus.gnl-solution.fr/interconnect", {
  method: "POST",
  headers: {
    "Content-Type": "application/json",
    "Accept": "application/json",
    "X-Request-Id": crypto.randomUUID()
  },
  body: JSON.stringify(body)
});

const data = await response.json();
if (!response.ok) {
  throw new Error(`Erreur API ${response.status}: ${JSON.stringify(data)}`);
}

console.log(data);
```

### 8.3 Python (`requests`)

```python
import uuid
import requests

payload = {
    "action": "list-active",
    "envelope": {
        "version": 1,
        "kind": "operation-interconnect-query",
        "app": "SARplus",
        "updatedAt": "2026-04-11T10:16:00.000Z",
        "entity": {"name": "ADRASEC 25", "departement": "25"},
        "source": {"path": "/", "mode": "connected", "syncSource": "join-operation"},
        "payload": {"excludeEntity": "ADRASEC 25", "excludeDepartement": "25"}
    }
}

resp = requests.post(
    "https://api.sarplus.gnl-solution.fr/interconnect",
    headers={
        "Content-Type": "application/json",
        "Accept": "application/json",
        "X-Request-Id": str(uuid.uuid4()),
    },
    json=payload,
    timeout=10,
)
resp.raise_for_status()
print(resp.json())
```

## 9. Contrat formel

Pour validation stricte et génération de SDK, utilisez le contrat OpenAPI du dépôt:

- `config/openapi.yaml`

