<?php

namespace App\Schemas\Dns;

use App\Services\Cloudflare;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\Models\Form\Inputs\DynamicInput;
use AriyaTech\DynamicUI\Models\Form\SelectInputValue;
use AriyaTech\DynamicUI\Schemas\ResourceForm;

/** $model is the Cloudflare record array (edit) or null (create). */
class RecordForm extends ResourceForm
{
    public function __construct(private readonly array $zone)
    {
    }

    protected function fields(mixed $model): array
    {
        return [
            DynamicInput::select('type', 'Type')->staticOptions(array_map(fn ($t) => new SelectInputValue($t, $t), Cloudflare::TYPES))
                ->value($model['type'] ?? 'A')->required(),
            DynamicInput::text('name', 'Name')->value($model['name'] ?? null)->required()
                ->helper("Full name (www.{$this->zone['name']}) or @ for {$this->zone['name']} itself."),
            DynamicInput::textarea('content', 'Content')->value($model['content'] ?? null)->required()
                ->helper('IP address for A/AAAA, a hostname for CNAME/MX, text for TXT.'),
            DynamicInput::number('priority', 'Priority (MX only)')->value($model['priority'] ?? null)->optional(),
            DynamicInput::number('ttl', 'TTL in seconds (1 = automatic)')->value($model['ttl'] ?? 1)->required(),
            DynamicInput::boolean('proxied', 'Proxy through Cloudflare (orange cloud — A/AAAA/CNAME only)')->value($model['proxied'] ?? false)->optional(),
            DynamicInput::text('comment', 'Comment')->value($model['comment'] ?? null)->optional(),
        ];
    }

    protected function submitUrl(mixed $model): string
    {
        return $model
            ? route('admin.dns.records.update', [$this->zone['id'], $model['id']])
            : route('admin.dns.records.store', $this->zone['id']);
    }

    protected function method(mixed $model): FormMethods
    {
        return $model ? FormMethods::Put : FormMethods::Post;
    }

    protected function redirectTo(mixed $model): string|array|null
    {
        return "/dns/{$this->zone['id']}";
    }

    protected function createTitle(): ?string
    {
        return "Add a DNS record to {$this->zone['name']}";
    }

    protected function editTitle(mixed $model): ?string
    {
        return "Edit {$model['type']} {$model['name']}";
    }

    protected function deleteUrl(mixed $model): ?string
    {
        return route('admin.dns.records.destroy', [$this->zone['id'], $model['id']]);
    }
}
