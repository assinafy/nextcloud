# User guide

## Connect

Open **Assinafy** in Nextcloud and select **Connect Assinafy**. Complete authorization in Assinafy and select exactly one workspace. If the connection button is unavailable, a Nextcloud administrator must configure the OAuth client ID.

The connection belongs to the current Nextcloud user. Disconnecting one user does not change another user's connection.

## Send a PDF

1. Browse folders in **Send** and select a PDF. The file must be readable by your Nextcloud account and no larger than 25 MB.
2. Enter the document title.
3. Add 1–50 recipients. Every recipient needs a name and email address.
4. Choose a method:

   - **Email** sends the notification by email.
   - **WhatsApp** requires a valid phone number and sends the notification through WhatsApp. Brazilian numbers can use the area code without a country code; include `+` and the country code for international numbers to avoid ambiguity.
   - **Biometric identity** requires a valid CPF.
   - **A1 / A3 digital certificate** requires a valid CPF or CNPJ. Alphanumeric CNPJ values are supported.

   Email and WhatsApp verification always use their matching notification channel. For biometric and digital-certificate verification, choose email or WhatsApp notification. WhatsApp notification requires a valid phone number; include `+` and the country code for international numbers to avoid ambiguity.

   For an Email or WhatsApp recipient, select **Sign inside Nextcloud** when the recipient should use the embedded signing page. The workspace must have Embed enabled and an administrator must have registered this Nextcloud site's public origin in Assinafy.

5. Turn on ordered signing when each recipient must wait for the previous person. Ordered signing is required when a digital-certificate signer has any co-signers.
6. Add an optional message and choose a deadline from 1 to 365 days.
7. Optionally open **Track this document as a contract** and enter the contract terms.
8. Select **Review price**. This uploads the PDF to the workspace without restricting it to a team. Wait while Assinafy processes the PDF and checks your choices, including signing order and embedded signing.
9. Confirm the credits, document use, balances, and availability.
10. Select **Send for signature**.

Changing the file, title, recipient, method, or signing order clears the displayed estimate. A changed Assinafy price also returns the workflow to price review.

## Send an envelope

In **Send**, select **Send several PDFs as an envelope**. Select up to 20 PDFs across your Nextcloud folders, enter an envelope name, and add up to 20 recipients. The selected filenames stay visible above the picker. Switching between envelope and single-document modes clears the selection and prepared IDs. Every recipient signs every selected PDF in parallel; digital-certificate signing requires a single recipient. Set the common deadline and optional message, review the combined estimate, and send once. Price review uploads the PDFs and resolves or creates the Assinafy contacts; it does not create the envelope. Envelopes require the corresponding Assinafy plan feature.

Open **Envelopes** to page through sent envelopes and inspect each document's status. **Cancel envelope** cancels documents still open for signing and leaves completed documents unchanged. Contract terms are not included in envelope sends. An embedded Email or WhatsApp recipient can open one signing session for all envelope documents still waiting for them.

## Documents

Open **Documents** to search recent Assinafy documents or filter by status. The list displays the Assinafy document ID so support and API operations can refer to the same resource. For an unfinished embedded recipient, select **Open signing**. Assinafy sends that recipient's verification code through the configured email or WhatsApp channel. Closing and reopening creates a fresh single-use session.

Select **Notifications** on a sent document to see attempts by recipient, channel and event. The table shows when an invitation was sent, delivered, opened or failed. A dash means no information is available. Check the reason for a failed invitation before contacting the recipient. Email clients sometimes open messages automatically, and WhatsApp users can disable read receipts. Check the signature status separately.

## Contract lifecycle

Open **Contracts** to search by document name or status.

- **Edit** changes tracked terms and sends the version timestamp that was loaded. Assinafy refuses the write if another process changed the contract first.
- **Renew** requires the current term number and loaded version timestamp. Assinafy advances the end date using the stored renewal term and refuses a duplicate or concurrent renewal.
- **Terminate** requires the loaded version timestamp, changes the status to terminated, and may record a reason of up to 500 characters.

The app disables renewal for terminated contracts and when the end date or current term is unavailable. It disables termination for terminated contracts. Refresh the list to retrieve missing timestamps or terms.

The tracked fields are counterparty name and CPF/CNPJ, value and ISO currency, start and end dates, automatic renewal, renewal term, notice period, and current term/state returned by Assinafy.

## Webhooks

Open **Webhooks** to manage outbound event delivery.

1. Enter a public HTTPS URL, a contact email and one or more event types. A name is optional.
2. Keep **Sign webhook deliveries** enabled unless the receiver cannot verify Standard Webhooks signatures.
3. Select **Create endpoint**.
4. Copy and store the returned secret before leaving **Webhooks**. Leaving this tab clears the displayed secret.
5. Select **Send test** to send one test event to that receiver. Check the result in **Recent deliveries**. The test works on a paused endpoint and leaves it paused.

Pausing stops new deliveries. Resuming also releases an endpoint that Assinafy held after repeated failures. Rotating a secret disables the old secret immediately. A held endpoint appears as **Paused**. Editing its name or events leaves the hold in place. Changing its URL while active or selecting **Resume** releases it. A manual retry sends the event immediately and reports whether the new attempt succeeded. A successful retry lifts a delivery hold. Retry is unavailable for test deliveries, inactive or deleted endpoints, and events the endpoint no longer receives. Use **Send test** to repeat a test.

## Disconnect

Select **Disconnect** and confirm to remove the local connection. Existing documents, contacts, contracts and webhooks remain in Assinafy.

## Recover from errors

- **Document still processing:** wait and select **Review price** again.
- **Insufficient resources:** add credits or document allowance in Assinafy, then request a new estimate.
- **Contact conflict:** update the saved Assinafy contact so its name, phone, and CPF/CNPJ match the intended recipient.
- **Price changed:** review the replacement estimate before sending.
- **Session expired:** connect Assinafy again. Rotating refresh tokens are never replayed after an uncertain refresh result.
- **Assinafy could not be reached:** the Nextcloud server could not look up the Assinafy address and sent nothing. The connection is kept; try again once the server is back online.
- **Embedded signing unavailable:** ask a workspace administrator to confirm the Embed plan feature and the exact public Nextcloud origin in Assinafy, then verify that the recipient was sent as embedded.
- **Send result unknown after a connection loss:** check **Documents** or **Envelopes** before starting another send. Do not assume the assignment failed only because its response did not arrive.
