<?php

namespace Tests\Feature\Comms;

use App\Domain\Comms\Mail\CommsMail;
use App\Domain\Comms\Mail\MarkdownText;
use Tests\TestCase;

/** EA audit E-02 and E-10: what people write reaches the email exactly as written, never as a link or formatting. */
class CommsMailRenderingTest extends TestCase
{
    private function mail(string $heading, string $body): CommsMail
    {
        return new CommsMail($heading, $body, 'https://tutor.infodot.co.za/learn', 'Open lesson', 'Lessons', false, 'https://tutor.infodot.co.za/comms/preferences');
    }

    public function test_markdown_links_and_formatting_in_user_text_are_not_rendered(): void
    {
        $html = $this->mail(
            'New answer on [Verify your account](https://evil.example/login)',
            "Thandi wrote: **urgent** ![x](https://evil.example/p.png) <https://evil.example/auto> <b>bold</b>\n# not a heading\n1. not a list",
        )->render();

        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringNotContainsString('src="https://evil.example', $html);
        $this->assertStringNotContainsString('<strong>urgent</strong>', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('[Verify your account](https://evil.example/login)', html_entity_decode($html));
        $this->assertStringContainsString('**urgent**', html_entity_decode($html));
        $this->assertStringContainsString('# not a heading', html_entity_decode($html));

        // The platform's own button link is still a link.
        $this->assertStringContainsString('href="https://tutor.infodot.co.za/learn"', $html);
    }

    public function test_ordinary_text_reads_unchanged(): void
    {
        $html = html_entity_decode($this->mail('Lesson confirmed', "Grade 11 Maths with Thandi, Mon 1 Dec at 15:30 (R250.00). Isn't that great?")->render());

        $this->assertStringContainsString('Grade 11 Maths with Thandi, Mon 1 Dec at 15:30 (R250.00). Isn\'t that great?', $html);
        $this->assertStringNotContainsString('\\', strip_tags($html));
    }

    public function test_plain_text_version_has_no_escape_backslashes(): void
    {
        $text = view('comms::mail.notification-text', [
            'heading' => 'Question: [link](x)', 'body' => 'Body (with) *stars*', 'actionUrl' => null, 'actionLabel' => null,
            'categoryLabel' => 'Lessons', 'mandatory' => false, 'settingsUrl' => 'https://tutor.infodot.co.za/comms/preferences', 'ics' => null,
        ])->render();
        $this->assertStringContainsString('Question: [link](x)', html_entity_decode($text));
        $this->assertStringContainsString('Body (with) *stars*', html_entity_decode($text));

        $this->assertSame('a\\[b\\]\\(c\\) 1\\. \\#h \\*s\\* x\\_y', MarkdownText::escape('a[b](c) 1. #h *s* x_y'));
    }
}
