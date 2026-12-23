<?php

namespace App\Schemas\Mail;

use App\Models\Mail\Forwarder;
use App\Models\Mail\MailDomain;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Schemas\ResourceForm;

class ForwarderForm extends ResourceForm
{
    public function __construct(private readonly ?int $domainId = null, private readonly ?string $redirect = null)
    {
    }

    protected function fields(mixed $model): array
    {
        /** @var Forwarder|null $model */
        $domains = MailDomain::query()->orderBy('name')->get()
            ->map(fn ($d) => new SelectInputValue((string) $d->id, '@' . $d->name))->all();

        [$local] = $model ? explode('@', $model->source, 2) + [null] : [null];

        return [
            DynamicInput::text('local', 'Address')->value($local)->required()->placeholder('sales')
                ->helper('The part before the @. Use * to catch every address of the domain.'),
            DynamicInput::select('domain_id', 'Domain')->staticOptions($domains)
                ->value((string) ($model?->domain_id ?? $this->domainId ?? ''))->required(),
            DynamicInput::tags('destinations', 'Forward to')->value($model ? array_map('trim', explode(',', $model->destination)) : [])->required()
                ->helper('One or more email addresses.'),
        ];
    }

    protected function submitUrl(mixed $model): string
    {
        return $model ? route('admin.mail.forwarders.update', $model->id) : route('admin.mail.forwarders.store');
    }

    protected function method(mixed $model): FormMethods
    {
        return $model ? FormMethods::Put : FormMethods::Post;
    }

    protected function redirectTo(mixed $model): string|array|null
    {
        return $this->redirect ?? '/mail/forwarders';
    }

    protected function createTitle(): ?string
    {
        return 'Add a forwarder';
    }

    protected function editTitle(mixed $model): ?string
    {
        return 'Edit forwarder ' . $model->source;
    }

    protected function deleteUrl(mixed $model): ?string
    {
        return route('admin.mail.forwarders.destroy', $model->id);
    }
}
