<?php

declare(strict_types=1);

namespace Hypervel\Types\Notifications;

use Hypervel\Notifications\Messages\MailMessage;

use function PHPStan\Testing\assertType;

function testMailMessageProperties(MailMessage $message): void
{
    assertType('array{}|array{0: array<int, string|Symfony\Component\Mime\Address>|string, 1?: string|null, ...}', $message->from);
    assertType('array<array{0: array<mixed>|string, 1?: string|null, ...}>', $message->replyTo);
    assertType('array<array{0: array<mixed>|string, 1?: string|null, ...}>', $message->cc);
    assertType('array<array{0: array<mixed>|string, 1?: string|null, ...}>', $message->bcc);
    assertType('array<array{file: Hypervel\Contracts\Mail\Attachable|Hypervel\Mail\Attachment|string, options: array<string, mixed>, ...}>', $message->attachments);
    assertType('array<array{data: resource|string, name: string, options: array<string, mixed>, ...}>', $message->rawAttachments);
}
