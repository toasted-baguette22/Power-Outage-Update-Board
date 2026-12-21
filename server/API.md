# Power Outage Update Board REST API

## Authentication

Send `Authorization: Bearer <JWT>` for protected endpoints. Registration and login responses return a two-hour token.

The API reads `PORT`, `MONGODB_URI`, `JWT_SECRET`, and `CLIENT_ORIGIN` from `server/.env`. See the [Assignment 3 setup guide](../README.md#local-setup) for local MongoDB and Atlas configuration.

## Search

`GET /api/outages?zone=north&status=active&service=electricity&q=campus&sort=newest`

- `zone`: `north`, `south`, `east`, `west`, or `central`
- `status`: `reported`, `verified`, `crew`, `restored`, or `active`
- `service`: `electricity`, `internet`, `water`, `street_lights`
- `sort`: `newest`, `longest`, or `confirmed`

## Create report

```json
{
  "zone": "north",
  "reporterName": "Muhammad Ahmad",
  "email": "ahmad@example.com",
  "severity": "partial",
  "description": "Power is out across two north-block buildings.",
  "startedAt": "2026-12-10T14:30:00Z",
  "services": ["electricity", "internet"]
}
```

## Utility-desk update

```json
{
  "status": "crew",
  "note": "Utility crew is at the substation.",
  "etrAt": "2026-12-10T18:30:00Z",
  "etrNote": "Estimate subject to inspection."
}
```

## Status codes

| Status | Meaning |
|---|---|
| `200` | Successful read or update |
| `201` | Report or account created |
| `204` | Report deleted |
| `400` | Malformed JSON |
| `401` | Missing/invalid login or authentication |
| `403` | Signed-in user lacks the required owner/desk role |
| `404` | Unknown endpoint or report |
| `409` | Duplicate report, email, or confirmation |
| `422` | Invalid field or status transition |
| `500` | Unexpected API/database error |

Errors use a JSON object with an `error` field. Validation errors may include a `fields` object; for example, `{ "error": { "code": "validation_failed", "message": "Please fix the highlighted fields.", "fields": { "description": "Path `description` is required." } } }`.
