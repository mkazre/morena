<?php

namespace App\Platform\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** An email from the platform itself (billing, sign-up, workspace finder) — not from an agency. */
class PlatformMessage extends Mailable
{
    use Queueable;

    public function __construct(public string $subjectLine, public string $heading, public array $lines, public ?string $actionUrl = null, public ?string $actionText = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'platform.mail');
    }
}
