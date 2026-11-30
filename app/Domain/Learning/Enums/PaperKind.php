<?php

namespace App\Domain\Learning\Enums;

/** What a catalogued past-paper file is. */
enum PaperKind: string
{
    case QuestionPaper = 'question_paper';
    case Memo = 'memo';
    case Addendum = 'addendum';
    case AnswerBook = 'answer_book';
    case DataFiles = 'data_files';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::QuestionPaper => 'Question paper',
            self::Memo => 'Memorandum',
            self::Addendum => 'Addendum',
            self::AnswerBook => 'Answer book',
            self::DataFiles => 'Data files',
            self::Other => 'Other',
        };
    }

    /** Sort order inside one paper: the question paper first, its memo next, then the extras. */
    public function position(): int
    {
        return match ($this) {
            self::QuestionPaper => 1,
            self::Memo => 2,
            self::Addendum => 3,
            self::AnswerBook => 4,
            self::DataFiles => 5,
            self::Other => 6,
        };
    }
}
