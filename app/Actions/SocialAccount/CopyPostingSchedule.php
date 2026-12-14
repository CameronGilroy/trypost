<?php

declare(strict_types=1);

namespace App\Actions\SocialAccount;

use App\Actions\Post\Queue\ReflowChannelQueue;
use App\Models\SocialAccount;
use App\Support\PostingWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CopyPostingSchedule
{
    public function handle(SocialAccount $account, SocialAccount $source): SocialAccount
    {
        if ($source->posting_schedule === null) {
            throw ValidationException::withMessages(['from' => trans('validation.exists', ['attribute' => 'from'])]);
        }

        return ReflowChannelQueue::withLock([$account->id], fn (): SocialAccount => DB::transaction(function () use ($account, $source): SocialAccount {
            $previousWindow = (int) $account->posting_window_minutes;
            $nextWindow = (int) $source->posting_window_minutes;

            $account->update([
                'posting_schedule' => $source->posting_schedule,
                'posting_window_minutes' => $nextWindow,
            ]);

            ReflowChannelQueue::handleLocked($account);

            if ($nextWindow !== $previousWindow) {
                PostingWindow::recomputeForChannel($account);
            }

            return $account;
        }));
    }
}
