<?php

namespace App\Livewire\Admin;

use App\Services\CustomText;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Customizable texts, one tab per CustomText group. Every tab is saved together.
 */
class TextsManagement extends Component
{
    /**
     * Custom values keyed by setting key (empty = default text).
     *
     * @var array<string, string>
     */
    public array $texts = [];

    /**
     * Displayed group (CustomText::groups() key).
     */
    #[Url]
    public string $tab = '';

    public function mount(): void
    {
        foreach (CustomText::keys() as $key) {
            $this->texts[$key] = CustomText::stored($key);
        }
    }

    public function save(): void
    {
        $rules = [];
        foreach (CustomText::definitions() as $key => $definition) {
            $rules["texts.{$key}"] = [
                'nullable',
                'string',
                $definition['multiline'] ? 'max:5000' : 'max:255',
                static function (string $attribute, mixed $value, \Closure $fail) use ($key): void {
                    $unknown = CustomText::unknownPlaceholders($key, (string) $value);
                    if ($unknown !== []) {
                        $fail('Variable inconnue pour ce texte : '.implode(', ', $unknown).'.');
                    }
                },
            ];
        }

        try {
            $this->validate($rules);
        } catch (ValidationException $exception) {
            $this->showFirstErrorTab(array_keys($exception->errors()));

            throw $exception;
        }

        foreach (CustomText::keys() as $key) {
            CustomText::set($key, $this->texts[$key] ?? '');
        }

        session()->flash('message', 'Textes enregistrés avec succès.');

        $this->redirectRoute('admin.texts-management', ['tab' => $this->currentTab()]);
    }

    /**
     * Fill the field with the default text, as a base for editing.
     */
    public function useDefault(string $key): void
    {
        if (array_key_exists($key, $this->texts)) {
            $this->texts[$key] = CustomText::default($key);
        }
    }

    /**
     * Clear a custom text so the default one is used again.
     */
    public function resetText(string $key): void
    {
        if (array_key_exists($key, $this->texts)) {
            $this->texts[$key] = '';
        }
    }

    /**
     * Displayed group, the first one when the tab is unknown.
     */
    private function currentTab(): string
    {
        $groups = CustomText::groups();

        return array_key_exists($this->tab, $groups) ? $this->tab : array_key_first($groups);
    }

    /**
     * Open the tab holding the first invalid text, unless the current tab has one.
     *
     * @param  array<int, string>  $errorKeys  Error keys such as "texts.{setting key}"
     */
    private function showFirstErrorTab(array $errorKeys): void
    {
        $errorGroups = $this->groupsOfErrors($errorKeys);

        if ($errorGroups !== [] && ! in_array($this->currentTab(), $errorGroups, true)) {
            $this->tab = $errorGroups[0];
        }
    }

    /**
     * Groups holding an invalid text, in display order.
     *
     * @param  array<int, string>  $errorKeys  Error keys such as "texts.{setting key}"
     * @return array<int, string>
     */
    private function groupsOfErrors(array $errorKeys): array
    {
        $groups = [];
        foreach ($errorKeys as $errorKey) {
            $group = CustomText::groupOf((string) str($errorKey)->after('texts.'));
            if ($group !== null) {
                $groups[$group] = true;
            }
        }

        return array_values(array_intersect(array_keys(CustomText::groups()), array_keys($groups)));
    }

    public function render()
    {
        $groups = CustomText::groups();
        $currentTab = $this->currentTab();

        return view('livewire.admin.texts-management', [
            'tabs' => array_map(static fn (array $group): string => $group['tab'], $groups),
            'currentTab' => $currentTab,
            'group' => $groups[$currentTab],
            'tabsWithErrors' => $this->groupsOfErrors($this->getErrorBag()->keys()),
            'placeholders' => array_map(
                static fn (string $key): array => CustomText::placeholders($key),
                array_combine(CustomText::keys(), CustomText::keys())
            ),
        ]);
    }
}
