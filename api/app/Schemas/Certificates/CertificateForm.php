<?php

namespace App\Schemas\Certificates;

use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Schemas\ResourceForm;

class CertificateForm extends ResourceForm
{
    protected function fields(mixed $model): array
    {
        return [
            DynamicInput::tags('domains', 'Domains')->required()
                ->helper('Every name the certificate should cover. Each must already point at this server (A record) — Let\'s Encrypt checks over HTTP.'),
            DynamicInput::text('cert_name', 'Certificate name')->optional()
                ->helper('Defaults to the first domain. Re-using an existing name expands that certificate.'),
            DynamicInput::boolean('staging', 'Test mode (Let\'s Encrypt staging — not trusted by browsers)')->value(false)->optional(),
        ];
    }

    protected function submitUrl(mixed $model): string
    {
        return route('admin.certificates.store');
    }

    protected function redirectTo(mixed $model): string|array|null
    {
        return '/certificates';
    }

    protected function createTitle(): ?string
    {
        return 'Issue an SSL certificate';
    }

    protected function actionLabel(mixed $model): ?string
    {
        return 'Issue certificate';
    }
}
