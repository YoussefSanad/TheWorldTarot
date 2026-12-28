<?php

namespace App\Actions;

use App\Enums\HandOverReason;
use App\Enums\ReadingStatus;
use App\Mail\ReadingOnItsWay;
use App\Mail\ReadingToWrite;
use App\Models\OrderLine;
use App\Models\Reading;
use App\Models\ReadingLink;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * A One Card reading going to Jennifer to write by hand. #142, epic #139,
 * ADR 0007 (#140); #144 reuses it for a writer that refused, failed or stuck.
 *
 * **By hand is where the reading goes, not a failure the buyer is shown.**
 * `CONTEXT.md` defines it. Jennifer is told why (`ReadingToWrite` with the
 * reason), and the buyer is told she is finishing it personally
 * (`ReadingOnItsWay`). **Neither message carries the reading's words**, which
 * are never emailed (ADR 0007, decision 6): a half-written `text` on a reading
 * the writer gave up on stays on the row.
 *
 * ## Once, whoever calls
 *
 * It moves a reading only from none, `pending` or `writing`. A reading already
 * `by_hand` or `ready` is returned untouched and nobody is told anything, so
 * the second of two callers does nothing. **Two callers arriving together are
 * serialised by a row lock**: the line's reading link first, then its reading
 * if it has one, the order the ask (#145) takes the same rows in, so the two
 * cannot deadlock. Without the lock both would read `writing`, both would move
 * it, and Jennifer and the buyer would each get two messages.
 *
 * ## The mail waits for the commit
 *
 * `DB::afterCommit`, for the reason `MarkOrderPaid` gives at length:
 * settlement calls this inside its own transaction, and a message sent from a
 * transaction that then rolls back has still been sent.
 */
class HandReadingToJennifer
{
    public function __invoke(OrderLine $line, HandOverReason $reason): Reading
    {
        return DB::transaction(function () use ($line, $reason): Reading {
            // The link is the row every road to this line's reading locks
            // first. Every caller reaches here with a paid One Card line, so
            // it exists, and settlement has just created it inside the same
            // transaction. What it holds is not needed, only the lock.
            ReadingLink::query()
                ->where('order_line_id', $line->getKey())
                ->lockForUpdate()
                ->first();

            $reading = Reading::query()
                ->where('order_line_id', $line->getKey())
                ->lockForUpdate()
                ->first();

            if ($reading === null) {
                // **No reading means nothing was picked**, which today is only
                // the empty deck. The querent is the buyer, because a One Card
                // line cannot be gifted, and the clock starts now: there was
                // no ask to count from.
                $customer = $line->loadMissing('order.customer')->order->customer;

                $reading = Reading::create([
                    'order_line_id' => $line->getKey(),
                    'status' => ReadingStatus::ByHand,
                    'question' => null,
                    'querent_email' => $customer->email,
                    'querent_name' => $customer->name,
                    'asked_at' => now(),
                    'failed_at' => now(),
                ]);
            } elseif (in_array($reading->status, [ReadingStatus::Pending, ReadingStatus::Writing], true)) {
                $reading->forceFill([
                    'status' => ReadingStatus::ByHand,
                    'failed_at' => now(),
                ])->save();
            } else {
                // Already by hand or ready. Somebody else made the move, or
                // there was none to make, and either way nobody is told twice.
                return $reading;
            }

            $order = $line->loadMissing('order')->order;

            DB::afterCommit(function () use ($order, $reading, $reason): void {
                Mail::to(config('mail.notify.orders'))
                    ->send(new ReadingToWrite($order, new Collection([$reading]), $reason));

                Mail::to($reading->querent_email)
                    ->send(new ReadingOnItsWay($reading, finishedByHand: true));
            });

            return $reading;
        });
    }
}
