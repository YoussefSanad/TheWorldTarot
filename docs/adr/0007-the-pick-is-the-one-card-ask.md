# The pick is the One Card ask

> **Decided 25 and 26 December 2026**, planning the One Card Experience, epic
> #139. Written 27 December 2026 by #140. The plan is the comment on #139
> (https://github.com/YoussefSanad/TheWorldTarot/issues/139#issuecomment-8093249304),
> and the UX source of truth is the prototype it links to.
>
> **It overrides parts of `docs/plans/milestone-7-plan.md`** (never approved)
> and `docs/plans/milestone-7-journeys.md`, and it amends
> `0004-a-reading-is-a-row-of-its-own.md` for the One Card Reading only. Each
> of those documents carries a dated pointer here.
>
> ~~**Status of the engineering calls in "Made at planning" below: proposed.**
> The owner's agreement of #140 confirms them. A veto is struck through and
> dated here, and the affected tickets change before they are built.~~
> **Agreed 28 December 2026.** The owner agreed all seven engineering calls
> in "Made at planning" below on #140, with no veto.

## What changed

M7 imagined the One Card Reading as something that happens **to** the buyer:
they pay, `MarkOrderPaid` draws a card, a job writes the reading, and a page
plays it back. The prototype approved over nine versions in December 2026 makes
it something the buyer **does**: they ask their question after paying, watch
the deck shuffle, and pick a card from a wheel. A card drawn at settlement
cannot be picked, so the moment the reading starts existing moves from the
payment to the pick.

That is the whole of this decision. Everything below is what follows from it,
and what it does not change.

## The decisions of 25 December 2026

Not reopened. Recorded here so the next person to have the original idea finds
the answer.

1. **The question is asked after payment, on the reading page.** The One Card
   product page has no question field, `one-card` answers
   `allows_question: false`, and a question on a `one-card` order line is a 422.
   The question of record is `readings.question`, written at the ask, as
   `CONTEXT.md` already defines it. `order_lines.question` is always null on a
   `one-card` line.
2. **The pick returns the card at that position in a deck fixed per
   purchase.** At settlement the deck is shuffled once and stored, order and
   orientation both, on `reading_links.deck`. Picking position 7 always gives
   the same card the same way up for that purchase, whatever happens to the
   tab. The deck's order never leaves the backend; only its size does.
3. **Reversals are included**, and each card is as likely to come out reversed
   as upright. Decided at settlement, stored in the deck, copied onto
   `reading_cards.reversed` at the pick.
4. **A private reading link is the way back.** One Card buyers are guests with
   no account. The token is a bearer credential like a gift code: it may appear
   in the page address, but it goes to the API **only in request bodies, never
   in a path** (frontend #170's rule). The link is in the receipt and on the
   confirmation page, and it works forever.
5. **The pick creates the reading.** `POST /readings/ask` is ADR 0004's "ask"
   for this product. A repeat ask returns the same card and the same reading.
   Two things guard it: a **unique `readings.order_line_id`**, and the writer
   job's `pending` to `writing` claim.
6. **The reading's text comes from a `ReadingWriter` behind an interface**,
   with `SampleReading` as the stand-in until spike #96 settles the real writer
   and its voice. **If the writer fails, the reading goes to Jennifer** to
   finish by hand. **The reading's text is never emailed.**

## The owner's answers, 26 December 2026

- **The One Card Reading page is part of this epic**, in the style of the other
  reading pages with copy of its own (frontend #203).
- **There is no `refunded` state, because there are no refunds.** A refund made
  by hand in the Stripe dashboard is invisible to this system, so a state for
  it would be a state nothing can reach. The page has five states.
- **A buyer whose reading goes to Jennifer is emailed**, reusing
  `ReadingOnItsWay`. It carries no reading text.

## Made at planning, ~~proposed until #140 is agreed~~ agreed 28 December 2026

The planning lead's engineering calls, from section 1 of the plan.

- **The token goes in the URL fragment, `/your-reading/#<token>`, not `?t=`.**
  A fragment is never sent to any server and never appears in a `Referer`, so
  the token stays out of Cloudflare's edge logs and out of every third party
  the page loads. It is still in the page address, as decision 4 allows.
- **The deck pool is the cards on the website in `en` that have a film**, the
  pool `cards/draw` uses (`FilmSource::eligible()`). Orders record no language
  and adding one would change `POST /orders`. The **reading** is written in the
  language of the ask's path, stored on `readings.locale`. A deck may hold
  fewer than 22 cards; with none, the reading goes straight to Jennifer.
- **`readings.status` defaults to `by_hand`.** Every hand-written reading is
  `by_hand`, the existing ones included, because that is true of them.
  Jennifer's working list becomes **undelivered and `by_hand`**, so an AI
  reading still being written never appears on it, and the One Card fallback
  lands there with no extra rule.
- **A ready AI reading is stamped `delivered_at`**, so `MarkOrderFulfilled`
  closes the order once the reading is on the page.
- **A new `Fulfillment::AiReading`**, the name M7 step 4 gave it. One Card
  answers `allows_question: false` and its line takes quantity 1, so one line is
  one reading and the unique key means what it says. `linesNeedingAPerson()`
  already filters on `ManualPdf`, so settlement stops mailing Jennifer about
  One Card with no new branch.
- **Reversed keywords live in the frontend's `card-content.json`**, beside the
  upright keywords the Library already reads. The backend holds no keywords
  today and gains none.
- **No `RefusesAnybodyElse` on the reading endpoints.** The token is the whole
  authority, and a forwarded link works for whoever holds it (M7 decision 2).
  Somebody signed in as another customer still reaches the reading.

## What this changes in M7

`docs/plans/milestone-7-plan.md` was drafted on 11 August 2026 and never
approved. Where it and this ADR disagree, this ADR wins.

- **The card is drawn at the pick, not in `MarkOrderPaid`.** M7 step 4's
  `BeginReading` inside settlement, drawing from the pool in the order's
  language, does not get built. Settlement **mints the reading link and the
  fixed deck** instead (#142), inside the same locked `pending` to `paid`
  transaction, beside `mintTheGiftCodes()`. Settlement is still the only place
  a link can come from, so a link exists only after payment.
- **M7's paywall sentence is replaced.** M7 said: "nothing but `MarkOrderPaid`
  may create a reading row, and nothing but a reading row may cause a call to
  the writer. There is no endpoint a customer can reach that starts a
  generation." **Now a customer request, the ask, starts a generation.** Hard
  rule 7 still holds by structure, one step removed: no payment, no link; no
  link, no reading row; no reading row, no writer call. And it happens **once
  per purchase, ever**: the unique `readings.order_line_id` refuses a second
  row, and the job's claim refuses a second write. An attacker holding a link
  can trigger nothing a second time.
- **The address is a token on a `reading_links` row minted at settlement, not
  a token on the order minted at placement.** M7 put it on the order so a
  buyer could be sent to it before the money landed. The confirmation page now
  waits for settlement instead (the threshold, frontend #205), reading
  `reading_url` from `POST /orders/status`, so no credential exists for an
  abandoned checkout.
- **The page's endpoint is `POST /{locale}/readings/lookup`**, not M7's
  `GET /api/v1/orders/{token}`, because the token never travels in a path.
- **`readings.order_line_id` becomes unique.** Migration
  `2026_09_02_000000_a_reading_is_a_row` left it non-unique deliberately; #141
  makes it unique, which is what M7's "idempotency is keyed to the order line"
  asked for. `CLAUDE.md` section 4's "unique constraint on order ID" is the
  older form of the same rule, and M7 already flagged it as wrong.

## What this changes in ADR 0004

ADR 0004 says two moments create a reading: settlement, for a line nobody
gifted, and redemption, for a line somebody did. **For One Card there is a
third, and it replaces settlement: the pick.** A paid One Card line holds a
reading link and a deck, and no reading, until the buyer picks. Everything else
in ADR 0004 stands, and its argument is what makes this possible: a reading
already exists from the moment somebody asks and never before, and "a paid
reading can be unasked" is already a state the schema can hold.

One consequence ADR 0004 did not need: **an `AiReading` line with no reading
is not delivered**, so `Order::everythingItOwesHasGone()` gains that clause
(#142). Without it an order holding an unasked One Card would be marked
fulfilled at settlement.

## What this does not change

- **The other three readings** are bought, asked at settlement and written by
  hand exactly as today. Their status is `by_hand`.
- **`GET /cards/draw`** stays public, stateless and the homepage's. The deck
  shares its pool and its film signing (`FilmSource::playbackFor()`), and
  nothing else.
- **Gifting.** `one-card` is not giftable.
- **The writer's voice and provider** are spike #96's.

## Consequences

- Three new pieces of schema (#141): `reading_links`, the status and text
  columns on `readings`, and `reading_cards`.
- Two new endpoints and one new key on `/orders/status`, all in
  `API_CONTRACT.md` under "Readings" and `POST /orders/status`.
- The receipt for a One Card line carries **Begin your reading** and stops
  promising a PDF (#146).
- **Launch needs 22 of 22 cards drawable on production.** Production has 2
  today (III and XVII). The empty-pool path goes to Jennifer, so nothing
  breaks, but a 2-card wheel is not the product.
