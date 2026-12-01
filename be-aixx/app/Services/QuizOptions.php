<?php

namespace App\Services;

use App\Models\TrainingQuestion;

/**
 * Shuffled answer options shared by module quizzes and the certification exam.
 * An attempt item stores options_mapping (displayed letter => original letter);
 * learners only ever see and send displayed letters.
 */
class QuizOptions
{
    public const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F'];

    /** A random displayed => original mapping for a question. */
    public static function shuffledMapping(TrainingQuestion $question): array
    {
        $letters = array_slice(self::LETTERS, 0, count($question->options ?? []));
        $shuffled = $letters;
        shuffle($shuffled);

        return array_combine($letters, $shuffled);
    }

    /** Options keyed by displayed letter. */
    public static function display(TrainingQuestion $question, array $mapping): array
    {
        $options = array_values($question->options ?? []);
        $out = [];
        foreach ($mapping as $display => $original) {
            $out[$display] = $options[ord($original) - ord('A')] ?? null;
        }
        ksort($out);

        return $out;
    }

    /** Displayed letter of the correct answer. */
    public static function correctDisplay(TrainingQuestion $question, array $mapping): ?string
    {
        return array_search(strtoupper((string) $question->correct_answer), $mapping, true) ?: null;
    }

    /** Whether a displayed letter maps to the correct original answer. */
    public static function isCorrect(TrainingQuestion $question, array $mapping, ?string $selected): bool
    {
        $original = $selected !== null ? ($mapping[strtoupper($selected)] ?? null) : null;

        return $original !== null && strtoupper($original) === strtoupper((string) $question->correct_answer);
    }
}
