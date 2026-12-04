<?php

namespace Tests\Browser\System\Support;

use PHPUnit\Framework\ExpectationFailedException;

/**
 * One email written by the "file" mailer (JSON summary).
 */
final class SentMail
{
    /**
     * @param  array<int, string>  $to
     * @param  array<int, string>  $links
     * @param  array<int, string>  $replyTo
     */
    private function __construct(
        public readonly string $file,
        public readonly array $to,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly array $links,
        public readonly array $replyTo,
    ) {
        //
    }

    public static function fromFile(string $file): self
    {
        $data = json_decode((string) file_get_contents($file), true);

        return new self(
            basename($file),
            $data['to'] ?? [],
            $data['subject'] ?? '',
            $data['html'] ?? '',
            $data['text'] ?? '',
            $data['links'] ?? [],
            $data['reply_to'] ?? [],
        );
    }

    public function isFor(string $email): bool
    {
        return in_array(mb_strtolower($email), array_map('mb_strtolower', $this->to), true);
    }

    /**
     * Path (without host) of the family form link of the email (/cadeau/{token}).
     */
    public function formLink(): string
    {
        foreach ($this->links as $link) {
            $path = (string) parse_url($link, PHP_URL_PATH);

            if (str_starts_with($path, '/cadeau/')) {
                return $path;
            }
        }

        throw new ExpectationFailedException("L'e-mail « {$this->subject} » ne contient pas de lien vers le formulaire.");
    }

    public function hasFormLink(): bool
    {
        return collect($this->links)->contains(fn (string $link): bool => str_contains($link, '/cadeau/'));
    }

    /**
     * Check that the text version of the email contains each given text (spaces normalized).
     */
    public function assertContains(string ...$texts): self
    {
        $body = self::normalize($this->text.' '.strip_tags($this->html));

        foreach ($texts as $text) {
            if (! str_contains($body, self::normalize($text))) {
                throw new ExpectationFailedException(
                    "L'e-mail « {$this->subject} » ne contient pas « {$text} ».\nTexte : ".mb_substr(self::normalize($this->text), 0, 1500)
                );
            }
        }

        return $this;
    }

    public function assertSubjectContains(string $text): self
    {
        if (! str_contains($this->subject, $text)) {
            throw new ExpectationFailedException("Objet inattendu : « {$this->subject} » (attendu : contient « {$text} »).");
        }

        return $this;
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));
    }
}
