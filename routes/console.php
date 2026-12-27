<?php

use App\Models\User;
use App\Jobs\SendPosEmail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

Artisan::command('pos:platform-admin {email}', function (): int {
    $email = strtolower($this->argument('email'));
    validator(['email' => $email], [
        'email' => 'required|email|max:255|unique:users',
    ])->validate();
    $user = User::create([
        'name' => 'Platform Administrator',
        'email' => $email,
        'password' => \Illuminate\Support\Str::random(48),
        'role' => 'platform_admin',
    ]);
    SendPosEmail::account($user);
    $this->info('Platform administrator created; a password setup email has been queued.');

    return 0;
})->purpose('Create a platform administrator');

Artisan::command('pos:mail-test {email}', function (): int {
    $email = validator(['email' => $this->argument('email')], [
        'email' => 'required|email|max:255',
    ])->validate()['email'];
    if (in_array(config('mail.default'), ['log', 'array'], true)) {
        throw new \RuntimeException('Configure a real MAIL_MAILER before testing production email delivery.');
    }

    Mail::raw('NTGlobalTechnologies POS email delivery test.', function ($message) use ($email): void {
        $message->to($email)->subject('NTGlobalTechnologies POS email test');
    });
    $this->info("Test email sent to {$email}.");

    return 0;
})->purpose('Send a test message using the configured mail transport');

Artisan::command('pos:reconcile-subscriptions', function (): int {
    $daraja = app(\App\Billing\Daraja::class);
    if (! $daraja->configured()) {
        return 0;
    }

    \Illuminate\Support\Facades\DB::table('subscription_payment_attempts')
        ->where('state', 'starting')->where('created_at', '<', now()->subMinutes(2))
        ->update(['state' => 'review']);

    \Illuminate\Support\Facades\DB::table('subscription_payment_attempts')
        ->where('state', 'pending')->where('created_at', '<', now()->subDay())
        ->update(['state' => 'review']);

    $attempts = \Illuminate\Support\Facades\DB::table('subscription_payment_attempts')
        ->where('state', 'pending')
        ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinute()))
        ->orderByRaw('checked_at ASC NULLS FIRST')->orderBy('id')->limit(10)->get();
    $payments = app(\App\Billing\SubscriptionPayments::class);
    foreach ($attempts as $attempt) {
        $payments->reconcile($attempt);
    }
    $this->info("Checked {$attempts->count()} subscription payment attempts.");

    return 0;
})->purpose('Reconcile pending subscription STK payments against M-Pesa');

\Illuminate\Support\Facades\Schedule::command('pos:reconcile-subscriptions')->everyMinute()->withoutOverlapping(10);

Artisan::command('pos:reconcile-sale-payments', function (): int {
    $payments = app(\App\Billing\SalePaymentIntents::class);
    $payments->expireStale();
    if (app(\App\Billing\Daraja::class)->configured()) {
        $count = $payments->reconcilePending();
        $this->info("Checked {$count} POS M-Pesa payment intents.");
    } else {
        $this->info('M-Pesa is unavailable; expired POS reservations were released where safe.');
    }

    return 0;
})->purpose('Reconcile POS M-Pesa intents and release expired inventory reservations');

\Illuminate\Support\Facades\Schedule::command('pos:reconcile-sale-payments')->everyMinute()->withoutOverlapping(10);

Artisan::command('pos:send-daily-report', function (): int {
    $date = CarbonImmutable::yesterday('Africa/Nairobi')->toDateString();
    $queued = 0;
    $recipients = \Illuminate\Support\Facades\DB::table('users')
        ->whereNotNull('shop_id')
        ->whereIn('role', ['administrator', 'branch_manager', 'store_manager', 'accountant', 'stock_clerk'])
        ->orderBy('shop_id')->orderBy('id')->get(['shop_id', 'id']);

    foreach ($recipients as $recipient) {
        $created = \Illuminate\Support\Facades\DB::transaction(function () use ($recipient, $date): bool {
            $inserted = \Illuminate\Support\Facades\DB::table('daily_report_deliveries')->insertOrIgnore([
                'shop_id' => $recipient->shop_id,
                'user_id' => $recipient->id,
                'report_date' => $date,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 1) {
                SendPosEmail::dailyReport($recipient->shop_id, $recipient->id, $date);
            }

            return $inserted === 1;
        });
        $queued += (int) $created;
    }

    $this->info("Queued {$queued} daily POS reports for {$date}.");

    return 0;
})->purpose('Queue branch-scoped daily stock, sales, and purchase reports');

\Illuminate\Support\Facades\Schedule::command('pos:send-daily-report')
    ->dailyAt('07:00')->timezone('Africa/Nairobi')->withoutOverlapping(120);
