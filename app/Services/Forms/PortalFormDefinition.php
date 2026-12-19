<?php

namespace App\Services\Forms;

use Illuminate\Validation\ValidationException;

final class PortalFormDefinition
{
    private const OPTION_TYPES = ['single_choice', 'multiple_choice', 'dropdown'];

    private const TEXT_TYPES = ['short_text', 'paragraph'];

    public function normalize(array $definition): array
    {
        $definition += ['mode' => 'login', 'allow_response_edit' => false];
        $definition['allow_response_edit'] = (bool) $definition['allow_response_edit'];
        $positions = array_flip(array_column($definition['sections'], 'key'));
        foreach ($definition['sections'] as $position => &$section) {
            $conditions = [];
            foreach ($section['questions'] as &$question) {
                $this->normalizeQuestion($question);
                if (in_array($question['type'], ['single_choice', 'dropdown'], true)) {
                    $conditions[$question['key']] = array_column($question['options'], 'key');
                }
            }
            unset($question);
            $branch = $section['branch'] ?? null;
            if ($branch !== null && (($positions[$branch['target']] ?? -1) <= $position
                || ! in_array($branch['option'], $conditions[$branch['question']] ?? [], true))) {
                $this->invalid('definition.sections', 'Branch must reference a choice in its section and a later section.');
            }
        }
        unset($section);

        return $definition;
    }

    public function preview(array $definition, array $answers): array
    {
        $visible = [];
        $sections = $definition['sections'];
        $positions = array_flip(array_column($sections, 'key'));
        for ($position = 0; isset($sections[$position]); $position++) {
            $section = $sections[$position];
            foreach ($section['questions'] as $question) {
                $key = $question['key'];
                $value = $answers[$key] ?? null;
                $visible[] = $key;
                if ($value === null && ! $question['required']) {
                    continue;
                }
                if (! $this->validAnswer($question, $value)) {
                    $this->invalid('answers.'.$key, 'Invalid or missing answer.');
                }
            }
            $branch = $section['branch'] ?? null;
            if ($branch !== null && ($answers[$branch['question']] ?? null) === $branch['option']) {
                $position = $positions[$branch['target']] - 1;
            }
        }
        if (array_diff(array_keys($answers), $visible) !== []) {
            $this->invalid('answers', 'Unknown or hidden answer.');
        }

        return ['visible' => $visible, 'answers' => $answers];
    }

    public function encode(array $definition): string
    {
        return json_encode($this->ordered($definition), JSON_THROW_ON_ERROR);
    }

    private function normalizeQuestion(array &$question): void
    {
        $optionKeys = array_column($question['options'] ?? [], 'key');
        if (in_array($question['type'], self::OPTION_TYPES, true) !== ($optionKeys !== [])
            || count(array_unique($optionKeys)) !== count($optionKeys)) {
            $this->invalid('definition.sections', 'Only choice questions use options, and option keys must be unique.');
        }
        if (isset($question['max_length'])) {
            if (! in_array($question['type'], self::TEXT_TYPES, true)) {
                $this->invalid('definition.sections', 'Only text questions support a length limit.');
            }
            $question['max_length'] = (int) $question['max_length'];
        }
        $question['required'] = (bool) $question['required'];
    }

    private function validAnswer(array $question, mixed $value): bool
    {
        $options = array_column($question['options'] ?? [], 'key');

        return match ($question['type']) {
            'short_text', 'paragraph' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= ($question['max_length'] ?? 2000),
            'single_choice', 'dropdown' => in_array($value, $options, true),
            'multiple_choice' => is_array($value) && array_is_list($value) && $value !== []
                && array_all($value, fn ($option) => in_array($option, $options, true))
                && count(array_unique($value)) === count($value),
            'date' => is_string($value) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]),
            default => false,
        };
    }

    private function ordered(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(fn ($value) => is_array($value) ? $this->ordered($value) : $value, $values);
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
