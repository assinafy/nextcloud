<?php

declare(strict_types=1);

namespace OCA\Assinafy\Tests\Unit;

use OCA\Assinafy\Domain\Quote;
use OCA\Assinafy\Exception\AssinafyException;
use OCA\Assinafy\Service\AssinafyClient;
use OCA\Assinafy\Service\OAuthService;
use OCA\Assinafy\Tests\ServiceTestClient;
use OCA\Assinafy\Tests\ServiceTestClientService;
use OCA\Assinafy\Tests\ServiceTestL10n;
use OCA\Assinafy\Tests\ServiceTestLogger;
use OCA\Assinafy\Tests\ServiceTestResponse;
use OCA\Assinafy\Tests\ServiceTestTimeFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function OCA\Assinafy\Tests\serviceTestApiResponse;
use function OCA\Assinafy\Tests\serviceTestEstimate;
use function OCA\Assinafy\Tests\serviceTestOAuth;
use function OCA\Assinafy\Tests\serviceTestRecipients;
use function OCA\Assinafy\Tests\serviceTestSession;

require_once dirname(__DIR__) . '/ServiceChecks.php';

final class AssinafyClientTest extends TestCase
{
    #[Test]
    public function paidWritesRequireAResourceInTheResponse(): void
    {
        $responses = [
            new ServiceTestResponse(200, ''),
            new ServiceTestResponse(200, '{"status":400,"data":{"id":"wrong"}}'),
            serviceTestApiResponse([]),
            serviceTestApiResponse(['id' => '']),
            serviceTestApiResponse(['id' => 'assignment', 'document_id' => 'other']),
        ];
        foreach ($responses as $response) {
            [$api, $http] = $this->client([
                $this->ready(), serviceTestApiResponse([]),
                serviceTestApiResponse(['id' => 'signer-test']), serviceTestApiResponse(serviceTestEstimate()), $response,
            ]);
            try {
                $api->send('doc', serviceTestRecipients(), false, Quote::fingerprint(serviceTestEstimate()), '', 30, ['value' => 100]);
                self::fail('An unconfirmed assignment was reported as sent.');
            } catch (AssinafyException $error) {
                self::assertSame('invalid_response', $error->errorCode());
                self::assertCount(5, $http->requests);
            }
        }
        [$api] = $this->client([
            $this->ready(), serviceTestApiResponse([]), serviceTestApiResponse(['id' => 'signer-test']),
            serviceTestApiResponse(serviceTestEstimate()), serviceTestApiResponse([]),
        ]);
        $this->expectException(AssinafyException::class);
        $api->sendEnvelope('Agreement', ['doc'], serviceTestRecipients(), Quote::fingerprint(serviceTestEstimate()), '', 30);
    }

    #[Test]
    public function invalidSigningInputStopsBeforeAnyRemoteWork(): void
    {
        [$api, $http] = $this->client([]);
        $recipients = serviceTestRecipients();
        $operations = [
            fn () => $api->estimate('doc', ['one' => $recipients[0]], false),
            fn () => $api->estimateEnvelope('Agreement', ['doc', 'DOC'], $recipients, 30),
            fn () => $api->send('doc', $recipients, false, '', '', 30, ['updated_at' => '2026-01-01T00:00:00Z']),
            fn () => $api->send('doc', $recipients, false, '', '', 30, ['status' => 'terminated']),
            fn () => $api->send('doc', $recipients, false, '', '', 30, ['status' => 'expired', 'end_date' => '2099-12-01']),
            fn () => $api->saveContract('doc', ['status' => 'expired', 'updated_at' => '2026-01-01T00:00:00Z']),
            fn () => $api->contracts(['status' => ['active']]),
            fn () => $api->webhookDeliveries(['delivered' => ['false']]),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Invalid input was accepted.');
            } catch (AssinafyException $error) {
                self::assertSame(400, $error->httpStatus());
                self::assertSame([], $http->requests);
            }
        }
    }

    #[Test]
    public function insufficientResourcesBlockBothSends(): void
    {
        $estimate = ['has_sufficient_resources' => false] + serviceTestEstimate();
        $quote = Quote::fingerprint($estimate);
        foreach ([false, true] as $envelope) {
            $responses = [
                $this->ready(), serviceTestApiResponse([]),
                serviceTestApiResponse(['id' => 'signer-test']), serviceTestApiResponse($estimate),
            ];
            [$api, $http] = $this->client($responses);
            try {
                if ($envelope) {
                    $api->sendEnvelope('Agreement', ['doc'], serviceTestRecipients(), $quote, '', 30);
                } else {
                    $api->send('doc', serviceTestRecipients(), false, $quote, '', 30, []);
                }
                self::fail('Send proceeded without resources.');
            } catch (AssinafyException $error) {
                self::assertSame('insufficient_resources', $error->errorCode());
                self::assertCount(count($responses), $http->requests);
            }
        }
    }

    #[Test]
    public function allVerificationAndNotificationPairsReachAssignmentsAndEnvelopes(): void
    {
        $pairs = [
            ['email', 'email', 'Email'],
            ['whatsapp', 'whatsapp', 'Whatsapp'],
            ['biometric', 'email', 'IdDocumentFaceMatchBasic'],
            ['biometric', 'whatsapp', 'IdDocumentFaceMatchBasic'],
            ['certificate', 'email', 'DigitalCertificate'],
            ['certificate', 'whatsapp', 'DigitalCertificate'],
        ];
        foreach ($pairs as [$method, $channel, $upstream]) {
            [$api, $http] = $this->client([
                $this->ready(), serviceTestApiResponse([]),
                serviceTestApiResponse(['id' => 'signer-test']), serviceTestApiResponse(serviceTestEstimate()), serviceTestApiResponse(['id' => 'assignment-test']),
            ]);
            $recipient = array_replace(serviceTestRecipients()[0], ['method' => $method, 'notification' => $channel, 'phone' => '+5511999999999', 'taxId' => '11144477735']);
            $result = $api->send('doc', [$recipient], false, Quote::fingerprint(serviceTestEstimate()), '', 30, []);
            self::assertSame('assignment-test', $result['assignment']['id']);
            $body = json_decode($http->requests[4][2]['body'], true, flags: JSON_THROW_ON_ERROR);
            $estimate = json_decode($http->requests[3][2]['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($body['signers'], $estimate['signers']);
            self::assertSame('signer-test', $body['signers'][0]['id']);
            self::assertSame($upstream, $body['signers'][0]['verification_method']);
            self::assertSame([ucfirst($channel)], $body['signers'][0]['notification_methods']);
            self::assertSame(0, $body['max_total_credits']);
            $contact = json_decode($http->requests[2][2]['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(in_array($method, ['biometric', 'certificate'], true), isset($contact['government_id']));
            self::assertSame($channel === 'whatsapp', isset($contact['whatsapp_phone_number']));

            [$api, $http] = $this->client([
                $this->ready(), serviceTestApiResponse([]), serviceTestApiResponse(['id' => 'signer-test']),
                serviceTestApiResponse(serviceTestEstimate()), serviceTestApiResponse(['id' => 'envelope-test']),
            ]);
            $api->sendEnvelope('Agreement', ['doc'], [$recipient], Quote::fingerprint(serviceTestEstimate()), '', 30);
            foreach ([3, 4] as $index) {
                $envelope = json_decode($http->requests[$index][2]['body'], true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($body['signers'], $envelope['signers']);
            }
        }
    }

    #[Test]
    public function orderedCertificateUsesOneStepPerSignerAndTheExactPrice(): void
    {
        $estimate = ['total_credits' => 0.45, 'credits' => 0.45] + serviceTestEstimate();
        [$api, $http] = $this->client([
            $this->ready(),
            serviceTestApiResponse([]), serviceTestApiResponse(['id' => 'first']),
            serviceTestApiResponse([]), serviceTestApiResponse(['id' => 'second']),
            serviceTestApiResponse($estimate), serviceTestApiResponse(['id' => 'assignment']),
        ]);
        $recipients = serviceTestRecipients();
        $recipients[] = [
            'name' => 'Example Company', 'email' => 'company@example.invalid',
            'method' => 'certificate', 'taxId' => '12.ABC.345/01DE-35',
        ];
        $api->send('doc', $recipients, true, Quote::fingerprint($estimate), '', 30, []);
        $body = json_decode($http->requests[6][2]['body'], true, flags: JSON_THROW_ON_ERROR);
        $review = json_decode($http->requests[5][2]['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([1, 2], array_column($review['signers'], 'step'));
        self::assertSame([1, 2], array_column($body['signers'], 'step'));
        self::assertSame(0.45, $body['max_total_credits']);
        self::assertSame('12ABC34501DE35', json_decode($http->requests[4][2]['body'], true, flags: JSON_THROW_ON_ERROR)['government_id']);
    }

    #[Test]
    public function exactEmailOnALaterSearchPageReusesTheContact(): void
    {
        $first = serviceTestApiResponse(array_fill(0, 50, ['email' => 'other@example.invalid']));
        $exact = serviceTestApiResponse([['id' => 'saved', 'email' => 'signer@example.invalid', 'full_name' => 'Example Signer']]);
        [$api, $http] = $this->client([$this->ready(), $first, $exact, serviceTestApiResponse(serviceTestEstimate())]);
        $api->estimateEnvelope('Example', ['doc'], serviceTestRecipients(), 30);
        self::assertStringEndsWith('page=2', $http->requests[2][1]);
        self::assertSame(['GET', 'GET', 'GET', 'POST'], array_column($http->requests, 0));
        $body = json_decode($http->requests[3][2]['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('saved', $body['signers'][0]['id']);

        [$api, $http] = $this->client([
            $this->ready(), $first, $first, serviceTestApiResponse(['id' => 'created']), serviceTestApiResponse(serviceTestEstimate()),
        ]);
        $api->estimateEnvelope('Example', ['doc'], serviceTestRecipients(), 30);
        self::assertSame(['GET', 'GET', 'GET', 'POST', 'POST'], array_column($http->requests, 0));
        self::assertStringContainsString('"id":"created"', $http->requests[4][2]['body']);
    }

    #[Test]
    public function requestsAskForTheNextcloudLanguage(): void
    {
        [$api, $http] = $this->client([serviceTestApiResponse([]), $this->ready(), serviceTestApiResponse(serviceTestEstimate())]);
        $api->webhookEventTypes();
        $api->estimate('doc', serviceTestRecipients(), false);
        foreach ($http->requests as [, , $options]) {
            self::assertSame('pt-BR', $options['headers']['Accept-Language']);
            self::assertSame('application/json', $options['headers']['Accept']);
            self::assertStringStartsWith('Bearer ', $options['headers']['Authorization']);
            self::assertFalse($options['http_errors']);
            self::assertFalse($options['allow_redirects']);
        }
        self::assertSame('application/json', $http->requests[2][2]['headers']['Content-Type']);
    }

    #[Test]
    public function conflictingSavedContactsStopBeforeAssignmentCreation(): void
    {
        $cases = [
            [serviceTestRecipients()[0], ['email' => 'signer@example.invalid', 'full_name' => 'Different Signer']],
            [
                array_replace(serviceTestRecipients()[0], ['method' => 'whatsapp', 'notification' => 'whatsapp', 'phone' => '+5511999999999']),
                ['email' => 'signer@example.invalid', 'full_name' => 'Example Signer', 'whatsapp_phone_number' => '+5511888888888'],
            ],
            [
                array_replace(serviceTestRecipients()[0], ['method' => 'biometric', 'taxId' => '11144477735']),
                ['email' => 'signer@example.invalid', 'full_name' => 'Example Signer', 'government_id' => '11222333000181'],
            ],
        ];

        foreach ($cases as [$recipient, $match]) {
            [$api, $http] = $this->client([
                $this->ready(), serviceTestApiResponse([$match]),
            ]);
            try {
                $api->send('doc', [$recipient], false, Quote::fingerprint(serviceTestEstimate()), '', 30, []);
                self::fail('A conflicting saved contact reached assignment creation.');
            } catch (AssinafyException $error) {
                self::assertSame('contact_conflict', $error->errorCode());
                self::assertCount(2, $http->requests);
            }
        }
    }

    #[Test]
    public function paidSendPreservesPartialContractFailure(): void
    {
        foreach (
            [
            serviceTestApiResponse(null, 403), new ServiceTestResponse(400, '{"status":400,"message":"","data":null}'), serviceTestApiResponse([]), serviceTestApiResponse(['document_id' => 'another']),
            ] as $failure
        ) {
            [$api] = $this->client([
                $this->ready(), serviceTestApiResponse([]),
                serviceTestApiResponse(['id' => 'signer-test']), serviceTestApiResponse(serviceTestEstimate()), serviceTestApiResponse(['id' => 'assignment-test']),
                $failure,
            ]);
            $result = $api->send('doc', serviceTestRecipients(), false, Quote::fingerprint(serviceTestEstimate()), '', 30, ['counterparty_name' => 'Example Company']);
            self::assertSame('assignment-test', $result['assignment']['id']);
            self::assertNull($result['contract']);
            self::assertNotEmpty($result['contractError']);
        }
    }

    #[Test]
    public function initialTermsNeverReplaceAnExistingContract(): void
    {
        [$api, $http] = $this->client([
            serviceTestApiResponse(['id' => 'doc', 'status' => 'metadata_ready', 'assignment' => null, 'has_contract' => true]),
        ]);
        try {
            $api->send('doc', serviceTestRecipients(), false, 'quote', '', 30, ['value' => 100]);
            self::fail('A send with new terms would replace an existing contract.');
        } catch (AssinafyException $error) {
            self::assertSame('contract_exists', $error->errorCode());
            self::assertCount(1, $http->requests);
        }
    }

    #[Test]
    public function aNewContactWithAReinterpretedPhoneStopsTheSend(): void
    {
        [$api, $http] = $this->client([
            $this->ready(), serviceTestApiResponse([]),
            serviceTestApiResponse(['id' => 'signer-test', 'whatsapp_phone_number' => '+5511888888888']),
        ]);
        $recipient = array_replace(serviceTestRecipients()[0], ['method' => 'whatsapp', 'notification' => 'whatsapp', 'phone' => '+5511999999999']);
        try {
            $api->send('doc', [$recipient], false, Quote::fingerprint(serviceTestEstimate()), '', 30, []);
            self::fail('An invitation would reach a different number.');
        } catch (AssinafyException $error) {
            self::assertSame('contact_conflict', $error->errorCode());
            self::assertCount(3, $http->requests);
        }
    }

    #[Test]
    public function aNewContactWithADifferentEmailStopsTheSend(): void
    {
        [$api, $http] = $this->client([
            $this->ready(), serviceTestApiResponse([]),
            serviceTestApiResponse(['id' => 'signer-test', 'email' => 'other@example.invalid']),
        ]);
        try {
            $api->send('doc', serviceTestRecipients(), false, Quote::fingerprint(serviceTestEstimate()), '', 30, []);
            self::fail('An invitation would reach a different email address.');
        } catch (AssinafyException $error) {
            self::assertSame('invalid_response', $error->errorCode());
            self::assertCount(3, $http->requests);
        }
    }

    #[Test]
    public function embeddedRecipientReachesEstimatesAndAssignments(): void
    {
        [$api, $http] = $this->client([
            $this->ready(), serviceTestApiResponse([]),
            serviceTestApiResponse(['id' => 'signer-test']), serviceTestApiResponse(serviceTestEstimate()), serviceTestApiResponse(['id' => 'assignment-test']),
        ]);
        $recipient = array_replace(serviceTestRecipients()[0], ['embedded' => true]);
        $api->send('doc', [$recipient], false, Quote::fingerprint(serviceTestEstimate()), '', 30, []);

        $estimate = json_decode($http->requests[3][2]['body'], true, flags: JSON_THROW_ON_ERROR);
        $assignment = json_decode($http->requests[4][2]['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($estimate['signers'][0]['embedded']);
        self::assertTrue($assignment['signers'][0]['embedded']);
    }

    #[Test]
    public function embedSessionUsesTheDocumentAssignmentAndAcceptsOnlyTheAppOrigin(): void
    {
        [$api, $http] = $this->client([
            serviceTestApiResponse([
                'status' => 'pending_signature',
                'assignment' => [
                    'id' => 'assignment-test',
                    'signers' => [['id' => 'signer-test', 'completed' => false]],
                    'signing_urls' => [['signer_id' => 'signer-test', 'url' => null, 'embedded' => true]],
                ],
            ]),
            serviceTestApiResponse(['url' => OAuthService::APP_ORIGIN . '/embed/synthetic-token', 'expires_at' => '2026-12-02T12:05:00Z']),
        ]);
        $session = $api->createEmbedSession('document-test', 'signer-test');
        self::assertSame(OAuthService::APP_ORIGIN . '/embed/synthetic-token', $session['url']);
        self::assertStringEndsWith('/documents/document-test/assignments/assignment-test/signers/signer-test/embed-sessions', $http->requests[1][1]);
        self::assertSame('POST', $http->requests[1][0]);

        [$api, $http] = $this->client([serviceTestApiResponse([
            'assignment' => ['id' => 'assignment-test', 'signing_urls' => [['signer_id' => 'signer-test', 'embedded' => false]]],
        ])]);
        try {
            $api->createEmbedSession('document-test', 'signer-test');
            self::fail('A non-embedded recipient received an embed session.');
        } catch (AssinafyException $error) {
            self::assertSame('embed_unavailable', $error->errorCode());
            self::assertCount(1, $http->requests);
        }

        [$api] = $this->client([
            serviceTestApiResponse([
                'status' => 'pending_signature',
                'assignment' => [
                    'id' => 'assignment-test',
                    'signers' => [['id' => 'signer-test', 'completed' => false]],
                    'signing_urls' => [['signer_id' => 'signer-test', 'embedded' => true]],
                ],
            ]),
            serviceTestApiResponse(['url' => 'https://synthetic@app.assinafy.com.br/embed/token']),
        ]);
        $this->expectException(AssinafyException::class);
        $api->createEmbedSession('document-test', 'signer-test');
    }

    #[Test]
    public function onlyProcessingDocumentsAskTheBrowserToPoll(): void
    {
        foreach (['uploaded', 'metadata_processing', 'failed', 'pending_signature', 'certificated'] as $status) {
            [$api, $http] = $this->client([serviceTestApiResponse(['status' => $status])]);
            try {
                $api->estimateEnvelope('Agreement', ['doc'], serviceTestRecipients(), 30);
                self::fail('An unavailable PDF reached contact resolution.');
            } catch (AssinafyException $error) {
                $processing = in_array($status, ['uploaded', 'metadata_processing'], true);
                self::assertSame($processing ? 'document_not_ready' : 'document_unavailable', $error->errorCode());
                self::assertCount(1, $http->requests);
            }
        }
    }

    #[Test]
    public function embedRequiresAPendingDocumentAndAnUnfinishedSigner(): void
    {
        foreach ([['certificated', false, false], ['pending_signature', true, false], ['pending_signature', false, true]] as [$status, $closed, $completed]) {
            [$api, $http] = $this->client([serviceTestApiResponse([
                'status' => $status,
                'is_closed' => $closed,
                'assignment' => [
                    'id' => 'assignment',
                    'signers' => [['id' => 'recipient', 'completed' => $completed]],
                    'signing_urls' => [['signer_id' => 'recipient', 'embedded' => true]],
                ],
            ])]);
            try {
                $api->createEmbedSession('doc', 'recipient');
                self::fail('An unavailable signer reached session creation.');
            } catch (AssinafyException $error) {
                self::assertSame('embed_unavailable', $error->errorCode());
                self::assertCount(1, $http->requests);
            }
        }
    }

    #[Test]
    public function notificationHistoryKeepsDeliveryAndOpenTimesPerSigner(): void
    {
        $history = [['signer_id' => 'recipient', 'notification_history' => [[
            'event' => 'signature_request', 'status' => 'delivered',
            'delivered_at' => '2026-12-01T12:00:01Z', 'opened_at' => null,
        ]]]];
        [$api, $http] = $this->client([serviceTestApiResponse($history), serviceTestApiResponse([])]);
        self::assertSame($history, $api->notificationHistory('doc'));
        self::assertSame([], $api->notificationHistory('unsent'));
        self::assertSame('GET', $http->requests[0][0]);
        self::assertSame(OAuthService::API_BASE . '/documents/doc/notification-history', $http->requests[0][1]);
    }

    #[Test]
    public function malformedHistoryDoesNotReachTheNotificationDialog(): void
    {
        [$api] = $this->client([serviceTestApiResponse([['signer_id' => 'recipient', 'notification_history' => [null]]])]);
        $this->expectException(AssinafyException::class);
        $api->notificationHistory('doc');
    }

    #[Test]
    public function browserResponsesOmitSigningLinksButPreserveEmbedState(): void
    {
        [$api] = $this->client([serviceTestApiResponse([[
            'id' => 'document-test',
            'signing_url' => 'https://api.assinafy.com.br/v1/sign/document-test',
            'artifacts' => ['original' => 'https://api.assinafy.com.br/v1/documents/document-test/download/original'],
            'assignment' => [
                'signing_urls' => [[
                    'signer_id' => 'signer-test',
                    'url' => 'https://api.assinafy.com.br/v1/sign/document-test?email=signer%40example.invalid',
                    'embedded' => false,
                ]],
            ],
        ]])]);

        $document = $api->documents('', '', 1)[0];
        self::assertArrayNotHasKey('signing_url', $document);
        self::assertArrayNotHasKey('url', $document['assignment']['signing_urls'][0]);
        self::assertFalse($document['assignment']['signing_urls'][0]['embedded']);
        self::assertArrayHasKey('original', $document['artifacts']);
    }

    #[Test]
    public function aCreditCeilingRefusalRequiresAnotherPriceReview(): void
    {
        [$api, $http] = $this->client([
            $this->ready(), serviceTestApiResponse([]),
            serviceTestApiResponse(['id' => 'signer-test']), serviceTestApiResponse(serviceTestEstimate()),
            new ServiceTestResponse(409, '{"status":409,"code":"CreditCeilingExceeded","data":null}'),
        ]);
        try {
            $api->send('doc', serviceTestRecipients(), false, Quote::fingerprint(serviceTestEstimate()), '', 30, []);
            self::fail('Credit ceiling refusal was ignored.');
        } catch (AssinafyException $error) {
            self::assertSame('quote_changed', $error->errorCode());
            self::assertSame('The Assinafy price changed. Review the new estimate before sending.', $error->getMessage());
            self::assertCount(5, $http->requests);
        }
    }

    #[Test]
    public function upstreamErrorMessagesNeverReachTheBrowser(): void
    {
        [$api] = $this->client([new ServiceTestResponse(403, '{"status":403,"message":"Signer signer@example.invalid was refused","data":null}')]);
        try {
            $api->documents('', '', 1);
            self::fail('The refusal was ignored.');
        } catch (AssinafyException $error) {
            self::assertSame(403, $error->httpStatus());
            self::assertSame('api_error', $error->errorCode());
            self::assertSame('Assinafy rejected the request.', $error->getMessage());
        }
    }

    #[Test]
    public function envelopeReestimatesAndUsesOneCreditCeilingForAllDocuments(): void
    {
        [$api, $http] = $this->client([
            $this->ready(), $this->ready(), serviceTestApiResponse([]), serviceTestApiResponse(['id' => 'signer-test']),
            serviceTestApiResponse(serviceTestEstimate()), serviceTestApiResponse(['id' => 'envelope-test']),
        ]);
        $recipients = serviceTestRecipients();
        $recipients[0]['embedded'] = true;
        $result = $api->sendEnvelope('Agreement', ['doc-one', 'doc-two'], $recipients, Quote::fingerprint(serviceTestEstimate()), 'Please sign.', 30);
        self::assertSame('envelope-test', $result['id']);
        self::assertSame(OAuthService::API_BASE . '/accounts/account-test/envelopes/estimate-cost', $http->requests[4][1]);
        $body = json_decode($http->requests[5][2]['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $body['max_total_credits']);
        self::assertSame(['doc-one', 'doc-two'], array_column($body['documents'], 'id'));
        self::assertSame(['signer-test'], $body['documents'][1]['signer_ids']);
        self::assertArrayNotHasKey('step', $body['signers'][0]);
        self::assertTrue($body['signers'][0]['embedded']);
    }

    #[Test]
    public function envelopeRefusesChangedPricesAndNeverRetriesAnUncertainCreation(): void
    {
        foreach ([new RuntimeException('Synthetic connection loss'), serviceTestApiResponse(null, 500)] as $failure) {
            [$api, $http] = $this->client([
                $this->ready(), serviceTestApiResponse([]), serviceTestApiResponse(['id' => 'signer-test']),
                serviceTestApiResponse(serviceTestEstimate()), $failure,
            ]);
            try {
                $api->sendEnvelope('Agreement', ['doc-one'], serviceTestRecipients(), Quote::fingerprint(serviceTestEstimate()), '', 30);
                self::fail('Uncertain creation was accepted.');
            } catch (AssinafyException) {
                self::assertCount(5, $http->requests);
            }
        }
        [$api, $http] = $this->client([
            $this->ready(), serviceTestApiResponse([]), serviceTestApiResponse(['id' => 'signer-test']), serviceTestApiResponse(serviceTestEstimate()),
        ]);
        try {
            $api->sendEnvelope('Agreement', ['doc-one'], serviceTestRecipients(), 'old-price', '', 30);
            self::fail('Changed price was accepted.');
        } catch (AssinafyException $error) {
            self::assertSame('quote_changed', $error->errorCode());
            self::assertCount(4, $http->requests);
        }
    }

    #[Test]
    public function envelopeRejectsInvalidDocumentsAndCertificateCosignersBeforeHttp(): void
    {
        [$api, $http] = $this->client([]);
        foreach ([[], ['doc', 'doc'], [['nested']], array_fill(0, 21, 'doc')] as $ids) {
            try {
                $api->estimateEnvelope('Agreement', $ids, serviceTestRecipients(), 30);
                self::fail('Invalid documents were accepted.');
            } catch (AssinafyException) {
                self::assertSame([], $http->requests);
            }
        }
        $recipients = serviceTestRecipients();
        $recipients[] = ['name' => 'Certificate Signer', 'email' => 'certificate@example.invalid', 'method' => 'certificate', 'taxId' => '11222333000181'];
        $this->expectException(AssinafyException::class);
        $api->estimateEnvelope('Agreement', ['doc'], $recipients, 30);
    }

    #[Test]
    public function webhookLifecycleUsesTheDocumentedMethodsAndTransientSecret(): void
    {
        [$api, $http] = $this->client([
            serviceTestApiResponse([['id' => 'document_ready']]), serviceTestApiResponse([['id' => 'endpoint', 'secret' => 'unexpected']]),
            serviceTestApiResponse(['id' => 'endpoint', 'secret' => 'whsec_synthetic']), serviceTestApiResponse(['id' => 'endpoint']),
            serviceTestApiResponse(['secret' => 'whsec_synthetic_rotated']), serviceTestApiResponse([]),
            serviceTestApiResponse(['id' => 'retry', 'delivered' => true]),
            serviceTestApiResponse(['id' => 'test', 'event' => 'webhook_test', 'endpoint_id' => 'endpoint', 'delivered' => false]),
            serviceTestApiResponse([]),
        ]);
        self::assertSame('document_ready', $api->webhookEventTypes()[0]['id']);
        self::assertSame([['id' => 'endpoint']], $api->webhookEndpoints());
        self::assertSame('whsec_synthetic', $api->createWebhookEndpoint(['name' => 'Example', 'url' => 'https://hooks.example.invalid/assinafy', 'email' => 'hooks@example.invalid', 'events' => ['document_ready']])['secret']);
        $api->updateWebhookEndpoint('endpoint', ['is_active' => false]);
        self::assertSame('whsec_synthetic_rotated', $api->rotateWebhookSecret('endpoint'));
        $api->webhookDeliveries(['per-page' => 100, 'delivered' => 'false']);
        self::assertSame('retry', $api->retryWebhookDelivery('delivery')['id']);
        self::assertFalse($api->testWebhookEndpoint('endpoint')['delivered']);
        $api->deleteWebhookEndpoint('endpoint');
        self::assertSame(['GET', 'GET', 'POST', 'PUT', 'POST', 'GET', 'POST', 'POST', 'DELETE'], array_column($http->requests, 0));
        self::assertStringContainsString('per-page=50', $http->requests[5][1]);
        self::assertStringEndsWith('/webhooks/delivery/retry', $http->requests[6][1]);
        self::assertSame(OAuthService::API_BASE . '/accounts/account-test/webhooks/endpoints/endpoint/test', $http->requests[7][1]);
        self::assertArrayNotHasKey('body', $http->requests[7][2]);
    }

    #[Test]
    public function writesRejectMissingOrMismatchedConfirmations(): void
    {
        $input = ['updated_at' => '2026-12-01T12:00:01Z', 'term' => 2];
        $operations = [
            fn ($api) => $api->renewContract('doc', $input),
            fn ($api) => $api->terminateContract('doc', $input),
            fn ($api) => $api->updateWebhookEndpoint('endpoint', ['is_active' => false]),
            fn ($api) => $api->testWebhookEndpoint('endpoint'),
            fn ($api) => $api->retryWebhookDelivery('delivery'),
        ];
        foreach ($operations as $operation) {
            [$api, $http] = $this->client([serviceTestApiResponse(['id' => 'other', 'document_id' => 'other'])]);
            try {
                $operation($api);
                self::fail('An unconfirmed operation was accepted.');
            } catch (AssinafyException $error) {
                self::assertSame('invalid_response', $error->errorCode());
                self::assertCount(1, $http->requests);
            }
        }
    }

    #[Test]
    public function envelopeReadAndCancellationUseAccountScopedRoutes(): void
    {
        [$api, $http] = $this->client([serviceTestApiResponse([]), serviceTestApiResponse([['id' => 'doc', 'cancelled' => true]])]);
        self::assertSame([], $api->envelopes(2));
        self::assertTrue($api->cancelEnvelope('envelope-test')[0]['cancelled']);
        self::assertSame(OAuthService::API_BASE . '/accounts/account-test/envelopes?page=2&per-page=20', $http->requests[0][1]);
        self::assertSame('PUT', $http->requests[1][0]);
    }

    #[Test]
    public function contractLifecycleRejectsNestedInputBeforeHttp(): void
    {
        [$api, $http] = $this->client([]);
        foreach ([['renewContract', ['term' => []]], ['renewContract', ['term' => 1, 'updated_at' => []]], ['terminateContract', ['reason' => []]], ['terminateContract', ['updated_at' => []]]] as [$method, $input]) {
            try {
                $api->$method('doc', $input);
                self::fail('Nested contract input was accepted.');
            } catch (AssinafyException) {
                self::assertSame([], $http->requests);
            }
        }
    }

    #[Test]
    public function contractMutationsRequireTheCurrentTimestampBeforeHttp(): void
    {
        [$api, $http] = $this->client([]);
        foreach ([['renewContract', ['term' => 1]], ['terminateContract', ['reason' => 'Superseded']]] as [$method, $input]) {
            try {
                $api->$method('doc', $input);
                self::fail('A contract mutation without updated_at was accepted.');
            } catch (AssinafyException $error) {
                self::assertSame('updated_at_required', $error->errorCode());
                self::assertSame([], $http->requests);
            }
        }
    }

    /** @return array{AssinafyClient, ServiceTestClient} */
    private function client(array $responses): array
    {
        $http = new ServiceTestClient($responses);
        $clients = new ServiceTestClientService($http);
        [$oauth] = serviceTestOAuth($clients, serviceTestSession());
        return [new AssinafyClient($oauth, $clients, new ServiceTestTimeFactory(), new ServiceTestL10n(), new ServiceTestLogger()), $http];
    }

    private function ready(): ServiceTestResponse
    {
        return serviceTestApiResponse(['id' => 'doc', 'status' => 'metadata_ready', 'assignment' => null]);
    }
}
