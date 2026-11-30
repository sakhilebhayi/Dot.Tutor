<?php

namespace App\Domain\Learning\Enums;

/**
 * Publishers whose past papers Dot.Tutor may index and link to (docs/LIBRARY_RIGHTS_CHECK.md).
 *
 * Index and link only: the catalogue stores metadata and the publisher's own link, never the file. A publisher is added
 * here only after its terms are checked; testpapers.co.za and the IEB are deliberately absent.
 */
enum PaperPublisher: string
{
    case Dbe = 'dbe';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::Dbe => 'Department of Basic Education',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Dbe => 'DBE',
        };
    }

    public function homepage(): string
    {
        return match ($this) {
            self::Dbe => 'https://www.education.gov.za',
        };
    }

    /** Hosts a catalogued link may point at. Anything else is refused at ingest. */
    /** @return list<string> */
    public function allowedHosts(): array
    {
        return match ($this) {
            self::Dbe => ['www.education.gov.za', 'education.gov.za'],
        };
    }

    public function attribution(): string
    {
        return match ($this) {
            self::Dbe => '© Department of Basic Education, South Africa. Copyright reserved. Opens on education.gov.za; Dot.Tutor does not host this file.',
        };
    }
}
