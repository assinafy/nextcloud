# Assinafy for Nextcloud

*[Leia em português](README.md) · English*

Assinafy for Nextcloud sends PDF files stored in Nextcloud to the Assinafy API, supports invitation and embedded signing, tracks documents and contract terms, and manages outbound webhook endpoints. Each user connects one Assinafy workspace with OAuth 2.0 Authorization Code and PKCE; access and refresh tokens remain encrypted in that user's Nextcloud configuration.

## Requirements

- Nextcloud 31–35
- PHP 8.3, 8.4, or 8.5 with JSON, mbstring, and OpenSSL
- HTTPS on the Nextcloud server and on webhook destinations
- An Assinafy OAuth public client with the callback URL shown in Nextcloud Administration settings
- An Assinafy plan and member permissions that allow the requested signing, Embed, contract, and webhook operations

## Install

Once the app is listed in the Nextcloud App Store, install **Assinafy** from **Apps**. To install a release archive manually, extract it into a writable Nextcloud apps directory; the installed directory must be named `assinafy`.

```sh
cd /path/to/nextcloud/apps
tar -xzf assinafy-0.6.3.tar.gz
php /path/to/nextcloud/occ app:enable assinafy
```

Release archives are signed for the Nextcloud App Store and contain one top-level `assinafy/` directory.

## Configure OAuth

1. In Nextcloud, open **Administration settings → Assinafy**.
2. Copy the displayed callback URL.
3. Register a public OAuth client in Assinafy with that exact callback URL. Do not configure a client secret.
4. Grant these scopes: `documents:read`, `documents:write`, `account:read`, `webhooks:write`, `openid`, `profile`, `email`, and `offline_access`.
5. Paste the OAuth client ID into Nextcloud and save.

The integration discovers the authorization, token, revocation, and protected-resource endpoints. It accepts only the configured Assinafy issuer and HTTPS endpoints on the expected Assinafy origins.

## Complete workflow

1. Open **Assinafy** from the Nextcloud application navigation.
2. Select **Connect Assinafy**, authorize the fixed scope set, and choose exactly one Assinafy workspace.
3. In **Send**, browse the current user's Nextcloud files and select a PDF no larger than 25 MB.
4. Set the Assinafy document title and add 1–50 recipients.
5. Choose a verification path for each recipient:

   - **Email:** `Email` verification with email notification.
   - **WhatsApp:** `Whatsapp` verification with WhatsApp notification; enter a Brazilian number with area code (no country code needed), or include `+` and the country code to avoid ambiguity for international numbers.
   - **Biometric identity:** `IdDocumentFaceMatchBasic` verification; a valid CPF is required.
   - **A1 / A3 digital certificate:** `DigitalCertificate` verification; a valid CPF or CNPJ is required, including the alphanumeric CNPJ format.

   Email and WhatsApp verification use the matching notification channel. Biometric and digital-certificate verification may notify by email or WhatsApp; WhatsApp notification requires a valid phone number. For international numbers, include `+` and the country code to avoid ambiguity.

   For an Email- or WhatsApp-verified recipient, **Sign inside Nextcloud** marks them for embedded signing. An Assinafy workspace administrator must first register the exact public Nextcloud origin; the recipient still verifies with the code Assinafy sends.

6. Choose parallel signing or ordered signing. Ordered recipients receive a one-based `step`. A digital-certificate signer with co-signers requires ordered signing so each certificate signer is alone in a signing step.
7. Optionally add the recipient message, signing deadline, and contract lifecycle terms.
8. Select **Review price**. The app uploads the PDF, waits for processing and submits the chosen verification, notification, signing order and embedded signing options for a `virtual` assignment estimate.
9. Review total credits, balances, itemized charges, extra document use, and resource availability.
10. Select **Send for signature**. The server obtains a new estimate and rejects the send when any charge component changed or resources are insufficient.
11. To send several PDFs, select **Send several PDFs as an envelope**, enter its name, choose up to 20 PDFs and 20 recipients, then review and send. Recipients sign every selected PDF in parallel; certificate signing requires one recipient. Embedded Email/WhatsApp recipients can sign the whole envelope inside Nextcloud. Switching send modes clears the file selection. Price review can create missing contacts. Use **Envelopes** to track each document or cancel unsigned documents. Envelope sends do not include contract terms.
12. In **Documents**, check the signature status. Select **Notifications** to see each recipient’s delivery attempts and any failure reason. An opened invitation does not confirm a signature.
13. Use **Contracts** to search tracked terms, edit them, renew from the current term, or terminate with an optional reason. Every change requires the current `updated_at` precondition.
14. In **Webhooks**, create or edit an endpoint, choose events and save its secret. **Send test** checks the receiver even while paused. Check the delivery result. You can retry a failed delivery, pause or resume the endpoint, rotate its secret or delete it.
15. In **Documents** or **Envelopes**, open the action for an unfinished embedded recipient. Each action mints a single-use session and loads Assinafy in an iframe.
16. Select **Disconnect** to remove the current user’s connection and request revocation.

When webhook signing is enabled, store the returned `whsec_…` secret before leaving **Webhooks**. OAuth applications receive it only when Assinafy creates it or rotates it. Receivers must verify the Standard Webhooks headers against the unmodified request body and reject stale timestamps.

## Operation boundaries

- Price review uploads PDFs to the workspace without a team restriction. Check who can access that workspace first. The file picker uses Nextcloud's user-scoped file API. A file ID outside the authenticated user's file tree is rejected.
- Assinafy does not allow OAuth applications to manage embed origins. A workspace administrator registers the exact Nextcloud origin outside this extension; the extension can then mint short-lived sessions for recipients created as embedded.
- A send uses `method: "virtual"`; no signature fields are placed on the document.
- A1 and A3 are signer-side ICP-Brasil certificate media handled by the same `DigitalCertificate` method.
- Contact email conflicts, WhatsApp phone conflicts, and taxpayer-ID conflicts stop the send instead of changing an existing Assinafy contact silently.
- If signing succeeds but contract-term storage fails, the response reports the signing assignment and the separate contract error.
- The app re-estimates and sends `max_total_credits` to prevent a higher charge. The app never repeats an assignment creation on its own; a connection loss during creation can still leave the final result unknown. Check **Documents** before starting another request from the same source file.
- Disconnect removes the local encrypted grant before attempting token revocation.
- Deleting a Nextcloud user account removes that user's encrypted grant and attempts token revocation before deletion.

## Documentation

- [User guide](docs/USER.md)
- [Administration guide](docs/ADMIN.md)
- [Extension API](docs/API.md)
- [Development and release](docs/DEVELOPMENT.md)
- [Security policy](SECURITY.md)

The upstream references are the [Assinafy API](https://api.assinafy.com.br/v1/docs) and the [Nextcloud app developer guide](https://docs.nextcloud.com/server/stable/developer_manual/).

## Development

```sh
composer install
make check
```

`make check` runs syntax and style checks, the dependency-free and PHPUnit tests, Psalm against the Nextcloud OCP API, the JavaScript tests, and the metadata and translation checks. `make package` builds `build/assinafy-<version>.tar.gz` from the committed `HEAD` and signs it when the App Store key and certificate are present; see [Development and release](docs/DEVELOPMENT.md).

## License

MIT
