<?php

namespace App\Mail;

use App\Enums\HandOverReason;
use App\Enums\Sender;
use App\Models\Order;
use App\Models\Reading;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailables\Content;

/**
 * Telling Jennifer somebody is waiting for a reading.
 *
 * The system notifies and records. It does not fulfill: she writes every
 * reading herself and emails it as a PDF, per docs/client-context.md.
 *
 * Carries the customer's question, because that is the thing she cannot work
 * without and the reason this is a message rather than a row she has to notice.
 *
 * **Who it is from is built here rather than in the view**, since issue #52
 * made a buyer's name optional and the answer stopped being an interpolation.
 * The same change moved three greetings out of their views for that reason.
 */
class ReadingToWrite extends QueuedMail
{
    /**
     * **The readings are carried rather than read off the order**, since
     * 3 September 2026 and B6 (#72).
     *
     * An order is not the asking any more. A basket may hold a present and a
     * self purchase together, and only one of those is work: printing every
     * line would put a gifted reading in front of Jennifer with "No question
     * was asked" under it, which is a job she cannot do and nobody has asked
     * for. It would also have been a second answer to "which of these is
     * waiting for a person", derived in a view, disagreeing by hand with the
     * one `MarkOrderPaid` already gives.
     *
     * **The order stays for the header**, which is genuinely about the order:
     * its number, its total and who paid. Redemption in B7 is the caller that
     * makes those two different things, months apart.
     *
     * **An Eloquent collection, corrected 3 September 2026 with B7 (#73).**
     * ~~`Illuminate\Support\Collection`~~ was what this said, and `content()`
     * below eager loads off it, which only an Eloquent collection can do. It
     * held because settlement is the only caller and hands over one already.
     * Redemption is the second caller, it builds its one line collection by
     * hand, and the first attempt fatalled inside the mailable rather than at
     * the call that got it wrong.
     *
     * **The reason is set only when a One Card reading came to her by hand**,
     * #142, through `HandReadingToJennifer`. An ordinary asking has none and
     * reads exactly as it did. It is printed in her words as the first thing
     * under the header, because it is the one thing that tells her this was
     * meant to be written for her and was not.
     *
     * @param  Collection<int, Reading>  $readings  What was asked in this one instant
     * @param  ?HandOverReason  $reason  Why a One Card reading is hers to write, or null for an ordinary asking
     */
    public function __construct(
        public readonly Order $order,
        public readonly Collection $readings,
        public readonly ?HandOverReason $reason = null,
    ) {}

    protected function sender(): Sender
    {
        return Sender::Fulfillment;
    }

    protected function subjectLine(): string
    {
        return 'A reading is waiting to be written';
    }

    public function content(): Content
    {
        return new Content(text: 'mail.reading-to-write', with: [
            'order' => $this->order,
            // The cards too, so a One Card reading handed over after its pick
            // says which card was drawn which way up. Hand-written readings
            // have none, and print nothing for them. **The reading's `text`
            // is never handed to the view**: the view reads named columns
            // only, and the words of a reading are never emailed (ADR 0007).
            'readings' => $this->readings->loadMissing('orderLine.product', 'cards'),
            'from' => $this->whoItIsFrom(),

            // **`handedOverBecause` and not `reason`**, which is this class's
            // public property and would win the key over `with:`, the trap
            // `ReadingOnItsWay` documents for `$reading`.
            'handedOverBecause' => $this->reason?->inWords(),
        ]);
    }

    /**
     * The buyer, as a line she can read and reply to.
     *
     * **The address is the half that cannot go missing**, because it is how she
     * answers somebody. A buyer with no name gives `jennifer@example.com` on
     * its own rather than `<jennifer@example.com>`, which reads as a fault in
     * our software rather than as a person nobody asked.
     *
     * **Blank counts as no name, not just null.** `''` is what
     * `OrderController` wrote into a NOT NULL column before #52, so a row of
     * that shape can predate the migration that made the column nullable, and
     * a name pasted into a form arrives padded. `App\Support\Greeting` trims
     * for the same reason.
     */
    private function whoItIsFrom(): string
    {
        $customer = $this->order->customer;
        $name = trim((string) $customer->name);

        return $name === '' ? $customer->email : "{$name} <{$customer->email}>";
    }
}
