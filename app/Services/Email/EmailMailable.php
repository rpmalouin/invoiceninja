<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\Email;

use App\Models\Document;
use App\Utils\Ninja;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Part\DataPart;

class EmailMailable extends Mailable
{
    public int $max_attachment_size = 3000000;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(public EmailObject $email_object)
    {
        foreach ($this->email_object->mailbox_headers as $name => $addresses) {
            $this->withSymfonyMessage(function ($message) use ($name, $addresses) {
                $message->getHeaders()->addMailboxListHeader($name, $addresses);
            });
        }

        // Embed the company logo as an inline (CID) MIME part so it renders in mail
        // clients that cannot resolve the app's /storage/... URL (self-hosted logos
        // are stored under the app URL, which is not reachable from the outside).
        $this->withSymfonyMessage(function ($message) {
            $logo = (string) ($this->email_object->settings->company_logo ?? '');

            if ($logo === '') {
                return;
            }

            $path = parse_url($logo, PHP_URL_PATH) ?: $logo;

            if (! str_contains($path, '/storage/')) {
                return;
            }

            $relative = ltrim(Str::after($path, '/storage/'), '/');

            if ($relative === '') {
                return;
            }

            try {
                $disk = Storage::disk(config('filesystems.default'));

                if (! $disk->exists($relative)) {
                    return;
                }

                $bytes = $disk->get($relative);

                if (! $bytes) {
                    return;
                }

                $cid = 'company-logo@invoices.home';
                $part = new DataPart($bytes, basename($relative), 'image/png');
                $part->asInline()->setContentId($cid);
                $message->addPart($part);

                $html = $message->getHtmlBody();

                if (is_string($html)) {
                    $html = str_replace([
                        'src="'.$logo.'"',
                        "src='".$logo."'",
                        'src="'.e($logo).'"',
                        'src="'.$path.'"',
                    ], 'src="cid:'.$cid.'"', $html);

                    $message->html($html);
                }
            } catch (\Throwable $e) {
                // Keep the original logo reference if the inline part cannot be built.
            }
        });
    }

    /**
     * Get the message envelope.
     *
     * @return \Illuminate\Mail\Mailables\Envelope
     */
    public function envelope()
    {
        return new Envelope(
            subject: str_replace("<br>", "", $this->email_object->subject ?? ''),
            tags: [$this->email_object->company_key],
            replyTo: $this->email_object->reply_to,
            from: $this->email_object->from,
            to: $this->email_object->to,
            bcc: $this->email_object->bcc,
            cc: $this->email_object->cc,
        );
    }

    /**
     * Get the message content definition.
     *
     * @return \Illuminate\Mail\Mailables\Content
     */
    public function content()
    {
        $links = Document::query()->whereIn('id', $this->email_object->documents)
            ->where('size', '>', $this->max_attachment_size)
            ->cursor()
            ->map(function ($document) {

                $hash = Str::random(64);
                Cache::put($hash, ['db' => $this->email_object->company->db, 'doc_hash' => $document->hash], now()->addDays(7));

                return "<a class='doc_links' href='" . URL::signedRoute('documents.hashed_download', ['hash' => $hash]) . "'>" . $document->name . "</a>";
            });

        return new Content(
            view: $this->email_object->html_template,
            text: $this->email_object->text_template,
            with: [
                'text_body'         => $this->email_object->text_body, //@todo this is a bit hacky here.
                'body'              => $this->email_object->body,
                'settings'          => $this->email_object->settings,
                'whitelabel'        => $this->email_object->whitelabel,
                'logo'              => $this->email_object->logo,
                'signature'         => $this->email_object->signature,
                'company'           => $this->email_object->company,
                'greeting'          => '',
                'links'             => array_merge($this->email_object->links, $links->toArray()),
                'email_preferences' => (Ninja::isHosted() && in_array($this->email_object->settings->email_sending_method, ['default', 'mailgun']) && $this->email_object->invitation)
                    ? URL::signedRoute('client.email_preferences', ['entity' => $this->email_object->invitation->getEntityString(), 'invitation_key' => $this->email_object->invitation->key])
                    : false,
            ]
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array
     */
    public function attachments()
    {
        $attachments = [];

        $attachments = collect($this->email_object->attachments)->map(function ($file) {

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_buffer($finfo, base64_decode($file['file']));
            $mime = $mime ?: 'application/octet-stream';
            finfo_close($finfo);

            return Attachment::fromData(fn() => base64_decode($file['file']), $file['name'])->withMime($mime);
        });

        $documents = Document::query()->whereIn('id', $this->email_object->documents)
            ->where('size', '<', $this->max_attachment_size)
            ->where('is_public', 1)
            ->cursor()
            ->map(function ($document) {

                $file = $document->getFile();

                if (empty($file)) {
                    nlog("EmailMailable: Document file is empty: {$document->url}");
                    return null;
                }

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_buffer($finfo, $file);
                $mime = $mime ?: 'application/octet-stream';
                finfo_close($finfo);

                return Attachment::fromData(fn() => $file, $document->name)->withMime($mime);
            })
            ->filter();

        return $attachments->merge($documents)->toArray();
    }

    /**
     * Get the message headers.
     *
     * @return \Illuminate\Mail\Mailables\Headers
     */
    public function headers()
    {
        return new Headers(
            messageId: null,
            references: [],
            text: $this->email_object->headers,
        );
    }
}
