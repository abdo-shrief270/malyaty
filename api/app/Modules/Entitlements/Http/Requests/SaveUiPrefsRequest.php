<?php

namespace App\Modules\Entitlements\Http\Requests;

use App\Modules\Kernel\Modules\ModuleRegistry;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class SaveUiPrefsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Widget, nav and quick-action keys are not checked against the modules: a client may know a key before
        // the API ships it, and keys nobody knows are ignored when the capabilities are built.
        $key = ['string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'];

        return [
            'hidden_modules' => ['sometimes', 'array', 'max:200', $this->hideable(...)],
            'hidden_modules.*' => $key,
            'dashboard_layout' => ['sometimes', 'array:order,hidden'],
            'dashboard_layout.order' => ['sometimes', 'array', 'max:200'],
            'dashboard_layout.order.*' => $key,
            'dashboard_layout.hidden' => ['sometimes', 'array', 'max:200'],
            'dashboard_layout.hidden.*' => $key,
            'nav_order' => ['sometimes', 'array', 'max:200'],
            'nav_order.*' => $key,
            'quick_actions' => ['sometimes', 'array', 'max:200'],
            'quick_actions.*' => $key,
        ];
    }

    /**
     * PUT replaces everything: what the request leaves out goes back to the default.
     *
     * @return array{hidden_modules: list<string>, dashboard_layout: array{order: list<string>, hidden: list<string>}, nav_order: list<string>, quick_actions: list<string>}
     */
    public function prefs(): array
    {
        return [
            'hidden_modules' => $this->strings('hidden_modules'),
            'dashboard_layout' => ['order' => $this->strings('dashboard_layout.order'), 'hidden' => $this->strings('dashboard_layout.hidden')],
            'nav_order' => $this->strings('nav_order'),
            'quick_actions' => $this->strings('quick_actions'),
        ];
    }

    /**
     * @return list<string>
     */
    private function strings(string $key): array
    {
        $value = $this->validated($key, []);

        return is_array($value) ? array_values(array_unique(array_filter($value, 'is_string'))) : [];
    }

    /** Only feature modules that can be switched off can be hidden: the app has no home without the core ones. */
    private function hideable(string $attribute, mixed $value, Closure $fail): void
    {
        $modules = app(ModuleRegistry::class);
        $unknown = [];
        foreach (is_array($value) ? $value : [] as $key) {
            $manifest = is_string($key) ? $modules->find($key) : null;
            if ($manifest === null || $manifest->alwaysOn()) {
                $unknown[] = is_string($key) ? $key : '?';
            }
        }

        if ($unknown !== []) {
            $fail(__('entitlements::errors.module_unknown', ['keys' => implode(', ', $unknown)]));
        }
    }
}
