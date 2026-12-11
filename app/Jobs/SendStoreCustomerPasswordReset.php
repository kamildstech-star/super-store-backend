<?php

namespace App\Jobs;

use App\Mail\StoreCustomerResetLink;
use App\Services\PosBackupGate;
use App\Services\StoreCustomerPasswordReset;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class SendStoreCustomerPasswordReset implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public const QUEUE = 'storefront-passwords';
    public int $tries = 1;
    public int $timeout = 30;

    public function __construct(public string $email, public int $requestedAt) {}

    public function handle(): void
    {
        if (now()->timestamp - $this->requestedAt > 300 || ! StoreCustomerPasswordReset::enabled()) {
            return;
        }
        $origin = StoreCustomerPasswordReset::origin();
        if ($origin === null) {
            return;
        }
        $backupGate = PosBackupGate::enabled() || PosBackupGate::sqlDownloadEnabled();
        $issue = fn () => StoreCustomerPasswordReset::issue($this->email);
        $result = $backupGate ? PosBackupGate::run(false, $issue) : $issue();
        if (! $result) {
            return;
        }

        // The raw token is only sent to the registered mailbox, not queued or logged.
        // URL fragments do not reach the storefront web server or HTTP referrers.
        $link = $origin.'/reset-password#token='.$result['token'];
        try {
            Mail::mailer('smtp')->to($result['email'])->send(
                new StoreCustomerResetLink($link, StoreCustomerPasswordReset::EXPIRES_MINUTES)
            );
        } catch (\Throwable) {
            $remove = fn () => DB::table('store_customer_password_resets')->where('token_hash', $result['hash'])->delete();
            if ($backupGate) {
                PosBackupGate::run(false, $remove);
            } else {
                $remove();
            }
            throw new \RuntimeException('Market Select could not deliver a password reset email via SMTP.');
        }
    }
}
