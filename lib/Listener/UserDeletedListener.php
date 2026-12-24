<?php

declare(strict_types=1);

namespace OCA\Assinafy\Listener;

use OCA\Assinafy\Service\OAuthService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\BeforeUserDeletedEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/** @implements IEventListener<BeforeUserDeletedEvent> */
final class UserDeletedListener implements IEventListener
{
    public function __construct(
        private readonly OAuthService $oauth,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void
    {
        if ($event instanceof BeforeUserDeletedEvent) {
            try {
                $this->oauth->disconnectUser($event->getUser()->getUID());
            } catch (Throwable $error) {
                // Nextcloud removes the stored grant with the user; a failed revocation must not block the deletion.
                $this->logger->error('Assinafy could not be disconnected for a deleted user.', ['exception' => $error::class]);
            }
        }
    }
}
