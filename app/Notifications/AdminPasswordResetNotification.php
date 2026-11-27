<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Reset link for the Pixilink admin panel.
 *
 * The panel is the Next.js app, not Laravel, so the link cannot use Laravel's
 * default /password/reset route — that endpoint does not exist here. It points
 * at the panel's own /admin/reset-password page instead.
 *
 * The base URL is configurable because the panel's hostname is currently
 * unsettled: Apache routes /admin on website.pixilink.com to Laravel, which
 * 404s, so today the panel only answers on client custom domains. Hardcoding
 * one of those into an email would put a client's domain in Pixilink's own
 * password reset. Set ADMIN_PANEL_URL once the panel has a proper hostname.
 */
class AdminPasswordResetNotification extends ResetPassword
{
    protected function resetUrl($notifiable): string
    {
        $base = rtrim((string) (config('app.admin_panel_url') ?: config('app.url')), '/');

        return $base . '/admin/reset-password?token=' . $this->token
             . '&email=' . urlencode($notifiable->getEmailForPasswordReset());
    }

    public function toMail($notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.admins.expire', 30);

        return (new MailMessage)
            ->subject('Reset your Pixilink admin password')
            ->line('A password reset was requested for your Pixilink admin account.')
            ->action('Set a new password', $this->resetUrl($notifiable))
            ->line("This link expires in {$minutes} minutes and can only be used once.")
            ->line('If you did not request this, you can ignore this email — your password has not changed.');
    }
}
