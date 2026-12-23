<?php

namespace App\Schemas\Mail;

use App\Models\Mail\MailDomain;
use App\Models\Mail\Mailbox;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Schemas\ResourceForm;

class MailboxForm extends ResourceForm
{
    public function __construct(private readonly ?int $domainId = null, private readonly ?string $redirect = null)
    {
    }

    protected function fields(mixed $model): array
    {
        /** @var Mailbox|null $model */
        if ($model) {
            return [
                DynamicInput::text('email', 'Email account')->value($model->email)->disabled()->optional(),
                DynamicInput::password('password', 'New password')->required()->helper('At least 10 characters.'),
                DynamicInput::password('password_confirmation', 'Repeat the new password')->required(),
            ];
        }

        $domains = MailDomain::query()->orderBy('name')->get()
            ->map(fn ($d) => new SelectInputValue((string) $d->id, '@' . $d->name))->all();

        return [
            DynamicInput::text('local', 'Username')->required()->placeholder('info')
                ->helper('The part before the @.'),
            DynamicInput::select('domain_id', 'Domain')->staticOptions($domains)
                ->value($this->domainId ? (string) $this->domainId : null)->required(),
            DynamicInput::password('password', 'Password')->required()->helper('At least 10 characters.'),
            DynamicInput::password('password_confirmation', 'Repeat the password')->required(),
        ];
    }

    protected function submitUrl(mixed $model): string
    {
        return $model ? route('admin.mail.mailboxes.update', $model->id) : route('admin.mail.mailboxes.store');
    }

    protected function method(mixed $model): FormMethods
    {
        return $model ? FormMethods::Put : FormMethods::Post;
    }

    protected function redirectTo(mixed $model): string|array|null
    {
        return $this->redirect ?? '/mail/accounts';
    }

    protected function createTitle(): ?string
    {
        return 'Create an email account';
    }

    protected function editTitle(mixed $model): ?string
    {
        return 'Change password — ' . $model->email;
    }

    protected function actionLabel(mixed $model): ?string
    {
        return $model ? 'Change password' : 'Create account';
    }
}
