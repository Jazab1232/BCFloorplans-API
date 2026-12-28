<?php

namespace App\Mail;

use App\Models\Organization;
use App\Services\EmailTemplateSanitizerService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LaunchAnnouncementMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $content;
    public string $subjectText;
    public ?Organization $organization;
    public string $recipientRole;
    public string $plainText;
    public ?string $fromAddress;
    public ?string $fromName;
    public ?string $replyToAddress;
    public bool $hideDefaultContactNote = true;
    public bool $hide_default_contact_note = true;

    public function __construct(
        string $content,
        string $subjectText,
        ?Organization $org,
        string $recipientRole,
        ?string $fromAddress = null,
        ?string $fromName = null,
        ?string $replyToAddress = null
    ) {
        $this->content = app(EmailTemplateSanitizerService::class)->sanitize($content);
        $this->subjectText = $subjectText;
        $this->organization = $org;
        $this->recipientRole = $recipientRole;
        $this->fromAddress = $fromAddress;
        $this->fromName = $fromName;
        $this->replyToAddress = $replyToAddress;
        $this->plainText = self::htmlToPlainText($this->content);
    }

    public function envelope(): Envelope
    {
        $from = $this->fromAddress
            ? new Address($this->fromAddress, $this->fromName ?: ($this->organization?->name ?? config('mail.from.name')))
            : null;

        $replyTo = $this->replyToAddress
            ? [new Address($this->replyToAddress)]
            : [];

        return new Envelope(
            from: $from,
            replyTo: $replyTo,
            subject: $this->subjectText,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.dynamic',
            text: 'emails.announcement_plain',
            with: [
                'hideDefaultContactNote' => true,
                'hide_default_contact_note' => true,
                'plainText' => $this->plainText,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }

    public static function htmlToPlainText(string $html): string
    {
        $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $html) ?? $html;
        $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $text) ?? $text;
        $text = preg_replace('/<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', '$2 ($1)', $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\/(p|div|li|tr|h[1-6])>/i', "\n\n", $text) ?? $text;
        $text = preg_replace('/<li\b[^>]*>/i', "- ", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }
}
