<?php

namespace App\Purchasability;

use App\Enums\Fulfillment;
use App\Models\Product;

/**
 * The rules a basket is held to, each stated once.
 *
 * Here rather than on Product, because none of them is a fact about a product
 * on its own. "Priced in the currency being charged" needs the basket to know
 * which currency that is, and the pass rules need to know who is buying. A rule
 * that is genuinely about a row belongs in App\Availability\Conditions with the
 * others.
 */
final class Rules
{
    /**
     * **One message for a product that is unpublished, unpriced or retired, and
     * that is deliberate.** They are three different facts and the customer is
     * told one thing, because the three are indistinguishable from outside and
     * saying which would answer questions nobody buying anything needs answered:
     * whether a key exists at all, and what Jennifer has switched off this week.
     *
     * The developer-facing half is not merged. Each rule below says exactly
     * which fact it was, because whoever reads that sentence is holding a stack
     * trace and needs it.
     */
    private const NOT_FOR_SALE = 'That is not something you can buy right now.';

    /**
     * Something we actually sell.
     *
     * A key nobody seeded, a key somebody invented, and a product Jennifer has
     * retired are one rule: the catalogue was asked and had nothing to give
     * back. Retired arrives here through the soft delete scope rather than as a
     * branch, which is what keeps an old order referring to a product that can
     * no longer be bought.
     */
    public static function soldHere(): Rule
    {
        return Rule::make(
            met: fn (Line $line): bool => $line->product !== null,
            field: 'product',
            words: self::NOT_FOR_SALE,
            fault: fn (Line $line): string => "Cannot place an order for unknown product [{$line->key}].",
        );
    }

    /**
     * Switched on.
     *
     * The same question App\Availability\Conditions::published asks of the
     * website, asked of a checkout instead. Two renderings of one fact rather
     * than one rule in two modules: unpublishing a product takes it off the
     * shop and refuses it at the till, and neither has to be remembered.
     */
    public static function published(): Rule
    {
        return Rule::aboutTheProduct(
            met: fn (Product $product): bool => (bool) $product->is_published,
            field: 'product',
            words: self::NOT_FOR_SALE,
            fault: fn (Line $line): string => "Product [{$line->key}] is not published.",
        );
    }

    /**
     * Priced in the currency this order is being charged in.
     *
     * Prices are three NOT NULL columns, so this cannot come from the
     * catalogue. It comes from a caller naming a currency this system does not
     * sell in, where `priceIn` returns null rather than falling back, because
     * charging somebody a number from the wrong currency is worse than refusing
     * them.
     */
    public static function pricedInTheCurrencyCharged(): Rule
    {
        return Rule::aboutTheProduct(
            met: fn (Product $product, Line $line, Basket $basket): bool => $product->priceIn($basket->currency) !== null,
            field: 'product',
            words: self::NOT_FOR_SALE,
            fault: fn (Line $line, Basket $basket): string => "Product [{$line->key}] has no price in {$basket->currency}.",
        );
    }

    /**
     * And priced at something real.
     *
     * A seeded product starts at zero in every currency, which the database
     * accepts: NOT NULL can insist a price exists, not that it means anything.
     * Nothing is ever sold for nothing.
     *
     * Met by a currency the product cannot be priced in at all, which is the
     * rule above's to refuse. One thing wrong, one thing said.
     */
    public static function pricedAtSomethingReal(): Rule
    {
        return Rule::aboutTheProduct(
            met: function (Product $product, Line $line, Basket $basket): bool {
                $price = $product->priceIn($basket->currency);

                return $price === null || $price > 0;
            },
            field: 'product',
            words: self::NOT_FOR_SALE,
            fault: fn (Line $line, Basket $basket): string => "Product [{$line->key}] is priced at nothing in {$basket->currency}.",
        );
    }

    /**
     * No more than one pass on a line.
     *
     * **The pass never expires, so it is the one thing in the catalogue that
     * cannot be sold to the same person twice.** Every other product is a new
     * thing each time it is bought. A second pass delivers nothing at all,
     * because grantViewingRoomAccess keeps the first date on purpose, so it is
     * money taken for a refund conversation.
     *
     * ~~This rule and the two after it~~ This rule and the two pass rules
     * after it (reworded 28 December 2026, #151 put a rule between them)
     * follow a product's fulfillment rather than its key, which is the same question MarkOrderPaid asks when it decides
     * whether to grant access. None of them has to learn about a second
     * access-granting product if one arrives.
     */
    public static function oneAccessGrantPerLine(): Rule
    {
        return Rule::aboutTheProduct(
            met: fn (Product $product, Line $line): bool => ! self::grantsAccess($product) || $line->quantity <= 1,
            field: 'quantity',
            words: 'One of these is all anybody can hold.',
            fault: fn (Line $line): string => "Cannot place an order for more than one [{$line->key}].",
        );
    }

    /**
     * And one of anything else on a line, #151.
     *
     * **A line is one thing bought once, because settlement delivers one.**
     * `MarkOrderPaid` asks one reading per line through `AskForReading` and
     * mints one gift per line (`gifts.order_line_id` is unique), whatever the
     * quantity. So until 28 December 2026 `"quantity": 3` on a reading charged
     * three and delivered one. Two of something is two lines, each fulfilled on
     * its own, which the website already sends.
     *
     * Below the pass's own rule, and the order is the decision: both hang on
     * `quantity`, at most one refusal per field is spoken, and somebody asking
     * for two passes is told the truer reason, that nobody can hold two.
     *
     * Asks nothing of the product, so it cannot miss a product kind added
     * later. That is also why it is not stated on fulfillment as the pass
     * rules are: there is no kind a line may hold several of.
     */
    public static function oneOfAnythingPerLine(): Rule
    {
        return Rule::make(
            met: fn (Line $line): bool => $line->quantity <= 1,
            field: 'quantity',
            words: 'Each line is one of these. Add another line for a second.',
            fault: fn (Line $line): string => "Cannot place an order for {$line->quantity} of [{$line->key}] on one line.",
        );
    }

    /**
     * And no more than one across the basket, however it is spelled.
     *
     * Counted across the whole basket rather than keyed by product, so the same
     * pass on two lines is caught as well as two on one, and so would two
     * different access-granting products. A rule stated more narrowly than the
     * seam enforces it is a 500 waiting for the day a second one exists.
     *
     * The second one is the refused one. The first is the one they meant.
     */
    public static function oneAccessGrantPerBasket(): Rule
    {
        return Rule::aboutTheProduct(
            met: function (Product $product, Line $line, Basket $basket): bool {
                if (! self::grantsAccess($product)) {
                    return true;
                }

                foreach ($basket->lines() as $earlier) {
                    if ($earlier->index >= $line->index) {
                        break;
                    }

                    if ($earlier->product !== null && self::grantsAccess($earlier->product)) {
                        return false;
                    }
                }

                return true;
            },
            field: 'product',
            words: 'Only one of these can be on an order.',
            fault: fn (Line $line): string => "Cannot place an order for [{$line->key}] beside another product granting the same access.",
        );
    }

    /**
     * And none at all to somebody who already holds what it grants.
     *
     * **Somebody signed in is told plainly. A guest is told what an unavailable
     * product is told, and the difference is deliberate.**
     *
     * **It narrows the leak rather than closing it, and that is worth being
     * honest about.** Refusing a guest at all means a holder gets a 422 where
     * anybody else gets a 201, so the status alone still answers "does this
     * address hold a pass" to whoever asks. What the shared wording buys is
     * that it does not confirm why, so a refusal is also what an unpublished or
     * unpriced pass looks like. The leak is accepted knowingly: a customer
     * charged twice for a thing they own forever is a worse outcome than
     * somebody learning an address owns a pass, and the likeliest double
     * purchase of all is a holder who is not signed in. Closing it properly
     * means not offering the pass to that person in the first place, which is
     * the frontend's to do with `has_viewing_room_access`.
     *
     * The buyer is asked of the basket, which looks them up at most once and
     * only because this rule asked. An ordinary order consults the customers
     * table nowhere.
     */
    public static function notAlreadyHeld(): Rule
    {
        return Rule::aboutTheProduct(
            met: fn (Product $product, Line $line, Basket $basket): bool => ! self::grantsAccess($product)
                || ! ($basket->buyer()?->hasViewingRoomAccess() ?? false),
            field: 'product',
            words: fn (Line $line, Basket $basket): string => $basket->isSignedIn()
                ? 'You already have this, and it does not expire.'
                : self::NOT_FOR_SALE,
            fault: fn (Line $line, Basket $basket): string => "Customer [{$basket->buyer()?->getKey()}] already holds the access [{$line->key}] grants.",
        );
    }

    /**
     * A gift only on something that may be given away.
     *
     * **Refused rather than ignored, which is the whole point of the rule.**
     * Taking the order and dropping the gift charges somebody for a present
     * that was never sent, and nothing afterwards can tell that it happened:
     * the buyer never receives the code, so the only person who would notice is
     * the one who was never written to.
     *
     * `is_giftable` is where it is recorded, the same way `allows_question` is
     * for the rule above, and the two are independent. ~~`one-card` takes a
     * question and cannot be gifted, so a rule deriving either from the other
     * is wrong on the product most people buy first.~~ Struck 28 December 2026,
     * #142: `one-card` takes no question at checkout now. Neither rule is
     * derived from the other all the same.
     *
     * The second rule here hanging on a field other than the product, and for
     * the same reason as the first: the thing the customer can change is the
     * gift rather than what they are buying.
     */
    public static function aGiftOnlyWhereOneIsAccepted(): Rule
    {
        return Rule::aboutTheProduct(
            met: fn (Product $product, Line $line): bool => $line->gift === null || $product->is_giftable,
            field: 'gift',
            words: 'This one cannot be given as a gift.',
            fault: fn (Line $line): string => "Product [{$line->key}] cannot be given as a gift.",
        );
    }

    /**
     * Whether buying this delivers access rather than a thing.
     *
     * Fulfillment rather than the product key, in one place, so the three rules
     * above cannot come to disagree about what they are even about.
     */
    private static function grantsAccess(Product $product): bool
    {
        return $product->fulfillment === Fulfillment::AccessGrant;
    }

    /**
     * A question only on something that takes one.
     *
     * ~~Every reading accepts one~~ Every reading written by hand accepts one
     * and none demands one. A pass and an add-on have nothing to ask about, and
     * `allows_question` is where that is recorded. **`one-card` is refused one
     * here since #142** (28 December 2026), because its question is asked after
     * payment, on the reading page. Nothing in this rule changed: the catalogue
     * did.
     *
     * The only rule here that hangs on a field other than the product, because
     * it is the only one where the thing the customer can change is the
     * question rather than what they are buying.
     */
    public static function aQuestionOnlyWhereOneIsTaken(): Rule
    {
        return Rule::aboutTheProduct(
            met: fn (Product $product, Line $line): bool => blank($line->question) || $product->allows_question,
            field: 'question',
            words: 'This one does not take a question.',
            fault: fn (Line $line): string => "Product [{$line->key}] does not take a question.",
        );
    }

    /**
     * A question only on a line nobody gifted.
     *
     * **The buyer is not the person who will ask.** A present is opened by
     * somebody who has not seen the reading yet, and the question they type at
     * redemption is the one that gets written. A question typed at checkout
     * beside a gift is the buyer asking on behalf of a stranger, about a
     * reading whose answer will never be sent to them.
     *
     * **Refused rather than quietly ignored**, added 3 September 2026, and the
     * only rule in this file that closes a hole in a document rather than in
     * the code. `API_CONTRACT.md` has promised the 422 since 2 September and
     * `PlaceOrder` wrote a null instead, so the buyer's words were dropped and
     * nobody was told. That left `question` and `gift` behaving differently on
     * one line for the same fault, with the principle the contract states two
     * lines above it, that a gift on a line that may not carry one is refused
     * rather than quietly ignored, applying to one field and not the other.
     *
     * The frontend had not built against the endpoint when this landed, which
     * is the whole of why it was the cheap moment to choose. Nothing was
     * relying on either behaviour.
     *
     * Not `aboutTheProduct`, because unlike every rule around it this is not a
     * fact about the catalogue at all. Both fields arrived on one line and
     * neither of them is a thing anybody sells.
     *
     * Hung on `question` rather than on `gift`, because the question is the
     * half the buyer can take back. They chose the present.
     *
     * **Blank is nothing asked**, the same reading `aQuestionOnlyWhereOneIsTaken`
     * gives and the same one `prepareForValidation` gives an empty email. A form
     * that posts every field it has sends `""` for the one nobody filled in, and
     * refusing an ordinary present over that would be refusing an order for a
     * field the buyer never touched.
     */
    public static function aQuestionOnlyOnALineNobodyGifted(): Rule
    {
        return Rule::make(
            met: fn (Line $line): bool => blank($line->question) || $line->gift === null,
            field: 'question',
            words: 'A present carries no question. Whoever receives it asks their own.',
            fault: fn (Line $line): string => "Line [{$line->key}] carries both a question and a gift.",
        );
    }
}
