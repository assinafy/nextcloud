<?php

declare(strict_types=1);

namespace OCA\Assinafy\Service;

use JsonException;
use OCA\Assinafy\Domain\ContractInput;
use OCA\Assinafy\Domain\Quote;
use OCA\Assinafy\Domain\Recipient;
use OCA\Assinafy\Domain\TaxId;
use OCA\Assinafy\Domain\WebhookInput;
use OCA\Assinafy\Exception\AssinafyException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Http\Client\IClientService;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

final class AssinafyClient
{
    public function __construct(
        private readonly OAuthService $oauth,
        private readonly IClientService $clients,
        private readonly ITimeFactory $timeFactory,
        private readonly IL10N $l10n,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return array<array-key, mixed> */
    public function prepare(File $file, string $title): array
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 250) {
            throw new AssinafyException('Document titles must contain 1 to 250 characters.');
        }
        // These characters would end the multipart filename or be read as a path.
        $filename = preg_replace('~[/\\\\"[:cntrl:]]~u', '-', $title) ?? $title;
        $document = $this->upload($file, str_ends_with(mb_strtolower($filename), '.pdf') ? $filename : $filename . '.pdf');
        $this->id($document);
        return $document;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{estimate: array<array-key, mixed>, quoteId: string}
     */
    public function estimate(string $documentId, array $input, bool $ordered): array
    {
        $recipients = $this->recipients($input, $ordered);
        $this->requireReadyDocument($documentId);
        $estimate = $this->assignmentEstimate($documentId, $this->signers($recipients, $ordered, resolveContacts: false));
        return ['estimate' => $estimate, 'quoteId' => Quote::fingerprint($estimate)];
    }

    /** @return array<array-key, mixed> */
    private function requireReadyDocument(string $documentId): array
    {
        $document = $this->request('GET', '/documents/' . rawurlencode($documentId));
        $status = $document['status'] ?? null;
        if (empty($document['assignment']) && in_array($status, ['uploading', 'uploaded', 'metadata_processing'], true)) {
            throw new AssinafyException('The document is still processing.', 409, 'document_not_ready');
        }
        if ($status !== 'metadata_ready' || !empty($document['assignment'])) {
            throw new AssinafyException('Check Documents. This PDF cannot be sent again.', 409, 'document_unavailable');
        }
        return $document;
    }

    /**
     * @param list<array<string, mixed>> $signers
     * @return array<array-key, mixed>
     */
    private function assignmentEstimate(string $documentId, array $signers): array
    {
        return $this->request('POST', '/documents/' . rawurlencode($documentId) . '/assignments/estimate-cost', json: [
            'method' => 'virtual',
            'signers' => $signers,
        ]);
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array<string, mixed> $contract
     * @return array<array-key, mixed>
     */
    public function send(
        string $documentId,
        array $input,
        bool $ordered,
        string $quoteId,
        string $message,
        int $expiresInDays,
        array $contract,
    ): array {
        if ($expiresInDays < 1 || $expiresInDays > 365) {
            throw new AssinafyException('The signing deadline must be 1 to 365 days.');
        }
        if (mb_strlen($message) > 2000) {
            throw new AssinafyException('The signing message must be at most 2,000 characters.');
        }
        $contractTerms = $contract === [] ? [] : ContractInput::initialTerms($contract, $this->timeFactory->getTime());
        $recipients = $this->recipients($input, $ordered);
        $document = $this->requireReadyDocument($documentId);
        if ($contractTerms !== [] && ($document['has_contract'] ?? false) === true) {
            throw new AssinafyException('This document already has contract terms. Edit them in Contracts.', 409, 'contract_exists');
        }
        // Contacts can take many requests, so price the assignment only once they are resolved.
        $signers = $this->signers($recipients, $ordered);
        $estimate = $this->assignmentEstimate($documentId, $signers);
        $this->checkQuote($estimate, $quoteId);

        $assignment = $this->request('POST', '/documents/' . rawurlencode($documentId) . '/assignments', json: [
            'method' => 'virtual',
            'signers' => $signers,
            'message' => trim($message),
            'max_total_credits' => $estimate['total_credits'],
            'expires_at' => gmdate('c', $this->timeFactory->getTime() + $expiresInDays * 86400),
        ], timeout: 180);

        $this->id($assignment);
        if (array_key_exists('document_id', $assignment) && $assignment['document_id'] !== $documentId) {
            throw new AssinafyException('Assinafy did not confirm the assigned document.', 502, 'invalid_response');
        }
        $result = ['assignment' => $assignment, 'contract' => null, 'contractError' => null];
        if ($contractTerms !== []) {
            try {
                $result['contract'] = $this->writeContract($documentId, $contractTerms);
            } catch (AssinafyException $error) {
                // The paid send already happened; report the separate CLM failure without implying it did not.
                $result['contractError'] = $error->getMessage();
            } catch (Throwable $error) {
                $this->logger->error('Contract terms failed unexpectedly after a send.', ['exception' => $error::class]);
                $result['contractError'] = 'The operation could not be completed.';
            }
        }
        return $result;
    }

    /** @return list<mixed> */
    public function documents(string $search, string $status, int $page): array
    {
        $query = ['search' => trim($search), 'sort' => '-updated_at', 'page' => max(1, $page), 'per-page' => 50];
        if ($status !== '') {
            $query['status'] = $status;
        }
        return $this->list($this->accountPath('/documents'), $query);
    }

    /** @return list<mixed> */
    public function notificationHistory(string $documentId): array
    {
        $history = $this->list('/documents/' . rawurlencode($documentId) . '/notification-history');
        foreach ($history as $recipient) {
            $entries = $recipient['notification_history'] ?? null;
            if (
                !is_string($recipient['signer_id'] ?? null) || $recipient['signer_id'] === ''
                || !is_array($entries) || !array_is_list($entries)
                || array_filter($entries, static fn (mixed $entry): bool => !is_string($entry['status'] ?? null))
            ) {
                throw new AssinafyException('Assinafy returned an invalid notification history.', 502, 'invalid_response');
            }
        }
        return $history;
    }

    /** @return list<mixed> */
    public function envelopes(int $page): array
    {
        return $this->list($this->accountPath('/envelopes'), ['page' => max(1, $page), 'per-page' => 20]);
    }

    /**
     * @param array<array-key, mixed> $documentIds
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    public function estimateEnvelope(string $name, array $documentIds, array $input, int $expiresInDays): array
    {
        $body = $this->envelopeBody($name, $documentIds, $input, '', $expiresInDays);
        $estimate = $this->request('POST', $this->accountPath('/envelopes/estimate-cost'), json: $body);
        return ['estimate' => $estimate, 'quoteId' => Quote::fingerprint($estimate)];
    }

    /**
     * @param array<array-key, mixed> $documentIds
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    public function sendEnvelope(string $name, array $documentIds, array $input, string $quoteId, string $message, int $expiresInDays): array
    {
        $body = $this->envelopeBody($name, $documentIds, $input, $message, $expiresInDays);
        $estimate = $this->request('POST', $this->accountPath('/envelopes/estimate-cost'), json: $body);
        $this->checkQuote($estimate, $quoteId);
        $body['max_total_credits'] = $estimate['total_credits'];
        $envelope = $this->request('POST', $this->accountPath('/envelopes'), json: $body, timeout: 180);
        $this->id($envelope);
        return $envelope;
    }

    /** @return array<array-key, mixed> */
    public function cancelEnvelope(string $envelopeId): array
    {
        return $this->request('PUT', $this->accountPath('/envelopes/' . rawurlencode($envelopeId) . '/cancel'));
    }

    /** @return array{url: string, expires_at?: string} */
    public function createEmbedSession(string $documentId, string $signerId): array
    {
        $document = $this->request('GET', '/documents/' . rawurlencode($documentId));
        $assignment = $document['assignment'] ?? null;
        if (
            ($document['status'] ?? null) !== 'pending_signature'
            || ($document['is_closed'] ?? false) === true
            || !is_array($assignment)
            || !is_array($assignment['signers'] ?? null)
            || !array_filter($assignment['signers'], static fn (mixed $signer): bool =>
                is_array($signer) && ($signer['id'] ?? null) === $signerId && ($signer['completed'] ?? null) === false)
        ) {
            throw new AssinafyException('This document is not awaiting this signature.', 409, 'embed_unavailable');
        }
        $assignmentId = $this->id($assignment);
        $signingUrls = $assignment['signing_urls'] ?? [];
        if (!is_array($signingUrls)) {
            throw new AssinafyException('Assinafy returned an invalid assignment.', 502, 'invalid_response');
        }
        $embedded = array_filter($signingUrls, static fn (mixed $link): bool =>
            is_array($link) && ($link['signer_id'] ?? null) === $signerId && ($link['embedded'] ?? false) === true);
        if (!$embedded) {
            throw new AssinafyException('This recipient is not enabled for embedded signing.', 409, 'embed_unavailable');
        }

        $session = $this->request(
            'POST',
            '/documents/' . rawurlencode($documentId) . '/assignments/' . rawurlencode($assignmentId)
                . '/signers/' . rawurlencode($signerId) . '/embed-sessions',
        );
        $url = $session['url'] ?? null;
        $expiresAt = $session['expires_at'] ?? null;
        if (!is_string($url) || OAuthService::origin($url) !== OAuthService::APP_ORIGIN || ($expiresAt !== null && !is_string($expiresAt))) {
            throw new AssinafyException('Assinafy returned an invalid embedded signing URL.', 502, 'invalid_response');
        }
        return ['url' => $url] + ($expiresAt === null ? [] : ['expires_at' => $expiresAt]);
    }

    /** @param array<array-key, mixed> $estimate */
    private function checkQuote(array $estimate, string $quoteId): void
    {
        if (!hash_equals(Quote::fingerprint($estimate), $quoteId)) {
            throw new AssinafyException('The Assinafy price changed. Review the new estimate before sending.', 409, 'quote_changed');
        }
        if ($estimate['has_sufficient_resources'] !== true) {
            throw new AssinafyException('The Assinafy workspace has insufficient resources.', 409, 'insufficient_resources');
        }
    }

    /**
     * @param array<array-key, mixed> $documentIds
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    private function envelopeBody(string $name, array $documentIds, array $input, string $message, int $expiresInDays): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255 || str_contains($name, '<')) {
            throw new AssinafyException('Envelope names must contain 1 to 255 plain-text characters.');
        }
        if (!array_is_list($documentIds) || count($documentIds) < 1 || count($documentIds) > 20) {
            throw new AssinafyException('Choose between 1 and 20 documents for an envelope.');
        }
        foreach ($documentIds as $id) {
            if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $id) !== 1) {
                throw new AssinafyException('An envelope document ID is invalid.');
            }
        }
        if (count(array_unique(array_map('strtolower', $documentIds))) !== count($documentIds)) {
            throw new AssinafyException('Each envelope document must appear only once.');
        }
        if (count($input) > 20) {
            throw new AssinafyException('An envelope supports at most 20 recipients.');
        }
        $recipients = $this->recipients($input, false);
        if ($expiresInDays < 1 || $expiresInDays > 365 || mb_strlen($message) > 2000) {
            throw new AssinafyException('Use a deadline of 1 to 365 days and a message of at most 2,000 characters.');
        }
        foreach ($documentIds as $id) {
            $this->requireReadyDocument($id);
        }
        $signers = $this->signers($recipients, false);
        $expiresAt = gmdate('c', $this->timeFactory->getTime() + $expiresInDays * 86400);
        $signerIds = array_column($signers, 'id');
        return [
            'name' => $name,
            'message' => trim($message),
            'signers' => $signers,
            'documents' => array_map(static fn (string $id): array => [
                'id' => $id,
                'method' => 'virtual',
                'signer_ids' => $signerIds,
                'expires_at' => $expiresAt,
            ], $documentIds),
        ];
    }

    /** @return list<mixed> */
    public function contracts(array $filters): array
    {
        $allowed = array_intersect_key($filters, array_flip([
            'status',
            'search',
            'counterparty',
            'end_date_from',
            'end_date_to',
            'ending_within_days',
            'external_system',
            'external_id',
            'sort',
            'page',
            'per-page',
        ]));
        $allowed['expand'] = 'document';
        $allowed = $this->pageFilters($allowed, 25);
        return $this->list($this->accountPath('/contracts'), $allowed);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<array-key, mixed>
     */
    public function saveContract(string $documentId, array $input): array
    {
        $terms = ContractInput::sanitize($input);
        if (!isset($terms['updated_at'])) {
            throw new AssinafyException('Contract edits require the current update timestamp.', 400, 'updated_at_required');
        }
        if (in_array($terms['status'] ?? null, ['expired', 'terminated'], true)) {
            throw new AssinafyException('Only draft and active statuses can be set when editing contract terms.');
        }
        return $this->writeContract($documentId, $terms);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<array-key, mixed>
     */
    public function renewContract(string $documentId, array $input): array
    {
        $body = [];
        if (isset($input['term']) && (is_int($input['term']) || is_string($input['term']) && ctype_digit($input['term'])) && (int) $input['term'] >= 1) {
            $body['term'] = (int) $input['term'];
        } else {
            throw new AssinafyException('Renewal requires the current contract term.');
        }
        if (!isset($input['updated_at']) || $input['updated_at'] === '') {
            throw new AssinafyException('Contract renewals require the current update timestamp.', 400, 'updated_at_required');
        }
        $body += ContractInput::sanitize(['updated_at' => $input['updated_at']]);
        return $this->writeContract($documentId, $body, '/renew');
    }

    /**
     * @param array<string, mixed> $input
     * @return array<array-key, mixed>
     */
    public function terminateContract(string $documentId, array $input): array
    {
        if (isset($input['reason']) && !is_string($input['reason'])) {
            throw new AssinafyException('Termination reasons must be strings.');
        }
        $reason = trim($input['reason'] ?? '');
        if (mb_strlen($reason) > 500) {
            throw new AssinafyException('Termination reasons must be at most 500 characters.');
        }
        $body = $reason === '' ? [] : ['reason' => $reason];
        if (!isset($input['updated_at']) || $input['updated_at'] === '') {
            throw new AssinafyException('Contract terminations require the current update timestamp.', 400, 'updated_at_required');
        }
        $body += ContractInput::sanitize(['updated_at' => $input['updated_at']]);
        return $this->writeContract($documentId, $body, '/terminate');
    }

    /** @return list<mixed> */
    public function webhookEventTypes(): array
    {
        return $this->list('/webhooks/event-types');
    }

    /** @return list<mixed> */
    public function webhookEndpoints(): array
    {
        $endpoints = $this->list($this->accountPath('/webhooks/endpoints'));
        foreach ($endpoints as $index => $endpoint) {
            if (is_array($endpoint)) {
                unset($endpoints[$index]['secret']);
            }
        }
        return $endpoints;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<array-key, mixed>
     */
    public function createWebhookEndpoint(array $input): array
    {
        $endpoint = $this->request('POST', $this->accountPath('/webhooks/endpoints'), json: WebhookInput::sanitize($input));
        $this->id($endpoint);
        return $endpoint;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<array-key, mixed>
     */
    public function updateWebhookEndpoint(string $endpointId, array $input): array
    {
        $path = $this->accountPath('/webhooks/endpoints/' . rawurlencode($endpointId));
        $endpoint = $this->request('PUT', $path, json: WebhookInput::sanitize($input, true));
        if (($endpoint['id'] ?? null) !== $endpointId) {
            throw new AssinafyException('Assinafy did not confirm the webhook endpoint.', 502, 'invalid_response');
        }
        return $endpoint;
    }

    public function deleteWebhookEndpoint(string $endpointId): void
    {
        $this->request('DELETE', $this->accountPath('/webhooks/endpoints/' . rawurlencode($endpointId)));
    }

    public function rotateWebhookSecret(string $endpointId): string
    {
        $data = $this->request('POST', $this->accountPath('/webhooks/endpoints/' . rawurlencode($endpointId) . '/secret/rotate'));
        $secret = $data['secret'] ?? null;
        if (!is_string($secret) || !str_starts_with($secret, 'whsec_')) {
            throw new AssinafyException('Assinafy did not return the new webhook secret.', 502, 'invalid_response');
        }
        return $secret;
    }

    /** @return list<mixed> */
    public function webhookDeliveries(array $filters): array
    {
        $allowed = array_intersect_key($filters, array_flip(['endpoint_id', 'event', 'delivered', 'from', 'to', 'page', 'per-page']));
        return $this->list($this->accountPath('/webhooks'), $this->pageFilters($allowed, 20));
    }

    /** @return array<string, scalar|null> */
    private function pageFilters(array $filters, int $defaultSize): array
    {
        foreach ($filters as $value) {
            if ($value !== null && !is_scalar($value)) {
                throw new AssinafyException('Use one value per filter.');
            }
        }
        $filters['page'] = max(1, (int) ($filters['page'] ?? 1));
        $filters['per-page'] = min(50, max(1, (int) ($filters['per-page'] ?? $defaultSize)));
        return $filters;
    }

    /** @return array<array-key, mixed> */
    public function retryWebhookDelivery(string $deliveryId): array
    {
        return $this->dispatchWebhook('/webhooks/' . rawurlencode($deliveryId) . '/retry');
    }

    /** @return array<array-key, mixed> */
    public function testWebhookEndpoint(string $endpointId): array
    {
        $attempt = $this->dispatchWebhook('/webhooks/endpoints/' . rawurlencode($endpointId) . '/test');
        if (($attempt['event'] ?? null) !== 'webhook_test' || ($attempt['endpoint_id'] ?? null) !== $endpointId) {
            throw new AssinafyException('Assinafy did not confirm the test delivery.', 502, 'invalid_response');
        }
        return $attempt;
    }

    /** @return array<array-key, mixed> */
    private function dispatchWebhook(string $path): array
    {
        $attempt = $this->request('POST', $this->accountPath($path));
        $this->id($attempt);
        if (!is_bool($attempt['delivered'] ?? null)) {
            throw new AssinafyException('Assinafy did not confirm the delivery result.', 502, 'invalid_response');
        }
        return $attempt;
    }

    /**
     * @param array<string, mixed> $terms
     * @return array<array-key, mixed>
     */
    private function writeContract(string $documentId, array $terms, string $action = ''): array
    {
        $path = $this->accountPath('/documents/' . rawurlencode($documentId) . '/contract' . $action);
        $contract = $this->request($action === '' ? 'PUT' : 'POST', $path, json: $terms);
        if (($contract['document_id'] ?? null) !== $documentId) {
            throw new AssinafyException('Assinafy did not confirm the contract terms.', 502, 'invalid_response');
        }
        return $contract;
    }

    /** @return array<array-key, mixed> */
    private function upload(File $file, string $filename): array
    {
        return $this->perform('POST', OAuthService::API_BASE . $this->accountPath('/documents'), static function () use ($file, $filename): array {
            $stream = $file->fopen('r');
            if (!is_resource($stream)) {
                throw new AssinafyException('The Nextcloud file could not be read.', 500, 'file_read_failed');
            }
            return [
                'multipart' => [[
                    'name' => 'file',
                    'contents' => $stream,
                    'filename' => $filename,
                    'headers' => ['Content-Type' => 'application/pdf'],
                ]],
                'timeout' => 180,
                'connect_timeout' => 15,
            ];
        });
    }

    /**
     * @param array<string, scalar|null> $query
     * @return list<mixed>
     */
    private function list(string $path, array $query = []): array
    {
        $data = $this->request('GET', $path, $query);
        if (!array_is_list($data)) {
            throw new AssinafyException('Assinafy returned an invalid list.', 502, 'invalid_response');
        }
        return $data;
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $json
     * @return array<array-key, mixed>|list<mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $json = null, int $timeout = 30): array
    {
        $url = OAuthService::API_BASE . $path;
        $filtered = array_filter($query, static fn (mixed $value): bool => $value !== null && $value !== '');
        if ($filtered !== []) {
            $url .= '?' . http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
        }
        return $this->perform($method, $url, static function () use ($json, $timeout): array {
            $options = ['timeout' => $timeout, 'connect_timeout' => 10];
            if ($json !== null) {
                $options['headers'] = ['Content-Type' => 'application/json'];
                $options['body'] = json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            return $options;
        });
    }

    /**
     * @param callable(): array<string, mixed> $options
     * @return array<array-key, mixed>|list<mixed>
     */
    private function perform(string $method, string $url, callable $options): array
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = $attempt === 0 ? $this->oauth->accessToken() : (string) $this->oauth->refresh(true, $token)['accessToken'];
            $requestOptions = $options() + ['http_errors' => false, 'allow_redirects' => false];
            $requestOptions['headers'] = ($requestOptions['headers'] ?? []) + [
                'Accept' => 'application/json',
                'Accept-Language' => str_replace('_', '-', $this->l10n->getLanguageCode()),
                'Authorization' => 'Bearer ' . $token,
            ];
            try {
                $response = $this->clients->newClient()->request($method, $url, $requestOptions);
                $status = $response->getStatusCode();
                $body = (string) $response->getBody();
            } catch (Throwable) {
                throw new AssinafyException('Assinafy could not be reached.', 503, 'transport_error');
            } finally {
                foreach ($requestOptions['multipart'] ?? [] as $part) {
                    if (is_array($part) && is_resource($part['contents'] ?? null)) {
                        fclose($part['contents']);
                    }
                }
            }
            $decoded = $this->decode($body);
            if ($status === 401 && $attempt === 0) {
                continue;
            }
            if ($status === 401) {
                $this->oauth->invalidate($token);
                throw new AssinafyException('Your Assinafy session expired. Connect again.', 401, 'session_expired');
            }
            if ($status < 200 || $status >= 300) {
                $code = ($decoded['code'] ?? null) === 'CreditCeilingExceeded' ? 'quote_changed' : 'api_error';
                $message = $code === 'quote_changed'
                    ? 'The Assinafy price changed. Review the new estimate before sending.'
                    : 'Assinafy rejected the request.';
                throw new AssinafyException($message, $status >= 400 && $status < 600 ? $status : 502, $code);
            }
            $data = $decoded['data'] ?? null;
            if (($decoded['status'] ?? null) !== $status || !is_array($data)) {
                throw new AssinafyException('Assinafy returned an invalid response.', 502, 'invalid_response');
            }
            return $this->withoutSigningLinks($data);
        }
        throw new AssinafyException('Your Assinafy session expired. Connect again.', 401, 'session_expired');
    }

    /** @return array<array-key, mixed>|list<mixed>|null */
    private function decode(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (JsonException) {
            return null;
        }
    }

    /** @param array<array-key, mixed> $data @return array<array-key, mixed> */
    private function withoutSigningLinks(array $data): array
    {
        unset($data['signing_url']);
        foreach ($data as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if ($key === 'signing_urls') {
                foreach ($value as $index => $entry) {
                    if (is_array($entry)) {
                        unset($entry['url']);
                        $value[$index] = $this->withoutSigningLinks($entry);
                    }
                }
            } else {
                $value = $this->withoutSigningLinks($value);
            }
            $data[$key] = $value;
        }
        return $data;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return list<Recipient>
     */
    private function recipients(array $input, bool $ordered): array
    {
        if (!array_is_list($input) || $input === [] || count($input) > 50) {
            throw new AssinafyException('Add between 1 and 50 recipients.');
        }
        $recipients = [];
        $emails = [];
        foreach ($input as $recipient) {
            if (!is_array($recipient)) {
                throw new AssinafyException('Each recipient must be an object.');
            }
            $validated = Recipient::fromArray($recipient);
            if (isset($emails[$validated->email])) {
                throw new AssinafyException('Each recipient email must appear only once.');
            }
            $emails[$validated->email] = true;
            $recipients[] = $validated;
        }
        Recipient::validateSigningOrder($recipients, $ordered);
        return $recipients;
    }

    /**
     * @param list<Recipient> $recipients
     * @return list<array<string, mixed>>
     */
    private function signers(array $recipients, bool $ordered, bool $resolveContacts = true): array
    {
        $signers = [];
        foreach ($recipients as $index => $recipient) {
            $signers[] = ($resolveContacts ? ['id' => $this->resolveSigner($recipient)] : [])
                + $recipient->terms($ordered ? $index + 1 : null)
                + ($recipient->embedded ? ['embedded' => true] : []);
        }
        return $signers;
    }

    private function resolveSigner(Recipient $recipient): string
    {
        $path = $this->accountPath('/signers');
        $page = 1;
        $previous = [];
        do {
            $matches = $this->list($path, ['search' => $recipient->email, 'per-page' => 50, 'page' => $page++]);
            // Assinafy answers a page past the end with the last page again.
            if ($matches === $previous) {
                break;
            }
            $previous = $matches;
            foreach ($matches as $match) {
                if (!is_array($match) || strtolower(trim((string) ($match['email'] ?? ''))) !== $recipient->email) {
                    continue;
                }
                return $this->confirmedContact($match, $recipient);
            }
        } while (count($matches) === 50);

        // Assinafy may reinterpret a phone number, so a new contact needs the same check as a saved one.
        return $this->confirmedContact($this->request('POST', $path, json: $recipient->contact()), $recipient);
    }

    /** @param array<array-key, mixed> $contact */
    private function confirmedContact(array $contact, Recipient $recipient): string
    {
        if (!is_string($contact['email'] ?? null) || strtolower(trim($contact['email'])) !== $recipient->email) {
            throw new AssinafyException('Assinafy returned an invalid response.', 502, 'invalid_response');
        }
        if (trim((string) ($contact['full_name'] ?? '')) !== $recipient->name) {
            throw new AssinafyException('A saved Assinafy contact uses this email with a different name.', 409, 'contact_conflict');
        }
        if ($recipient->phone !== null && $this->phone((string) ($contact['whatsapp_phone_number'] ?? '')) !== $recipient->phone) {
            throw new AssinafyException('Update the saved Assinafy contact with the intended WhatsApp number first.', 409, 'contact_conflict');
        }
        if ($recipient->taxId !== null && TaxId::normalize((string) ($contact['government_id'] ?? '')) !== $recipient->taxId) {
            throw new AssinafyException('Update the saved Assinafy contact with the intended CPF or CNPJ first.', 409, 'contact_conflict');
        }
        return $this->id($contact);
    }

    /** @param array<array-key, mixed> $data */
    private function id(array $data): string
    {
        $id = $data['id'] ?? null;
        if (!is_string($id) || trim($id) === '') {
            throw new AssinafyException('Assinafy returned an invalid response.', 502, 'invalid_response');
        }
        return $id;
    }

    private function accountPath(string $suffix): string
    {
        $session = $this->oauth->session();
        $accountId = is_array($session) ? ($session['accountId'] ?? null) : null;
        if (!is_string($accountId) || $accountId === '') {
            throw new AssinafyException('Connect your Assinafy account first.', 401, 'not_connected');
        }
        return '/accounts/' . rawurlencode($accountId) . $suffix;
    }

    private function phone(string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        return $digits === '' ? null : '+' . $digits;
    }
}
