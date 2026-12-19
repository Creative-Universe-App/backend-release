<?php

namespace App\Http\Forms;

use App\Services\Forms\PortalFormDefinition;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FormDraftInput
{
    public function __construct(private PortalFormDefinition $definitions) {}

    public function read(Request $request, array $metadata): array
    {
        if (array_diff_key($request->all(), $metadata + ['definition' => true]) !== []) {
            throw ValidationException::withMessages(['definition' => 'Unsupported draft fields.']);
        }
        $key = ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/D'];
        $data = $request->validate($metadata + [
            'definition' => ['required', 'array:title,description,confirmation,mode,allow_response_edit,sections'],
            'definition.title' => ['required', 'string', 'max:160'],
            'definition.description' => ['nullable', 'string', 'max:2000'],
            'definition.confirmation' => ['nullable', 'string', 'max:2000'],
            'definition.mode' => ['sometimes', 'required', 'in:login,public'],
            'definition.allow_response_edit' => ['sometimes', 'required', 'boolean'],
            'definition.sections' => ['present', 'array', 'list', 'max:20'],
            'definition.sections.*' => ['required', 'array:key,title,questions,branch'],
            'definition.sections.*.key' => [...$key, 'distinct:strict'],
            'definition.sections.*.title' => ['nullable', 'string', 'max:160'],
            'definition.sections.*.questions' => ['present', 'array', 'list', 'max:30'],
            'definition.sections.*.questions.*' => ['required', 'array:key,label,description,type,required,max_length,options'],
            'definition.sections.*.questions.*.key' => [...$key, 'distinct:strict'],
            'definition.sections.*.questions.*.label' => ['required', 'string', 'max:200'],
            'definition.sections.*.questions.*.description' => ['nullable', 'string', 'max:2000'],
            'definition.sections.*.questions.*.type' => ['required', 'in:short_text,paragraph,single_choice,multiple_choice,dropdown,date'],
            'definition.sections.*.questions.*.required' => ['required', 'boolean'],
            'definition.sections.*.questions.*.max_length' => ['sometimes', 'required', 'integer', 'min:1', 'max:2000'],
            'definition.sections.*.questions.*.options' => ['sometimes', 'required', 'array', 'list', 'max:30'],
            'definition.sections.*.questions.*.options.*' => ['required', 'array:key,label'],
            'definition.sections.*.questions.*.options.*.key' => $key,
            'definition.sections.*.questions.*.options.*.label' => ['required', 'string', 'max:100'],
            'definition.sections.*.branch' => ['sometimes', 'required', 'array:question,option,target'],
            'definition.sections.*.branch.question' => ['required_with:definition.sections.*.branch', 'string'],
            'definition.sections.*.branch.option' => ['required_with:definition.sections.*.branch', 'string'],
            'definition.sections.*.branch.target' => ['required_with:definition.sections.*.branch', 'string'],
        ]);
        $data['definition'] = $this->definitions->normalize($data['definition']);

        return $data;
    }
}
