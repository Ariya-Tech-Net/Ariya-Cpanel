<?php

namespace App\Pages;

use AriyaTech\DynamicUI\enums\LucideIcons;
use AriyaTech\DynamicUI\Models\Sidebar\DynamicSidebar;
use AriyaTech\DynamicUI\Models\Sidebar\SidebarItem;

/** The nav, sent with the session (§9.6). The platform-settings link is appended to "Server" by the package. */
class PanelSidebar
{
    public static function make(): DynamicSidebar
    {
        return DynamicSidebar::make(config('app.name'), '/')
            ->variant('panel')
            ->items([
                SidebarItem::make('/', 'Home', LucideIcons::LayoutDashboard)->exact(),
                SidebarItem::make('', 'Domains', LucideIcons::Globe)->children(
                    SidebarItem::make('/projects', 'Projects', LucideIcons::FolderKanban),
                    SidebarItem::make('/sites', 'Sites', LucideIcons::Globe),
                    SidebarItem::make('/server-sites', 'All nginx sites', LucideIcons::Server),
                    SidebarItem::make('/deploy-scripts', 'Deploy scripts', LucideIcons::Rocket),
                    SidebarItem::make('/deploy-hooks', 'Push to deploy', LucideIcons::Webhook),
                    SidebarItem::make('/dns', 'DNS zones', LucideIcons::Network),
                    SidebarItem::make('/phpmyadmin', 'phpMyAdmin', LucideIcons::Database),
                ),
                SidebarItem::make('/certificates', 'SSL certificates', LucideIcons::Lock),
                SidebarItem::make('', 'Tools', LucideIcons::Wrench)->children(
                    SidebarItem::make('/cron', 'Cron jobs', LucideIcons::Clock),
                    SidebarItem::make('/queue-workers', 'Queue workers', LucideIcons::Layers),
                    SidebarItem::make('/env', '.env files', LucideIcons::FileLock),
                    SidebarItem::make('/logs', 'Logs', LucideIcons::ScrollText),
                    SidebarItem::make('/disk', 'Disk usage', LucideIcons::HardDrive),
                    SidebarItem::make('/php', 'PHP versions', LucideIcons::Code),
                    SidebarItem::make('/processes', 'Processes', LucideIcons::Activity),
                    SidebarItem::make('/metrics', 'Server graphs', LucideIcons::ChartLine),
                    SidebarItem::make('/app-errors', 'App errors', LucideIcons::Bug),
                ),
                SidebarItem::make('/databases', 'Databases', LucideIcons::Database),
                SidebarItem::make('/backups', 'Backups', LucideIcons::DatabaseBackup),
                SidebarItem::make('', 'Security', LucideIcons::ShieldCheck)->children(
                    SidebarItem::make('/firewall', 'Firewall', LucideIcons::ShieldCheck),
                    SidebarItem::make('/ssh', 'SSH access', LucideIcons::KeyRound),
                    SidebarItem::make('/passwords', 'Password protection', LucideIcons::LockKeyhole),
                    SidebarItem::make('/ftp', 'FTP accounts', LucideIcons::FolderUp),
                    SidebarItem::make('/packages', 'System updates', LucideIcons::PackageCheck),
                ),
                ...(config('panel.mail') ? [SidebarItem::make('', 'Email', LucideIcons::Mail)->children(
                    SidebarItem::make('/mail/domains', 'Email domains', LucideIcons::Mail),
                    SidebarItem::make('/mail/accounts', 'Email accounts', LucideIcons::Inbox),
                    SidebarItem::make('/mail/forwarders', 'Forwarders', LucideIcons::Forward),
                    SidebarItem::make('/mail/queue', 'Mail queue', LucideIcons::Mails),
                )] : []),
                SidebarItem::make('', 'Settings', LucideIcons::Settings)->children(
                    SidebarItem::make('/services', 'Services & pm2', LucideIcons::Server),
                    SidebarItem::make('/updates', 'Updates', LucideIcons::RefreshCw),
                    SidebarItem::make('/activity', 'Activity log', LucideIcons::History),
                    SidebarItem::make('/admins', 'Admins', LucideIcons::Users),
                    SidebarItem::make('/settings', 'Panel settings', LucideIcons::Wrench),
                    SidebarItem::make('/telegram', 'Telegram bot', LucideIcons::Bot),
                    SidebarItem::make('/account/security', 'Your security', LucideIcons::ShieldCheck),
                ),
            ]);
    }
}
