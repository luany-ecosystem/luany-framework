<?php

namespace Luany\Framework\Mail;

use Luany\Framework\Queue\Job;

/** An email sent by a worker: PendingMail::queue(). */
final class SendMessage extends Job
{
    public int $tries = 5;

    public function __construct(private Message $message) {}

    public function handle(Mailer $mailer): void
    {
        $mailer->sendMessage($this->message);
    }
}
