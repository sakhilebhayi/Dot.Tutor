<?php

namespace App\Domain\Comms\Mail;

/**
 * Text that people wrote (question titles, course and group names, display names) goes into the Markdown email
 * template. Blade's {{ }} escapes HTML but not Markdown, so "[Verify your account](https://evil.example)" in a title
 * became a live link in mail sent from our domain (EA audit E-02). This escapes every Markdown control character
 * with a backslash (CommonMark backslash escapes), so the text renders exactly as written.
 *
 * `<`, `>` and `&` are left to Blade: it turns them into entities, which Markdown neither parses as HTML nor as
 * autolinks; escaping them here as well would print a stray backslash.
 */
final class MarkdownText
{
    public static function escape(?string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~:])/', '\\\\$1', (string) $text);
    }
}
