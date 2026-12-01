<?php

namespace App\Domain\Learning\Enums;

/** The examination sitting a past paper belongs to. */
enum PaperSession: string
{
    case November = 'november';
    case MayJune = 'may_june';
    case FebMarch = 'feb_march';
    case Supplementary = 'supplementary';
    case Exemplar = 'exemplar';
    case CommonPaper = 'common_paper';
    case AnnualAssessment = 'annual_assessment';
    case Diagnostic = 'diagnostic';
    case Gec = 'gec';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::November => 'November',
            self::MayJune => 'May/June',
            self::FebMarch => 'February/March',
            self::Supplementary => 'Supplementary',
            self::Exemplar => 'Exemplar',
            self::CommonPaper => 'Common paper',
            self::AnnualAssessment => 'Annual National Assessment',
            self::Diagnostic => 'Diagnostic test',
            self::Gec => 'General Education Certificate',
            self::Other => 'Other',
        };
    }
}
