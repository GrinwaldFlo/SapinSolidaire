<?php

namespace Tests\Browser\Guide\Support;

use App\SystemTests\SystemTestJournal;
use App\SystemTests\SystemTestPaths;
use Symfony\Component\Process\Process;
use Tests\Browser\System\Support\BrowserSession;
use Tests\Browser\System\Support\SentMail;
use Tests\Browser\System\Support\SystemTestCase;

/**
 * Writes the illustrated guide to the run journal: chapters, then steps made of an explanation and
 * a screenshot of the page as it is when step() is called, with numbered marks on the elements explained.
 */
final class Guide
{
    /** Who does the chapter: label and color on the page (see system-tests.guide). */
    public const ACTOR_ADMIN = 'admin';

    public const ACTOR_FAMILY = 'family';

    public const ACTOR_VALIDATOR = 'validator';

    public const ACTOR_ORGANIZER = 'organizer';

    public const ACTOR_RECEPTION = 'reception';

    /** The families use their phone, the team a computer. */
    private const PHONE = [430, 760];

    private const DESKTOP = [1280, 720];

    private const MAIL = [680, 400];

    private int $chapter = 0;

    private int $step = 0;

    /** @var array<int, string> */
    private array $missingMarks = [];

    /**
     * @param  string  $text  Markdown
     */
    public function chapter(string $title, string $actor, string $text): void
    {
        $this->chapter++;
        $this->step = 0;

        SystemTestJournal::record(SystemTestJournal::GUIDE_CHAPTER, [
            'number' => $this->chapter,
            'title' => $title,
            'actor' => $actor,
            'text' => $text,
        ]);
    }

    /**
     * Step on a page of the team (computer screen).
     *
     * @param  string  $text  Markdown
     * @param  array<string, string>  $marks  Element => explanation: a CSS selector, or "text=..." for the
     *                                        smallest visible element with this text (its button, link or row)
     * @param  ?string  $only  CSS selector of the only part of the page to show (e.g. the page lists real people)
     * @param  ?string  $hide  CSS selector of elements left out of the screenshot
     */
    public function step(string $title, string $text, BrowserSession $browser, array $marks = [], ?string $only = null, ?string $hide = null): void
    {
        $this->record($title, $text, $marks, 'desktop', $this->capture($browser, self::DESKTOP, $marks, $only, $hide));
    }

    /**
     * Step on a page of the family (phone screen).
     *
     * @param  array<string, string>  $marks
     */
    public function phone(string $title, string $text, BrowserSession $browser, array $marks = []): void
    {
        $this->record($title, $text, $marks, 'phone', $this->capture($browser, self::PHONE, $marks));
    }

    /**
     * Step showing an email received by the family.
     */
    public function mail(string $title, string $text, SentMail $mail): void
    {
        $browser = BrowserSession::open(SystemTestCase::mailPath($mail));
        $this->record($title, $text, [], 'mail', $this->capture($browser, self::MAIL, []), $mail->subject);
    }

    /**
     * Step showing the first page of a PDF (without picture when pdftoppm is not installed).
     */
    public function pdf(string $title, string $text, string $content): void
    {
        $name = sprintf('%02d-%02d-pdf', $this->chapter, $this->step + 1);
        $process = new Process(['pdftoppm', '-singlefile', '-png', '-r', '90', '-', SystemTestPaths::screenshots($name)]);
        $process->setInput($content);
        $process->run();

        if ($process->isSuccessful()) {
            $this->cropWhiteBorders(SystemTestPaths::screenshots($name.'.png'));
        }

        $this->record($title, $text, [], 'document', $process->isSuccessful() ? "screenshots/{$name}.png" : null);
    }

    private function cropWhiteBorders(string $file): void
    {
        $cropped = imagecropauto(imagecreatefrompng($file), IMG_CROP_WHITE);

        if ($cropped !== false) {
            imagepng($cropped, $file);
        }
    }

    /**
     * Every element explained must exist on its page. Checked at the end, to list all the missing ones at once.
     */
    public function finish(): void
    {
        expect($this->missingMarks)->toBe([], 'Éléments à montrer introuvables');
    }

    /**
     * @param  array<string, string>  $marks
     */
    private function record(string $title, string $text, array $marks, string $kind, ?string $image, ?string $subject = null): void
    {
        SystemTestJournal::record(SystemTestJournal::GUIDE_STEP, [
            'chapter' => $this->chapter,
            'number' => ++$this->step,
            'title' => $title,
            'text' => $text,
            'marks' => array_values($marks),
            'kind' => $kind,
            'image' => $image,
            'subject' => $subject,
        ]);
    }

    /**
     * Screenshot of the whole page at the given screen size, then the page is put back as it was.
     *
     * @param  array{0: int, 1: int}  $size
     * @param  array<string, string>  $marks
     */
    private function capture(BrowserSession $browser, array $size, array $marks, ?string $only = null, ?string $hide = null): string
    {
        [$width, $height] = $size;
        $browser->assertNothingBlocked();
        $browser->page->resize($width, $height);
        $browser->settle();

        // Window as high as the page: marks and dialogs (fixed on the screen) keep their place on the picture
        $browser->page->resize($width, max($height, (int) $browser->script('() => document.documentElement.scrollHeight')));
        $browser->settle();

        $missing = $browser->script((string) file_get_contents(__DIR__.'/annotate.js'), [
            array_keys($marks), $this->replacements(), $hide, $only,
        ]);
        foreach ($missing as $mark) {
            $this->missingMarks[] = "{$this->chapter}.".($this->step + 1)." : {$mark} (".$browser->url().')';
        }

        try {
            return $browser->screenshot(sprintf('%02d-%02d', $this->chapter, $this->step + 1), $only);
        } finally {
            $browser->script('() => window.__guideRestore()');
            $browser->page->resize($width, $height);
        }
    }

    /**
     * Texts that only exist in the tests, replaced on the pictures.
     *
     * @return array<string, string>
     */
    private function replacements(): array
    {
        return [
            config('system_tests.season_prefix').' ' => '',
            config('system_tests.admin.name') => 'Équipe Administration',
            config('system_tests.email_domain') => 'example.org',
            rtrim((string) config('app.url'), '/') => 'https://sapin.example.org',
        ];
    }
}
