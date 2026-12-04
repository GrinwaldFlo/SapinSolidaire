<?php

namespace App\Mail\Transport;

use Illuminate\Support\Str;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Writes every email to a folder instead of sending it: the raw message (.eml)
 * and a JSON summary (recipients, subject, bodies, links) read by the system tests.
 * Registered only outside production (AppServiceProvider).
 */
class FileTransport extends AbstractTransport
{
    public function __construct(private readonly string $path)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if (! is_dir($this->path)) {
            mkdir($this->path, 0775, true);
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $recipients = array_map(fn (Address $address): string => $address->getAddress(), $message->getEnvelope()->getRecipients());
        $sentAt = now();

        $basename = $sentAt->format('Ymd-His-u').'_'.Str::slug($recipients[0] ?? 'inconnu').'_'.Str::random(4);

        file_put_contents("{$this->path}/{$basename}.eml", $message->toString());
        file_put_contents("{$this->path}/{$basename}.json", json_encode(
            $this->summary($email, $recipients, $sentAt->toIso8601String(), "{$basename}.eml"),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * @param  array<int, string>  $recipients
     * @return array<string, mixed>
     */
    private function summary(Email $email, array $recipients, string $sentAt, string $emlFile): array
    {
        $html = (string) $email->getHtmlBody();

        return [
            'sent_at' => $sentAt,
            'to' => $recipients,
            'from' => array_map(fn (Address $address): string => $address->getAddress(), $email->getFrom()),
            'reply_to' => array_map(fn (Address $address): string => $address->getAddress(), $email->getReplyTo()),
            'subject' => (string) $email->getSubject(),
            'html' => $html,
            'text' => (string) $email->getTextBody(),
            'links' => self::links($html),
            'eml_file' => $emlFile,
        ];
    }

    /**
     * Unique href targets of the HTML body, in order of appearance.
     *
     * @return array<int, string>
     */
    public static function links(string $html): array
    {
        preg_match_all('/href=["\']([^"\']+)["\']/i', $html, $matches);

        return array_values(array_unique(array_map(
            fn (string $href): string => html_entity_decode($href, ENT_QUOTES | ENT_HTML5),
            $matches[1]
        )));
    }

    public function __toString(): string
    {
        return 'file://'.$this->path;
    }
}
