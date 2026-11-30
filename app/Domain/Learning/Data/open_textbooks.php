<?php

/**
 * Openly licensed textbooks listed beside the past papers (docs/LIBRARY_RIGHTS_CHECK.md). Link only: each entry
 * opens the publisher's own read-online page; nothing is copied or hosted.
 *
 * Siyavula: every read-online page below was loaded on 2026-11-30 (HTTP 200, no sign-in) and carries Siyavula's
 * footer releasing its textbook content under CC BY 3.0. The downloadable PDFs are mostly CC BY-ND, so they are not
 * linked. Left out on purpose: Computer Applications Technology and Information Technology (closed copyright) and the
 * Grade 4-6 Natural Sciences books (their read-online pages are on another site that was not checked).
 *
 * @return list<array{grade: int, subject: string, title: string, url: string, language: string, publisher: string, licence: string, licence_url: string}>
 */
$siyavula = static fn (int $grade, string $subject, string $slug): array => [
    'grade' => $grade,
    'subject' => $subject,
    'title' => "{$subject} Grade {$grade}",
    'url' => "https://www.siyavula.com/read/za/{$slug}/grade-{$grade}",
    'language' => 'en',
    'publisher' => 'Siyavula Education',
    'licence' => 'CC BY 3.0',
    'licence_url' => 'https://creativecommons.org/licenses/by/3.0/',
];

return [
    $siyavula(7, 'Mathematics', 'mathematics'),
    $siyavula(8, 'Mathematics', 'mathematics'),
    $siyavula(9, 'Mathematics', 'mathematics'),
    $siyavula(10, 'Mathematics', 'mathematics'),
    $siyavula(11, 'Mathematics', 'mathematics'),
    $siyavula(12, 'Mathematics', 'mathematics'),
    $siyavula(10, 'Mathematical Literacy', 'mathematical-literacy'),
    $siyavula(10, 'Physical Sciences', 'physical-sciences'),
    $siyavula(11, 'Physical Sciences', 'physical-sciences'),
    $siyavula(12, 'Physical Sciences', 'physical-sciences'),
    $siyavula(10, 'Life Sciences', 'life-sciences'),
    $siyavula(7, 'Natural Sciences', 'natural-sciences'),
    $siyavula(8, 'Natural Sciences', 'natural-sciences'),
    $siyavula(9, 'Natural Sciences', 'natural-sciences'),
];
