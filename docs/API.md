# Extension API

These routes are same-origin Nextcloud application routes under `/apps/assinafy`. They are intended for the bundled interface, not third-party cross-origin clients.

All routes require an authenticated Nextcloud session. Send the Nextcloud `requesttoken` CSRF header with every JSON request. GET and DELETE requests have no body. Path placeholders are URL-encoded resource IDs. Only the read-only HTML page and the OAuth callback are exempt from the CSRF check. JSON writes use `Content-Type: application/json`. OAuth access and refresh tokens are never returned.

The document, signer, envelope, contract and webhook routes expect successful Assinafy responses in the form `{ "status": 200, "message": "", "data": ... }`. The extension checks that the status matches the HTTP response, removes the outer envelope and returns `data`. An unreadable or incomplete response returns `502 invalid_response`. Lists are wrapped in `items`. Assignment and envelope signing links are stripped. The app preserves compatible resource fields unless a route specifies a narrower response. An upstream refusal normally maps to `api_error` with its HTTP status and a fixed local message; `CreditCeilingExceeded` maps to `quote_changed` and prompts another price review. Upstream error text is not returned to the browser. Every Assinafy request sends the user's Nextcloud language as `Accept-Language`. Local messages are returned in English and translated by the interface.

Errors use:

```json
{
  "error": "stable_local_code",
  "message": "Actionable message"
}
```

`400` indicates invalid input, `401` a missing or expired connection, `403` an Assinafy permission/feature refusal, `404` a missing user-owned or Assinafy resource, `409` a changed state or quote, or `oauth_busy` while another request updates the same user's OAuth connection, `429` rate limiting, `502` an invalid upstream response, and `503` transport failure. Nextcloud's own per-user rate limit also answers `429`, with an empty JSON list instead of this object; the interface shows its own message in that case. `503 unreachable` means the server could not look up the Assinafy address while renewing the access token. Nothing was sent, so the refresh grant is kept for the next request.

### `GET /`

Renders the Nextcloud application HTML with the connection controls and Send, Documents, Envelopes, Contracts, and Webhooks work areas. The optional `error` query is restricted to the OAuth error codes listed below; unknown text is not displayed. It requires login but is exempt from CSRF because rendering is read-only.

## OAuth and state

### `POST /oauth/connect`

Request:

```json
{}
```

Response:

```json
{
  "url": "https://auth.assinafy.com.br/oauth/authorize?..."
}
```

The server creates a 10-minute OAuth attempt with a random state and S256 verifier. The authorization URL carries `client_id`, the absolute `redirect_uri`, `response_type=code`, the space-separated scopes listed below plus `offline_access`, `state`, `code_challenge`, `code_challenge_method=S256` and the discovered `resource`. The app reads issuer metadata at `https://auth.assinafy.com.br/.well-known/oauth-authorization-server` and resource metadata at `https://api.assinafy.com.br/.well-known/oauth-protected-resource`.

### `GET /oauth/callback`

Query parameters from Assinafy:

```text
state=<opaque>&code=<authorization-code>&iss=https%3A%2F%2Fauth.assinafy.com.br
```

On success, redirects to `/apps/assinafy/`. On refusal or validation failure, redirects with an `error` code: `access_denied`, `incomplete_response`, `invalid_oauth_response`, `oauth_exchange_failed`, `workspace_required`, `oauth_busy`, `transport_error`, `unreachable`, or `connection_failed`. The page shows the fixed message for a known code and ignores any other value. The app checks state, age and issuer, then submits the stored redirect URI, resource and verifier during exchange. The client ID that started the connection is stored with the grant and used for its exchange, refresh and revocation, even if an administrator changes the configured ID later. Exactly one workspace must be returned by `GET /v1/accounts`. If token exchange succeeds but account validation or local session storage fails, the unused refresh grant is revoked.

An authorization refusal can supply `error=access_denied` instead of a code. Any other authorization error becomes `connection_failed`. The browser receives a redirect without any OAuth parameters other than the local error code.

Server-side exchanges use form encoding. The following table lists field names only. These values never form part of a local JSON response.

| Operation | Outbound fields | Success fields consumed |
| --- | --- | --- |
| `POST /v1/oauth/token` with `grant_type=authorization_code` | `client_id`, `redirect_uri`, `code`, `code_verifier`, `resource` | Flat `access_token`, `refresh_token`, `token_type` (Bearer), positive integer `expires_in`, optional `scope` |
| `GET /v1/oauth/userinfo` | None | `sub`, `name`, `email` |
| `GET /v1/accounts` | None | One list item with `id` and `name` |
| `POST /v1/oauth/token` with `grant_type=refresh_token` | `client_id`, `refresh_token` | Same token fields, including a replacement refresh token |
| `POST /v1/oauth/revoke` | `client_id`, `token`, `token_type_hint=refresh_token` | No response data needed |

### `POST /oauth/disconnect`

Request:

```json
{}
```

Response:

```json
{
  "connected": false
}
```

Local OAuth state is deleted before best-effort refresh-token revocation.

### `GET /api/bootstrap`

Response when connected:

```json
{
  "configured": true,
  "connected": true,
  "account": {
    "name": "Example Workspace",
    "user": "Example User",
    "email": "user@example.invalid",
    "scopes": [
      "documents:read",
      "documents:write",
      "account:read",
      "webhooks:write",
      "openid",
      "profile",
      "email"
    ]
  }
}
```

Response when disconnected:

```json
{
  "configured": true,
  "connected": false,
  "account": null
}
```

## Nextcloud files and signing

### `GET /api/files?path=Contracts/2026`

Only folders and PDF files from the authenticated user's Nextcloud file tree are returned.

```json
{
  "items": [
    {
      "id": 42,
      "name": "Customer",
      "path": "Contracts/2026/Customer",
      "type": "folder",
      "size": 0,
      "mime": "httpd/unix-directory"
    },
    {
      "id": 84,
      "name": "Agreement.pdf",
      "path": "Contracts/2026/Agreement.pdf",
      "type": "file",
      "size": 245760,
      "mime": "application/pdf"
    }
  ]
}
```

### `POST /api/documents/prepare`

Request:

```json
{
  "fileId": 84,
  "title": "Service agreement"
}
```

The file ID must resolve to a PDF in the current user's tree and its size must be 1 byte–25 MB. A PDF available only through a share that forbids downloads returns `403 download_forbidden`. The server uploads it as multipart field `file` to `POST /v1/accounts/{accountId}/documents` without a team restriction. The title becomes the filename, here `Service agreement.pdf`. Slashes, backslashes, double quotes and control characters become `-`, and Assinafy may simplify other characters in the returned `name`. Titles accept 1–250 characters. The API accepts up to 2,000 pages.

Response is the Assinafy document object with signing-link fields omitted:

```json
{
  "resource": "document",
  "id": "66b2f0e1c3a4d5e6f7a8b9c0",
  "account_id": "d199996981dbd199996981db",
  "template_id": null,
  "team_id": null,
  "name": "Service agreement.pdf",
  "status": "metadata_processing",
  "artifacts": {
    "original": "https://api.assinafy.com.br/v1/documents/66b2f0e1c3a4d5e6f7a8b9c0/download/original"
  },
  "pages": [],
  "tags": [],
  "is_closed": false,
  "verification_code": null,
  "verification_url": null,
  "decline_reason": null,
  "declined_by": null,
  "created_at": "2026-10-31T12:00:00Z",
  "updated_at": "2026-10-31T12:00:00Z"
}
```

The upload includes `pages`. Rename responses can omit pages. Only an individual document read returns `has_contract` when known.

### Recipient payload

Single-document estimate and send routes accept 1–50 recipients with unique email addresses; envelopes accept 1–20:

```json
[
  {
    "name": "Example Signer",
    "email": "signer@example.invalid",
    "method": "email",
    "notification": "email",
    "phone": "",
    "taxId": "",
    "embedded": true
  },
  {
    "name": "WhatsApp Signer",
    "email": "whatsapp@example.invalid",
    "method": "whatsapp",
    "notification": "whatsapp",
    "phone": "+5511999999999",
    "taxId": ""
  },
  {
    "name": "Biometric Signer",
    "email": "biometric@example.invalid",
    "method": "biometric",
    "notification": "whatsapp",
    "phone": "+5511988888888",
    "taxId": "11144477735"
  },
  {
    "name": "Certificate Signer",
    "email": "certificate@example.invalid",
    "method": "certificate",
    "notification": "email",
    "phone": "",
    "taxId": "12.ABC.345/01DE-35"
  }
]
```

Mappings sent to Assinafy:

| Local method | `verification_method` | Allowed local `notification` | Additional requirement |
| --- | --- | --- | --- |
| `email` | `Email` | `email` | — |
| `whatsapp` | `Whatsapp` | `whatsapp` | Phone, 10 to 15 digits. A Brazilian area code and number typed without `+` is sent with `+55`; any other value is sent as `+` and its digits, so another country's number needs its country code |
| `biometric` | `IdDocumentFaceMatchBasic` | `email` or `whatsapp` | Valid CPF |
| `certificate` | `DigitalCertificate` | `email` or `whatsapp` | Valid CPF or CNPJ; ordered signing with co-signers |

The local notification values map to the single-entry Assinafy arrays `["Email"]` and `["Whatsapp"]`. When omitted, `notification` defaults to `whatsapp` for WhatsApp verification and `email` for every other method. A WhatsApp notification requires `phone`, regardless of verification method. CPF values are normalized to digits; CNPJ values are normalized to uppercase digits and letters. The final two CNPJ check digits must be numeric.

`embedded` defaults to `false`. It may be `true` only with `email` or `whatsapp` verification. Both estimates and sends include `"embedded": true` for an enabled recipient. The estimate checks plan support before a user confirms the send.

### `POST /api/documents/{documentId}/estimate`

Request:

```json
{
  "recipients": [
    {
      "name": "Example Signer",
      "email": "signer@example.invalid",
      "method": "email",
      "notification": "email",
      "phone": "",
      "taxId": "",
      "embedded": true
    }
  ],
  "ordered": false
}
```

The server first reads `GET /v1/documents/{documentId}` and requires an unassigned `metadata_ready` document. During upload or processing, `409 document_not_ready` lets the browser poll up to 20 times at two-second intervals. An assigned or otherwise unavailable PDF returns `409 document_unavailable` and stops polling.

For ordered requests, both price review and the final estimate include each recipient’s one-based `step`. Price review omits contact IDs and creates no contacts for a single PDF. The final estimate adds each contact `id`. This parallel example sends the following body to `POST /v1/documents/{documentId}/assignments/estimate-cost`.

```json
{
  "method": "virtual",
  "signers": [
    {
      "verification_method": "Email",
      "notification_methods": ["Email"],
      "embedded": true
    }
  ]
}
```

Response:

```json
{
  "estimate": {
    "documents": 1,
    "credits": 0,
    "needs_extra_document": true,
    "extra_document_cost": 1,
    "total_credits": 1,
    "breakdown": [],
    "document_balance": 0,
    "credit_balance": 5,
    "has_sufficient_resources": true,
    "blocking_reason": null,
    "message": null
  },
  "quoteId": "sha256-hex-value"
}
```

A billable line has the shape `{"code":"NotificationWhatsapp","name":"WhatsApp Notification","quantity":2,"cost":0.9,"unit_cost":0.45}`. Charges depend on the plan. The displayed price and credit ceiling both use `total_credits`. Invalid charge fields return `502 invalid_response`. A send with insufficient resources returns `409 insufficient_resources`.

`quoteId` is a server-generated SHA-256 identity over document consumption, all aggregate charges, extra-document use and charge, and sorted breakdown code/name/quantity/cost/unit cost. It is not an Assinafy credential or accepted-price token.

### `POST /api/documents/{documentId}/send`

Request:

```json
{
  "recipients": [
    {
      "name": "Example Signer",
      "email": "signer@example.invalid",
      "method": "email",
      "notification": "email",
      "phone": "",
      "taxId": "",
      "embedded": true
    }
  ],
  "ordered": true,
  "quoteId": "sha256-hex-value",
  "message": "Please review and sign.",
  "expiresInDays": 30,
  "contract": {
    "counterparty_name": "Example Company",
    "counterparty_taxpayer_id": "11222333000181",
    "start_date": "2026-11-01",
    "end_date": "2027-10-31",
    "value": 120000.5,
    "currency": "BRL",
    "auto_renew": true,
    "renewal_term_months": 12,
    "notice_period_days": 30
  }
}
```

The send checks that the PDF is ready, resolves the contacts, then repeats the estimate immediately before creation and checks `quoteId` plus `has_sufficient_resources`. It sends the accepted `total_credits` as `max_total_credits`, so Assinafy atomically refuses a higher charge. `CreditCeilingExceeded` becomes local `409 quote_changed`. Contacts are found by exact normalized email or created under `/accounts/{accountId}/signers`. Existing and newly created contacts must return the requested email and name and match any supplied phone/CPF/CNPJ. If contract terms are supplied for a document that already has them, the send stops with `409 contract_exists` before any contact or charge.

When `ordered` is false, all signers share an implicit signing step. Because Assinafy requires a `DigitalCertificate` signer to be alone in a step, a certificate signer may use parallel signing only when they are the sole recipient. With co-signers, `ordered` must be true.

The app searches `GET /v1/accounts/{accountId}/signers?search=signer%40example.invalid&per-page=50&page=1`. The search also matches parts of a name or email, so the app checks successive pages for an exact email before creating a contact. A repeated page means the results have ended. A missing contact is created with `POST /v1/accounts/{accountId}/signers`. For the email recipient above, the body is `{"full_name":"Example Signer","email":"signer@example.invalid"}`. Only WhatsApp notifications add `whatsapp_phone_number` in E.164 format. Only biometric or certificate verification adds the normalized `government_id`. The app uses the returned signer `id`. Conflicts return `409 contact_conflict`.

`ordered` defaults to false. The signing deadline is 1–365 days (default 30), and the optional message accepts up to 2,000 characters. Omit `contract` or send an empty array to skip tracking. Otherwise the app validates the terms before assignment and sends them without the wrapper to `PUT /v1/accounts/{accountId}/documents/{documentId}/contract` after assignment.

Upstream assignment payload for `POST /v1/documents/{documentId}/assignments`:

```json
{
  "method": "virtual",
  "signers": [
    {
      "id": "signer-resource-id",
      "verification_method": "Email",
      "notification_methods": ["Email"],
      "embedded": true,
      "step": 1
    }
  ],
  "message": "Please review and sign.",
  "expires_at": "2026-11-30T12:00:00+00:00",
  "max_total_credits": 1
}
```

Response:

```json
{
  "assignment": {
    "resource": "assignment",
    "id": "assignment-resource-id",
    "document_id": "66b2f0e1c3a4d5e6f7a8b9c0",
    "created_at": "2026-10-31T12:00:00Z",
    "sender_email": "sender@example.invalid",
    "method": "virtual",
    "expires_at": "2026-11-30T12:00:00Z",
    "message": "Please review and sign.",
    "signers": [
      {
        "id": "signer-resource-id",
        "full_name": "Example Signer",
        "email": "signer@example.invalid",
        "whatsapp_phone_number": null,
        "government_id": null,
        "has_accepted_terms": false,
        "language": null,
        "verification_method": "Email",
        "notification_methods": ["Email"],
        "step": 1,
        "notified": true,
        "identity_verification_status": null,
        "completed": false,
        "notification_history": []
      }
    ],
    "copy_receivers": [],
    "items": [],
    "summary": {"signer_count": 1, "completed_count": 0, "signers": []},
    "signing_urls": [
      {
        "signer_id": "signer-resource-id",
        "embedded": true
      }
    ]
  },
  "contract": {
    "resource": "document_contract",
    "document_id": "66b2f0e1c3a4d5e6f7a8b9c0",
    "status": "draft",
    "counterparty_name": "Example Company",
    "counterparty_taxpayer_id": "11222333000181",
    "value": 120000.5,
    "currency": "BRL",
    "start_date": "2026-11-01",
    "end_date": "2027-10-31",
    "auto_renew": true,
    "renewal_term_months": 12,
    "notice_period_days": 30,
    "term": 1,
    "owner_id": null,
    "metadata": null,
    "external_references": [],
    "created_at": "2026-10-31T12:00:00Z",
    "updated_at": "2026-10-31T12:00:00Z"
  },
  "contractError": null
}
```

A missing assignment or envelope ID or a mismatched assignment document ID returns `502 invalid_response`. Check the workspace before sending again. When assignment creation succeeds and the separate contract write fails, `assignment` remains populated, `contract` is `null`, and `contractError` contains a nonempty failure message.

### `GET /api/documents?search=agreement&status=pending_signature&page=1`

All filters are optional. The first page is page 1. Response for an embedded recipient awaiting signature:

```json
{
  "items": [
    {
      "id": "66b2f0e1c3a4d5e6f7a8b9c0",
      "account_id": "d199996981dbd199996981db",
      "template_id": null,
      "team_id": null,
      "name": "Service agreement.pdf",
      "status": "pending_signature",
      "artifacts": {
        "original": "https://api.assinafy.com.br/v1/documents/66b2f0e1c3a4d5e6f7a8b9c0/download/original"
      },
      "pages": [
        {
          "id": "page-id",
          "number": 1,
          "height": 2100,
          "width": 1275,
          "download_url": "https://api.assinafy.com.br/v1/documents/66b2f0e1c3a4d5e6f7a8b9c0/pages/page-id/download"
        }
      ],
      "tags": [],
      "is_closed": false,
      "verification_code": null,
      "verification_url": null,
      "decline_reason": null,
      "declined_by": null,
      "created_at": "2026-10-31T12:00:00Z",
      "updated_at": "2026-10-31T12:00:00Z",
      "assignment": {
        "resource": "assignment",
        "id": "assignment-resource-id",
        "document_id": "66b2f0e1c3a4d5e6f7a8b9c0",
        "created_at": "2026-10-31T12:00:00Z",
        "sender_email": "sender@example.invalid",
        "method": "virtual",
        "expires_at": "2026-11-30T12:00:00Z",
        "message": "Please review and sign.",
        "signers": [
          {
            "id": "signer-resource-id",
            "full_name": "Example Signer",
            "email": "signer@example.invalid",
            "whatsapp_phone_number": null,
            "government_id": null,
            "has_accepted_terms": false,
            "language": null,
            "verification_method": "Email",
            "notification_methods": [
              "Email"
            ],
            "step": 1,
            "notified": true,
            "identity_verification_status": null,
            "completed": false,
            "notification_history": []
          }
        ],
        "copy_receivers": [],
        "items": [],
        "summary": {
          "signer_count": 1,
          "completed_count": 0,
          "signers": []
        },
        "signing_urls": [
          {
            "signer_id": "signer-resource-id",
            "embedded": true
          }
        ]
      }
    }
  ]
}
```

The proxy fixes `sort=-updated_at` and `per-page=50`.

### `GET /api/documents/{documentId}/notification-history`

The request has no body or query parameters. It reads `GET /v1/documents/{documentId}/notification-history` with `documents:read`. An unsent document returns `{"items":[]}`. Each assigned recipient has a list of attempts, newest first. Join `signer_id` to the document’s `assignment.signers[].id` for the name and notification channel.

```json
{
  "items": [
    {
      "signer_id": "signer-resource-id",
      "notification_history": [
        {
          "event": "signature_request",
          "status": "delivered",
          "error_code": null,
          "error_message": null,
          "sent_at": "2026-12-01T12:00:00Z",
          "delivered_at": "2026-12-01T12:00:05Z",
          "opened_at": null,
          "failed_at": null
        }
      ]
    }
  ]
}
```

The status can be `sent`, `delivered`, `opened` or `failed`. Unobserved times are null. A failed attempt may include an error code and a localized explanation. An email client can open a message automatically, and a recipient can turn off read receipts. Use document and signer state to confirm a signature.

## Envelopes

The app sends 1–20 uploaded PDFs to the same 1–20 recipients in parallel, using virtual assignments. A certificate signer must be the sole recipient. Envelope estimation resolves or creates contacts because Assinafy requires their IDs. Upload each PDF through `POST /api/documents/prepare` first; all documents must be `metadata_ready` and unassigned. Duplicate document IDs (including case variants) and recipient emails are rejected before HTTP requests. The workspace must have the Envelopes feature.

### `POST /api/envelopes/estimate`

Request:

```json
{
  "name": "Agreement and annex",
  "documentIds": ["document-one", "document-two"],
  "recipients": [{"name": "Example Signer", "email": "signer@example.invalid", "method": "email", "notification": "email", "embedded": true}],
  "expiresInDays": 30
}
```

Names contain 1–255 characters without `<`. The deadline defaults to 30 days and accepts 1–365. No envelope is created by this operation. Response:

```json
{
  "estimate": {
    "documents": 1,
    "credits": 0,
    "needs_extra_document": true,
    "extra_document_cost": 1,
    "total_credits": 1,
    "breakdown": [],
    "document_balance": 0,
    "credit_balance": 5,
    "has_sufficient_resources": true,
    "blocking_reason": null,
    "message": null
  },
  "quoteId": "sha256-hex-value"
}
```

Upstream request to `POST /v1/accounts/{accountId}/envelopes/estimate-cost`:

```json
{
  "name": "Agreement and annex",
  "message": "",
  "signers": [{"id": "signer-id", "verification_method": "Email", "notification_methods": ["Email"], "embedded": true}],
  "documents": [
    {"id": "document-one", "method": "virtual", "signer_ids": ["signer-id"], "expires_at": "2026-12-24T12:00:00+00:00"},
    {"id": "document-two", "method": "virtual", "signer_ids": ["signer-id"], "expires_at": "2026-12-24T12:00:00+00:00"}
  ]
}
```

### `POST /api/envelopes/send`

Request uses the estimate fields plus the required `quoteId` and optional message (at most 2,000 characters):

```json
{
  "name": "Agreement and annex",
  "documentIds": ["document-one", "document-two"],
  "recipients": [{"name": "Example Signer", "email": "signer@example.invalid", "method": "email", "notification": "email", "embedded": true}],
  "expiresInDays": 30,
  "quoteId": "sha256-hex-value",
  "message": "Please review both PDFs."
}
```

The server re-estimates, checks the quote and resources, then posts the same upstream body with the message and `max_total_credits` to `/v1/accounts/{accountId}/envelopes`. It never retries an ambiguous creation. Success means creation succeeded; it does not guarantee notification delivery. Contract terms are not part of an envelope send.

Response is the Assinafy envelope object. Each entry has its own document status; an envelope has no aggregate status:

```json
{
  "resource": "envelope",
  "id": "envelope-id",
  "team_id": null,
  "name": "Agreement and annex",
  "message": "Please review both PDFs.",
  "documents": [
    {"id": "document-one", "position": 1, "name": "agreement.pdf", "status": "pending_signature", "artifacts": {"original": "https://api.assinafy.com.br/v1/documents/document-one/download/original"}, "signers": [{"id": "signer-id", "full_name": "Example Signer", "email": "signer@example.invalid", "whatsapp_phone_number": null, "completed": false, "signed_at": null}]},
    {"id": "document-two", "position": 2, "name": "annex.pdf", "status": "pending_signature", "artifacts": {"original": "https://api.assinafy.com.br/v1/documents/document-two/download/original"}, "signers": [{"id": "signer-id", "full_name": "Example Signer", "email": "signer@example.invalid", "whatsapp_phone_number": null, "completed": false, "signed_at": null}]}
  ],
  "counts": {"pending_signature": 2},
  "signing_urls": [{"signer_id": "signer-id", "embedded": true}],
  "created_at": "2026-11-24T12:00:00Z"
}
```

### `GET /api/envelopes?page=1`

Returns the most recent envelopes first, 20 per page. Listing artifacts contain only thumbnails. `counts` can be null when no documents remain. Read-only members may receive no `signing_urls`.

```json
{
  "items": [
    {
      "id": "envelope-id",
      "team_id": null,
      "name": "Agreement and annex",
      "message": "Please review both PDFs.",
      "documents": [
        {
          "id": "document-one",
          "position": 1,
          "name": "agreement.pdf",
          "status": "pending_signature",
          "artifacts": {
            "thumbnail": "https://api.assinafy.com.br/v1/documents/document-one/thumbnail"
          },
          "signers": [
            {
              "id": "signer-id",
              "full_name": "Example Signer",
              "email": "signer@example.invalid",
              "whatsapp_phone_number": null,
              "completed": false,
              "signed_at": null
            }
          ]
        },
        {
          "id": "document-two",
          "position": 2,
          "name": "annex.pdf",
          "status": "pending_signature",
          "artifacts": {
            "thumbnail": "https://api.assinafy.com.br/v1/documents/document-two/thumbnail"
          },
          "signers": [
            {
              "id": "signer-id",
              "full_name": "Example Signer",
              "email": "signer@example.invalid",
              "whatsapp_phone_number": null,
              "completed": false,
              "signed_at": null
            }
          ]
        }
      ],
      "counts": {
        "pending_signature": 2
      },
      "signing_urls": [
        {
          "signer_id": "signer-id",
          "embedded": true
        }
      ],
      "created_at": "2026-11-24T12:00:00Z"
    }
  ]
}
```

### `PUT /api/envelopes/{envelopeId}/cancel`

No request body. Cancels documents that can still be cancelled; completed documents remain unchanged. Safe to repeat. Response:

```json
[
  {"id": "document-one", "status": "rejected_by_user", "cancelled": true},
  {"id": "document-two", "status": "certificated", "cancelled": false}
]
```

### Embedded signing

Assinafy does not permit OAuth applications to manage embed origins. Before using this feature, an Assinafy workspace administrator must register the exact public Nextcloud origin (scheme, host, and optional port) outside this extension. The workspace plan must include Embed.

An email- or WhatsApp-verified recipient sent with `"embedded": true` has `embedded: true` in `signing_urls`. The local API removes `signing_url` and every `signing_urls[].url` from Assinafy responses. The Documents and Envelopes tables offer signing for an unfinished embedded recipient on a `pending_signature` document. An envelope uses the first such document for that signer. Only the newly created Embed session URL is returned to the browser.

### `POST /api/documents/{documentId}/signers/{signerId}/embed-session`

Request:

```json
{}
```

The server reads the document and requires a pending, open document with an unfinished signer (`completed: false`) marked as embedded in the current signing step. It then calls `POST /v1/documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/embed-sessions`. It accepts only a returned HTTPS URL on `https://app.assinafy.com.br`.

Response:

```json
{
  "url": "https://app.assinafy.com.br/embed/synthetic-session-token",
  "expires_at": "2026-12-02T12:05:00Z"
}
```

The bundled interface immediately loads `url` in an iframe. The token is single-use and must be opened within five minutes, so closing and reopening the signing view creates a new session. For an envelope, the session lists every document still waiting for that signer. The recipient still verifies with the code Assinafy sends through the selected notification channel. The local route returns `409 embed_unavailable` when the document is no longer pending, the signer has finished, or the current assignment has no embedded entry for this signer. Assinafy may return `403 PlanRestricted`, `409 already_signed`, `409 document_not_ready`, `409 document_unavailable`, `409 embed_origins_missing`, or `429` after 30 sessions for one signer in an hour.

## Contract lifecycle

Supported contract terms are `status`, `counterparty_name`, `counterparty_taxpayer_id`, `value`, `currency`, `start_date`, `end_date`, `auto_renew`, `renewal_term_months`, `notice_period_days`, `owner_id`, and `updated_at`. Empty editable values become `null`; `auto_renew` is always boolean. For creation, omit `updated_at`. An initially terminated contract needs an end date. An initially expired one needs a past end date in Brasília time. Edits can specify `draft` or `active`, subject to Assinafy lifecycle rules. An active contract cannot return to draft. Use termination to close a contract and renewal to reopen an expired one.

Counterparty names accept up to 255 plain-text characters. Use a valid CPF or CNPJ and calendar dates from year 1000 in `YYYY-MM-DD` format with end on or after start. Values range from 0 to 9,999,999,999,999.99 with at most two decimal places. Currency is a three-letter code. Renewal terms are 1–600 months and notice is 0–3,650 days. Owner IDs identify active workspace members. The app preserves metadata and external references by omitting them from writes. Every write, including renewal and termination, must return the requested `document_id` or the extension reports `502 invalid_response`. Refresh before attempting another change.

### `GET /api/contracts`

Accepted query parameters are `status`, `search`, `counterparty`, `end_date_from`, `end_date_to`, `ending_within_days`, `external_system`, `external_id`, `sort`, `page`, and `per-page`. Use one scalar value per filter. Separate multiple statuses with commas. Dates use `YYYY-MM-DD`. The `ending_within_days` range is 0–3650. Sort by `end_date` or `updated_at` with optional descending prefix `-`. The proxy adds `expand=document` and clamps `per-page` to 1–50 (default 25).

Response:

```json
{
  "items": [
    {
      "document_id": "66b2f0e1c3a4d5e6f7a8b9c0",
      "status": "active",
      "counterparty_name": "Example Company",
      "counterparty_taxpayer_id": "11222333000181",
      "value": 120000.5,
      "currency": "BRL",
      "start_date": "2026-11-01",
      "end_date": "2027-10-31",
      "auto_renew": true,
      "renewal_term_months": 12,
      "notice_period_days": 30,
      "term": 1,
      "owner_id": null,
      "metadata": null,
      "external_references": [],
      "document": {
        "id": "66b2f0e1c3a4d5e6f7a8b9c0",
        "name": "Service agreement.pdf",
        "status": "certificated"
      },
      "created_at": "2026-10-31T12:00:00Z",
      "updated_at": "2026-10-31T13:00:00Z"
    }
  ]
}
```

### `PUT /api/documents/{documentId}/contract`

Request wraps the partial Assinafy terms object:

```json
{
  "terms": {
    "counterparty_name": "Example Company",
    "counterparty_taxpayer_id": "11222333000181",
    "value": 125000,
    "currency": "BRL",
    "start_date": "2026-11-01",
    "end_date": "2027-10-31",
    "auto_renew": true,
    "renewal_term_months": 12,
    "notice_period_days": 0,
    "updated_at": "2026-10-31T13:00:00Z"
  }
}
```

`updated_at` is required for this standalone edit route; omission returns `400` with `error: "updated_at_required"` before any upstream write. Initial contract creation as part of the send flow does not require a timestamp. A stale `updated_at` returns `409` without changing terms. A successful edit returns the saved contract.

```json
{
  "resource": "document_contract",
  "document_id": "66b2f0e1c3a4d5e6f7a8b9c0",
  "status": "active",
  "counterparty_name": "Example Company",
  "counterparty_taxpayer_id": "11222333000181",
  "value": 125000,
  "currency": "BRL",
  "start_date": "2026-11-01",
  "end_date": "2027-10-31",
  "auto_renew": true,
  "renewal_term_months": 12,
  "notice_period_days": 0,
  "term": 1,
  "owner_id": null,
  "metadata": null,
  "external_references": [],
  "created_at": "2026-10-31T12:00:00Z",
  "updated_at": "2026-10-31T14:00:00Z"
}
```

### `POST /api/documents/{documentId}/contract/renew`

Request:

```json
{
  "term": 1,
  "updatedAt": "2026-10-31T13:00:00Z"
}
```

Upstream payload:

```json
{
  "term": 1,
  "updated_at": "2026-10-31T13:00:00Z"
}
```

Assinafy advances the current term and end date. A terminated contract cannot be renewed.

```json
{
  "resource": "document_contract",
  "document_id": "66b2f0e1c3a4d5e6f7a8b9c0",
  "status": "active",
  "counterparty_name": "Example Company",
  "counterparty_taxpayer_id": "11222333000181",
  "value": 125000,
  "currency": "BRL",
  "start_date": "2026-11-01",
  "end_date": "2028-10-31",
  "auto_renew": true,
  "renewal_term_months": 12,
  "notice_period_days": 0,
  "term": 2,
  "owner_id": null,
  "metadata": null,
  "external_references": [],
  "created_at": "2026-10-31T12:00:00Z",
  "updated_at": "2026-10-31T14:05:00Z"
}
```

`updatedAt` is required; omission returns `400` with `error: "updated_at_required"` before any upstream write. A stale value returns `409` without renewing the contract.

### `POST /api/documents/{documentId}/contract/terminate`

Request:

```json
{
  "reason": "Replaced by a new agreement",
  "updatedAt": "2026-10-31T13:00:00Z"
}
```

Upstream payload:

```json
{
  "reason": "Replaced by a new agreement",
  "updated_at": "2026-10-31T13:00:00Z"
}
```

The optional reason accepts up to 500 characters. Assinafy records it in the termination event. The response contains the contract.

```json
{
  "resource": "document_contract",
  "document_id": "66b2f0e1c3a4d5e6f7a8b9c0",
  "status": "terminated",
  "counterparty_name": "Example Company",
  "counterparty_taxpayer_id": "11222333000181",
  "value": 125000,
  "currency": "BRL",
  "start_date": "2026-11-01",
  "end_date": "2027-10-31",
  "auto_renew": true,
  "renewal_term_months": 12,
  "notice_period_days": 0,
  "term": 1,
  "owner_id": null,
  "metadata": null,
  "external_references": [],
  "created_at": "2026-10-31T12:00:00Z",
  "updated_at": "2026-10-31T14:10:00Z"
}
```

`updatedAt` is required; omission returns `400` with `error: "updated_at_required"` before any upstream write. A stale value returns `409` without terminating the contract.

## Webhooks

Endpoint and delivery routes use `/v1/accounts/{accountId}/webhooks`. The delivery list uses that path directly and retry adds `/{deliveryId}/retry`. Endpoint operations append the local suffix beginning with `/endpoints`. The catalog comes from `GET /v1/webhooks/event-types`.

### `GET /api/webhooks/event-types`

Response:

```json
{
  "items": [
    {
      "id": "document_ready",
      "description": "Triggered when the last signer completes the document."
    },
    {
      "id": "signer_signed_document",
      "description": "Triggered when a signer signs a document."
    }
  ]
}
```

The exact catalog is controlled by Assinafy and should be loaded before endpoint creation.

### `GET /api/webhooks/endpoints`

Response:

```json
{
  "items": [
    {
      "resource": "activity_event_subscription",
      "id": "65f1c2a9b3e4d5f60718293a4b5c6d7e",
      "name": "Contract system",
      "url": "https://hooks.example.invalid/assinafy",
      "email": "webhooks@example.invalid",
      "events": ["document_ready", "signer_signed_document"],
      "is_active": true,
      "is_held": false,
      "held_since": null,
      "signing_enabled": true,
      "created_at": "2026-10-31T12:00:00Z",
      "updated_at": "2026-10-31T12:00:00Z"
    }
  ]
}
```

### `POST /api/webhooks/endpoints`

Request:

```json
{
  "name": "Contract system",
  "url": "https://hooks.example.invalid/assinafy",
  "email": "webhooks@example.invalid",
  "events": ["document_ready", "signer_signed_document"],
  "isActive": true,
  "signingEnabled": true
}
```

Response is a complete endpoint object plus a one-time secret when signing is enabled:

```json
{
  "resource": "activity_event_subscription",
  "id": "65f1c2a9b3e4d5f60718293a4b5c6d7e",
  "name": "Contract system",
  "url": "https://hooks.example.invalid/assinafy",
  "email": "webhooks@example.invalid",
  "events": ["document_ready", "signer_signed_document"],
  "is_active": true,
  "is_held": false,
  "held_since": null,
  "signing_enabled": true,
  "secret": "whsec_base64example",
  "created_at": "2026-10-31T12:00:00Z",
  "updated_at": "2026-10-31T12:00:00Z"
}
```

The optional name accepts up to 255 plain-text characters. An empty name is omitted on create or edit. Supply 1–100 event codes. The app maps `isActive` and `signingEnabled` to `is_active` and `signing_enabled`, both true by default. The URL must be public HTTPS, contain no embedded credentials, and be at most 255 bytes. The local check rejects private/reserved IP literals; Assinafy also resolves hostnames and rejects non-public destinations.

### `PUT /api/webhooks/endpoints/{endpointId}`

Request wraps any non-empty partial change:

```json
{
  "changes": {
    "name": "Contract system v2",
    "url": "https://hooks.example.invalid/assinafy-v2",
    "email": "webhooks@example.invalid",
    "events": ["document_ready"],
    "is_active": true,
    "signing_enabled": true
  }
}
```

Response is the complete updated endpoint. If the request turns signing on and Assinafy creates a key, the response also includes the one-time `secret`. Sending `is_active: true` or resubmitting the URL of an active endpoint releases a delivery hold. The editor omits an unchanged URL and leaves activation to Pause and Resume.

```json
{
  "resource": "activity_event_subscription",
  "id": "65f1c2a9b3e4d5f60718293a4b5c6d7e",
  "name": "Contract system v2",
  "url": "https://hooks.example.invalid/assinafy-v2",
  "email": "webhooks@example.invalid",
  "events": [
    "document_ready"
  ],
  "is_active": true,
  "is_held": false,
  "held_since": null,
  "signing_enabled": true,
  "created_at": "2026-10-31T12:00:00Z",
  "updated_at": "2026-10-31T12:05:00Z"
}
```

### `DELETE /api/webhooks/endpoints/{endpointId}`

Response:

```json
{
  "deleted": true
}
```

### `POST /api/webhooks/endpoints/{endpointId}/secret/rotate`

Request:

```json
{}
```

Response:

```json
{
  "secret": "whsec_newbase64example"
}
```

The old secret stops working immediately.

### `POST /api/webhooks/endpoints/{endpointId}/test`

Send an empty JSON object to request one `webhook_test` delivery to the selected endpoint. This calls `POST /v1/accounts/{accountId}/webhooks/endpoints/{endpointId}/test` without a body. It requires `webhooks:write` and allows ten tests per user per ten minutes.

```json
{}
```

The response describes the manual attempt. Check `delivered` even when the HTTP status is 200.

```json
{
  "resource": "activity_dispatching_history",
  "id": "test-dispatch-id",
  "event": "webhook_test",
  "activity_id": 457,
  "endpoint_id": "65f1c2a9b3e4d5f60718293a4b5c6d7e",
  "endpoint": "https://hooks.example.invalid/assinafy",
  "payload": null,
  "delivered": true,
  "webhook_id": "test-delivery-id",
  "attempt": 1,
  "kind": "manual",
  "will_retry": false,
  "duration_ms": 84,
  "http_status": 204,
  "response_body": "",
  "error": null,
  "created_at": "2026-12-01T12:05:00Z",
  "updated_at": "2026-12-01T12:05:00Z"
}
```

A test works on paused or inactive endpoints and leaves the pause unchanged. It appears in delivery history. It cannot be selected as a subscription event. A missing dispatch ID or non-boolean `delivered` on a test or retry returns `502 invalid_response`. Tests also require the requested endpoint ID and the `webhook_test` event in the response.

### `GET /api/webhooks/deliveries`

Accepted query parameters are `endpoint_id`, `event`, `delivered` (`true` or `false`), `from` and `to` Unix timestamps, `page`, and `per-page` (clamped to 1–50).

Response:

```json
{
  "items": [
    {
      "resource": "activity_dispatching_history",
      "id": "a1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6",
      "event": "document_ready",
      "activity_id": 456,
      "endpoint_id": "65f1c2a9b3e4d5f60718293a4b5c6d7e",
      "endpoint": "https://hooks.example.invalid/assinafy",
      "payload": {},
      "delivered": false,
      "webhook_id": "9f86d081884c7d659a2feaa0c55ad015",
      "attempt": 2,
      "kind": "scheduled",
      "will_retry": true,
      "duration_ms": 184,
      "http_status": 503,
      "response_body": "unavailable",
      "error": null,
      "created_at": "2026-10-31T12:00:00Z",
      "updated_at": "2026-10-31T12:00:01Z"
    }
  ]
}
```

### `POST /api/webhooks/deliveries/{deliveryId}/retry`

Request:

```json
{}
```

The API attempts delivery immediately, even on hold. A successful retry lifts the hold. Check `delivered` even after HTTP 200. A deleted endpoint has a null `endpoint_id`. Assinafy returns `400` for a test delivery, an inactive endpoint or an event the endpoint no longer receives, so the interface offers no retry in those cases. The response is the new dispatch entry:

```json
{
  "resource": "activity_dispatching_history",
  "id": "new-dispatch-id",
  "activity_id": 456,
  "endpoint": "https://hooks.example.invalid/assinafy",
  "payload": null,
  "webhook_id": "9f86d081884c7d659a2feaa0c55ad015",
  "event": "document_ready",
  "endpoint_id": "65f1c2a9b3e4d5f60718293a4b5c6d7e",
  "delivered": true,
  "attempt": 1,
  "kind": "manual",
  "will_retry": false,
  "duration_ms": 121,
  "http_status": 204,
  "response_body": "",
  "error": null,
  "created_at": "2026-10-31T12:05:00Z",
  "updated_at": "2026-10-31T12:05:00Z"
}
```

## Administration

### `POST /settings`

This route requires a Nextcloud administrator.

Request:

```json
{
  "clientId": "public-client-id"
}
```

Response:

```json
{
  "saved": true
}
```

Client IDs accept 1–255 ASCII letters, digits, `.`, `_`, `~`, and `-`. Client secrets are not accepted or stored. An invalid ID returns `400` with `error: "invalid_client_id"`.
