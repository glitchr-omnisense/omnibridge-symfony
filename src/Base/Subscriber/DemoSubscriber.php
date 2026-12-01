<?php

namespace Base\Subscriber;

use Base\Demo\DemoAccountRegistry;
use Base\Demo\DemoSafeguards;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;

/**
 * Two of the demonstration's safeguards (registered in the `demo` environment only, config/services/demo.php), hooked
 * where Symfony answers a page and hands an e-mail over; the rules are omnibase's Base\Demo\DemoSafeguards:
 *
 *  - its headers() on every response (no page indexed);
 *  - an e-mail it refuses (refusesMail()) rejected where the mailer hands it over - as it is queued and as it is
 *    sent - whatever transport MAILER_DSN names. What would have gone is logged (recipients and subject, not the body).
 */
class DemoSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly DemoSafeguards $safeguards = new DemoSafeguards(new DemoAccountRegistry()),
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onResponse', -1024],
            // Before every other listener of the mailer: nothing has to be prepared for a message that goes nowhere.
            MessageEvent::class => ['onMessage', 1024],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        foreach ($this->safeguards->headers() as $name => $value) {
            $event->getResponse()->headers->set($name, $value);
        }
    }

    public function onMessage(MessageEvent $event): void
    {
        if ($event->isRejected() || !$this->safeguards->refusesMail()) {
            return;
        }

        $message = $event->getMessage();
        $this->logger?->info('Demonstration: e-mail not sent.', [
            'to' => array_map(static fn ($address): string => $address->getAddress(), $event->getEnvelope()->getRecipients()),
            'subject' => $message instanceof Email ? $message->getSubject() : null,
            'queued' => $event->isQueued(),
        ]);

        $event->reject();
    }
}
