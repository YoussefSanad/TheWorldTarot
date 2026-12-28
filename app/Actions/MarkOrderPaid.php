<?php

namespace App\Actions;

use App\Contracts\FilmSource;
use App\Enums\Fulfillment;
use App\Enums\HandOverReason;
use App\Enums\OrderStatus;
use App\Enums\PasswordLink;
use App\Enums\ProductKey;
use App\Mail\GiftToRedeem;
use App\Mail\OrderPaid;
use App\Mail\SetPasswordLink;
use App\Models\Card;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ReadingLink;
use App\Payments\OrderBelongsToNobody;
use App\Support\DeckShuffler;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

/**
 * The one moment an order becomes paid, and everything that follows from it.
 *
 * **Everything downstream of payment happens here and nowhere else.** A person
 * settling an order in the panel and, in phase B, a webhook from a card
 * processor both arrive at this action, so fulfillment cannot come to differ
 * between them.
 *
 * ## Running twice
 *
 * It will. Managed queues deliver at least once, and a payment webhook is
 * redelivered as a matter of routine. Surviving that is not discipline here, it
 * is structure: the row is locked, the transition only happens if the order is
 * still pending, and everything else is inside the branch that only a real
 * transition reaches. A second delivery finds the work done and does nothing.
 *
 * ## Ordering, which is the part that is easy to get wrong
 *
 * Access is granted **inside** the transaction, so a failure halfway cannot
 * leave somebody holding a pass for an order that never got marked paid.
 *
 * Mail is queued **after** it commits, for the opposite reason: a message sent
 * inside a transaction that then rolls back has still been sent, and no amount
 * of rolling back unsends it.
 *
 * **Which half of that is a mechanism and which is a position.** Both halves
 * used to read as ordering, and only one of them was enforced by anything. The
 * grant is inside the transaction because the statement is inside the closure,
 * which is the whole of it. The mail waits because `tell()` hands its sends to
 * `DB::afterCommit`, and that holds under a caller that has wrapped this action
 * in a transaction of its own, where merely standing after
 * `DB::transaction(...)` returned does not: the inner transaction is a
 * savepoint, so it returns while the outer one is still open and the mail goes
 * out for an order that is about to roll back. `AskForReading:43-47` says the
 * same thing about the same road.
 */
class MarkOrderPaid
{
    public function __construct(
        private readonly MarkOrderFulfilled $markFulfilled,
        private readonly AskForReading $askForReading,
        // The three below are the One Card's, #142. The film source is bound
        // to this class contextually from `config/reading.php`.
        private readonly FilmSource $films,
        private readonly DeckShuffler $shuffler,
        private readonly HandReadingToJennifer $handToJennifer,
    ) {}

    /**
     * @return bool Whether this call is the one that changed anything. False
     *              means it was already paid, which is a success.
     */
    public function __invoke(Order $order): bool
    {
        $paid = DB::transaction(function () use ($order): bool {
            // Locked, so two settlements arriving together cannot both see a
            // pending order and both grant a pass.
            $locked = Order::whereKey($order->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->status !== OrderStatus::Pending) {
                return false;
            }

            // **An order with no customer cannot be settled here**, and this
            // is a fault in the caller rather than a case to handle. Since
            // 29 August 2026 an order can be placed holding no identity,
            // because Stripe's hosted page collects the buyer's email after
            // the order exists. `RecordStripePayment` attaches the buyer
            // before it reaches this action, precisely so that everything
            // below has somebody to grant a pass to and somebody to write to.
            // Arriving here without one would spend the one transition that
            // delivers all of it on nobody.
            if ($locked->customer_id === null) {
                throw OrderBelongsToNobody::soItCannotBeSettled($locked);
            }

            $locked->forceFill([
                'status' => OrderStatus::Paid,
                'paid_at' => now(),
            ])->save();

            $this->fulfill($locked);

            return true;
        });

        if ($paid) {
            $this->tell($order->refresh()->load('lines.product', 'lines.gift', 'customer'));
        }

        return $paid;
    }

    /**
     * What being paid for actually delivers.
     *
     * Driven by the product's `fulfillment`, so ~~the One Card Reading becoming
     * AI written in M7 is a data change here and not a new branch.~~ struck 28
     * December 2026, #142: it became a branch after all, `mintTheReadingLinks`,
     * because an AI reading is not asked at settlement. Its buyer asks at the
     * pick, after payment (ADR 0007, #140), so what settlement owes the line is
     * a way back and a deck, not a reading.
     */
    private function fulfill(Order $order): void
    {
        $order->load('lines.product', 'lines.gift', 'customer');

        if ($this->grantsAccess($order)) {
            // Granting twice keeps the first date on purpose, so a duplicate
            // settlement cannot rewrite when somebody got in.
            $order->customer->grantViewingRoomAccess();
        }

        // **This is the moment a gift code comes into existence**, and the
        // only one. B6 (#72).
        $this->mintTheGiftCodes($order);

        // **And the moment a One Card line's reading link and deck come into
        // existence**, #142, beside the gift codes and for the same reasons:
        // a bearer credential minted only once the money is in, inside the
        // row lock and the single transition.
        $this->mintTheReadingLinks($order);

        // **Somebody has asked, and that is now a row.** Since 2 September 2026
        // and `docs/adr/0004-a-reading-is-a-row-of-its-own.md`: a paid order
        // used to be the only record that a person was waiting, and a gift
        // redeemed three months after it was bought makes that untrue. What is
        // handed over is the lines that are waiting, so `AskForReading` never
        // has to ask the question this line has just answered.
        //
        // **Inside the transaction on purpose.** A reading is part of what
        // settling an order does, and an order that is paid with nothing on
        // Jennifer's list to show for it is the failure this row exists to
        // prevent. The mail it queues waits for the commit, which is
        // `AskForReading`'s to arrange and is why the telling is no longer in
        // `tell()` below.
        if ($this->needsAPerson($order)) {
            ($this->askForReading)(
                $this->linesNeedingAPerson($order),
                $order->customer->email,
                $order->customer->name,
            );
        }

        // **Delivered is asked of the order rather than decided a second time
        // here**, since 3 September 2026 and B6.
        //
        // This was `if (! $this->needsAPerson($order))` and an early return,
        // which was the same question as `everythingItOwesHasGone` for as long
        // as the only two shapes were a pass and a reading. **A gift is the
        // shape that parts them.** Nobody has to do anything about a gifted
        // line at settlement, and the order is very much not delivered: it owes
        // a present nobody has redeemed. Left as it was, a gift order was
        // stamped fulfilled in the instant it was paid for.
        //
        // Asking the order is what stops that becoming the third pair of
        // answers that have to agree by hand. `Order::everythingItOwesHasGone`
        // is where "every reading delivered, every gift redeemed and delivered"
        // is written down, ADR 0004 and ADR 0006 both put it that way, and B4
        // built it for the panel's caller. This is the payment path learning to
        // ask the same one.
        //
        // **After the asking, not before.** The readings this settlement
        // creates are part of what the order owes, so a question asked ahead of
        // them would answer about an order that momentarily owed nothing.
        //
        // The stamping itself is `MarkOrderFulfilled`'s, which is the same
        // writer her panel action reaches.
        if ($order->everythingItOwesHasGone()) {
            ($this->markFulfilled)($order);
        }
    }

    /**
     * A code for every present on this order, and the one place they are made.
     *
     * **At settlement and never at placement**, decided in
     * `database/migrations/2026_09_03_000000_a_gift_is_a_line_bought_for_somebody_else.php`
     * and built here. A code minted when the buyer typed the address would be a
     * live bearer credential backed by a payment that may never arrive, one per
     * abandoned checkout. Minting inside this action inherits the row lock, the
     * single transition and the redelivery behaviour that everything else here
     * already rests on, and "what happens to an abandoned gift" stops being a
     * question: the row is inert and nothing can be redeemed with it.
     *
     * **The row already exists and this fills a column in.** B5 writes it at
     * placement holding the four things the buyer typed, so there is nothing to
     * insert and `gifts.order_line_id` being unique is what says there is
     * exactly one present per line.
     *
     * **Only the ones with no code yet.** Redelivery is answered by the
     * transition guard in `__invoke` rather than by this, so a second
     * `payment_intent.succeeded` never reaches this method at all. Writing it
     * this way round anyway means the method is correct because of what it
     * does rather than because of what cannot reach it, and a code somebody has
     * already been emailed is the worst thing in this file to overwrite.
     */
    private function mintTheGiftCodes(Order $order): void
    {
        foreach ($order->gifts() as $gift) {
            if ($gift->isMinted()) {
                continue;
            }

            $gift->mint();
        }
    }

    /**
     * A reading link and a fixed deck for every One Card line, #142.
     *
     * Epic #139, ADR 0007 (#140), plan section 3. **The reading is not created
     * here.** It starts existing at the pick (#145), so a paid One Card line
     * holds a link and a deck and nothing on Jennifer's list.
     *
     * **The pool is the cards on the website in the default language that
     * have a film**, asked of the film source exactly as `CardController::draw`
     * asks it, so the deck never holds a card the pick could not play. It is
     * read once per settlement and dealt fresh for each line, so two One Card
     * lines on one order are two different decks.
     *
     * **An empty pool still mints the link**, with `deck: []`, so the buyer's
     * way back exists and answers `deck_size: 0` (#143). There is nothing to
     * pick, so the reading goes straight to Jennifer. That is
     * `HandReadingToJennifer`'s, inside this transaction, and its mail waits
     * for the commit like everything else here. Nothing about it throws: an
     * empty deck is a state, not a fault.
     *
     * **Only lines with no gift and no link yet**, for the reason
     * `mintTheGiftCodes` gives about its own guard: correct because of what it
     * does rather than because of what cannot reach it. `one-card` cannot be
     * gifted, and a gifted line's reading belongs to whoever redeems it.
     */
    private function mintTheReadingLinks(Order $order): void
    {
        $order->loadMissing('lines.readingLink');

        $lines = $order->lines->filter(
            fn (OrderLine $line): bool => $line->product?->fulfillment === Fulfillment::AiReading
                && $line->gift === null
                && $line->readingLink === null,
        );

        if ($lines->isEmpty()) {
            return;
        }

        // Ordered, so the shuffle is the only source of order in the deck and
        // a test binding a fixed shuffler sees a fixed answer.
        $pool = $this->films->eligible(Card::availableIn(config('app.fallback_locale')))
            ->orderBy('cards.id')
            ->pluck('cards.id')
            ->all();

        foreach ($lines as $line) {
            $link = ReadingLink::create([
                'order_line_id' => $line->getKey(),
                'token' => ReadingLink::mintToken(),
                'deck' => $this->shuffler->deal($pool),
            ]);

            $line->setRelation('readingLink', $link);

            if ($link->deckSize() === 0) {
                ($this->handToJennifer)($line, HandOverReason::NoCardWithAFilm);
            }
        }
    }

    /**
     * Whether anything on this order is waiting for Jennifer.
     *
     * Asked twice by two callers and answered once, because the two answers are
     * exact opposites and nothing would fail if they came apart. An order
     * fulfilled at payment that she is also told about is work on her list that
     * is already done, and one left waiting that she never hears about is a
     * customer who paid and receives nothing.
     *
     * **The two callers became the two branches of one `if` on 2 September
     * 2026**, when the telling moved out to `AskForReading`. The pair this
     * guards against can no longer be written, since there is one place that
     * decides and no second derivation to drift from it. The reasoning is kept
     * rather than deleted: it is why the shape is a branch and not two
     * questions, and the next person to separate them needs to find out why
     * they were joined.
     *
     * **~~The branch is an `if`/`else` and the two halves are exact
     * opposites.~~ Struck 3 September 2026**, building B6 (#72). They were
     * opposites while an order held only readings and passes. A gift is neither:
     * nothing is waiting for a person and the order still owes a present, so
     * "is anybody waiting" and "has everything gone" became two genuinely
     * different questions asked of the same order. This one still answers the
     * first, and `Order::everythingItOwesHasGone` answers the second. Nothing
     * here derives one from the other any more, which is what keeps them from
     * drifting.
     */
    private function needsAPerson(Order $order): bool
    {
        return $this->linesNeedingAPerson($order)->isNotEmpty();
    }

    /**
     * Which lines on this order are waiting for her, rather than whether any is.
     *
     * A reading is a row per line now, so the answer that used to be a boolean
     * has to name them. `needsAPerson` above is this question with its answer
     * thrown away, and keeping it that way round is what stops a second
     * definition of "waiting for a person" existing.
     *
     * **A gifted line is not one of them, and this is the trap B6 (#72) exists
     * to close.** A gifted `month-ahead` line is `Fulfillment::ManualPdf` like
     * any other, so on `fulfillment` alone a settled gift order reached
     * `AskForReading` and created a reading with **the buyer as querent**,
     * carrying whatever question the buyer had not typed. A gift tells Jennifer
     * nothing until it is redeemed: the person who will ask has not seen the
     * present yet, and asking is what redemption is for.
     *
     * **The clause is here rather than on `fulfillment`**, because a gift is
     * not a different kind of fulfillment. The same reading, written by the
     * same person, arrives by the same road once somebody asks for it. What is
     * different is only when that happens, which is a fact about the line and
     * not about the product.
     *
     * @return Collection<int, OrderLine>
     */
    private function linesNeedingAPerson(Order $order): Collection
    {
        return $order->lines->filter(
            fn ($line): bool => $line->product?->fulfillment === Fulfillment::ManualPdf
                && $line->gift === null,
        )->values();
    }

    /**
     * Whether anything on this order lets somebody into the Viewing Room.
     *
     * Asked twice by two callers and answered once, for the same reason as
     * `needsAPerson` above: two answers that must agree, derived a few lines
     * apart, and nothing failing if they came apart. An order that sends an
     * invitation to a password nobody has any use for, and one that grants a
     * pass while staying silent about the key to it, are the two shapes of that
     * disagreement.
     *
     * **A pass is what the password is for**, which is why `tell()` asks this
     * at all. Decided 30 August 2026 as option B of #46, built as #51: until
     * then every unclaimed buyer was invited to choose one, so the claim mail
     * was the only reason a reading buyer ever heard the word "account".
     *
     * Driven by `fulfillment` rather than by the product's type, so an add-on
     * that grants access is covered without being named here.
     */
    private function grantsAccess(Order $order): bool
    {
        return $order->lines->contains(
            fn ($line): bool => $line->product?->fulfillment === Fulfillment::AccessGrant,
        );
    }

    /**
     * The access-granting product on the order, so the claim link can carry the
     * buyer on to it. Null when the order grants no access.
     */
    private function accessProduct(Order $order): ?ProductKey
    {
        return $order->lines
            ->first(fn ($line): bool => $line->product?->fulfillment === Fulfillment::AccessGrant)
            ?->product->key;
    }

    /**
     * Everybody who needs to know, once the payment is definitely recorded.
     */
    private function tell(Order $order): void
    {
        $customer = $order->customer;

        // **Held back by the mechanism rather than by where this call sits.**
        // Standing after `DB::transaction(...)` returned is only deferral for a
        // caller that opens no transaction of its own. One that does gets a
        // savepoint: the inner transaction returns, `__invoke` sees a real
        // transition, and all of this goes out for an order that is about to
        // roll back. `DB::afterCommit` is what `AskForReading:120` and `:166`
        // already use on the same road, and it runs the callback immediately
        // when nothing is open, so both live callers today are unchanged.
        DB::afterCommit(function () use ($order, $customer): void {
            // ~~**One receipt, and the claim link rides in it.** Issue #108: the
            // set-password invitation used to be a second mail beside this
            // one.~~ **A receipt, and after it a welcome email carrying the
            // link**, since 24 November 2026 (#135). The client restated the
            // flow: pay, land in the Viewing Room signed in, and a welcome
            // email arrives separately with a secure link to set a password
            // for future visits. That undoes #108 for pass orders, and
            // decision 6 of #126 with it. The token is minted exactly as
            // before, below; only the envelope it travels in changed.
            //
            // The link follows the Viewing Room, not the money. A password is
            // what gets somebody back to the films, so it is minted on the
            // order that grants them and on no other. A reading is written by
            // hand and arrives as a PDF, and needs no account to read, so a
            // reading buyer never hears the word. An order holding both does
            // get it: it contains a pass, and the pass is what the password is
            // for.
            //
            // Somebody who wants to sign in without ever having bought a pass
            // asks for a reset link, which sets a first password just as well.
            //
            // ~~**A claim link goes only to an account nobody has claimed.**
            // Sending one to an address that already has an account would mean
            // a stranger who knows your email can cause a set-a-password link
            // to land in your inbox. It hands them nothing, and it is still a
            // phishing shaped tool pointed at our own customers.~~ Reversed 6
            // November 2026, issue #114, by decision in refinement.
            //
            // **Every pass order now mints a link, claimed account or not.** A
            // repeat buyer who had forgotten their password used to get a
            // receipt with no way back in. An unclaimed account gets a
            // set-password link and a claimed one gets a reset link, because
            // set-password refuses an account that already has a password
            // (`ClaimAccount` answers `AlreadyClaimed`). Which kind is decided
            // here, under the lock, and carried to the mail as `PasswordLink`,
            // so the mail never re-decides from an account that has changed
            // while the message waited in the queue. **Both kinds go in the
            // same welcome email with the same words** (#135): only the page
            // behind the button differs.
            //
            // **The risk this accepts, written down because it is the same shape
            // as the one struck above.** Anybody who pays full price for a pass
            // at Stripe's hosted page, typing somebody else's email, causes a
            // reset link to land in that person's own inbox. It hands the buyer
            // nothing: the link goes to the owner, and the endpoints that spend
            // it answer the same whether an address has an account or not. What
            // it costs the owner is any reset link they already held, since the
            // broker keeps one token per address. The price of a pass is what
            // stands in the way, and nothing cheaper reaches this branch.
            //
            // ~~**And only when there is not already one in their inbox**, for
            // the reason in `holdsALiveClaimLink`. Such a receipt is sent with
            // no token and says where to ask for a new link.~~ Reversed 6
            // November 2026, issue #114. `holdsALiveClaimLink` is gone. Minting
            // a second token still kills the first, which is Laravel's
            // behaviour (`DatabaseTokenRepository::create()` calls
            // `deleteExisting()` before it inserts), and that is now the
            // accepted cost: the newest ~~receipt~~ welcome email (#135) always
            // carries a working link,
            // and the older mail's link stops working. A person reaches for the
            // latest mail, and #110's alternative left the latest mail with no
            // link at all.
            //
            // **The mint still holds the customer lock**, issue #110. Without it
            // two settlements can interleave inside the broker's
            // delete-then-insert and collide on the table's email key, which
            // throws before that order's receipt is sent. This callback runs
            // after the order commit, so this is a real transaction, not a
            // savepoint, and the lock holds until the mint commits. The
            // receipt, the welcome email and the gift mails stay outside it.
            $minted = $this->grantsAccess($order)
                ? DB::transaction(function () use ($customer): ?array {
                    $locked = Customer::whereKey($customer->getKey())->lockForUpdate()->first();

                    if ($locked === null) {
                        return null;
                    }

                    // The token, its recipient and its kind all come from the
                    // same locked row. ~~So does whether the confirmation page
                    // may be handed it too (#122).~~ Retired 14 November 2026,
                    // #128: the page is handed no link, so nothing else is
                    // asked here. ~~`POST /orders/enter` asks
                    // `ClaimLinkHandover::isFor()` itself, on every request.~~
                    // It asks nothing about the account since #135.
                    return [
                        Password::broker('customers')->createToken($locked),
                        $locked,
                        $locked->isUnclaimed() ? PasswordLink::Set : PasswordLink::Reset,
                    ];
                })
                : null;

            // ~~**The receipt's own token, kept for the confirmation page**,
            // issue #122, so the page and the inbox hold one link rather than
            // two that kill each other.~~ Retired 14 November 2026, #128's
            // second step, decided in #126: the page signs a ~~first-time~~
            // pass buyer in through `POST /orders/enter` instead, so the
            // token is kept nowhere but the welcome email (the receipt until
            // #135) and the broker's hashed row. Nothing here writes
            // `claim-link-for-the-page:*` any more.

            // **The receipt carries no credential**, since #135. Its pass
            // paragraph sends the buyer into the Viewing Room, which they are
            // already signed in to by `POST /orders/enter`.
            Mail::to($customer->email)->send(new OrderPaid($order));

            // **The welcome email, queued after the receipt**, so the two
            // arrive in the order they read: what you bought, then how to come
            // back to it. Only a pass order holds a token (#51), and the token,
            // its recipient and its kind all come from the one locked row.
            // `SetPasswordLink` was unused from #108 until #135 revived it for
            // this; the name is historical, as its docblock says.
            if ($minted !== null) {
                [$token, $holder, $link] = $minted;

                Mail::to($holder->email)->send(new SetPasswordLink(
                    $holder,
                    $token,
                    // Read from the paid order's own lines, never from input.
                    $this->accessProduct($order),
                    $link,
                ));
            }

            // **And whoever was given a present.** B6 (#72), and it is the
            // second of the two mails a settled gift order sends. **The buyer
            // never receives the code**, decided 2 September 2026, so these two
            // messages carry different things to different people out of one
            // payment: the recipient gets the credential, and the buyer gets a
            // receipt naming the address it went to.
            //
            // **After the commit, like everything else in this closure**, and
            // the closure is what makes that true rather than the position of
            // the call. A code emailed out of a transaction that then rolls
            // back is a live credential for a present that does not exist, and
            // no amount of rolling back unsends it.
            //
            // One mail per gift rather than one per order. Two presents bought
            // together are two different people, and a shared message would
            // hand each of them the other's code.
            foreach ($order->gifts() as $gift) {
                Mail::to($gift->recipient_email)->send(new GiftToRedeem($gift));
            }
        });

        // **Telling Jennifer a reading is waiting left here on 2 September
        // 2026**, for `AskForReading`, which now owns the moment a reading
        // starts existing and the message that follows from it. It is reached
        // from `fulfill()` above rather than from here, because the row belongs
        // in the transaction and the mail belongs after it, and one action can
        // arrange both. Redemption reaches the same action months later, which
        // is the whole reason it is no longer payment's.
        //
        // What stays here is what payment itself has to say: the receipt, and
        // ~~the invitation to a password it carries~~ the welcome email
        // carrying the invitation to a password when a pass is what was
        // bought (#135).
    }
}
