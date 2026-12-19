<?php

namespace App\Services\Fixtures\Forms;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FormDefinition
{
    public function read(Request $request): array
    {
        if (array_diff(array_keys($request->all()), ['title', 'allow_edit', 'mode', 'sections']) !== []) {
            $this->invalid('definition', 'Unsupported definition setting.');
        }

        $definition = $request->validate([
            'title' => 'required|string|max:160',
            'allow_edit' => 'required|boolean',
            'mode' => 'sometimes|in:login',
            'sections' => 'required|array|list|max:20',
            'sections.*' => 'array:questions,branch',
            'sections.*.questions' => 'required|array|list|max:30',
            'sections.*.questions.*' => 'array:key,label,type,required,options',
            'sections.*.questions.*.key' => 'required|string|regex:/^[a-z][a-z0-9_]{0,39}$/D|distinct:strict',
            'sections.*.questions.*.label' => 'required|string|max:200',
            'sections.*.questions.*.type' => 'required|in:text,choice,integer',
            'sections.*.questions.*.required' => 'required|boolean',
            'sections.*.questions.*.options' => 'sometimes|required|array|list|max:30',
            'sections.*.questions.*.options.*' => 'required|string|max:100',
            'sections.*.branch' => 'sometimes|required|array:question,option,target',
            'sections.*.branch.question' => 'required_with:sections.*.branch|string',
            'sections.*.branch.option' => 'required_with:sections.*.branch|string',
            'sections.*.branch.target' => 'required_with:sections.*.branch|integer',
        ]);
        foreach ($definition['sections'] as $index => $section) {
            $branch = $section['branch'] ?? null;
            $options = [];
            foreach ($section['questions'] as $question) {
                $values = $question['options'] ?? [];
                if (($question['type'] === 'choice') !== ($values !== []) || count(array_unique($values)) !== count($values)) {
                    $this->invalid('sections', 'Invalid choice options.');
                }
                $options[$question['key']] = $values;
            }
            if ($branch !== null && ($branch['target'] <= $index || $branch['target'] >= count($definition['sections']) || ! in_array($branch['option'], $options[$branch['question']] ?? [], true))) {
                $this->invalid('sections', 'Branch must reference a local option and a later section.');
            }
        }

        return $definition + ['mode' => 'login'];
    }

    public function validateAnswers(Request $request, array $definition): array
    {
        $answers = $request->validate(['answers' => 'present|array|max:600'])['answers'];
        $visible = [];
        for ($i = 0; isset($definition['sections'][$i]); $i++) {
            $section = $definition['sections'][$i];
            foreach ($section['questions'] as $question) {
                $key = $question['key'];
                $visible[] = $key;
                $value = $answers[$key] ?? null;
                if ($value === null && ! $question['required']) {
                    continue;
                }
                $valid = match ($question['type']) {
                    'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 2000,
                    'choice' => in_array($value, $question['options'], true),
                    'integer' => is_int($value),
                    default => false,
                };
                if (! $valid) {
                    $this->invalid('answers.'.$key, 'Invalid or missing answer.');
                }
            }
            $branch = $section['branch'] ?? null;
            if ($branch !== null && ($answers[$branch['question']] ?? null) === $branch['option']) {
                $i = $branch['target'] - 1;
            }
        }
        if (array_diff(array_keys($answers), $visible) !== []) {
            $this->invalid('answers', 'Unknown or hidden answer.');
        }

        return ['visible' => $visible, 'answers' => $answers];
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
