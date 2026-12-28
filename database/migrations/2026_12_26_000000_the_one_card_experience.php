<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The One Card Experience: a reading link and a fixed deck per paid One Card
     * line, a reading that knows its status and holds its text, and the cards a
     * reading was drawn with. #141, epic #139, ADR 0007 (#140).
     *
     * **Schema and nothing that writes it.** Settlement mints the links (#142)
     * and the ask creates the readings and their cards (#145). Until those land,
     * every existing reading reads back `by_hand`, which is true of all of them.
     *
     * **`readings.order_line_id` becomes unique here**, after
     * `2026_09_02_000000_a_reading_is_a_row` deliberately left it not unique on
     * the grounds that "nothing here promises it is asked about exactly once".
     * Decision 5 of #139 now promises exactly that: the pick creates the
     * reading, a repeat ask returns the same one, and this index is what is left
     * standing if the row lock in #145 is ever wrong. M7 asked for the same key
     * in August ("idempotency is keyed to the order line, not the order"). One
     * line is one reading for every product: the three written readings are
     * asked once at settlement or once at redemption, and ~~One Card lines take
     * quantity 1 from #142~~ every line takes quantity 1 from #151 (28 December
     * 2026).
     */
    public function up(): void
    {
        // **Checked before anything changes**, so a failure leaves the schema as
        // it was. No code path creates two readings on one line today, so this
        // should never fire; if it does, it names the lines rather than leaving
        // somebody to decode a constraint error after half a migration.
        $repeated = DB::table('readings')
            ->select('order_line_id')
            ->groupBy('order_line_id')
            ->havingRaw('count(*) > 1')
            ->orderBy('order_line_id')
            ->pluck('order_line_id');

        if ($repeated->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot make readings.order_line_id unique: these order lines have more than one reading: '
                .$repeated->implode(', ').'. Decide which reading each line keeps before migrating (#141).'
            );
        }

        Schema::create('reading_links', function (Blueprint $table) {
            $table->id();

            // One link per paid One Card line, and the unique index is the
            // backstop under `MarkOrderPaid`'s lock (#142). Restricted, like
            // every other row hanging off a purchase: deleting the record of a
            // purchase must fail loudly rather than strand the buyer's way back.
            $table->foreignId('order_line_id')->unique()->constrained()->restrictOnDelete();

            // `ReadingLink::mintToken()`, 48 characters from 62, never derived
            // from anything. 64 leaves room without inviting a longer token
            // nobody decided on. Unique, so one token can never open two
            // purchases.
            $table->string('token', 64)->unique();

            // The deck, in wheel order: `[{ "card_id": 18, "reversed": true }, ...]`.
            // Shuffled once at settlement and never again, so a pick always
            // gives the same card the same way up (decision 2 of #139).
            // **Not null**: the empty pool is `[]`, which is a fact about the
            // day it was minted, not a missing value. Deliberately not a foreign
            // key per card: the deck is a record of what was dealt, and the
            // reading's own card is constrained in `reading_cards` at the pick.
            $table->jsonb('deck');

            $table->timestamps();
        });

        Schema::table('readings', function (Blueprint $table) {
            // `ReadingStatus`. **Defaults to `by_hand`**, so every existing
            // reading, all of them written by Jennifer, reads back as what it
            // is, and `AskForReading` needs no change to keep writing them.
            // An AI reading is `pending` at the ask, `writing` once a worker
            // claims it, then `ready`, or `by_hand` if it falls back to her.
            $table->string('status')->default('by_hand');

            // The language an AI reading is written in, from the ask's path.
            // Null on hand-written readings: she writes in whatever language
            // she and the querent share, and nothing here decides that.
            $table->string('locale')->nullable();

            // `{ "card": "...", "answer": ["...", "..."], "carry": "..." }`, plain
            // text. Null until written, and null on every hand-written reading,
            // whose words never pass through this system.
            $table->jsonb('text')->nullable();

            // Which `ReadingWriter` wrote it and in which voice (M7 decision 5),
            // so a reading can be traced to the thing that produced it.
            $table->string('writer')->nullable();
            $table->string('voice_version')->nullable();

            // When a worker claimed it (the sweep reads this), when the writer
            // finished, and when it was handed to Jennifer instead.
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('written_at')->nullable();
            $table->timestamp('failed_at')->nullable();

            $table->unique('order_line_id');
        });

        Schema::create('reading_cards', function (Blueprint $table) {
            $table->id();

            // A reading's cards go with it. Nothing else points at this row.
            $table->foreignId('reading_id')->constrained()->cascadeOnDelete();

            // Restricted. The link works forever, so a reading must always be
            // able to say which card it was drawn with. The panel soft deletes
            // cards, which leaves the row; this refuses the row itself going.
            $table->foreignId('card_id')->constrained()->restrictOnDelete();

            // Position in the reading's spread: always 0 for One Card, and the
            // shape the panel fulfillment milestone needs for three, five and
            // more (M7 step 2's amendment of 25 August 2026).
            $table->unsignedSmallInteger('ordinal');

            $table->boolean('reversed')->default(false);

            // The wheel position the buyer picked. Null on cards Jennifer chose.
            $table->unsignedSmallInteger('deck_position')->nullable();

            $table->unique(['reading_id', 'ordinal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_cards');

        Schema::table('readings', function (Blueprint $table) {
            $table->dropUnique(['order_line_id']);
            $table->dropColumn([
                'status', 'locale', 'text', 'writer', 'voice_version',
                'claimed_at', 'written_at', 'failed_at',
            ]);
        });

        Schema::dropIfExists('reading_links');
    }
};
