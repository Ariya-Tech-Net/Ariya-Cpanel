<?php

namespace App\Repositories;

use App\Models\Admin;
use App\Services\Telegram\Telegram;
use App\Services\Telegram\TelegramException;
use AriyaTech\DynamicUI\enums\BadgeColor;
use AriyaTech\DynamicUI\enums\FormMethods;
use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\enums\TailwindClasses;
use AriyaTech\DynamicUI\Models\Show\DynamicShow;
use AriyaTech\DynamicUI\Models\Show\Sections\KeyValueSection;
use AriyaTech\DynamicUI\Models\Show\Sections\TableSection;
use AriyaTech\DynamicUI\Models\Show\ShowAction;
use AriyaTech\DynamicUI\Models\Show\ShowColumn;
use AriyaTech\DynamicUI\Models\Show\ShowField;
use AriyaTech\DynamicUI\Models\Table\ColumnAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Settings → Telegram bot: connection state, linking your chat, linked admins. */
class TelegramRepository
{
    public function __construct(private readonly Telegram $tg)
    {
    }

    public function page(?Admin $me): DynamicShow
    {
        $show = DynamicShow::make('Telegram bot', 'Control the panel from Telegram: server status, sites, certificates (issue and renew), '
            . 'Node apps, services, deploys and updates, plus alerts when something needs you.', LucideIcons::Bot);

        if (! $this->tg->configured()) {
            return $show->actions([ShowAction::link('Add the bot token', '/settings', LucideIcons::Settings, null, TailwindClasses::TextSuccess)])
                ->section(KeyValueSection::make('Set up', LucideIcons::Bot)->addMany([
                    ShowField::html('Steps', '<ol style="margin:0;padding-inline-start:18px;line-height:1.9">'
                        . '<li>In Telegram, open <b>@BotFather</b>, send <code>/newbot</code> and pick a name. It answers with a token.</li>'
                        . '<li>Paste the token in <b>Panel settings → Telegram bot token</b> and save. The panel connects the bot.</li>'
                        . '<li>Come back here and press <b>Link my Telegram</b>.</li></ol>')->colSpan(2),
                ]));
        }

        $bot = $this->tg->botName();
        try {
            $info = $this->tg->webhookInfo();
            $hook = ($info['url'] ?? '') === $this->tg->webhookUrl()
                ? ShowField::badge('Webhook', ($info['last_error_message'] ?? null) ? 'Error: ' . $info['last_error_message'] : 'Connected', ($info['last_error_message'] ?? null) ? BadgeColor::Amber : BadgeColor::Green)
                : ShowField::badge('Webhook', 'Not pointed at this panel — click Reconnect', BadgeColor::Red);
        } catch (TelegramException $e) {
            $hook = ShowField::badge('Webhook', mb_substr($e->getMessage(), 0, 120), BadgeColor::Red);
        }

        $show->actions([
            ShowAction::link('Send test message', route('admin.telegram.test'), LucideIcons::Send, FormMethods::Post, TailwindClasses::TextSuccess),
            ShowAction::link('Check alerts now', route('admin.telegram.alerts'), LucideIcons::BellRing, FormMethods::Post),
            ShowAction::link('Reconnect', route('admin.telegram.reconnect'), LucideIcons::RefreshCw, FormMethods::Post),
        ])->section(KeyValueSection::make('Bot', LucideIcons::Bot)->addMany([
            ShowField::link('Bot', '@' . $bot, "https://t.me/{$bot}"),
            $hook,
            ShowField::text('Webhook URL', $this->tg->webhookUrl()),
            ShowField::text('Alerts', 'Every 10 minutes: certificates expiring within 14 days, services or Node apps that stop or crash-loop, disk over 90%, new panel versions. '
                . 'Also: finished deploys and updates, and every panel sign-in.'),
        ]));

        if ($me) {
            if ($me->telegram_chat_id) {
                $show->section(KeyValueSection::make('Your Telegram', LucideIcons::MessageCircle)->addMany([
                    ShowField::badge('Linked', $me->telegram_name ?: 'chat ' . $me->telegram_chat_id, BadgeColor::Green),
                    ShowField::text('Since', $me->telegram_linked_at?->diffForHumans()),
                    ShowField::badge('Alerts', $me->telegram_notify ? 'On' : 'Off (send /notify to the bot)', $me->telegram_notify ? BadgeColor::Green : BadgeColor::Gray),
                ]));
            } else {
                $code = Str::random(32);
                Cache::put('tg.link.' . $code, $me->id, now()->addMinutes(15));
                $url = "https://t.me/{$bot}?start={$code}";
                $show->section(KeyValueSection::make('Your Telegram', LucideIcons::MessageCircle)->addMany([
                    ShowField::html('Link my Telegram', '<a href="' . e($url) . '" target="_blank" rel="noopener" style="display:inline-flex;gap:8px;align-items:center;'
                        . 'background:#229ED9;color:#fff;padding:10px 18px;border-radius:10px;font-weight:600;text-decoration:none">✈️ Link my Telegram</a>'
                        . '<div style="margin-top:10px;font-size:13px;color:#6b7280">Opens the bot; press <b>Start</b>. The link works once, for 15 minutes '
                        . '(reload this page for a new one). On another device: send <code>/start ' . e($code) . '</code> to @' . e($bot) . '.</div>')->colSpan(2),
                ]));
            }
        }

        $rows = Admin::query()->whereNotNull('telegram_chat_id')->orderBy('name')->get()->map(fn (Admin $a) => [
            'id' => $a->id, 'name' => $a->name, 'telegram' => $a->telegram_name ?: $a->telegram_chat_id,
            'alerts' => $a->telegram_notify ? 'On' : 'Off', 'since' => $a->telegram_linked_at?->diffForHumans(),
            'actions' => [(new ColumnAction(link: route('admin.telegram.unlink', $a), emitName: ColumnAction::deleteButtonClickedEventName,
                iconName: LucideIcons::Unlink, tailwindClasses: TailwindClasses::TextDanger))->tooltip('Unlink this chat')->toArray()],
        ])->all();

        return $show->section(TableSection::make('Linked admins', LucideIcons::Users, 'No admin has linked Telegram yet.')
            ->columns([
                ShowColumn::make('name', 'Admin'),
                ShowColumn::make('telegram', 'Telegram'),
                ShowColumn::badge('alerts', 'Alerts', ['On' => BadgeColor::Green, 'Off' => BadgeColor::Gray]),
                ShowColumn::make('since', 'Linked'),
                ShowColumn::actions(),
            ])->rows($rows)->sortableColumns([]));
    }
}
