<?php

namespace App\Schemas\Mail;

use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Schemas\ResourceForm;

class MailDomainForm extends ResourceForm
{
    protected function fields(mixed $model): array
    {
        return [
            DynamicInput::text('name', 'Domain')->required()->placeholder('example.com'),
            DynamicInput::boolean('dkim', 'Generate a DKIM signing key')->value(true)->optional(),
            DynamicInput::boolean('apply_dns', 'Publish MX, SPF, DKIM and DMARC records in Cloudflare')->value(true)->optional(),
        ];
    }

    protected function submitUrl(mixed $model): string
    {
        return route('admin.mail.domains.store');
    }

    protected function redirectTo(mixed $model): string|array|null
    {
        return '/mail/domains';
    }

    protected function createTitle(): ?string
    {
        return 'Add an email domain';
    }

    protected function actionLabel(mixed $model): ?string
    {
        return 'Add domain';
    }
}
