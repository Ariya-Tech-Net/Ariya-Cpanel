<?php

namespace App\Schemas\Admin;

use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Schemas\ResourceForm;

class AdminForm extends ResourceForm
{
    protected function fields(mixed $model): array
    {
        return [
            DynamicInput::text('name', 'Name')->value($model?->name)->required(),
            DynamicInput::email('email', 'Email')->value($model?->email)->required(),
            DynamicInput::password('password', 'Password')->required($model === null)
                ->helper($model ? 'Leave empty to keep the current password.' : 'At least 10 characters.'),
        ];
    }

    protected function submitUrl(mixed $model): string
    {
        return $model ? route('admin.admins.update', $model) : route('admin.admins.store');
    }

    protected function method(mixed $model): FormMethods
    {
        return $model ? FormMethods::Put : FormMethods::Post;
    }

    protected function redirectTo(mixed $model): string|array|null
    {
        return '/admins';
    }

    protected function createTitle(): ?string
    {
        return 'Add an admin';
    }

    protected function editTitle(mixed $model): ?string
    {
        return 'Edit ' . $model->name;
    }
}
