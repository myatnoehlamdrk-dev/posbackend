<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Shop membership mail: a join request, an approval, or a rejection.
 *
 * One class with a purpose constant, following `OtpMail`, because the three
 * messages differ only in wording. A template per purpose would drift; the
 * request and approval wording in particular has to agree about what the
 * recipient is being asked to do.
 *
 * Every send is wrapped in try/catch by the caller. Registration and approval
 * must not fail because a mail host is unreachable -- the row is the source of
 * truth, and the Team screen shows the same state the mail would have.
 */
class ShopMemberMail extends Mailable
{
    use Queueable, SerializesModels;

    /** Sent to the owner/manager when somebody links to their shop. */
    public const PURPOSE_REQUESTED = 'requested';

    /** Sent to the member once they may sign in. */
    public const PURPOSE_APPROVED = 'approved';

    /** Sent to the member when the request is declined or withdrawn. */
    public const PURPOSE_REJECTED = 'rejected';

    public function __construct(
        private readonly string $purpose,
        private readonly string $shopName,
        private readonly string $memberName,
        private readonly ?string $role = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: match ($this->purpose) {
                self::PURPOSE_REQUESTED => 'Someone wants to join '.$this->shopName,
                self::PURPOSE_APPROVED => 'You can now sign in to '.$this->shopName,
                default => 'Your request to join '.$this->shopName.' was declined',
            },
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->buildHtml(),
        );
    }

    private function buildHtml(): string
    {
        // Shop and member names come from user input, so they are escaped
        // before interpolation.
        $shop = e($this->shopName);
        $member = e($this->memberName);
        $role = e((string) ($this->role ?? ''));

        $body = match ($this->purpose) {
            self::PURPOSE_REQUESTED => <<<HTML
                <p><strong>{$member}</strong> has asked to join <strong>{$shop}</strong>.</p>
                <p>Open the app, go to <strong>Settings &rarr; Team &amp; Access</strong>, and approve or decline the request. They cannot see any of your shop's data until you do.</p>
                HTML,
            self::PURPOSE_APPROVED => <<<HTML
                <p>Your request to join <strong>{$shop}</strong> was approved as <strong>{$role}</strong>.</p>
                <p>Sign in to the app with the email and password you registered with.</p>
                HTML,
            default => <<<HTML
                <p>Your request to join <strong>{$shop}</strong> was not approved.</p>
                <p>If you believe this is a mistake, contact the shop owner directly.</p>
                HTML,
        };

        return <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
        </head>
        <body style="font-family: -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif; color: #1f2937; line-height: 1.5;">
            <h2 style="margin: 0 0 16px;">{$shop}</h2>
            {$body}
            <p style="margin-top: 24px; color: #6b7280; font-size: 13px;">This message was sent by the POS app. Please do not reply to it.</p>
        </body>
        </html>
        HTML;
    }
}
