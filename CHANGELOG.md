# Changelog

All notable changes to this project are documented in this file. The format follows Keep a Changelog and the project uses Semantic Versioning.

## [0.6.3] - 2026-12-31

### Fixed

- A newly created contact must return the intended email address before a signature request is created.
- API refusals use fixed local messages instead of returning upstream error text. A credit ceiling refusal asks for another price review.
- Incomplete send and webhook creation requests reach application validation instead of failing during controller argument binding.

## [0.6.2] - 2026-12-29

### Fixed

- A connection survives a DNS outage on the Nextcloud server while its access token is being renewed.
- Reaching Nextcloud's request limit shows a message asking to try again later.
- When Assinafy no longer accepts a prepared PDF, the next price review uploads it again.
- A webhook signing secret that arrives while another tab is open is shown on return to **Webhooks**.
- Saving a webhook endpoint without changes closes the editor. A saved endpoint name can be changed but not left empty.
- An unavailable delivery history is reported in its own section and no longer hides the result of a saved webhook change.
- Opening folders in quick succession always shows the last one selected.
- The progress message disappears once the price is shown, and folder rows fill the file list.
- The Escape key closes the notification history and signing dialogs on Nextcloud 35.

## [0.6.1] - 2026-12-24

### Fixed

- Connecting, refreshing and disconnecting work on servers that keep file locks in the database, such as PostgreSQL servers without Redis.
- Changing the OAuth client ID no longer breaks existing connections. Deleting a Nextcloud user succeeds even when the Assinafy connection cannot be revoked.
- Error messages follow the user's Nextcloud language, and names show characters such as `&` correctly.
- PDFs from shares that forbid downloads cannot be uploaded. PDFs available through more than one share can be selected.
- Document titles are applied during upload, so preparation no longer fails while Assinafy processes the PDF.
- New contacts are checked against the requested phone and CPF or CNPJ before sending. The final price is confirmed after contacts are resolved.
- Initial contract terms no longer replace existing ones. A contract failure after a send always reports that the document was sent, and closing the contract section warns that its terms will not be sent.
- Webhook edits send only changed fields, repeated clicks no longer hide a new signing secret, and retry appears only for deliveries that Assinafy accepts.
- Endpoints remain available when the delivery history cannot be loaded. Failed page changes keep the current page.
- Contact search handles result counts that exactly fill a page.

## [0.6.0] - 2026-12-22

### Added

- The Documents tab shows notification history for each signer, including delivery times and failure reasons.
- Webhooks can send a test delivery to one endpoint and show its result without changing a delivery hold.

### Fixed

- Contact lookup checks additional search pages for an exact email before creating a new signer.
- Price estimates include signing order and embedded signing settings. Processing checks stop when a PDF can no longer be sent.
- Send controls remain reachable on smaller screens. Embedded signing requires an open document that still awaits the selected signer.
- Contract renewals, terminations and webhook changes check the returned resource before confirming success.
- Webhook names are optional. Endpoint lists omit signing secrets.
- OAuth rejects malformed workspace identities. Missing PDFs return a file-not-found response.
- Signed packages built on macOS exclude AppleDouble metadata.

## [0.5.2] - 2026-12-12

### Fixed

- Price review rejects incomplete charge data and shows the same total used for the credit ceiling. Sends require a confirmed assignment or envelope ID.
- Switching send modes clears the file selection. Embedded signing opens the first pending document that still needs the recipient’s signature.
- Contract creation checks closing dates before sending. Renewal uses the loaded term and excludes terminated contracts.
- Held webhook endpoints can be resumed explicitly. Manual retries report the actual delivery result, and leaving Webhooks clears the displayed secret.
- Interrupted OAuth refresh responses require reconnection to avoid reusing a rotated grant.

## [0.5.1] - 2026-12-08

### Fixed

- Work-area tabs support standard keyboard navigation and return to the Send panel after reconnection.
- Signing links are removed from local API responses; only a newly created Embed session URL reaches the browser.
- Release packaging uses an immutable offline signing image and builds the published archive from committed files plus the generated Nextcloud integrity signature.

## [0.5.0] - 2026-12-02

### Added

- Email- and WhatsApp-verified recipients can sign single documents and envelopes inside Nextcloud through short-lived Assinafy Embed sessions.

## [0.4.1] - 2026-12-01

### Fixed

- OAuth authorization requests only the document, account, webhook, and identity scopes used by the app and verifies the protected resource's authorization server.
- Contract renewal and termination require the current `updated_at` value before changing server state.
- Deselecting an envelope PDF discards its prepared Assinafy document ID.

## [0.4.0] - 2026-11-24

### Added

- Send up to 20 Nextcloud PDFs as an envelope to the same recipients, review the combined price, track each document, and cancel unsigned documents.

### Fixed

- PDF uploads use the complete Assinafy API URL.
- Document and envelope sends enforce the confirmed credit total with `max_total_credits`.
- Pending sends lock the form, and unsuccessful sends require a new price review.
- Late authorization failures preserve a newer OAuth session; cache-reload failures release the user lock.
- Duplicate recipients and malformed text or webhook event values are rejected before submission.
- Contract and webhook list page sizes respect the API's 50-item limit.

## [0.3.2] - 2026-11-17

### Fixed

- A Brazilian WhatsApp number typed with its area code and without the country code is sent with `+55`. It was sent with a bare `+` in front of the area code, so an existing Assinafy contact with that number stopped the send as a conflict. Other numbers are sent as before.

## [0.3.1] - 2026-11-05

### Fixed

- Deleting a Nextcloud user now removes local OAuth state and attempts token revocation.

## [0.3.0] - 2026-11-02

First public release.

### Added

- Send PDF files from the user's Nextcloud storage to Assinafy for signature with email, WhatsApp, biometric identity (CPF), or ICP-Brasil A1/A3 digital-certificate (CPF or CNPJ) verification, parallel or ordered signing, a message, and a deadline.
- Price review before sending; the server re-estimates immediately before a paid send and stops when any charge changed or resources are insufficient.
- Recent document status, contract lifecycle terms with editing, renewal, and termination, and webhook endpoint management with delivery history, retry, and signing-secret rotation.
- Per-user OAuth 2.0 connection with PKCE to exactly one Assinafy workspace. Tokens stay encrypted on the Nextcloud server, refresh tokens rotate, and concurrent requests share a single refresh.
- Nextcloud 31–35 on PHP 8.3–8.5, in English and Brazilian Portuguese.

## [0.2.0] - 2026-10-31

### Added

- Email or WhatsApp notification selection for biometric and digital-certificate signers.
- Alphanumeric CNPJ validation and normalization for contacts and contract terms.

### Fixed

- Biometric CPF requirements and digital-certificate signing-step validation now match the Assinafy assignment rules.
- OAuth completion, refresh, invalidation, and disconnect now serialize per user and revoke an unused rotating grant after a failed connection.
- Sensitive OAuth session storage uses `IUserConfig` on Nextcloud 32–35 and authenticated encryption through `IConfig` on Nextcloud 31, with migration on read.
- Standalone contract edits require the current `updated_at` timestamp, while optional terms are validated before assignment and initial creation remains timestamp-free.
- Invalid OAuth callbacks preserve the valid pending attempt, and ordered estimate payloads omit assignment-only signing steps.
- Non-public IPv6 webhook destinations are rejected before provider submission.
- Successful sends and changed quotes leave the send action disabled until a new workflow or estimate is available.
- Package archive names derive their version from the same committed metadata included in the archive.
- App metadata follows the App Store schema, which is enforced by the standard checks.

## [0.1.0] - 2026-10-31

### Added

- Nextcloud 31–35 application for sending user-owned PDF files through Assinafy.
- OAuth 2.0 Authorization Code with S256 PKCE, discovery, rotating refresh tokens, revocation, and encrypted per-user session storage.
- Email, WhatsApp, biometric identity, and digital-certificate signature methods with matching notification and recipient requirements.
- Cost estimation, resource checks, full quote identity validation, ordered signing, messages, and deadlines.
- Document listing and contract lifecycle term editing, renewal, and termination.
- Webhook event discovery, endpoint management, signing-secret rotation, delivery history, and manual retry.
- Responsive English interface and Brazilian Portuguese localization.
- Administration settings, automated checks, release packaging, and operator documentation.

[0.6.1]: https://github.com/assinafy/nextcloud/releases/tag/v0.6.1
[0.6.0]: https://github.com/assinafy/nextcloud/releases/tag/v0.6.0
[0.5.2]: https://github.com/assinafy/nextcloud/releases/tag/v0.5.2
[0.5.1]: https://github.com/assinafy/nextcloud/releases/tag/v0.5.1
[0.5.0]: https://github.com/assinafy/nextcloud/releases/tag/v0.5.0
[0.4.1]: https://github.com/assinafy/nextcloud/releases/tag/v0.4.1
[0.4.0]: https://github.com/assinafy/nextcloud/releases/tag/v0.4.0
[0.3.2]: https://github.com/assinafy/nextcloud/releases/tag/v0.3.2
[0.3.1]: https://github.com/assinafy/nextcloud/releases/tag/v0.3.1
[0.3.0]: https://github.com/assinafy/nextcloud/releases/tag/v0.3.0
[0.2.0]: https://github.com/assinafy/nextcloud/releases/tag/v0.2.0
[0.1.0]: https://github.com/assinafy/nextcloud/releases/tag/v0.1.0
