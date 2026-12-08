<?php

function gradeAssessmentAnswers(array $questions, string $scoring, $uniformPoints): array
{
    if (!$questions) {
        throw new InvalidArgumentException('This assessment has no questions.');
    }

    $score = 0;
    $total = 0;
    $correctCount = 0;

    foreach ($questions as $question) {
        $points = $scoring === 'uniform'
            ? (int) $uniformPoints
            : (int) $question['points'];

        $total += $points;

        $correct = json_decode($question['correct_answer'], true);
        $response = $question['response'] === null
            ? null
            : json_decode($question['response'], true);

        $isCorrect = false;

        if ($question['question_type'] === 'multiple') {
            if (is_array($correct) && is_array($response)) {
                $correctValues = $correct;
                $responseValues = $response;
                sort($correctValues);
                sort($responseValues);
                $isCorrect = $correctValues === $responseValues;
            }
        } elseif ($question['question_type'] === 'text') {
            if (is_string($correct) && is_string($response)) {
                $isCorrect =
                    mb_strtolower(trim($correct), 'UTF-8') ===
                    mb_strtolower(trim($response), 'UTF-8');
            }
        } elseif (is_string($correct) && is_string($response)) {
            $isCorrect = $correct === $response;
        }

        if ($isCorrect) {
            $score += $points;
            $correctCount++;
        }
    }

    return [
        'score' => $score,
        'total' => $total,
        'correct_count' => $correctCount,
    ];
}