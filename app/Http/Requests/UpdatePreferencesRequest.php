<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdatePreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'remote_floor' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000000'],
            'onsite_floor' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000000'],
            'hard_min' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000000'],
            'onsite_states' => ['sometimes', 'array', 'max:60'],
            'onsite_states.*' => ['string', 'size:2', 'alpha'],
            'include_titles' => ['sometimes', 'array', 'max:100'],
            'include_titles.*' => ['string', 'max:200'],
            'exclude_titles' => ['sometimes', 'array', 'max:100'],
            'exclude_titles.*' => ['string', 'max:200'],
            'include_stack' => ['sometimes', 'array', 'max:100'],
            'include_stack.*' => ['string', 'max:100'],
            'exclude_stack' => ['sometimes', 'array', 'max:100'],
            'exclude_stack.*' => ['string', 'max:100'],
            // The two "worth my time" gates, in percent.
            'min_match_percent' => ['sometimes', 'required', 'integer', 'min:0', 'max:100'],
            'min_fit_percent' => ['sometimes', 'required', 'integer', 'min:0', 'max:100'],
            // Empty/null resets to the default criteria.
            'scoring_criteria' => ['sometimes', 'nullable', 'string', 'max:10000'],
            // Hand-corrections to the text extracted from the uploaded file.
            'resume_text' => ['sometimes', 'nullable', 'string', 'max:100000'],
            // What application prep may type into a form (blank = read from the resume).
            'application_profile' => ['sometimes', 'nullable', 'array:first_name,last_name,email,phone,linkedin,website,location'],
            'application_profile.first_name' => ['nullable', 'string', 'max:100'],
            'application_profile.last_name' => ['nullable', 'string', 'max:100'],
            'application_profile.email' => ['nullable', 'email', 'max:200'],
            'application_profile.phone' => ['nullable', 'string', 'max:40'],
            'application_profile.linkedin' => ['nullable', 'url', 'max:300'],
            'application_profile.website' => ['nullable', 'url', 'max:300'],
            'application_profile.location' => ['nullable', 'string', 'max:200'],
            // Extra experience/notes drawn on for draft answers (empty = resume only).
            'application_context' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('onsite_states'))) {
            $this->merge(['onsite_states' => array_map(fn ($s) => is_string($s) ? strtoupper(trim($s)) : $s, $this->input('onsite_states'))]);
        }
    }
}
