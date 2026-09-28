<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\Mailbox;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts a copy of each letter, exactly as it went out, into the sending
 * mailbox's Sent folder (IMAP APPEND), the way a mail client does — so people
 * see the campaign in invest@'s "Sent" (owner decision 2026-09-28).
 *
 * Best effort: SMTP has already delivered the letter, so a failure here is
 * logged and never undoes or blocks sending. Off when
 * outreach.send.sent_copy.host is empty.
 */
class SentCopy
{
    public function store(string $raw): bool
    {
        $host = (string) config('outreach.send.sent_copy.host', '');
        if ($host === '') {
            return false;
        }

        try {
            $mailbox = new Mailbox([
                'host' => $host,
                'port' => (int) config('outreach.send.sent_copy.port', 993),
                'encryption' => (string) config('outreach.send.sent_copy.encryption', 'ssl'),
                'username' => (string) config('outreach.send.sent_copy.username'),
                'password' => (string) config('outreach.send.sent_copy.password'),
                'validate_cert' => (bool) config('outreach.send.sent_copy.validate_cert', true),
            ]);
            $mailbox->folders()->findOrFail((string) config('outreach.send.sent_copy.folder', 'Sent'))
                ->messages()->append($raw, [ImapFlag::Seen]);

            return true;
        } catch (Throwable $e) {
            Log::warning('outreach.sent_copy_failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
