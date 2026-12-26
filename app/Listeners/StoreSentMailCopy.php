<?php

namespace App\Listeners;

use App\Mail\Contracts\NotArchived;
use App\Services\SentMailArchiver;
use Illuminate\Mail\Events\MessageSent;
use Symfony\Component\Mime\Address;

class StoreSentMailCopy
{
    public function __construct(private SentMailArchiver $archiver) {}

    public function handle(MessageSent $event): void
    {
        // Class of the mailable, set by Laravel on every email built from one
        if (is_a((string) ($event->data['__laravel_mailable'] ?? ''), NotArchived::class, true)) {
            return;
        }

        $message = $event->message;
        $recipients = implode(', ', array_map(fn (Address $address) => $address->getAddress(), $message->getTo()));

        $this->archiver->archive(
            $event->sent->toString(),
            "to {$recipients} \"{$message->getSubject()}\""
        );
    }
}
