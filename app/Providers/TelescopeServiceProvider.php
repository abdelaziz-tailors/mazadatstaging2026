<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope::night();

        $this->hideSensitiveRequestDetails();

        Telescope::filter(function (IncomingEntry $entry) {
            // Replay request URLs and responses contain signed playback links.
            if (request()->is('api/live/replay/*')) {
                return false;
            }
            // Agora recording requests carry Basic auth, storage credentials and RTC tokens.
            if ($entry->type === 'client_request' && preg_match(
                '#\Ahttps://api\.agora\.io/(?:v1/apps/[^/]+/cloud_recording/|dev/v1/channel/user/)#',
                $entry->content['uri'] ?? ''
            )) {
                return false;
            }
            // Suppress all entry types for identity verification, including query bindings and responses.
            if (request()->is('api/nafath/*', 'api/v1/nafath/*', 'api/user/register', 'api/user/social-register', 'api/user/social-login')) {
                return false;
            }
            // Request entries include response bodies, including the raw challenge token.
            if ($entry->type === 'request' && preg_match('#^/api/user/(register|verify-account)(?:\\?|$)#', $entry->content['uri'] ?? '')) {
                return false;
            }
            if ($this->app->environment('local')) {
                return true;
            }

            return $entry->isReportableException() ||
                   $entry->isFailedRequest() ||
                   $entry->isFailedJob() ||
                   $entry->isScheduledTask() ||
                   $entry->hasMonitoredTag();
        });
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        Telescope::hideRequestParameters(['challenge_id', 'otp', 'password', 'password_confirmation',
            'national_id', 'nationalId', 'verification_token', 'registration_token', 'token']);
        Telescope::hideRequestHeaders(['x-registration-id', 'x-registration-token', 'x-nafath-verification-token']);
        if ($this->app->environment('local')) {
            return;
        }

        Telescope::hideRequestParameters(['_token']);

        Telescope::hideRequestHeaders([
            'cookie',
            'x-csrf-token',
            'x-xsrf-token',
        ]);
    }

    /**
     * Register the Telescope gate.
     *
     * This gate determines who can access Telescope in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', function ($user) {
            return in_array($user->email, [
                //
            ]);
        });
    }
}
