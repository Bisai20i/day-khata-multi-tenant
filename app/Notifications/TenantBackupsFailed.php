<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Mailed to platform admins when backups:run-daily could not back up one or
 * more tenants. Sent on-demand (Notification::route('mail', ...)) because
 * PlatformAdmin is not a Notifiable model.
 */
class TenantBackupsFailed extends Notification
{
    /**
     * @param  array<string, string>  $failures  tenant key => error message
     */
    public function __construct(public array $failures) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Daily backup failed for '.count($this->failures).' tenant(s)')
            ->line('The automatic daily backup failed for the following tenants:');

        foreach ($this->failures as $tenantKey => $error) {
            $message->line("- {$tenantKey}: {$error}");
        }

        return $message->line('Please investigate; IRD requires business records to be retained.');
    }
}
