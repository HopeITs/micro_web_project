<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** X15: the Excel list of the beneficiaries of an instalment waiver, sent to the address typed for IT (who forward the message text through the external service). */
final class WaiverListMail extends Mailable
{
    public function __construct(public string $fileName, public string $bytes, public int $lines, public string $period, public string $reason, public string $messageText, public bool $withPhones, string $mailLocale)
    {
        $this->locale($mailLocale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('finance.waivers.mail_subject', ['period' => $this->period], $this->locale));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.waiver-list', text: 'mail.waiver-list-text');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->bytes, $this->fileName)->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')];
    }
}
