<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Validation\Fixtures;

use Hypervel\Foundation\Http\FormRequest;
use Hypervel\Support\Fluent;
use Hypervel\Validation\Rule;

class BenchmarkFormRequest extends FormRequest
{
    /**
     * Authorize the form submission.
     */
    public function authorize(): bool
    {
        return $this->isMethod('POST');
    }

    /**
     * Choose the rules for this request.
     */
    public function rules(): array
    {
        return self::declarations($this->header('Shape'));
    }

    /**
     * Supply identical declarations to the request and individual validation phases.
     */
    public static function declarations(string $shape): array
    {
        return match ($shape) {
            'flat' => ['name' => 'required|string|max:100', 'count' => 'required|integer|min:1', 'active' => 'required|boolean'],
            'list' => [
                'name' => ['required', 'string', 'max:100'],
                'count' => ['required', 'integer', 'min:1'],
                'active' => ['required', 'boolean'],
            ],
            'conditional' => [
                'name' => ['required', 'string', Rule::when(static fn (Fluent $data): bool => $data->active, 'max:100')],
                'count' => 'required|integer|min:1',
                'active' => 'required|boolean',
            ],
            'wildcard' => [
                'rows' => 'required|array',
                'rows.*.name' => 'required|string|max:100',
                'rows.*.count' => 'required|integer|min:1',
                'rows.*.active' => 'required|boolean',
            ],
            'missing' => ['name' => 'nullable|string|max:100', 'count' => 'integer|min:1', 'active' => 'nullable|boolean'],
            'escaped' => ['name\.here' => 'required|string|max:100', 'count\*' => 'required|integer|min:1', 'active' => 'required|boolean'],
        };
    }
}
